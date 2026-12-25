<?php

namespace App\Services\New\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Services\New\OrderTaxService;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class OrderTaxAnalyticsService extends OrderTaxService
{
    use ComparablePeriodTrait;

    private const ORDER_TYPE_ORDER = 'order';

    private const SELLER_TYPE_ADMIN = 'admin';

    private const TAX_FOR_ORDERS = 'tax_for_orders';

    public const SETUP_TYPE_PRODUCT_WISE = 'product_wise';

    public const SETUP_TYPE_CATEGORY_WISE = 'category_wise';

    public const SETUP_TYPE_ORDER_WISE = 'order_wise';

    public const PAYER_ADMIN = 'admin';

    public const PAYER_VENDOR = 'vendor';

    private const ORDER_STATUS_DELIVERED = 'delivered';

    public function getCollectedTaxByModule(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        $totals = [];

        $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->selectRaw('orders.business_module AS business_module, orders.seller_is AS seller_is, COALESCE(SUM(order_taxes.tax_amount), 0) AS tax')
            ->groupBy('orders.business_module', 'orders.seller_is')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$totals): void {
                $payer = $row->seller_is === self::SELLER_TYPE_ADMIN ? self::PAYER_ADMIN : self::PAYER_VENDOR;
                $totals[$row->business_module][$payer] = ($totals[$row->business_module][$payer] ?? 0) + (float) $row->tax;
            });

        return $totals;
    }

    public function getCollectedTaxTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'order_taxes.created_at');
        $trend = [];

        $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->selectRaw("{$bucket} AS bucket, orders.seller_is AS seller_is, COALESCE(SUM(order_taxes.tax_amount), 0) AS tax")
            ->groupBy('bucket', 'orders.seller_is')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$trend): void {
                $payer = $row->seller_is === self::SELLER_TYPE_ADMIN ? self::PAYER_ADMIN : self::PAYER_VENDOR;
                $trend[$row->bucket][$payer] = ($trend[$row->bucket][$payer] ?? 0) + (float) $row->tax;
            });

        return $trend;
    }

    public function getCollectedTaxByStore(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->selectRaw("CASE WHEN orders.seller_is = ? THEN 'admin' ELSE CAST(orders.seller_id AS CHAR) END AS store_key, COALESCE(SUM(order_taxes.tax_amount), 0) AS tax", [self::SELLER_TYPE_ADMIN])
            ->groupBy('store_key')
            ->orderByDesc('tax')
            ->toBase()
            ->pluck('tax', 'store_key')
            ->map(fn (mixed $tax): float => (float) $tax)
            ->all();
    }

    public function getCollectedTaxByOrderForPeriods(CarbonInterface $from, CarbonInterface $to, CarbonInterface $previousFrom, CarbonInterface $previousTo, int $sellerId, ?string $businessModule = null): array
    {
        return [
            AnalyticsPeriod::WINDOW_CURRENT => $this->collectedTaxByOrder(query: $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)),
            AnalyticsPeriod::WINDOW_PREVIOUS => $this->collectedTaxByOrder(query: $this->collectedTaxQuery(from: $previousFrom, to: $previousTo, businessModule: $businessModule, sellerId: $sellerId)),
        ];
    }

    public function getCollectedTaxByOrderIds(array $orderIds, int $sellerId): array
    {
        $now = Carbon::now();

        return $this->collectedTaxByOrder(query: $this->collectedTaxQuery(from: $now, to: $now, businessModule: null, sellerId: $sellerId, orderIds: $orderIds));
    }

    public function getTaxLinesByOrder(array $orderIds, int $sellerId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $now = Carbon::now();
        $lines = [];

        $this->collectedTaxQuery(from: $now, to: $now, businessModule: null, sellerId: $sellerId, orderIds: $orderIds)
            ->selectRaw('order_taxes.order_id AS order_id, order_taxes.tax_on AS tax_on, order_taxes.tax_name AS tax_name, COALESCE(SUM(order_taxes.tax_amount), 0) AS tax')
            ->groupBy('order_taxes.order_id', 'order_taxes.tax_on', 'order_taxes.tax_name')
            ->orderBy('order_taxes.tax_on')
            ->orderBy('order_taxes.tax_name')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$lines): void {
                $lines[(int) $row->order_id][] = ['tax_on' => (string) $row->tax_on, 'tax_name' => (string) $row->tax_name, 'tax' => (float) $row->tax];
            });

        return $lines;
    }

    private function collectedTaxByOrder(Builder $query): array
    {
        return $query->selectRaw('order_taxes.order_id AS order_id, orders.business_module AS business_module, COALESCE(SUM(order_taxes.tax_amount), 0) AS tax, MIN(order_taxes.created_at) AS charged_at')
            ->groupBy('order_taxes.order_id', 'orders.business_module')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->order_id => [
                'business_module' => (string) $row->business_module,
                'tax' => (float) $row->tax,
                'charged_at' => (string) $row->charged_at,
            ]])
            ->all();
    }

    private function collectedTaxQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?array $orderIds = null): Builder
    {
        return $this->model->newQuery()
            ->join('orders', 'orders.id', '=', 'order_taxes.order_id')
            ->where('order_taxes.tax_for', self::TAX_FOR_ORDERS)
            ->where('order_taxes.order_type', self::ORDER_TYPE_ORDER)
            ->where('orders.order_status', self::ORDER_STATUS_DELIVERED)
            ->when($orderIds === null, fn (Builder $query) => $query->whereBetween('order_taxes.created_at', [$from, $to]))
            ->when($orderIds !== null, fn (Builder $query) => $query->whereIn('order_taxes.order_id', $orderIds))
            ->when($businessModule !== null, fn (Builder $query) => $query->where('orders.business_module', $businessModule))
            ->when($sellerId !== null, fn (Builder $query) => $query->where('orders.seller_is', 'seller')->where('orders.seller_id', $sellerId));
    }

    private const TAX_ON_DELIVERY_CHARGE = 'tax_on_delivery_charge';

    public function countTaxedOrders(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): int
    {
        return (int) $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->where('order_taxes.tax_amount', '>', 0)
            ->toBase()
            ->distinct()
            ->count('order_taxes.order_id');
    }

    public function getDeliveryChargeTax(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): float
    {
        return (float) $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->where('order_taxes.tax_on', self::TAX_ON_DELIVERY_CHARGE)
            ->sum('order_taxes.tax_amount');
    }

    public function getTaxedOrderList(
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $businessModule = null,
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        ?int $sellerId = null,
    ): LengthAwarePaginator {
        return $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->where('order_taxes.tax_amount', '>', 0)
            ->when(! empty($searchValue), fn (Builder $query) => $query->where('orders.id', 'like', '%'.$searchValue.'%'))
            ->selectRaw('orders.id AS order_id, MAX(orders.created_at) AS ordered_at, MAX(orders.business_module) AS business_module, MAX(orders.order_amount) AS order_amount, COALESCE(SUM(order_taxes.tax_amount), 0) AS tax')
            ->groupBy('orders.id')
            ->orderByDesc('ordered_at')
            ->toBase()
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function getSetupTypeByOrder(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?array $orderIds = null): array
    {
        return $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, orderIds: $orderIds)
            ->where('order_taxes.tax_on', self::TAX_ON_BASIC)
            ->selectRaw('order_taxes.order_id AS order_id, MAX(order_taxes.tax_type) AS setup_type')
            ->groupBy('order_taxes.order_id')
            ->toBase()
            ->pluck('setup_type', 'order_id')
            ->all();
    }

    public function getSetupTypeByOrderIds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        return $this->orderTaxesOfOrders(orderIds: $orderIds)
            ->where('order_taxes.tax_on', self::TAX_ON_BASIC)
            ->selectRaw('order_taxes.order_id AS order_id, MAX(order_taxes.tax_type) AS setup_type')
            ->groupBy('order_taxes.order_id')
            ->toBase()
            ->pluck('setup_type', 'order_id')
            ->all();
    }

    public function getTaxedDeliveryChargeByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        return $this->orderTaxesOfOrders(orderIds: $orderIds)
            ->join('orders', 'orders.id', '=', 'order_taxes.order_id')
            ->where('order_taxes.tax_on', self::TAX_ON_DELIVERY_CHARGE)
            ->where('order_taxes.tax_amount', '>', 0)
            ->selectRaw('order_taxes.order_id AS order_id, MAX(orders.shipping_cost) AS shipping_cost')
            ->groupBy('order_taxes.order_id')
            ->toBase()
            ->pluck('shipping_cost', 'order_id')
            ->map(fn (mixed $shippingCost): float => (float) $shippingCost)
            ->all();
    }

    private function orderTaxesOfOrders(array $orderIds): Builder
    {
        return $this->model->newQuery()
            ->where('order_taxes.tax_for', self::TAX_FOR_ORDERS)
            ->where('order_taxes.order_type', self::ORDER_TYPE_ORDER)
            ->whereIn('order_taxes.order_id', $orderIds);
    }

    public function getChargedRatesByOrder(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?array $orderIds = null): array
    {
        $rates = [];

        $this->collectedTaxQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, orderIds: $orderIds)
            ->where('order_taxes.tax_on', self::TAX_ON_BASIC)
            ->where('order_taxes.tax_rate', '>', 0)
            ->toBase()
            ->distinct()
            ->get(['order_taxes.order_id', 'order_taxes.tax_rate'])
            ->each(function (object $row) use (&$rates): void {
                $rates[(int) $row->order_id][] = (float) $row->tax_rate;
            });

        return $rates;
    }
}
