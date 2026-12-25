<?php

namespace App\Services\New\Analytics;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\OrderProductDailySummaryService;
use App\Services\New\OrderService;
use App\Traits\AnalyticsFigureCacheTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class OrderProductDailySummaryAnalyticsService extends OrderProductDailySummaryService
{
    use AnalyticsFigureCacheTrait;

    private const PERFORMANCE_SUMMARY_CACHE_KEY = 'analytics.product-performance-summary-with-priced-sales';

    private const CACHE_DATE_FORMAT = 'Y-m-d H:i:s';

    private const LEADER_BUFFER_FACTOR = 4;

    private const DATE_STATUS_PRODUCT_INDEX = 'order_product_daily_summaries_date_status_product_index';

    private const SALES_FIGURES = [
        'product_name' => ['summary' => 'MAX(product_name)', 'source' => 'MAX('.self::SNAPSHOT_NAME_EXPRESSION.')', 'outer' => 'MAX'],
        'seller_id' => ['summary' => 'MAX(line_seller_id)', 'source' => 'MAX(order_details.seller_id)', 'outer' => 'MAX'],
        'seller_is' => ['summary' => "MAX(NULLIF(seller_is, ''))", 'source' => 'MAX(orders.seller_is)', 'outer' => 'MAX'],
        'quantity' => ['summary' => 'SUM(quantity)', 'source' => 'SUM(order_details.qty)'],
        'sales' => ['summary' => 'SUM(sales)', 'source' => 'SUM('.self::LINE_AMOUNT_EXPRESSION.')'],
        'orders' => ['summary' => 'SUM(order_count)', 'source' => 'COUNT(DISTINCT order_details.order_id)'],
    ];

    private const ORDER_GOODS_EXPRESSION = '(SELECT SUM(order_goods.price * order_goods.qty - order_goods.discount) FROM order_details AS order_goods WHERE order_goods.order_id = orders.id)';

    public function getProductSalesTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?array $productIds = null, ?string $sellerIs = null): array
    {
        if ($sellerId === null && $productIds === null) {
            return $this->sumProductSalesTotals(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, productIds: $productIds, sellerIs: $sellerIs);
        }

        return $this->rememberFigures(
            figure: __FUNCTION__,
            arguments: get_defined_vars(),
            build: fn (): array => $this->sumProductSalesTotals(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, productIds: $productIds, sellerIs: $sellerIs),
            sellerId: $sellerId,
        );
    }

    private function sumProductSalesTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId, ?array $productIds, ?string $sellerIs): array
    {
        $totals = [];

        foreach ($this->productFigures(from: $from, to: $to, figures: self::SALES_FIGURES, businessModule: $businessModule, sellerId: $sellerId, productIds: $productIds, sellerIs: $sellerIs) as $row) {
            $totals[(int) $row['product_id']] = [
                'product_id' => (int) $row['product_id'],
                'name' => $row['product_name'],
                'store_key' => $row['seller_is'] === OrderService::SELLER_IS_ADMIN ? OrderService::SELLER_IS_ADMIN : (string) $row['seller_id'],
                'quantity' => (int) $row['quantity'],
                'sales' => (float) $row['sales'],
                'orders' => (int) $row['orders'],
            ];
        }

        return $totals;
    }

    public function getProductPerformance(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?array $productIds = null, ?string $sellerIs = null): array
    {
        $performance = [];

        foreach ($this->performanceFigures(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, productIds: $productIds, sellerIs: $sellerIs) as $row) {
            $performance[(int) $row['product_id']] = $this->performanceRow(row: $row);
        }

        return $performance;
    }

    public function getProductPerformanceSummary(CarbonInterface $from, CarbonInterface $to, int $limit, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $from = $from->copy();
        $to = $to->copy();

        return AppCache::rememberLatest(
            group: CacheGroup::reportsFor(vendorId: $sellerId),
            key: self::PERFORMANCE_SUMMARY_CACHE_KEY,
            params: [
                'from' => $from->format(self::CACHE_DATE_FORMAT),
                'to' => $to->format(self::CACHE_DATE_FORMAT),
                'business_module' => $businessModule,
                'seller_id' => $sellerId,
                'seller_is' => $sellerIs,
                'limit' => $limit,
            ],
            build: fn (): array => $this->summarizeProductPerformance(
                rows: $this->performanceFigures(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs),
                limit: $limit,
            ),
        );
    }

    private function performanceFigures(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId, ?array $productIds = null, ?string $sellerIs = null): array
    {
        return $this->productFigures(
            from: $from,
            to: $to,
            figures: self::SALES_FIGURES + [
                'revenue' => ['summary' => 'SUM(revenue)', 'source' => 'COALESCE(SUM('.self::lineRevenueExpression(orderGoodsColumn: self::ORDER_GOODS_EXPRESSION).'), 0)'],
                'cost' => ['summary' => 'SUM(cost)', 'source' => 'COALESCE(SUM('.self::LINE_COST_EXPRESSION.'), 0)'],
            ],
            businessModule: $businessModule,
            sellerId: $sellerId,
            productIds: $productIds,
            sellerIs: $sellerIs,
        );
    }

    private function productFigures(CarbonInterface $from, CarbonInterface $to, array $figures, ?string $businessModule, ?int $sellerId, ?array $productIds, ?string $sellerIs = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $scope = fn (QueryBuilder $query, string $table, string $productColumn): QueryBuilder => $query
            ->whereIn("{$table}.order_status", OrderAnalyticsService::salesStatuses())
            ->when($businessModule !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.business_module", $businessModule))
            ->when($sellerId !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.seller_is", OrderService::SELLER_IS_SELLER)->where("{$table}.seller_id", $sellerId))
            ->when($sellerIs !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.seller_is", $sellerIs))
            ->when($productIds !== null, fn (QueryBuilder $scoped) => $scoped->whereIn($productColumn, $productIds));

        $rows = $this->sumPeriodFigures(
            summaryQuery: $scope($this->query()->toBase()->forceIndex(self::DATE_STATUS_PRODUCT_INDEX)->where('order_count', '>', 0), $this->model->getTable(), 'product_id'),
            sourceQuery: $scope(
                DB::table('order_details')->join('orders', 'orders.id', '=', 'order_details.order_id')->whereRaw(self::keptLineCondition()),
                'orders',
                'order_details.product_id',
            ),
            sourceCreatedAtColumn: 'orders.created_at',
            from: $from,
            to: $to,
            groups: ['product_id' => ['summary' => 'product_id', 'source' => 'COALESCE(order_details.product_id, 0)']],
            sums: $figures,
        );

        usort($rows, fn (array $first, array $second): int => (int) $first['product_id'] <=> (int) $second['product_id']);

        return $rows;
    }

    private function summarizeProductPerformance(iterable $rows, int $limit): array
    {
        $totals = ['sales' => 0.0, 'orders' => 0, 'revenue' => 0.0, 'inhouse_sales' => 0.0, 'inhouse_orders' => 0, 'inhouse_cost' => 0.0, 'inhouse_priced_sales' => 0.0, 'inhouse_unpriced_products' => 0];
        $leaders = array_fill_keys([...OrderDetailAnalyticsService::TOP_PRODUCT_RANKINGS, OrderDetailAnalyticsService::TOP_INHOUSE, OrderDetailAnalyticsService::TOP_VENDOR], []);

        foreach ($rows as $row) {
            $product = $this->performanceRow(row: $row);

            $totals['sales'] += $product['sales'];
            $totals['orders'] += $product['orders'];
            $totals['revenue'] += $product['revenue'];

            if ($product['is_inhouse']) {
                $totals['inhouse_sales'] += $product['sales'];
                $totals['inhouse_orders'] += $product['orders'];
                $totals['inhouse_cost'] += $product['cost'];
                $totals['inhouse_priced_sales'] += $product['cost'] > 0 ? $product['sales'] : 0.0;
                $totals['inhouse_unpriced_products'] += $product['cost'] > 0 ? 0 : 1;
            }

            foreach ($this->leaderRankings(isInhouse: $product['is_inhouse']) as $list => $rankBy) {
                $leaders[$list][] = $product;

                if (count($leaders[$list]) > $limit * self::LEADER_BUFFER_FACTOR) {
                    $leaders[$list] = $this->rankLeaders(leaders: $leaders[$list], rankBy: $rankBy, limit: $limit);
                }
            }
        }

        $rankings = $this->leaderRankings(isInhouse: true) + $this->leaderRankings(isInhouse: false);
        $rankedLeaders = [];

        foreach ($leaders as $list => $products) {
            $rankedLeaders[$list] = array_column($this->rankLeaders(leaders: $products, rankBy: $rankings[$list], limit: $limit), null, 'product_id');
        }

        return ['totals' => $totals, 'top' => $rankedLeaders];
    }

    private function leaderRankings(bool $isInhouse): array
    {
        return array_combine(OrderDetailAnalyticsService::TOP_PRODUCT_RANKINGS, OrderDetailAnalyticsService::TOP_PRODUCT_RANKINGS) + [($isInhouse ? OrderDetailAnalyticsService::TOP_INHOUSE : OrderDetailAnalyticsService::TOP_VENDOR) => 'sales'];
    }

    private function rankLeaders(array $leaders, string $rankBy, int $limit): array
    {
        usort($leaders, fn (array $first, array $second): int => [$second[$rankBy], $first['product_id']] <=> [$first[$rankBy], $second['product_id']]);

        return array_slice($leaders, 0, $limit);
    }

    private function performanceRow(array $row): array
    {
        return [
            'product_id' => (int) $row['product_id'],
            'name' => $row['product_name'],
            'store_key' => $row['seller_is'] === OrderService::SELLER_IS_ADMIN ? OrderService::SELLER_IS_ADMIN : (string) $row['seller_id'],
            'is_inhouse' => $row['seller_is'] === OrderService::SELLER_IS_ADMIN,
            'quantity' => (int) $row['quantity'],
            'sales' => (float) $row['sales'],
            'orders' => (int) $row['orders'],
            'revenue' => (float) $row['revenue'],
            'cost' => (float) $row['cost'],
        ];
    }
}
