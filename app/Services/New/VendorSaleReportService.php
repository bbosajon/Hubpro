<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Services\BaseService;
use App\Traits\ReportFigureCacheTrait;
use App\Traits\ReportPeriodTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

class VendorSaleReportService extends BaseService
{
    use ReportFigureCacheTrait;
    use ReportPeriodTrait;

    private const SELLER_IS_SELLER = 'seller';

    private const ORDER_STATUS_DELIVERED = 'delivered';

    private const ORDER_TYPE_DEFAULT = 'default_type';

    private const DISCOUNT_TYPE_COUPON = 'coupon_discount';

    private const COUPON_BEARER_IN_HOUSE = 'inhouse';

    private const FREE_DELIVERY_BEARER_ADMIN = 'admin';

    private const SHIPPING_RESPONSIBILITY_SELLER_WISE = 'sellerwise_shipping';

    private const DELIVERY_TYPE_SELF = 'self_delivery';

    private const REFUND_STATUS_REFUNDED = 'refunded';

    private const REFUND_PAYMENT_STATUS_PAID = 'paid';

    public function __construct(
        Order $order,
        private readonly RefundRequest $refundRequest,
    ) {
        parent::__construct($order);
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    protected function query(): Builder
    {
        return parent::query()->businessModule($this->businessModule());
    }

    public function getVendorSaleList(
        string $dateType,
        ?string $from = null,
        ?string $to = null,
        ?int $sellerId = null,
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        ?string $asOf = null,
        ?array $sellerFigures = null,
    ): Collection|LengthAwarePaginator {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to, asOf: $asOf);

        if ($sellerFigures !== null && ! $searchValue && $dataLimit !== 'all') {
            return $this->paginateSellerFigures(period: $period, sellerFigures: $sellerFigures, perPage: (int) $dataLimit, page: $page);
        }

        $query = $this->deliveredVendorOrdersQuery(period: $period, sellerId: $sellerId)
            ->with(['seller.shop'])
            ->select('seller_id')
            ->selectRaw('COUNT(*) AS total_order_count, SUM(order_amount) AS total_order_amount, SUM(admin_commission) AS total_admin_commission')
            ->when($searchValue, fn (Builder $builder) => $this->applyVendorSearch(query: $builder, searchValue: $searchValue))
            ->groupBy('seller_id');

        $vendorSales = $dataLimit === 'all' ? $query->get() : $query->paginate(perPage: (int) $dataLimit, page: $page, total: fn (): int => $this->rememberReportFigures(
            key: 'vendor-sale-report.list-total',
            period: $period,
            build: fn (): int => $query->toBase()->getCountForPagination(),
            params: ['seller_id' => $sellerId, 'search' => $searchValue],
        ));
        $isPaginated = $vendorSales instanceof LengthAwarePaginator;
        $sellerIds = ($isPaginated ? $vendorSales->getCollection() : $vendorSales)->pluck('seller_id')->all();
        $refunds = $this->getRefundsBySeller(period: $period, sellerIds: $sellerIds);

        $toRow = fn (Order $vendorSale): array => $this->buildVendorSaleRow(vendorSale: $vendorSale, refundAmount: $refunds->get($vendorSale->seller_id));

        return $isPaginated ? $vendorSales->through($toRow) : $vendorSales->map($toRow);
    }

    public function getOrderAmountChartStatuses(string $dateType): ?array
    {
        return $dateType === self::DATE_TYPE_TODAY ? null : [self::ORDER_STATUS_DELIVERED];
    }

