<?php

namespace App\Services\New\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Services\New\OrderDiscountDailySummaryService;
use App\Services\New\OrderProductDailySummaryService;
use App\Traits\AnalyticsFigureCacheTrait;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class OrderDiscountDailySummaryAnalyticsService extends OrderDiscountDailySummaryService
{
    use AnalyticsFigureCacheTrait;
    use ComparablePeriodTrait;

    private const DISCOUNT_FIGURES = [
        'orders' => ['summary' => 'SUM(order_count)', 'source' => 'COUNT(DISTINCT order_details.order_id)'],
        'discount' => ['summary' => 'SUM(discount)', 'source' => 'SUM(order_details.discount)'],
        'sales' => ['summary' => 'SUM(sales)', 'source' => 'SUM('.self::LINE_AMOUNT_EXPRESSION.')'],
    ];

    public function getProductDiscountByType(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerIs): array {
            $byKind = [];

            foreach ($this->discountFigures(from: $from, to: $to, groups: ['discount_kind' => ['summary' => 'discount_kind', 'source' => self::DISCOUNT_KIND_EXPRESSION]], businessModule: $businessModule, sellerIs: $sellerIs) as $row) {
                $byKind[$row['discount_kind']] = ['orders' => (int) $row['orders'], 'discount' => (float) $row['discount'], 'sales' => (float) $row['sales']];
            }

            return $byKind;
        });
    }

    public function getProductDiscountTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?string $sellerIs = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $interval, $businessModule, $sellerIs): array {
            $trend = [];
            $groups = ['bucket' => ['summary' => $this->intervalBucketExpression(interval: $interval, column: 'summary_date'), 'source' => $this->intervalBucketExpression(interval: $interval, column: 'orders.created_at')]];

            foreach ($this->discountFigures(from: $from, to: $to, groups: $groups, businessModule: $businessModule, sellerIs: $sellerIs, canReadSummary: $interval !== AnalyticsPeriod::INTERVAL_HOURLY) as $row) {
                $trend[$row['bucket']] = ['discount' => (float) $row['discount'], 'sales' => (float) $row['sales']];
            }

            return $trend;
        });
    }

    private function discountFigures(CarbonInterface $from, CarbonInterface $to, array $groups, ?string $businessModule, ?string $sellerIs, bool $canReadSummary = true): array
    {
        $scope = fn (QueryBuilder $query, string $table): QueryBuilder => $query
            ->whereIn("{$table}.order_status", OrderAnalyticsService::salesStatuses())
            ->when($businessModule !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.business_module", $businessModule))
            ->when($sellerIs !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.seller_is", $sellerIs));

        return $this->sumPeriodFigures(
            summaryQuery: $scope($this->query()->toBase(), $this->model->getTable()),
            sourceQuery: $scope(
                DB::table('order_details')->forceIndex(self::ORDER_PROMOTION_AMOUNTS_INDEX)->join('orders', 'orders.id', '=', 'order_details.order_id')->where('order_details.discount', '>', 0)->whereRaw(OrderProductDailySummaryService::keptLineCondition()),
                'orders',
            ),
            sourceCreatedAtColumn: 'orders.created_at',
            from: $from,
            to: $to,
            groups: $groups,
            sums: self::DISCOUNT_FIGURES,
            canReadSummary: $canReadSummary,
        );
    }
}
