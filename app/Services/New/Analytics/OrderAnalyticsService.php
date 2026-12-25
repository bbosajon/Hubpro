<?php

namespace App\Services\New\Analytics;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService;
use App\Traits\AnalyticsFigureCacheTrait;
use App\Traits\AnalyticsParticipantSalesTrait;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class OrderAnalyticsService extends OrderService
{
    use AnalyticsFigureCacheTrait;
    use AnalyticsParticipantSalesTrait;
    use ComparablePeriodTrait;

    public const QUALIFIED_ID_COLUMN = 'orders.id';

    public const SALES_EXCLUDED_STATUSES = [self::STATUS_CANCELED, self::STATUS_FAILED, self::STATUS_RETURNED];

    public const STATUS_BUCKET_COMPLETED = 'completed';

    public const STATUS_BUCKET_IN_PROGRESS = 'in_progress';

    public const STATUS_BUCKET_PENDING = 'pending';

    public const STATUS_BUCKET_CANCELED = 'cancelled';

    public const STATUS_BUCKET_RETURNED = 'returned';

    public const STATUS_BUCKET_FAILED = 'failed';

    public const STATUS_BUCKETS = [
        self::STATUS_BUCKET_COMPLETED => [self::STATUS_DELIVERED],
        self::STATUS_BUCKET_IN_PROGRESS => [self::STATUS_CONFIRMED, self::STATUS_PROCESSING, self::STATUS_OUT_FOR_DELIVERY],
        self::STATUS_BUCKET_PENDING => [self::STATUS_PENDING],
        self::STATUS_BUCKET_CANCELED => [self::STATUS_CANCELED],
        self::STATUS_BUCKET_RETURNED => [self::STATUS_RETURNED],
        self::STATUS_BUCKET_FAILED => [self::STATUS_FAILED],
    ];

    private const PARTICIPANT_ORDERS_INDEX = 'idx_orders_created_participants';

    private const ORDER_PROMOTION_AMOUNTS_INDEX = 'idx_order_details_order_promotion_amounts';

    private const NO_BUCKET = '';

    private const NO_BUCKET_EXPRESSION = "''";

    private const SELLER_STATUS_INDEX = 'orders_scope_seller_index';

    private const EMPTY_COUPON_CODES = ['0', ''];

    private const HAS_KEPT_LINE_EXPRESSION = 'EXISTS (SELECT 1 FROM order_details WHERE order_details.order_id = orders.id AND order_details.refund_request NOT IN ('.OrderDetailService::REFUND_REQUEST_APPROVED.', '.OrderDetailService::REFUND_REQUEST_REFUNDED.'))';

    private const PARTICIPANT_ID_CHUNK_SIZE = 10000;

    private const FIRST_DELIVERED_ALIAS = 'first_delivered';

    private const NO_DELIVERY_MINUTES = ['total' => 0.0, 'count' => 0];

    private const NO_COURIER_DELIVERIES = ['assigned' => 0, 'delivered' => 0, 'revenue' => 0.0, 'minutes' => self::NO_DELIVERY_MINUTES, 'on_time' => 0, 'scored' => 0];

    private const NO_BUCKET_DELIVERIES = ['assigned' => 0, 'delivered' => 0, 'on_time' => 0, 'scored' => 0];

    /** @return array<int, string> */
    public static function salesStatuses(): array
    {
        return array_values(array_diff(self::ORDER_STATUSES, self::SALES_EXCLUDED_STATUSES));
    }

    public function getVendorSettledAndHeldOrders(CarbonInterface $from, CarbonInterface $to, QueryBuilder $settledOrderIds, int $sellerId, ?string $businessModule, bool $includesSettled, bool $includesHeld, ?string $searchValue, int $dataLimit, ?int $page): LengthAwarePaginator
    {
        $settledOrders = $settledOrderIds->newQuery()
            ->fromSub($settledOrderIds, 'settled_sources')
            ->selectRaw('CAST(settled_sources.source_id AS UNSIGNED) AS settled_order_id, MAX(settled_sources.occurred_at) AS settled_at')
            ->groupBy('settled_sources.source_id');
        $transactionDate = '(SELECT order_transactions.created_at FROM order_transactions WHERE order_transactions.order_id = orders.id ORDER BY order_transactions.id LIMIT 1)';

        return $this->model->newQuery()
            ->select($this->model->qualifyColumn('*'))
            ->selectRaw('settled_orders.settled_order_id IS NOT NULL AS is_settled')
            ->selectRaw('COALESCE(settled_orders.settled_at, '.$transactionDate.', orders.updated_at) AS earning_date')
            ->leftJoinSub($settledOrders, 'settled_orders', 'settled_orders.settled_order_id', '=', $this->model->qualifyColumn('id'))
            ->with(['orderTransaction', 'details' => fn ($details) => $details->select(['id', 'order_id', 'price', 'qty', 'discount'])])
            ->where($this->model->qualifyColumn('seller_is'), self::SELLER_IS_SELLER)
            ->where($this->model->qualifyColumn('seller_id'), $sellerId)
            ->where(function (Builder $query) use ($from, $to, $includesSettled, $includesHeld): void {
                $query->whereRaw('1 = 0')
                    ->when($includesSettled, fn (Builder $settled) => $settled->orWhereNotNull('settled_orders.settled_order_id'))
                    ->when($includesHeld, fn (Builder $held) => $held->orWhere(fn (Builder $onHold) => $onHold->whereNull('settled_orders.settled_order_id')->whereHas('orderTransaction', fn (Builder $transaction) => $transaction->where('status', OrderTransactionService::STATUS_HOLD)->whereBetween('created_at', [$from, $to]))));
            })
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->when($searchValue, fn (Builder $query) => $query->where($this->model->qualifyColumn('id'), 'like', '%'.$this->escapeLikeWildcards($searchValue).'%'))
            ->orderByDesc('earning_date')
            ->orderByDesc($this->model->qualifyColumn('id'))
            ->paginate(perPage: $dataLimit, page: $page);
    }

    public function getVendorPosOrders(CarbonInterface $from, CarbonInterface $to, int $sellerId): Collection
    {
        return $this->deliveredVendorPosOrderQuery(sellerId: $sellerId)
            ->whereBetween('created_at', [$from, $to])
            ->latest()
            ->get();
    }

    public function getVendorPosOrdersForPeriods(CarbonInterface $from, CarbonInterface $to, CarbonInterface $previousFrom, CarbonInterface $previousTo, int $sellerId): array
    {
        $windows = $this->comparableWindows(from: $from, to: $to, previousFrom: $previousFrom, previousTo: $previousTo);
        $query = $this->deliveredVendorPosOrderQuery(sellerId: $sellerId)
            ->select($this->model->getTable().'.*')
            ->latest();

        $this->whereWithinAnyWindow(query: $query, column: 'created_at', windows: $windows);
        $this->selectWindowFlags(query: $query, column: 'created_at', windows: $windows);

        return $this->splitRowsByWindow(rows: $query->get(), windows: $windows);
    }

    public function getVendorDeliveredOrdersForPeriods(CarbonInterface $from, CarbonInterface $to, CarbonInterface $previousFrom, CarbonInterface $previousTo, int $sellerId, array $businessModules): array
    {
        $query = $this->deliveredVendorOrderQuery(sellerId: $sellerId)->whereIn('business_module', $businessModules);
        $this->whereWithinAnyWindow(query: $query, column: 'created_at', windows: $this->comparableWindows(from: $from, to: $to, previousFrom: $previousFrom, previousTo: $previousTo));

        return $this->deliveredVendorOrderRows(query: $query);
    }

    public function getVendorDeliveredOrdersByIds(int $sellerId, array $orderIds): array
    {
        return $this->deliveredVendorOrderRows(query: $this->deliveredVendorOrderQuery(sellerId: $sellerId)->whereIn('id', $orderIds));
    }

    private function deliveredVendorOrderQuery(int $sellerId): Builder
    {
        return $this->model->newQuery()
            ->where('order_status', self::STATUS_DELIVERED)
            ->where('seller_is', self::SELLER_IS_SELLER)
            ->where('seller_id', $sellerId);
    }

    private function deliveredVendorOrderRows(Builder $query): array
    {
        return $query->toBase()
            ->get(['id', 'business_module', 'order_type', 'order_amount', 'created_at'])
            ->mapWithKeys(fn (object $order): array => [(int) $order->id => [
                'business_module' => (string) $order->business_module,
                'order_amount' => (float) $order->order_amount,
                'created_at' => (string) $order->created_at,
                'is_pos' => $order->order_type === self::SOURCE_POS,
            ]])
            ->all();
    }

    public function findVendorPosOrder(int $sellerId, int $orderId): ?Model
    {
        return $this->deliveredVendorPosOrderQuery(sellerId: $sellerId)->find($orderId);
    }

    private function deliveredVendorPosOrderQuery(int $sellerId): Builder
    {
        return $this->query()
            ->where('order_type', self::SOURCE_POS)
            ->where('order_status', self::STATUS_DELIVERED)
            ->where('seller_is', self::SELLER_IS_SELLER)
            ->where('seller_id', $sellerId);
    }

    public function countPendingOrders(?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): int
    {
        return $this->model->newQuery()
            ->where('order_status', self::STATUS_PENDING)
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->when($businessModule === null && $sellerId !== null, fn (Builder $query) => $query->forceIndex(self::SELLER_STATUS_INDEX)->whereIn('business_module', BusinessModule::values()))
            ->tap(fn (Builder $query) => $this->whereSeller(query: $query, sellerId: $sellerId, sellerIs: $sellerIs))
            ->count();
    }

    private function salesQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?string $sellerIs = null): Builder
    {
        return $this->model->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('order_status', self::salesStatuses())
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->tap(fn (Builder $query) => $this->whereSeller(query: $query, sellerId: $sellerId, sellerIs: $sellerIs));
    }

    public function getDeliveryManFigures(
        CarbonInterface $from,
        CarbonInterface $to,
        string $interval,
        ?string $businessModule,
        QueryBuilder $firstDeliveredQuery,
        QueryBuilder $dispatchedAtQuery,
        QueryBuilder $deliveredHistoryQuery,
        ?string $deliveryManOwnerIs = null,
    ): array {
        return $this->rememberLatestFigures(
            figure: __FUNCTION__,
            arguments: ['from' => $from, 'to' => $to, 'interval' => $interval, 'business_module' => $businessModule, 'delivery_man_owner_is' => $deliveryManOwnerIs],
            build: fn (): array => $this->buildDeliveryManFigures(
                assignedRows: $this->getDeliveryManAssignedRows(from: $from, to: $to, interval: $interval, businessModule: $businessModule, deliveryManOwnerIs: $deliveryManOwnerIs),
                deliveredRows: $this->getDeliveryManDeliveredRows(
                    from: $from,
                    to: $to,
                    interval: $interval,
                    businessModule: $businessModule,
                    deliveryManOwnerIs: $deliveryManOwnerIs,
                    firstDeliveredQuery: $firstDeliveredQuery,
                    dispatchedAtQuery: $dispatchedAtQuery,
                    deliveredHistoryQuery: $deliveredHistoryQuery,
                ),
            ),
        );
    }

    private function deliveryManOrdersQuery(?string $businessModule, ?string $deliveryManOwnerIs): Builder
    {
        return $this->model->newQuery()
            ->whereNotNull($this->model->qualifyColumn('delivery_man_id'))
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->when($deliveryManOwnerIs !== null, fn (Builder $query) => $query->whereHas('deliveryMan', fn (Builder $deliveryMan) => $deliveryMan->ownedBy($deliveryManOwnerIs)));
    }

    private function getDeliveryManAssignedRows(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule, ?string $deliveryManOwnerIs): array
    {
        return $this->deliveryManOrdersQuery(businessModule: $businessModule, deliveryManOwnerIs: $deliveryManOwnerIs)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw(
                'delivery_man_id, '.$this->intervalBucketExpression(interval: $interval, column: 'created_at').' AS bucket, COUNT(*) AS assigned, SUM(order_status IN (?, ?)) AS failed_returned',
                [self::STATUS_FAILED, self::STATUS_RETURNED],
            )
            ->groupBy('delivery_man_id', 'bucket')
            ->toBase()
            ->get()
            ->all();
    }

    private function getDeliveryManDeliveredRows(
        CarbonInterface $from,
        CarbonInterface $to,
        string $interval,
        ?string $businessModule,
        ?string $deliveryManOwnerIs,
        QueryBuilder $firstDeliveredQuery,
        QueryBuilder $dispatchedAtQuery,
        QueryBuilder $deliveredHistoryQuery,
    ): array {
        $orderColumns = array_map(fn (string $column): string => $this->model->qualifyColumn($column), ['id', 'delivery_man_id', 'deliveryman_charge', 'expected_delivery_date']);
        $firstDeliveredAt = self::FIRST_DELIVERED_ALIAS.'.'.OrderStatusHistoryAnalyticsService::FIRST_REACHED_AT;

        $deliveredWithHistory = $this->deliveryManOrdersQuery(businessModule: $businessModule, deliveryManOwnerIs: $deliveryManOwnerIs)
            ->toBase()
            ->joinSub($firstDeliveredQuery, self::FIRST_DELIVERED_ALIAS, self::FIRST_DELIVERED_ALIAS.'.order_id', '=', $this->model->getQualifiedKeyName())
            ->where($this->model->qualifyColumn('order_status'), self::STATUS_DELIVERED)
            ->select($orderColumns)
            ->selectRaw("{$firstDeliveredAt} AS delivered_at, {$firstDeliveredAt} AS delivered_moment")
            ->selectSub($dispatchedAtQuery, 'dispatched_at');

        $deliveredWithoutHistory = $this->deliveryManOrdersQuery(businessModule: $businessModule, deliveryManOwnerIs: $deliveryManOwnerIs)
            ->toBase()
            ->where($this->model->qualifyColumn('order_status'), self::STATUS_DELIVERED)
            ->whereBetween($this->model->qualifyColumn('created_at'), [$from, $to])
            ->whereNotExists($deliveredHistoryQuery)
            ->select($orderColumns)
            ->selectRaw('NULL AS delivered_at, '.$this->model->qualifyColumn('created_at').' AS delivered_moment, NULL AS dispatched_at');

        return DB::query()
            ->fromSub($deliveredWithHistory->unionAll($deliveredWithoutHistory), 'delivered_orders')
            ->selectRaw(
                'delivery_man_id, '.$this->intervalBucketExpression(interval: $interval, column: 'delivered_moment').' AS bucket,
                COUNT(*) AS delivered,
                COALESCE(SUM(deliveryman_charge), 0) AS revenue,
                SUM(delivered_at IS NOT NULL AND dispatched_at IS NOT NULL) AS timed,
                COALESCE(SUM(CASE WHEN delivered_at IS NOT NULL AND dispatched_at IS NOT NULL THEN GREATEST(TIMESTAMPDIFF(SECOND, dispatched_at, delivered_at), 0) ELSE 0 END), 0) AS timed_seconds,
                SUM(delivered_at IS NOT NULL AND expected_delivery_date IS NOT NULL) AS scored,
                SUM(delivered_at IS NOT NULL AND expected_delivery_date IS NOT NULL AND delivered_at < expected_delivery_date + INTERVAL 1 DAY) AS on_time',
            )
            ->groupBy('delivery_man_id', 'bucket')
            ->get()
            ->all();
    }

    private function buildDeliveryManFigures(array $assignedRows, array $deliveredRows): array
    {
        $figures = ['assigned' => 0, 'delivered' => 0, 'failed_returned' => 0, 'minutes' => self::NO_DELIVERY_MINUTES, 'on_time' => 0, 'scored' => 0, 'couriers' => [], 'buckets' => []];
        foreach ($assignedRows as $row) {
            $courier = (int) $row->delivery_man_id;
            $figures['couriers'][$courier] ??= self::NO_COURIER_DELIVERIES;
            $figures['buckets'][$row->bucket] ??= self::NO_BUCKET_DELIVERIES;
            $figures['assigned'] += (int) $row->assigned;
            $figures['failed_returned'] += (int) $row->failed_returned;
            $figures['couriers'][$courier]['assigned'] += (int) $row->assigned;
            $figures['buckets'][$row->bucket]['assigned'] += (int) $row->assigned;
        }

        foreach ($deliveredRows as $row) {
            $courier = (int) $row->delivery_man_id;
            $minutes = (float) $row->timed_seconds / 60;
            $figures['couriers'][$courier] ??= self::NO_COURIER_DELIVERIES;
            $figures['buckets'][$row->bucket] ??= self::NO_BUCKET_DELIVERIES;

            foreach (['delivered', 'on_time', 'scored'] as $figure) {
                $figures[$figure] += (int) $row->{$figure};
                $figures['couriers'][$courier][$figure] += (int) $row->{$figure};
                $figures['buckets'][$row->bucket][$figure] += (int) $row->{$figure};
            }

            $figures['couriers'][$courier]['revenue'] += (float) $row->revenue;
            $figures['minutes']['total'] += $minutes;
            $figures['minutes']['count'] += (int) $row->timed;
            $figures['couriers'][$courier]['minutes']['total'] += $minutes;
            $figures['couriers'][$courier]['minutes']['count'] += (int) $row->timed;
        }

        ksort($figures['couriers']);

        return $figures;
    }

    public function getTopCustomers(CarbonInterface $from, CarbonInterface $to, bool $rankBySpend, int $limit, ?string $businessModule = null, ?string $orderStatus = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $rankBySpend, $limit, $businessModule, $orderStatus): array {
            $participantSales = $orderStatus === null ? $this->participantSales(from: $from, to: $to, businessModule: $businessModule) : [];

            $top = $this->customerOrdersQuery(from: $from, to: $to, businessModule: $businessModule, orderStatus: $orderStatus)
                ->forceIndex(self::PARTICIPANT_ORDERS_INDEX)
                ->when($orderStatus === null, fn (Builder $query) => $query->whereIn('order_status', self::salesStatuses()))
                ->selectRaw('customer_id, COUNT(*) AS total_orders, '.$this->netSalesSum().' AS total_spend')
                ->groupBy('customer_id')
                ->when($orderStatus === null, fn (Builder $query) => $query->having('total_spend', '>', 0))
                ->orderByDesc($rankBySpend ? 'total_spend' : 'total_orders')
                ->limit($limit + count(array_unique(array_column($participantSales, 'customer_id'))))
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(int) $row->customer_id => ['orders' => (int) $row->total_orders, 'spend' => (float) $row->total_spend]])
                ->all();

            foreach ($participantSales as $sale) {
                $top[$sale['customer_id']] ??= ['orders' => 0, 'spend' => 0.0];
                $top[$sale['customer_id']]['orders']++;
                $top[$sale['customer_id']]['spend'] += $sale['amount'];
            }

            uasort($top, fn (array $first, array $second): int => $rankBySpend
                ? [$second['spend'], $second['orders']] <=> [$first['spend'], $first['orders']]
                : [$second['orders'], $second['spend']] <=> [$first['orders'], $first['spend']]);

            return array_slice($top, 0, $limit, preserve_keys: true);
        }, alsoReading: [CacheGroup::AUCTION_REPORTS, CacheGroup::CUSTOMER_REPORTS]);
    }

    public function getOrderFiguresByCustomer(array $customerIds, CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?string $orderStatus = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($customerIds, $from, $to, $businessModule, $orderStatus): array {
            if ($customerIds === []) {
                return [];
            }

            $figures = $this->customerOrdersQuery(from: $from, to: $to, businessModule: $businessModule, orderStatus: $orderStatus)
                ->whereIn('customer_id', $customerIds)
                ->selectRaw('customer_id, COUNT(*) AS total_orders, MAX(created_at) AS last_order_at')
                ->groupBy('customer_id')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(int) $row->customer_id => ['orders' => (int) $row->total_orders, 'last_order_at' => $row->last_order_at]])
                ->all();

            foreach ($orderStatus === null ? $this->participantSales(from: $from, to: $to, businessModule: $businessModule) : [] as $sale) {
                if (! in_array($sale['customer_id'], $customerIds, true)) {
                    continue;
                }

                $figures[$sale['customer_id']] ??= ['orders' => 0, 'last_order_at' => null];
                $figures[$sale['customer_id']]['orders']++;
                $figures[$sale['customer_id']]['last_order_at'] = max((string) $figures[$sale['customer_id']]['last_order_at'], $sale['at']);
            }

            return $figures;
        }, alsoReading: [CacheGroup::AUCTION_REPORTS, CacheGroup::CUSTOMER_REPORTS]);
    }

    private function customerOrdersQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $orderStatus): Builder
    {
        return $this->periodOrdersQuery(from: $from, to: $to, businessModule: $businessModule)
            ->where('is_guest', 0)
            ->where('customer_id', '>', 0)
            ->when($orderStatus !== null, fn (Builder $query) => $query->where('order_status', $orderStatus));
    }

    public function getCouponUsageByCode(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $sellerIs): array {
            return $this->couponOrdersQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->selectRaw('coupon_code, COUNT(*) AS total_orders, '.$this->netSalesSum().' AS total_sales, COALESCE(SUM(discount_amount), 0) AS total_discount, COUNT(DISTINCT customer_id) AS customers')
                ->groupBy('coupon_code')
                ->orderByDesc('total_orders')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(string) $row->coupon_code => ['orders' => (int) $row->total_orders, 'sales' => (float) $row->total_sales, 'discount' => (float) $row->total_discount, 'customers' => (int) $row->customers]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getCouponUsageTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $interval, $businessModule, $sellerId, $sellerIs): array {
            $bucket = $this->intervalBucketExpression(interval: $interval, column: 'created_at');

            return $this->couponOrdersQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->selectRaw("{$bucket} AS bucket, COUNT(*) AS total_orders, {$this->netSalesSum()} AS total_sales")
                ->groupBy('bucket')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->bucket => ['orders' => (int) $row->total_orders, 'sales' => (float) $row->total_sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    private function couponOrdersQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?string $sellerIs = null): Builder
    {
        return $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->whereNotNull('coupon_code')
            ->whereNotIn('coupon_code', self::EMPTY_COUPON_CODES)
            ->whereRaw(OrderDailySummaryService::HAS_KEPT_LINE_CONDITION);
    }

    public function getExtraDiscountByType(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, array $excludedTypes = [], ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $excludedTypes, $sellerIs): array {
            return $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->where('extra_discount', '>', 0)
                ->whereNotNull('extra_discount_type')
                ->when($excludedTypes !== [], fn (Builder $query) => $query->whereNotIn('extra_discount_type', $excludedTypes))
                ->selectRaw('extra_discount_type, COUNT(*) AS total_orders, COALESCE(SUM('.self::EXTRA_DISCOUNT_AMOUNT_EXPRESSION.'), 0) AS discount, '.$this->netSalesSum().' AS total_sales')
                ->groupBy('extra_discount_type')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->extra_discount_type => ['orders' => (int) $row->total_orders, 'discount' => (float) $row->discount, 'sales' => (float) $row->total_sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getExtraDiscountTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null, array $excludedTypes = [], ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $interval, $businessModule, $sellerId, $excludedTypes, $sellerIs): array {
            $bucket = $this->intervalBucketExpression(interval: $interval, column: 'created_at');

            return $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->where('extra_discount', '>', 0)
                ->when($excludedTypes !== [], fn (Builder $query) => $query->where(fn (Builder $type) => $type->whereNull('extra_discount_type')->orWhereNotIn('extra_discount_type', $excludedTypes)))
                ->selectRaw("{$bucket} AS bucket, COALESCE(SUM(".self::EXTRA_DISCOUNT_AMOUNT_EXPRESSION."), 0) AS discount, {$this->netSalesSum()} AS total_sales")
                ->groupBy('bucket')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->bucket => ['discount' => (float) $row->discount, 'sales' => (float) $row->total_sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getCouponDiscountTotals(CarbonInterface $from, CarbonInterface $to, array $couponCodes, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $couponCodes, $businessModule, $sellerId, $sellerIs): array {
            if ($couponCodes === []) {
                return ['orders' => 0, 'discount' => 0.0, 'sales' => 0.0];
            }

            $row = $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->whereIn('coupon_code', $couponCodes)
                ->where('discount_amount', '>', 0)
                ->selectRaw('COUNT(*) AS total_orders, COALESCE(SUM(discount_amount), 0) AS discount, '.$this->netSalesSum().' AS total_sales')
                ->toBase()
                ->first();

            return ['orders' => (int) $row->total_orders, 'discount' => (float) $row->discount, 'sales' => (float) $row->total_sales];
        }, sellerId: $sellerId);
    }

    public function getCouponDiscountTrend(CarbonInterface $from, CarbonInterface $to, string $interval, array $couponCodes, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $interval, $couponCodes, $businessModule, $sellerId, $sellerIs): array {
            if ($couponCodes === []) {
                return [];
            }

            $bucket = $this->intervalBucketExpression(interval: $interval, column: 'created_at');

            return $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->whereIn('coupon_code', $couponCodes)
                ->where('discount_amount', '>', 0)
                ->selectRaw("{$bucket} AS bucket, COALESCE(SUM(discount_amount), 0) AS discount")
                ->groupBy('bucket')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->bucket => ['discount' => (float) $row->discount]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getDiscountedOrderSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, array $excludedExtraTypes = [], array $couponCodes = [], ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $excludedExtraTypes, $couponCodes, $sellerIs): array {
            $discountedLine = fn (Builder $detail) => $detail->forceIndex(self::ORDER_PROMOTION_AMOUNTS_INDEX)->where('discount', '>', 0);
            $salesOrders = fn (): Builder => $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);
            $withDiscountedLine = $salesOrders()
                ->forceIndex(self::PARTICIPANT_ORDERS_INDEX)
                ->whereHas('orderDetails', $discountedLine)
                ->selectRaw('COUNT(*) AS total_orders, '.$this->netSalesSum().' AS total_sales')
                ->toBase()
                ->first();
            $otherDiscountedOrderIds = $salesOrders()
                ->where('extra_discount', '>', 0)
                ->when($excludedExtraTypes !== [], fn (Builder $type) => $type->where(fn (Builder $kind) => $kind->whereNull('extra_discount_type')->orWhereNotIn('extra_discount_type', $excludedExtraTypes)))
                ->whereDoesntHave('orderDetails', $discountedLine)
                ->toBase()
                ->select('id')
                ->when($couponCodes !== [], fn (QueryBuilder $extra) => $extra->union($salesOrders()
                    ->whereIn('coupon_code', $couponCodes)
                    ->where('discount_amount', '>', 0)
                    ->whereDoesntHave('orderDetails', $discountedLine)
                    ->toBase()
                    ->select('id')));
            $withOtherDiscount = $this->model->newQuery()
                ->toBase()
                ->joinSub($otherDiscountedOrderIds, 'other_discounted_orders', 'other_discounted_orders.id', '=', 'orders.id')
                ->selectRaw('COUNT(*) AS total_orders, '.$this->netSalesSum().' AS total_sales')
                ->first();

            return ['orders' => (int) $withDiscountedLine->total_orders + (int) $withOtherDiscount->total_orders, 'sales' => (float) $withDiscountedLine->total_sales + (float) $withOtherDiscount->total_sales];
        }, sellerId: $sellerId);
    }

    public function getLastOrderDatesBySeller(array $sellerIds, CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($sellerIds, $from, $to, $businessModule): array {
            if ($sellerIds === []) {
                return [];
            }

            $lastOrders = $this->periodOrdersQuery(from: $from, to: $to, businessModule: $businessModule)
                ->where('seller_is', self::SELLER_IS_SELLER)
                ->whereIn('seller_id', $sellerIds)
                ->selectRaw('seller_id, MAX(created_at) AS last_order_at')
                ->groupBy('seller_id')
                ->toBase()
                ->pluck('last_order_at', 'seller_id')
                ->all();

            foreach ($this->vendorParticipantSales(from: $from, to: $to, businessModule: $businessModule) as $sale) {
                $sellerId = (int) $sale['store_key'];

                if (in_array($sellerId, $sellerIds, true)) {
                    $lastOrders[$sellerId] = max((string) ($lastOrders[$sellerId] ?? ''), $sale['at']);
                }
            }

            return $lastOrders;
        }, alsoReading: [CacheGroup::AUCTION_REPORTS, CacheGroup::CUSTOMER_REPORTS]);
    }

    public const LIST_SORT_COLUMNS = ['id' => 'id', 'date' => 'created_at', 'status' => 'order_status', 'amount' => 'order_amount'];

    public function getPeriodOrderList(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $searchValue, ?string $sortBy, string $direction, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?int $sellerId = null, ?string $sellerIs = null): LengthAwarePaginator
    {
        return $this->periodOrdersQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->with(['customer:id,f_name,l_name'])
            ->when($searchValue, fn (Builder $query) => $query->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('id', 'like', "%{$searchValue}%")
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('f_name', 'like', "%{$searchValue}%")->orWhere('l_name', 'like', "%{$searchValue}%")->orWhereRaw("CONCAT(f_name, ' ', l_name) LIKE ?", ["%{$searchValue}%"]));
            }))
            ->orderBy(self::LIST_SORT_COLUMNS[$sortBy] ?? self::LIST_SORT_COLUMNS['date'], $direction)
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    private function periodOrdersQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?string $sellerIs = null): Builder
    {
        return $this->model->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->tap(fn (Builder $query) => $this->whereSeller(query: $query, sellerId: $sellerId, sellerIs: $sellerIs));
    }

    public function countActiveParticipants(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule): array {
            $activeOrders = fn (): Builder => $this->periodOrdersQuery(from: $from, to: $to, businessModule: $businessModule)->forceIndex(self::PARTICIPANT_ORDERS_INDEX);
            $customers = $activeOrders()->toBase()->distinct()->select('customer_id')->where('is_guest', 0)->where('customer_id', '>', 0)->whereNotIn('order_status', self::SALES_EXCLUDED_STATUSES);
            $vendors = $activeOrders()->toBase()->distinct()->select('seller_id')->where('seller_is', self::SELLER_IS_SELLER)->whereNotIn('order_status', self::SALES_EXCLUDED_STATUSES);
            $row = DB::query()
                ->selectSub(DB::query()->fromSub($customers, 'active_customers')->whereExists(fn (QueryBuilder $user) => $user->selectRaw('1')->from('users')->whereColumn('users.id', 'active_customers.customer_id'))->selectRaw('COUNT(*)'), 'customers')
                ->selectSub(DB::query()->fromSub($vendors, 'active_vendors')->whereExists(fn (QueryBuilder $seller) => $seller->selectRaw('1')->from('sellers')->whereColumn('sellers.id', 'active_vendors.seller_id'))->selectRaw('COUNT(*)'), 'vendors')
                ->selectSub($activeOrders()->toBase()->where('order_status', self::STATUS_DELIVERED)->selectRaw('COUNT(DISTINCT delivery_man_id)'), 'delivery_men')
                ->first();

            $active = ['customers' => (int) $row->customers, 'vendors' => (int) $row->vendors, 'delivery_men' => (int) $row->delivery_men];
            $participants = $this->participantActivity(from: $from, to: $to, businessModule: $businessModule);
            $customerIds = array_values(array_unique(array_merge(array_column($participants->sales, 'customer_id'), $participants->bidderIds)));

            if ($customerIds === []) {
                return $active;
            }

            $sellerIds = array_values(array_unique(array_map('intval', array_column($this->vendorSales(sales: $participants->sales), 'store_key'))));
            $active['customers'] += count($customerIds) - $this->countPeriodParticipants(from: $from, to: $to, businessModule: $businessModule, column: 'customer_id', ids: $customerIds, scope: fn (Builder $query) => $query->where('is_guest', 0));
            $active['vendors'] += count($sellerIds) - $this->countPeriodParticipants(from: $from, to: $to, businessModule: $businessModule, column: 'seller_id', ids: $sellerIds === [] ? [0] : $sellerIds, scope: fn (Builder $query) => $query->where('seller_is', self::SELLER_IS_SELLER));

            return $active;
        }, alsoReading: [CacheGroup::AUCTION_REPORTS, CacheGroup::CUSTOMER_REPORTS]);
    }

    private function countPeriodParticipants(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, string $column, array $ids, Closure $scope): int
    {
        $participantOrders = fn (): Builder => $this->periodOrdersQuery(from: $from, to: $to, businessModule: $businessModule)
            ->forceIndex(self::PARTICIPANT_ORDERS_INDEX)
            ->tap($scope)
            ->whereNotIn('order_status', self::SALES_EXCLUDED_STATUSES);

        if (count($ids) <= self::PARTICIPANT_ID_CHUNK_SIZE) {
            return $participantOrders()->whereIn($column, $ids)->toBase()->distinct()->count($column);
        }

        $wantedIds = array_fill_keys($ids, true);
        $participants = 0;

        foreach ($participantOrders()->toBase()->distinct()->whereNotNull($column)->pluck($column) as $participantId) {
            $participants += isset($wantedIds[$participantId]) ? 1 : 0;
        }

        return $participants;
    }

    public function getEarningOrderList(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, string $scope, ?string $searchValue, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null): LengthAwarePaginator
    {
        return $this->salesQuery(from: $from, to: $to, businessModule: $businessModule)
            ->when($scope === 'admin', fn (Builder $query) => $query->where('seller_is', 'admin'))
            ->when($scope === 'vendor', fn (Builder $query) => $query->where('seller_is', 'seller'))
            ->when($searchValue, fn (Builder $query) => $query->where('id', 'like', "%{$searchValue}%"))
            ->latest('id')
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public const EXCLUDED_LINE_TAX_EXPRESSION = "COALESCE((SELECT SUM(order_details.tax) FROM order_details WHERE order_details.order_id = orders.id AND order_details.tax_model = 'exclude'), 0)";

    private const EXTRA_DISCOUNT_TYPE_PERCENT = 'percent';

    public const EXTRA_DISCOUNT_TYPE_FREE_SHIPPING = 'free_shipping_over_order_amount';

    public const EXTRA_DISCOUNT_AMOUNT_EXPRESSION = "CASE WHEN orders.extra_discount_type = '".self::EXTRA_DISCOUNT_TYPE_PERCENT."' THEN GREATEST(COALESCE((SELECT SUM(order_details.price * order_details.qty - order_details.discount) FROM order_details WHERE order_details.order_id = orders.id), 0) - orders.discount_amount, 0) * orders.extra_discount / 100 ELSE orders.extra_discount END";

    private function netSalesSum(): string
    {
        return 'COALESCE(SUM(orders.order_amount - '.self::ACCEPTED_REFUND_AMOUNT_EXPRESSION.'), 0)';
    }

    private function whereSeller(Builder $query, ?int $sellerId, ?string $sellerIs = null): void
    {
        if ($sellerId !== null) {
            $query->where('seller_is', self::SELLER_IS_SELLER)->where('seller_id', $sellerId);
        }

        if ($sellerIs !== null) {
            $query->where('seller_is', $sellerIs);
        }
    }

    public const COURIER_THIRD_PARTY = 'third_party';

    public const COURIER_VENDOR_THIRD_PARTY = 'vendor_third_party';

    public const COURIER_UNASSIGNED = 'unassigned';

    public function getOrderCountsByPaymentMethod(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId): array {
            return $this->periodOrdersQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->selectRaw('payment_method, COUNT(*) AS total_orders')
                ->groupBy('payment_method')
                ->toBase()
                ->pluck('total_orders', 'payment_method')
                ->map(fn (mixed $total): int => (int) $total)
                ->all();
        }, sellerId: $sellerId);
    }

    public function getDeliveredOrderCountsByCourier(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        $rows = $this->periodOrdersQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->where('order_status', self::STATUS_DELIVERED)
            ->selectRaw('CASE WHEN delivery_type = ? AND shipping_responsibility = ? THEN ? WHEN delivery_type = ? THEN ? WHEN delivery_man_id > 0 THEN CAST(delivery_man_id AS CHAR) ELSE ? END AS courier, COUNT(*) AS total_orders', [self::DELIVERY_TYPE_THIRD_PARTY, self::SHIPPING_RESPONSIBILITY_SELLERWISE, self::COURIER_VENDOR_THIRD_PARTY, self::DELIVERY_TYPE_THIRD_PARTY, self::COURIER_THIRD_PARTY, self::COURIER_UNASSIGNED])
            ->groupBy('courier')
            ->toBase()
            ->pluck('total_orders', 'courier')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();

        return [
            self::COURIER_THIRD_PARTY => $rows[self::COURIER_THIRD_PARTY] ?? 0,
            self::COURIER_VENDOR_THIRD_PARTY => $rows[self::COURIER_VENDOR_THIRD_PARTY] ?? 0,
            self::COURIER_UNASSIGNED => $rows[self::COURIER_UNASSIGNED] ?? 0,
            'delivery_men' => array_diff_key($rows, array_flip([self::COURIER_THIRD_PARTY, self::COURIER_VENDOR_THIRD_PARTY, self::COURIER_UNASSIGNED])),
        ];
    }

    private const SELLER_FUNDED_BEARER = 'seller';

    private const FUNDED_COUPON_AMOUNT_EXPRESSION = "CASE WHEN orders.coupon_discount_bearer = '".self::SELLER_FUNDED_BEARER."' AND orders.coupon_code IS NOT NULL AND orders.coupon_code NOT IN ('0', '') THEN orders.discount_amount ELSE 0 END";

    private const FUNDED_EXTRA_AMOUNT_EXPRESSION = 'CASE WHEN orders.is_shipping_free = 0 THEN '.self::EXTRA_DISCOUNT_AMOUNT_EXPRESSION.' ELSE 0 END';

    private const KEPT_LINE_SHARE_EXPRESSION = 'COALESCE((SELECT SUM(CASE WHEN order_details.refund_request NOT IN ('.OrderDetailService::REFUND_REQUEST_APPROVED.', '.OrderDetailService::REFUND_REQUEST_REFUNDED.') THEN order_details.price * order_details.qty - order_details.discount ELSE 0 END) / NULLIF(SUM(order_details.price * order_details.qty - order_details.discount), 0) FROM order_details WHERE order_details.order_id = orders.id), 1)';

    private const FUNDED_FREE_DELIVERY_AMOUNT_EXPRESSION = "CASE WHEN orders.is_shipping_free <> 0 AND orders.free_delivery_bearer = '".self::SELLER_FUNDED_BEARER."' THEN orders.extra_discount ELSE 0 END";

    public function getPromotionalOrderSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId): array {
            $row = $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $coupon) => $coupon->whereNotNull('coupon_code')->whereNotIn('coupon_code', self::EMPTY_COUPON_CODES))
                    ->orWhere('extra_discount', '>', 0)
                    ->orWhereHas('orderDetails', fn (Builder $detail) => $detail->where('discount', '>', 0)))
                ->selectRaw('COUNT(*) AS total_orders, '.$this->netSalesSum().' AS total_sales')
                ->toBase()
                ->first();

            return ['orders' => (int) $row->total_orders, 'sales' => (float) $row->total_sales];
        }, sellerId: $sellerId);
    }

    public const PROMOTIONAL_SCOPE_ALL = 'all';

    public const PROMOTIONAL_SCOPE_COUPON = 'coupon';

    public const PROMOTIONAL_SCOPE_ITEMS = 'items';

    public function getAttributedPromotionalOrderSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, string $scope = self::PROMOTIONAL_SCOPE_ALL, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $scope, $sellerIs): array {
            return $this->attributedPromotionalOrderFigures(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, scope: $scope, bucket: self::NO_BUCKET_EXPRESSION)[self::NO_BUCKET] ?? ['orders' => 0, 'sales' => 0.0];
        }, sellerId: $sellerId);
    }

    public function countCouponOrdersWithAttributedItems(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): int
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $sellerIs): int {
            return (int) $this->couponOrdersQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->whereHas('orderDetails', fn (Builder $detail) => $detail->where(fn (Builder $attributed) => $attributed->whereNotNull('promotion_type')->orWhereNotNull('deal_type')))
                ->count();
        }, sellerId: $sellerId);
    }

    public function getAttributedPromotionalOrderTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null, string $scope = self::PROMOTIONAL_SCOPE_ALL, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $interval, $businessModule, $sellerId, $scope, $sellerIs): array {
            return $this->attributedPromotionalOrderFigures(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, scope: $scope, bucket: $this->intervalBucketExpression(interval: $interval, column: 'created_at'));
        }, sellerId: $sellerId);
    }

    private function attributedPromotionalOrderFigures(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId, ?string $sellerIs, string $scope, string $bucket): array
    {
        $attributedLine = fn (Builder $detail) => $detail->where(fn (Builder $attributed) => $attributed->whereNotNull('promotion_type')->orWhereNotNull('deal_type'));
        $salesOrders = fn (): Builder => $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);
        $parts = [];

        if ($scope !== self::PROMOTIONAL_SCOPE_COUPON) {
            $parts[] = $salesOrders()->whereHas('orderDetails', $attributedLine);
        }

        if ($scope !== self::PROMOTIONAL_SCOPE_ITEMS) {
            $parts[] = $salesOrders()
                ->whereNotNull('coupon_code')
                ->whereNotIn('coupon_code', self::EMPTY_COUPON_CODES)
                ->when($scope === self::PROMOTIONAL_SCOPE_ALL, fn (Builder $coupon) => $coupon->whereDoesntHave('orderDetails', fn (Builder $detail) => $attributedLine($detail->forceIndex(self::ORDER_PROMOTION_AMOUNTS_INDEX))));
        }

        $figures = [];

        foreach ($parts as $part) {
            $rows = $part->selectRaw("{$bucket} AS bucket, COUNT(*) AS total_orders, {$this->netSalesSum()} AS total_sales")->groupBy('bucket')->toBase()->get();

            foreach ($rows as $row) {
                $figures[$row->bucket] = [
                    'orders' => ($figures[$row->bucket]['orders'] ?? 0) + (int) $row->total_orders,
                    'sales' => ($figures[$row->bucket]['sales'] ?? 0.0) + (float) $row->total_sales,
                ];
            }
        }

        return $figures;
    }

    public function getSellerFundedOrderDiscounts(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, bool $excludeRefunded = false): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $excludeRefunded): array {
            $row = $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->when($excludeRefunded, fn (Builder $query) => $query->whereRaw(self::HAS_KEPT_LINE_EXPRESSION))
                ->selectRaw('COALESCE(SUM('.$this->keptShareOf(expression: self::FUNDED_COUPON_AMOUNT_EXPRESSION, excludeRefunded: $excludeRefunded).'), 0) AS coupon')
                ->selectRaw('COALESCE(SUM('.$this->keptShareOf(expression: self::FUNDED_EXTRA_AMOUNT_EXPRESSION, excludeRefunded: $excludeRefunded).'), 0) AS extra')
                ->selectRaw('COALESCE(SUM('.self::FUNDED_FREE_DELIVERY_AMOUNT_EXPRESSION.'), 0) AS free_delivery')
                ->toBase()
                ->first();

            return ['coupon' => (float) $row->coupon, 'extra' => (float) $row->extra, 'free_delivery' => (float) $row->free_delivery];
        }, sellerId: $sellerId);
    }

    public function getSellerFundedOrders(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, int $sellerId, bool $excludeRefunded = false): array
    {
        return $this->fundedOrderColumns(
            query: $this->salesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->when($excludeRefunded, fn (Builder $query) => $query->whereRaw(self::HAS_KEPT_LINE_EXPRESSION))
                ->where(fn (Builder $query) => $query
                    ->whereRaw(self::FUNDED_COUPON_AMOUNT_EXPRESSION.' > 0')
                    ->orWhereRaw(self::FUNDED_EXTRA_AMOUNT_EXPRESSION.' > 0')
                    ->orWhereRaw(self::FUNDED_FREE_DELIVERY_AMOUNT_EXPRESSION.' > 0'))
                ->orderByDesc('orders.created_at')
                ->orderByDesc('orders.id'),
            excludeRefunded: $excludeRefunded,
        )
            ->toBase()
            ->get()
            ->map(fn (object $row): array => $this->fundedOrderRow(row: $row))
            ->all();
    }

    public function findSellerFundedOrder(int $id, int $sellerId, bool $excludeRefunded = false): ?array
    {
        $row = $this->fundedOrderColumns(
            query: $this->model->newQuery()
                ->whereKey($id)
                ->whereIn('order_status', self::salesStatuses())
                ->when($excludeRefunded, fn (Builder $query) => $query->whereRaw(self::HAS_KEPT_LINE_EXPRESSION))
                ->tap(fn (Builder $query) => $this->whereSeller(query: $query, sellerId: $sellerId)),
            excludeRefunded: $excludeRefunded,
        )
            ->toBase()
            ->first();

        return $row === null ? null : $this->fundedOrderRow(row: $row);
    }

    private function fundedOrderColumns(Builder $query, bool $excludeRefunded): Builder
    {
        return $query
            ->select(['orders.id', 'orders.business_module', 'orders.created_at', 'orders.order_amount', 'orders.coupon_code'])
            ->selectRaw($this->keptShareOf(expression: self::FUNDED_COUPON_AMOUNT_EXPRESSION, excludeRefunded: $excludeRefunded).' AS funded_coupon')
            ->selectRaw($this->keptShareOf(expression: self::FUNDED_EXTRA_AMOUNT_EXPRESSION, excludeRefunded: $excludeRefunded).' AS funded_extra')
            ->selectRaw(self::FUNDED_FREE_DELIVERY_AMOUNT_EXPRESSION.' AS funded_free_delivery')
            ->selectRaw(($excludeRefunded ? self::KEPT_LINE_SHARE_EXPRESSION : '1').' AS kept_share');
    }

    private function keptShareOf(string $expression, bool $excludeRefunded): string
    {
        return $excludeRefunded ? '('.$expression.') * '.self::KEPT_LINE_SHARE_EXPRESSION : $expression;
    }

    private function fundedOrderRow(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'business_module' => $row->business_module,
            'ordered_at' => (string) $row->created_at,
            'order_amount' => (float) $row->order_amount,
            'coupon_code' => $row->coupon_code,
            'coupon' => (float) $row->funded_coupon,
            'extra' => (float) $row->funded_extra,
            'free_delivery' => (float) $row->funded_free_delivery,
            'kept_share' => (float) $row->kept_share,
        ];
    }
}