    /** @return array<int, array{duration: int|string, order_amount: float}> */
    public function getOrderAmountChart(string $dateType, ?string $from = null, ?string $to = null, ?int $sellerId = null, ?array $bucketAmounts = null): array
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to);

        if ($bucketAmounts !== null) {
            return $this->chartOfAmounts(period: $period, amounts: collect($bucketAmounts));
        }

        return $this->rememberReportFigures(
            key: 'vendor-sale-report.amount-chart',
            period: $period,
            build: fn (): array => $this->buildOrderAmountChart(period: $period, dateType: $dateType, sellerId: $sellerId),
            params: ['date_type' => $dateType, 'seller_id' => $sellerId],
        );
    }

    private function buildOrderAmountChart(array $period, string $dateType, ?int $sellerId): array
    {
        $amounts = $this->query()
            ->where('seller_is', self::SELLER_IS_SELLER)
            ->when($dateType !== self::DATE_TYPE_TODAY, fn (Builder $builder) => $builder->where('order_status', self::ORDER_STATUS_DELIVERED))
            ->when($sellerId !== null, fn (Builder $builder) => $builder->where('seller_id', $sellerId))
            ->whereBetween('created_at', [$period['start'], $period['end']])
            ->selectRaw($this->bucketExpression(period: $period).' AS bucket, COALESCE(SUM(order_amount), 0) AS order_amount')
            ->groupBy('bucket')
            ->toBase()
            ->pluck('order_amount', 'bucket');

        return $this->chartOfAmounts(period: $period, amounts: $amounts);
    }

    private function chartOfAmounts(array $period, Collection $amounts): array
    {
        $chart = [];
        foreach ($period['buckets'] as $bucket => $duration) {
            $chart[] = ['duration' => $duration, 'order_amount' => (float) $amounts->get($bucket, 0)];
        }

        return $chart;
    }

    /** @return array{total_store_earning: float, total_order_amount: float, delivered_order_count: int, active_vendor_count: int, average_vendor_revenue: float, average_order_value: float} */
    public function getVendorSaleSummary(string $dateType, ?string $from = null, ?string $to = null, ?int $sellerId = null, ?array $orderTotals = null): array
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to);

        return $this->rememberReportFigures(
            key: 'vendor-sale-report.summary',
            period: $period,
            build: fn (): array => $this->buildVendorSaleSummary(
                period: $period,
                sellerId: $sellerId,
                orderTotals: $orderTotals === null ? $this->getDeliveredVendorOrderTotals(period: $period, sellerId: $sellerId) : (object) $orderTotals,
            ),
            params: ['seller_id' => $sellerId],
        );
    }

    public static function saleEarningExpression(): string
    {
        return "COALESCE(order_amount, 0) + COALESCE(refer_and_earn_discount, 0) - COALESCE(shipping_cost, 0)
            + CASE WHEN discount_type = '".self::DISCOUNT_TYPE_COUPON."' AND coupon_discount_bearer = '".self::COUPON_BEARER_IN_HOUSE."' THEN COALESCE(discount_amount, 0) ELSE 0 END
            + CASE WHEN is_shipping_free <> 0 AND free_delivery_bearer = '".self::FREE_DELIVERY_BEARER_ADMIN."' THEN COALESCE(extra_discount, 0) ELSE 0 END
            + CASE WHEN order_type = '".self::ORDER_TYPE_DEFAULT."' AND shipping_responsibility = '".self::SHIPPING_RESPONSIBILITY_SELLER_WISE."' THEN
                CASE WHEN COALESCE(is_shipping_free, 0) = 0 THEN COALESCE(shipping_cost, 0) ELSE COALESCE(extra_discount, 0) END
            ELSE 0 END
            - CASE WHEN order_type = '".self::ORDER_TYPE_DEFAULT."' AND delivery_type = '".self::DELIVERY_TYPE_SELF."' AND shipping_responsibility = '".self::SHIPPING_RESPONSIBILITY_SELLER_WISE."' THEN COALESCE(deliveryman_charge, 0) ELSE 0 END";
    }

    private function getDeliveredVendorOrderTotals(array $period, ?int $sellerId): object
    {
        return $this->deliveredVendorOrdersQuery(period: $period, sellerId: $sellerId)
            ->selectRaw(
                'COALESCE(SUM(order_amount), 0) AS total_order_amount,
                COALESCE(SUM('.self::saleEarningExpression().'), 0) AS earn_from_order,
                COALESCE(SUM(admin_commission), 0) AS admin_commission,
                COUNT(*) AS delivered_order_count,
                COUNT(DISTINCT seller_id) AS active_vendor_count'
            )
            ->toBase()
            ->first();
    }

    private function paginateSellerFigures(array $period, array $sellerFigures, int $perPage, ?int $page): LengthAwarePaginator
    {
        $page ??= Paginator::resolveCurrentPage();
        $pageRows = array_slice($sellerFigures, ($page - 1) * $perPage, $perPage);
        $vendorSales = $this->model->newCollection(array_map(
            fn (array $row): Order => $this->model->newFromBuilder([
                'seller_id' => (int) $row['seller_id'],
                'total_order_count' => (int) $row['total_order_count'],
                'total_order_amount' => $row['total_order_amount'],
                'total_admin_commission' => $row['total_admin_commission'],
            ]),
            $pageRows,
        ))->load(['seller.shop']);
        $refunds = $this->getRefundsBySeller(period: $period, sellerIds: $vendorSales->pluck('seller_id')->all());

        return new LengthAwarePaginator(
            items: $vendorSales->map(fn (Order $vendorSale): array => $this->buildVendorSaleRow(vendorSale: $vendorSale, refundAmount: $refunds->get($vendorSale->seller_id)))->all(),
            total: count($sellerFigures),
            perPage: $perPage,
            currentPage: $page,
            options: ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
    }

    private function buildVendorSaleSummary(array $period, ?int $sellerId, object $orderTotals): array
    {
        $totalOrderAmount = (float) $orderTotals->total_order_amount;
        $deliveredOrderCount = (int) $orderTotals->delivered_order_count;
        $activeVendorCount = (int) $orderTotals->active_vendor_count;

        return [
            'total_store_earning' => (float) $orderTotals->earn_from_order
                - (float) $orderTotals->admin_commission
                - $this->getPaidRefundAmount(period: $period, sellerId: $sellerId),
            'total_order_amount' => $totalOrderAmount,
            'delivered_order_count' => $deliveredOrderCount,
            'active_vendor_count' => $activeVendorCount,
            'average_vendor_revenue' => $activeVendorCount > 0 ? $totalOrderAmount / $activeVendorCount : 0.0,
            'average_order_value' => $deliveredOrderCount > 0 ? $totalOrderAmount / $deliveredOrderCount : 0.0,
        ];
    }

    private function deliveredVendorOrdersQuery(array $period, ?int $sellerId): Builder
    {
        return $this->query()
            ->where(['seller_is' => self::SELLER_IS_SELLER, 'order_status' => self::ORDER_STATUS_DELIVERED])
            ->when($sellerId !== null, fn (Builder $builder) => $builder->where('seller_id', $sellerId))
            ->whereBetween('created_at', [$period['start'], $period['end']]);
    }

    private function applyVendorSearch(Builder $query, string $searchValue): void
    {
        $query->where(function (Builder $inner) use ($searchValue): void {
            $inner->whereHas('seller.shop', fn (Builder $shop) => $shop->where('name', 'like', "%{$searchValue}%"))
                ->orWhereHas('seller', fn (Builder $seller) => $seller->where('f_name', 'like', "%{$searchValue}%")
                    ->orWhere('l_name', 'like', "%{$searchValue}%")
                    ->orWhereRaw("CONCAT(f_name, ' ', l_name) LIKE ?", ["%{$searchValue}%"])
                    ->orWhereRaw("CONCAT(l_name, ' ', f_name) LIKE ?", ["%{$searchValue}%"]));
        });
    }

    private function getRefundsBySeller(array $period, array $sellerIds): Collection
    {
        if ($sellerIds === []) {
            return collect();
        }

        return $this->refundQuery(period: $period)
            ->whereIn('orders.seller_id', $sellerIds)
            ->selectRaw('orders.seller_id AS payer_id, SUM(refund_requests.amount) AS amount')
            ->groupBy('orders.seller_id')
            ->toBase()
            ->pluck('amount', 'payer_id');
    }

    private function getPaidRefundAmount(array $period, ?int $sellerId): float
    {
        return (float) $this->refundQuery(period: $period)
            ->where('refund_requests.payment_status', self::REFUND_PAYMENT_STATUS_PAID)
            ->when($sellerId !== null, fn (Builder $builder) => $builder->where('orders.seller_id', $sellerId))
            ->sum('refund_requests.amount');
    }

    private function refundQuery(array $period): Builder
    {
        return $this->refundRequest->newQuery()
            ->join('orders', 'orders.id', '=', 'refund_requests.order_id')
            ->where('orders.seller_is', self::SELLER_IS_SELLER)
            ->where('orders.business_module', $this->businessModule())
            ->where('refund_requests.status', self::REFUND_STATUS_REFUNDED)
            ->whereBetween('refund_requests.updated_at', [$period['start'], $period['end']]);
    }

    /** @return array{seller_id: int, shop_name: ?string, is_verified: bool, vendor_name: ?string, total_order_count: int, total_order_amount: float, total_admin_commission: float, refund_rate: ?float} */
    private function buildVendorSaleRow(Order $vendorSale, mixed $refundAmount): array
    {
        $totalOrderAmount = (float) $vendorSale->total_order_amount;

        return [
            'seller_id' => (int) $vendorSale->seller_id,
            'shop_name' => $vendorSale->seller?->shop?->name,
            'is_verified' => (bool) $vendorSale->seller?->hasVerifiedBadge(),
            'vendor_name' => $vendorSale->seller ? $vendorSale->seller->f_name.' '.$vendorSale->seller->l_name : null,
            'total_order_count' => (int) $vendorSale->total_order_count,
            'total_order_amount' => $totalOrderAmount,
            'total_admin_commission' => (float) $vendorSale->total_admin_commission,
            'refund_rate' => $refundAmount === null ? null : ($totalOrderAmount > 0 ? (float) $refundAmount / $totalOrderAmount * 100 : 0.0),
        ];
    }
}
