<?php

namespace App\Services\New\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Services\New\OrderDetailService;
use App\Services\New\ProductService;
use App\Traits\AnalyticsFigureCacheTrait;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

class OrderDetailAnalyticsService extends OrderDetailService
{
    use AnalyticsFigureCacheTrait;
    use ComparablePeriodTrait;

    public function getCampaignOrderTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $sellerIs): array {
            $row = $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->whereNotNull('order_details.campaign_id')
                ->selectRaw('COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM('.self::LINE_AMOUNT.'), 0) AS sales, COALESCE(SUM(order_details.qty), 0) AS units')
                ->toBase()
                ->first();

            return ['orders' => (int) $row->orders, 'sales' => (float) $row->sales, 'units' => (int) $row->units];
        }, sellerId: $sellerId);
    }

    public function getCampaignTotalsById(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId): array {
            return $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->whereNotNull('order_details.campaign_id')
                ->selectRaw('order_details.campaign_id, COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM('.self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('order_details.campaign_id')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(int) $row->campaign_id => ['orders' => (int) $row->orders, 'sales' => (float) $row->sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getCampaignSalesTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $interval, $businessModule, $sellerId, $sellerIs): array {
            $bucket = $this->intervalBucketExpression(interval: $interval, column: 'orders.created_at');

            return $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->whereNotNull('order_details.campaign_id')
                ->selectRaw("{$bucket} AS bucket, COALESCE(SUM(".self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('bucket')
                ->toBase()
                ->pluck('sales', 'bucket')
                ->map(fn (mixed $sales): float => (float) $sales)
                ->all();
        }, sellerId: $sellerId);
    }

    public function getProductWindowTotals(array $windows, CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($windows, $from, $to, $businessModule, $sellerId): array {
            if ($windows === []) {
                return ['orders' => 0, 'sales' => 0.0, 'units' => 0];
            }

            $row = $this->productWindowsQuery(windows: $windows, from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->selectRaw('COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM('.self::LINE_AMOUNT.'), 0) AS sales, COALESCE(SUM(order_details.qty), 0) AS units')
                ->toBase()
                ->first();

            return ['orders' => (int) $row->orders, 'sales' => (float) $row->sales, 'units' => (int) $row->units];
        }, sellerId: $sellerId);
    }

    public function getProductWindowTrend(array $windows, CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($windows, $from, $to, $interval, $businessModule, $sellerId): array {
            if ($windows === []) {
                return [];
            }

            $bucket = $this->intervalBucketExpression(interval: $interval, column: 'orders.created_at');

            return $this->productWindowsQuery(windows: $windows, from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->selectRaw("{$bucket} AS bucket, COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM(".self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('bucket')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->bucket => ['orders' => (int) $row->orders, 'sales' => (float) $row->sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getProductWindowSalesByProduct(array $windows, CarbonInterface $from, CarbonInterface $to, int $limit, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($windows, $from, $to, $limit, $businessModule, $sellerId): array {
            if ($windows === []) {
                return [];
            }

            return $this->productWindowsQuery(windows: $windows, from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->selectRaw("order_details.product_id, MAX(JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.name'))) AS product_name, COALESCE(SUM(".self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('order_details.product_id')
                ->orderByDesc('sales')
                ->limit($limit)
                ->toBase()
                ->get()
                ->map(fn (object $row): array => ['name' => (string) $row->product_name, 'sales' => (float) $row->sales])
                ->all();
        }, sellerId: $sellerId);
    }

    public const ATTRIBUTION_PROMOTION = 'promotion';

    public const ATTRIBUTION_DEAL = 'deal';

    private const ATTRIBUTION_COLUMNS = [
        self::ATTRIBUTION_PROMOTION => ['type' => 'order_details.promotion_type', 'id' => 'order_details.promotion_id', 'title' => 'order_details.promotion_title'],
        self::ATTRIBUTION_DEAL => ['type' => 'order_details.deal_type', 'id' => 'order_details.deal_id', 'title' => 'order_details.deal_title'],
    ];

    private const ATTRIBUTION_FIGURES = 'COUNT(DISTINCT order_details.order_id) AS orders, COUNT(DISTINCT orders.customer_id) AS customers, COALESCE(SUM(order_details.qty), 0) AS units, COALESCE(SUM(order_details.discount), 0) AS discount, COALESCE(SUM(order_details.price * order_details.qty - order_details.discount), 0) AS sales';

    public function getAttributionBreakdown(CarbonInterface $from, CarbonInterface $to, string $dimension, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $dimension, $businessModule, $sellerId, $sellerIs): array {
            $columns = self::ATTRIBUTION_COLUMNS[$dimension];

            return $this->attributedLinesQuery(from: $from, to: $to, dimension: $dimension, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->selectRaw("{$columns['type']} AS type, COALESCE({$columns['id']}, 0) AS entity_id, MAX({$columns['title']}) AS title, ".self::ATTRIBUTION_FIGURES)
                ->groupBy('type', 'entity_id')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->type.':'.$row->entity_id => ['type' => (string) $row->type, 'id' => (int) $row->entity_id, 'title' => $row->title] + $this->attributionFigures(row: $row)])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getAttributionTotals(CarbonInterface $from, CarbonInterface $to, string $dimension, ?array $types = null, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $dimension, $types, $businessModule, $sellerId, $sellerIs): array {
            $row = $this->attributedLinesQuery(from: $from, to: $to, dimension: $dimension, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, types: $types)
                ->selectRaw(self::ATTRIBUTION_FIGURES)
                ->toBase()
                ->first();

            return $this->attributionFigures(row: $row);
        }, sellerId: $sellerId);
    }

    public function getAttributionTrend(CarbonInterface $from, CarbonInterface $to, string $dimension, string $interval, ?array $types = null, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $dimension, $interval, $types, $businessModule, $sellerId, $sellerIs): array {
            $bucket = $this->intervalBucketExpression(interval: $interval, column: 'orders.created_at');

            return $this->attributedLinesQuery(from: $from, to: $to, dimension: $dimension, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, types: $types)
                ->selectRaw("{$bucket} AS bucket, COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM(".self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('bucket')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->bucket => ['orders' => (int) $row->orders, 'sales' => (float) $row->sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getAttributionSalesByProduct(CarbonInterface $from, CarbonInterface $to, string $dimension, string $type, int $limit, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $dimension, $type, $limit, $businessModule, $sellerId, $sellerIs): array {
            return $this->attributedLinesQuery(from: $from, to: $to, dimension: $dimension, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, types: [$type])
                ->selectRaw('order_details.product_id, MAX('.self::SNAPSHOT_NAME.') AS product_name, COALESCE(SUM('.self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('order_details.product_id')
                ->orderByDesc('sales')
                ->limit($limit)
                ->toBase()
                ->get()
                ->map(fn (object $row): array => ['product_id' => (int) $row->product_id, 'name' => (string) $row->product_name, 'sales' => (float) $row->sales])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getUnattributedDiscountTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $sellerIs): array {
            $row = $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->where('order_details.discount', '>', 0)
                ->whereNull('order_details.promotion_type')
                ->selectRaw(self::ATTRIBUTION_FIGURES)
                ->toBase()
                ->first();

            return $this->attributionFigures(row: $row);
        }, sellerId: $sellerId);
    }

    public function getAttributionUnionTotals(CarbonInterface $from, CarbonInterface $to, array $dealTypes, array $promotionTypes, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $dealTypes, $promotionTypes, $businessModule, $sellerId, $sellerIs): array {
            $row = $this->attributionUnionQuery(from: $from, to: $to, dealTypes: $dealTypes, promotionTypes: $promotionTypes, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->selectRaw(self::ATTRIBUTION_FIGURES)
                ->toBase()
                ->first();

            return $this->attributionFigures(row: $row);
        }, sellerId: $sellerId);
    }

    public function getAttributionUnionTrend(CarbonInterface $from, CarbonInterface $to, array $dealTypes, array $promotionTypes, string $interval, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $dealTypes, $promotionTypes, $interval, $businessModule, $sellerId): array {
            $bucket = $this->intervalBucketExpression(interval: $interval, column: 'orders.created_at');

            return $this->attributionUnionQuery(from: $from, to: $to, dealTypes: $dealTypes, promotionTypes: $promotionTypes, businessModule: $businessModule, sellerId: $sellerId)
                ->selectRaw("{$bucket} AS bucket, COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM(".self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('bucket')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->bucket => ['orders' => (int) $row->orders, 'sales' => (float) $row->sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    private function attributionUnionQuery(CarbonInterface $from, CarbonInterface $to, array $dealTypes, array $promotionTypes, ?string $businessModule, ?int $sellerId, ?string $sellerIs = null): Builder
    {
        return $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->where(fn (Builder $query) => $query
                ->whereIn('order_details.deal_type', $dealTypes)
                ->orWhereIn('order_details.promotion_type', $promotionTypes));
    }

    private function attributedLinesQuery(CarbonInterface $from, CarbonInterface $to, string $dimension, ?string $businessModule, ?int $sellerId, ?array $types = null, ?string $sellerIs = null): Builder
    {
        $typeColumn = self::ATTRIBUTION_COLUMNS[$dimension]['type'];

        return $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->whereNotNull($typeColumn)
            ->when($types !== null, fn (Builder $query) => $query->whereIn($typeColumn, $types));
    }

    private function attributionFigures(?object $row): array
    {
        return [
            'orders' => (int) ($row->orders ?? 0),
            'customers' => (int) ($row->customers ?? 0),
            'units' => (int) ($row->units ?? 0),
            'discount' => (float) ($row->discount ?? 0),
            'sales' => (float) ($row->sales ?? 0),
        ];
    }

    private function productWindowsQuery(array $windows, CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null): Builder
    {
        return $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->where(function (Builder $query) use ($windows): void {
                foreach ($windows as $window) {
                    $query->orWhere(fn (Builder $inner) => $inner
                        ->whereIn('order_details.product_id', $window['product_ids'])
                        ->whereBetween('orders.created_at', [$window['start'], $window['end']]));
                }
            });
    }

    public const DISCOUNT_TYPE_PERCENT = 'percent';

    public const DISCOUNT_TYPE_FLAT = 'flat';

    private const SNAPSHOT_DISCOUNT_TYPE = "JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.discount_type'))";

    private const APPLIED_DISCOUNT_TYPE = 'COALESCE(order_details.promotion_discount_type, '.self::SNAPSHOT_DISCOUNT_TYPE.')';

    public function getDiscountedProductList(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $searchValue, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?int $sellerId = null, ?string $sellerIs = null): LengthAwarePaginator
    {
        return $this->rememberFigurePage(
            figure: __FUNCTION__,
            arguments: get_defined_vars(),
            build: function () use ($from, $to, $businessModule, $searchValue, $dataLimit, $page, $sellerId, $sellerIs): LengthAwarePaginator {
                $products = $this->discountedProductsQuery(from: $from, to: $to, businessModule: $businessModule, searchValue: $searchValue, sellerId: $sellerId, sellerIs: $sellerIs)
                    ->selectRaw('order_details.product_id')
                    ->selectRaw('COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM(order_details.qty), 0) AS units, COALESCE(SUM(order_details.discount), 0) AS discount, COALESCE(SUM('.self::LINE_AMOUNT.'), 0) AS sales')
                    ->groupBy('order_details.product_id')
                    ->orderByDesc('discount')
                    ->toBase()
                    ->paginate(perPage: (int) $dataLimit, page: $page);
                $snapshots = $this->getDiscountedProductSnapshots(productIds: array_map(fn (object $row): ?int => $row->product_id === null ? null : (int) $row->product_id, $products->items()), from: $from, to: $to, businessModule: $businessModule, searchValue: $searchValue, sellerId: $sellerId, sellerIs: $sellerIs);

                return $products->setCollection($products->getCollection()->map(fn (object $row): object => (object) [
                    'product_id' => $row->product_id,
                    'product_name' => $snapshots[(string) $row->product_id]->product_name ?? null,
                    'discount_kind' => $snapshots[(string) $row->product_id]->discount_kind ?? null,
                    'orders' => $row->orders,
                    'units' => $row->units,
                    'discount' => $row->discount,
                    'sales' => $row->sales,
                ]));
            },
            sellerId: $sellerId,
        );
    }

    private function getDiscountedProductSnapshots(array $productIds, CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $searchValue, ?int $sellerId, ?string $sellerIs): array
    {
        if ($productIds === []) {
            return [];
        }

        $knownProductIds = array_values(array_filter($productIds, fn (?int $productId): bool => $productId !== null));
        $query = $this->model->newQuery()->join('orders', 'orders.id', '=', 'order_details.order_id');
        $this->applyPeriodOrderFilter(query: $query, from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);

        return $query
            ->whereNotIn('order_details.refund_request', self::REFUND_REQUESTS_ACCEPTED)
            ->where('order_details.discount', '>', 0)
            ->where(fn (Builder $products) => $products
                ->whereIn('order_details.product_id', $knownProductIds)
                ->when(count($knownProductIds) < count($productIds), fn (Builder $unknown) => $unknown->orWhereNull('order_details.product_id')))
            ->tap(fn (Builder $lines) => $this->whereSnapshotNameMatches(query: $lines, searchValue: $searchValue))
            ->selectRaw('order_details.product_id, MAX('.self::SNAPSHOT_NAME.') AS product_name')
            ->selectRaw('MAX(CASE WHEN '.self::APPLIED_DISCOUNT_TYPE." = 'percent' THEN 'percent' ELSE 'flat' END) AS discount_kind")
            ->groupBy('order_details.product_id')
            ->toBase()
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->product_id)
            ->all();
    }

    private function discountedProductsQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $searchValue, ?int $sellerId, ?string $sellerIs): Builder
    {
        return $this->discountedLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->tap(fn (Builder $lines) => $this->whereSnapshotNameMatches(query: $lines, searchValue: $searchValue));
    }

    private function whereSnapshotNameMatches(Builder $query, ?string $searchValue): void
    {
        $query->when($searchValue, fn (Builder $lines) => $lines->whereRaw(self::SNAPSHOT_NAME.' LIKE ?', ["%{$searchValue}%"]));
    }

    private function discountedLinesQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?string $sellerIs = null): Builder
    {
        return $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->forceIndex(self::ORDER_PROMOTION_AMOUNTS_INDEX)
            ->where('order_details.discount', '>', 0);
    }

    private function orderLinesQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?string $sellerIs = null): Builder
    {
        return $this->salesOrderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->whereNotIn('order_details.refund_request', self::REFUND_REQUESTS_ACCEPTED);
    }

    private function salesOrderLinesQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?string $sellerIs = null): Builder
    {
        $query = $this->model->newQuery()->join($this->periodOrdersTable(businessModule: $businessModule, sellerId: $sellerId), 'orders.id', '=', 'order_details.order_id');

        $this->applyPeriodOrderFilter(query: $query, from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);

        return $query;
    }

    private function periodOrdersTable(?string $businessModule, ?int $sellerId): Expression|string
    {
        if ($sellerId !== null) {
            return 'orders';
        }

        return DB::raw('`orders` FORCE INDEX (`'.($businessModule === null ? self::PERIOD_ORDERS_INDEX : self::MODULE_PERIOD_ORDERS_INDEX).'`)');
    }

    private function applyPeriodOrderFilter(Builder|BaseBuilder $query, CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId, ?string $sellerIs = null): void
    {
        $query
            ->whereBetween('orders.created_at', [$from, $to])
            ->whereIn('orders.order_status', OrderAnalyticsService::salesStatuses())
            ->when($businessModule !== null, fn ($query) => $query->where('orders.business_module', $businessModule))
            ->when($sellerId !== null, fn ($query) => $query->where('orders.seller_is', 'seller')->where('orders.seller_id', $sellerId))
            ->when($sellerIs !== null, fn ($query) => $query->where('orders.seller_is', $sellerIs));
    }

    private const PERIOD_ORDERS_INDEX = 'idx_orders_status_created_at';

    private const MODULE_PERIOD_ORDERS_INDEX = 'orders_scope_status_index';

    private const ORDER_PROMOTION_AMOUNTS_INDEX = 'idx_order_details_order_promotion_amounts';

    public const DETAIL_SORT_COLUMNS = ['product' => 'product_name', 'qty' => 'order_details.qty', 'amount' => 'line_amount', 'date' => 'orders.created_at'];

    private const LINE_AMOUNT = 'order_details.price * order_details.qty - order_details.discount';

    private const SNAPSHOT_NAME = "JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.name'))";

    public function getProductOrderIds(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $orderIds = [];
        $lines = $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
            ->select(['order_details.product_id', 'order_details.order_id'])
            ->toBase()
            ->cursor();

        foreach ($lines as $line) {
            $orderIds[$line->product_id ?? ''][] = $line->order_id;
        }

        return $orderIds;
    }

    public function getSalesDetails(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $searchValue, ?string $sortBy, string $direction, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?int $sellerId = null, ?string $sellerIs = null): LengthAwarePaginator
    {
        return $this->rememberFigurePage(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $searchValue, $sortBy, $direction, $dataLimit, $page, $sellerId, $sellerIs): LengthAwarePaginator {
            $sortColumn = self::DETAIL_SORT_COLUMNS[$sortBy] ?? self::DETAIL_SORT_COLUMNS['date'];
            $sortExpression = $sortColumn === self::DETAIL_SORT_COLUMNS['product'] ? self::SNAPSHOT_NAME : ($sortColumn === self::DETAIL_SORT_COLUMNS['amount'] ? self::LINE_AMOUNT : $sortColumn);

            $pageIds = $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)
                ->when($searchValue, fn (Builder $query) => $query->whereRaw('CONVERT('.self::SNAPSHOT_NAME.' USING utf8mb4) LIKE ?', ['%'.$searchValue.'%']))
                ->select('order_details.id')
                ->orderBy(DB::raw($sortExpression), $direction)
                ->orderBy('order_details.id')
                ->toBase()
                ->paginate(perPage: (int) $dataLimit, page: $page);
            $ids = array_map(fn (object $row): int => (int) $row->id, $pageIds->items());
            $rows = $ids === [] ? collect() : $this->model->newQuery()
                ->join('orders', 'orders.id', '=', 'order_details.order_id')
                ->whereIn('order_details.id', $ids)
                ->selectRaw('order_details.id, order_details.order_id, order_details.product_id, order_details.qty, order_details.seller_id, orders.seller_is, orders.business_module, orders.created_at AS ordered_at, '.self::SNAPSHOT_NAME.' AS product_name, '.self::LINE_AMOUNT.' AS line_amount')
                ->toBase()
                ->get()
                ->keyBy('id');

            return $pageIds->setCollection(collect($ids)->map(fn (int $id): object => $rows->get($id))->values());
        }, sellerId: $sellerId);
    }

    public const TOP_PRODUCT_RANKINGS = ['sales', 'orders', 'revenue', 'quantity'];

    public const TOP_INHOUSE = 'inhouse';

    public const TOP_VENDOR = 'vendor';

    public function getCategorySalesTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId): array {
            return $this->orderLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->leftJoin('products', 'products.id', '=', 'order_details.product_id')
                ->selectRaw('COALESCE(products.category_id, 0) AS category_id, SUM(order_details.qty) AS quantity, SUM('.self::LINE_AMOUNT.') AS sales')
                ->groupBy(DB::raw('COALESCE(products.category_id, 0)'))
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(int) $row->category_id => ['sales' => (float) $row->sales, 'quantity' => (int) $row->quantity]])
                ->all();
        }, sellerId: $sellerId);
    }

    private const ORDER_ID_CHUNK = 10000;

    private const VENDOR_EARNING = "CASE WHEN orders.seller_is = 'seller' THEN (order_details.price * order_details.qty - order_details.discount) - (order_details.price * order_details.qty - order_details.discount) / NULLIF(order_goods.goods, 0) * orders.admin_commission ELSE 0 END";

    public function getVendorEarningsByOrderAndProductType(array $orderIds): array
    {
        $byOrder = [];

        foreach (array_chunk($orderIds, self::ORDER_ID_CHUNK) as $orderIdChunk) {
            $byOrder += $this->getVendorEarningsByOrderAndProductTypeChunk(orderIds: $orderIdChunk);
        }

        return $byOrder;
    }

    private function getVendorEarningsByOrderAndProductTypeChunk(array $orderIds): array
    {
        $orderGoods = $this->model->newQuery()->toBase()
            ->selectRaw('order_id, SUM('.self::LINE_AMOUNT.') AS goods')
            ->whereIn('order_id', $orderIds)
            ->groupBy('order_id');

        $rows = $this->model->newQuery()
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->joinSub($orderGoods, 'order_goods', 'order_goods.order_id', '=', 'order_details.order_id')
            ->whereIn('order_details.order_id', $orderIds)
            ->selectRaw("order_details.order_id, JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.product_type')) AS product_type, SUM(".self::VENDOR_EARNING.') AS earning')
            ->groupBy('order_details.order_id', 'product_type')
            ->toBase()
            ->get();

        $byOrder = [];

        foreach ($rows as $row) {
            $byOrder[(int) $row->order_id][(string) $row->product_type] = (float) $row->earning;
        }

        return $byOrder;
    }

    public function getVendorEarningsDigitalPart(array $vendorAmountByOrder, float $vendorTotal): float
    {
        $byOrderType = $this->getVendorEarningsByOrderAndProductType(orderIds: array_keys($vendorAmountByOrder));
        $digital = 0.0;
        $overallByType = [];

        foreach ($vendorAmountByOrder as $orderId => $vendorAmount) {
            $digital += $vendorAmount * $this->digitalShare(byType: $byOrderType[$orderId] ?? []);
        }

        foreach ($byOrderType as $byType) {
            foreach ($byType as $type => $earning) {
                $overallByType[$type] = ($overallByType[$type] ?? 0.0) + $earning;
            }
        }

        return $digital + ($vendorTotal - array_sum($vendorAmountByOrder)) * $this->digitalShare(byType: $overallByType);
    }

    private function digitalShare(array $byType): float
    {
        $typeTotal = array_sum($byType);

        return $typeTotal > 0 ? ($byType[self::PRODUCT_TYPE_DIGITAL] ?? 0) / $typeTotal : 0.0;
    }

    public function getItemCountsByOrderIds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('order_id', $orderIds)
            ->selectRaw('order_id, SUM(qty) AS items')
            ->groupBy('order_id')
            ->toBase()
            ->pluck('items', 'order_id')
            ->map(fn (mixed $items): int => (int) $items)
            ->all();
    }

    public const DISCOUNT_DEPTH_SHALLOW = 'under_10';

    public const DISCOUNT_DEPTH_MEDIUM = 'from_10_to_25';

    public const DISCOUNT_DEPTH_DEEP = 'over_25';

    private const DISCOUNT_DEPTH_RATIO = 'order_details.discount / NULLIF(order_details.price * order_details.qty, 0)';

    public function getProductDiscountByDepth(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId): array {
            $ratio = self::DISCOUNT_DEPTH_RATIO;

            return $this->discountedLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->selectRaw("CASE WHEN {$ratio} < 0.10 THEN ? WHEN {$ratio} <= 0.25 THEN ? ELSE ? END AS depth", [self::DISCOUNT_DEPTH_SHALLOW, self::DISCOUNT_DEPTH_MEDIUM, self::DISCOUNT_DEPTH_DEEP])
                ->selectRaw('COUNT(DISTINCT order_details.product_id) AS products, COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM(order_details.discount), 0) AS discount, COALESCE(SUM('.self::LINE_AMOUNT.'), 0) AS sales')
                ->groupBy('depth')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->depth => ['products' => (int) $row->products, 'orders' => (int) $row->orders, 'discount' => (float) $row->discount, 'sales' => (float) $row->sales]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getProductDiscountSummaryForDiscountType(string $discountType, CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($discountType, $from, $to, $businessModule, $sellerId): array {
            $row = $this->discountedLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
                ->whereHasIn('product', fn (Builder $product) => $product
                    ->when($businessModule !== null, fn (Builder $module) => $module->businessModule($businessModule))
                    ->when($sellerId !== null, fn (Builder $owned) => $owned->ownedBySeller($sellerId))
                    ->when(
                        $discountType === ProductService::DISCOUNT_TYPE_PERCENT,
                        fn (Builder $percent) => $percent->where('discount_type', ProductService::DISCOUNT_TYPE_PERCENT),
                        fn (Builder $other) => $other->where(fn (Builder $notPercent) => $notPercent->whereNull('discount_type')->orWhere('discount_type', '!=', ProductService::DISCOUNT_TYPE_PERCENT)),
                    ))
                ->selectRaw('COUNT(DISTINCT order_details.product_id) AS products, COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM(order_details.discount), 0) AS discount, COALESCE(SUM('.self::LINE_AMOUNT.'), 0) AS sales')
                ->toBase()
                ->first();

            return ['products' => (int) $row->products, 'orders' => (int) $row->orders, 'discount' => (float) $row->discount, 'sales' => (float) $row->sales];
        }, sellerId: $sellerId);
    }

    public const TAX_GROUP_TOTAL = 'total';

    public const TAX_GROUP_MONTH = 'month';

    public const TAX_GROUP_CATEGORY = 'category';

    public const TAX_GROUPS = [self::TAX_GROUP_MONTH, self::TAX_GROUP_CATEGORY];

    public const TAX_MODEL_INCLUDE = 'include';

    public const TAX_MODEL_EXCLUDE = 'exclude';

    private const SNAPSHOT_CATEGORY = "JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.category_id'))";

    public function getTaxableSalesBreakdown(CarbonInterface $from, CarbonInterface $to, string $groupBy = self::TAX_GROUP_TOTAL, ?string $businessModule = null, ?int $sellerId = null, ?array $orderIds = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $groupBy, $businessModule, $sellerId, $orderIds): array {
            $group = $this->taxGroupExpression(groupBy: $groupBy, dateColumn: 'orders.created_at');
            $line = self::LINE_AMOUNT;

            return $this->deliveredLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, orderIds: $orderIds)
                ->selectRaw("{$group} AS group_key, COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM({$line}), 0) AS sales, COALESCE(SUM(CASE WHEN order_details.tax > 0 THEN {$line} ELSE 0 END), 0) AS taxable_sales, COALESCE(SUM(order_details.tax), 0) AS tax, COALESCE(SUM(CASE WHEN order_details.tax_model = ? THEN order_details.tax ELSE 0 END), 0) AS included_tax", [self::TAX_MODEL_INCLUDE])
                ->groupBy('group_key')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(string) $row->group_key => [
                    'orders' => (int) $row->orders,
                    'sales' => (float) $row->sales,
                    'taxable_sales' => (float) $row->taxable_sales,
                    'tax' => (float) $row->tax,
                    'included_tax' => (float) $row->included_tax,
                    'added_tax' => (float) $row->tax - (float) $row->included_tax,
                ]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getAcceptedRefundLineTax(CarbonInterface $from, CarbonInterface $to, string $groupBy = self::TAX_GROUP_TOTAL, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $groupBy, $businessModule, $sellerId): array {
            $acceptedAt = '('.RefundRequestAnalyticsService::ACCEPTED_AT_EXPRESSION.')';
            $group = $this->taxGroupExpression(groupBy: $groupBy, dateColumn: $acceptedAt);

            return $this->acceptedRefundLinesQuery(businessModule: $businessModule, sellerId: $sellerId)
                ->whereRaw($acceptedAt.' BETWEEN ? AND ?', [$from, $to])
                ->selectRaw("{$group} AS group_key, COALESCE(SUM(order_details.tax), 0) AS tax, COUNT(DISTINCT orders.id) AS orders, COUNT(DISTINCT order_details.id) AS products")
                ->groupBy('group_key')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(string) $row->group_key => ['tax' => (float) $row->tax, 'orders' => (int) $row->orders, 'products' => (int) $row->products]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function getAcceptedRefundLineTaxForPeriods(CarbonInterface $from, CarbonInterface $to, CarbonInterface $previousFrom, CarbonInterface $previousTo, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(
            figure: __FUNCTION__,
            arguments: get_defined_vars(),
            build: fn (): array => $this->sumAcceptedRefundLineTaxForWindows(windows: $this->comparableWindows(from: $from, to: $to, previousFrom: $previousFrom, previousTo: $previousTo), businessModule: $businessModule, sellerId: $sellerId),
            sellerId: $sellerId,
        );
    }

    private function sumAcceptedRefundLineTaxForWindows(array $windows, ?string $businessModule, ?int $sellerId): array
    {
        $acceptedAt = '('.RefundRequestAnalyticsService::ACCEPTED_AT_EXPRESSION.')';
        $lines = $this->acceptedRefundLinesQuery(businessModule: $businessModule, sellerId: $sellerId)
            ->where(function (Builder $within) use ($acceptedAt, $windows): void {
                foreach ($windows as [$windowFrom, $windowTo]) {
                    $within->orWhereRaw($acceptedAt.' BETWEEN ? AND ?', [$windowFrom, $windowTo]);
                }
            })
            ->selectRaw("order_details.id AS line_id, orders.id AS order_id, order_details.tax AS tax, {$acceptedAt} AS accepted_at")
            ->toBase();
        $totals = $lines->newQuery()->fromSub($lines, 'accepted_refund_lines');

        foreach ($windows as $window => [$windowFrom, $windowTo]) {
            $totals->selectRaw(
                "COALESCE(SUM(CASE WHEN accepted_at BETWEEN ? AND ? THEN tax END), 0) AS {$window}_tax, COUNT(DISTINCT CASE WHEN accepted_at BETWEEN ? AND ? THEN order_id END) AS {$window}_orders, COUNT(DISTINCT CASE WHEN accepted_at BETWEEN ? AND ? THEN line_id END) AS {$window}_products",
                [$windowFrom, $windowTo, $windowFrom, $windowTo, $windowFrom, $windowTo],
            );
        }

        $row = $totals->first();

        return array_map(fn (string $window): array => [
            'tax' => (float) $row->{$window.'_tax'},
            'orders' => (int) $row->{$window.'_orders'},
            'products' => (int) $row->{$window.'_products'},
        ], array_combine(array_keys($windows), array_keys($windows)));
    }

    private function acceptedRefundLinesQuery(?string $businessModule, ?int $sellerId): Builder
    {
        return $this->model->newQuery()
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->join('refund_requests', 'refund_requests.order_details_id', '=', 'order_details.id')
            ->whereIn('refund_requests.status', [RefundRequestAnalyticsService::STATUS_APPROVED, RefundRequestAnalyticsService::STATUS_REFUNDED])
            ->when($businessModule !== null, fn (Builder $query) => $query->where('orders.business_module', $businessModule))
            ->when($sellerId !== null, fn (Builder $query) => $query->where('orders.seller_is', 'seller')->where('orders.seller_id', $sellerId));
    }

    public function getTaxedOrderIdsByCategory(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?array $orderIds = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId, $orderIds): array {
            $categoryOrderIds = [];

            $this->deliveredLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, orderIds: $orderIds)
                ->where('order_details.tax', '>', 0)
                ->selectRaw(self::SNAPSHOT_CATEGORY.' AS category_id, order_details.order_id AS order_id')
                ->distinct()
                ->toBase()
                ->get()
                ->each(function (object $row) use (&$categoryOrderIds): void {
                    $categoryOrderIds[(string) $row->category_id][] = (int) $row->order_id;
                });

            return $categoryOrderIds;
        }, sellerId: $sellerId);
    }

    public function getTopTaxedProducts(CarbonInterface $from, CarbonInterface $to, int $limit, ?string $businessModule = null, ?int $sellerId = null, ?array $orderIds = null): array
    {
        return $this->deliveredLinesQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, orderIds: $orderIds)
            ->where('order_details.tax', '>', 0)
            ->selectRaw('order_details.product_id, MAX('.self::SNAPSHOT_NAME.') AS product_name, SUM(order_details.tax) AS tax')
            ->groupBy('order_details.product_id')
            ->orderByDesc('tax')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['product_id' => (int) $row->product_id, 'name' => (string) $row->product_name, 'tax' => (float) $row->tax])
            ->all();
    }

    public function getTaxBasisByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $basis = [];

        $this->model->newQuery()
            ->whereIn('order_id', $orderIds)
            ->selectRaw('order_id, tax_model, COALESCE(SUM(CASE WHEN tax > 0 THEN price * qty - discount ELSE 0 END), 0) AS taxable_amount, COALESCE(SUM(tax), 0) AS tax')
            ->groupBy('order_id', 'tax_model')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$basis): void {
                $orderId = (int) $row->order_id;
                $basis[$orderId]['taxable_amount'] = ($basis[$orderId]['taxable_amount'] ?? 0.0) + (float) $row->taxable_amount;
                $basis[$orderId]['tax'] = ($basis[$orderId]['tax'] ?? 0.0) + (float) $row->tax;
                $basis[$orderId]['tax_models'] ??= [];
                $basis[$orderId]['line_tax_models'][] = (string) $row->tax_model;

                if ((float) $row->tax > 0) {
                    $basis[$orderId]['tax_models'][] = (string) $row->tax_model;
                }
            });

        return array_map(fn (array $order): array => [
            ...$order,
            'tax_models' => $order['tax_models'] ?: $order['line_tax_models'],
        ], $basis);
    }

    private function taxGroupExpression(string $groupBy, string $dateColumn): string
    {
        return match ($groupBy) {
            self::TAX_GROUP_MONTH => $this->intervalBucketExpression(interval: AnalyticsPeriod::INTERVAL_MONTHLY, column: $dateColumn),
            self::TAX_GROUP_CATEGORY => 'COALESCE('.self::SNAPSHOT_CATEGORY.", '')",
            default => "'".self::TAX_GROUP_TOTAL."'",
        };
    }

    private function deliveredLinesQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null, ?array $orderIds = null): Builder
    {
        return $this->model->newQuery()
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->where('orders.order_status', OrderAnalyticsService::STATUS_DELIVERED)
            ->when($orderIds === null, fn (Builder $query) => $query->whereBetween('orders.created_at', [$from, $to]))
            ->when($orderIds !== null, fn (Builder $query) => $query->whereIn('order_details.order_id', $orderIds))
            ->when($businessModule !== null, fn (Builder $query) => $query->where('orders.business_module', $businessModule))
            ->when($sellerId !== null, fn (Builder $query) => $query->where('orders.seller_is', 'seller')->where('orders.seller_id', $sellerId));
    }
}
