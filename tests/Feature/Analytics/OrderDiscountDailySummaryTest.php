<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\CacheGroup;
use App\Events\OrderFiguresChangedEvent;
use App\Models\OrderDiscountDailySummary;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDiscountDailySummaryAnalyticsService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderDiscountDailySummaryService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderDiscountDailySummaryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DELTA = 0.000001;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_refreshing_a_period_before_the_summary_table_exists_does_nothing(): void
    {
        $summary = new OrderDiscountDailySummaryService((new OrderDiscountDailySummary)->setTable('order_discount_daily_summaries_not_migrated'));

        $this->assertSame(0, $summary->refreshPeriod(fromDay: Carbon::today()->subDays(40)->format('Y-m-d'), untilDay: Carbon::today()->format('Y-m-d')));
    }

    public function test_summary_discount_figures_equal_the_live_order_line_figures(): void
    {
        $summary = app(OrderDiscountDailySummaryAnalyticsService::class);
        $firstDay = $this->requireFixture($summary->getFirstSourceDay(), 'orders');
        $summary->refreshPeriod(fromDay: $firstDay, untilDay: Carbon::today()->format('Y-m-d'));
        $periods = [
            [Carbon::parse($firstDay), Carbon::now()->endOfDay()],
            [Carbon::parse($firstDay)->addHours(13)->addMinutes(20), Carbon::today()->subDay()->setTime(8, 15, 30)],
            [Carbon::today()->subDays(29), Carbon::now()->endOfDay()],
        ];

        foreach ($periods as [$from, $to]) {
            foreach ([null, 'retail'] as $module) {
                foreach ([null, 'admin', 'seller'] as $sellerIs) {
                    AppCache::forgetGroup(CacheGroup::REPORTS);

                    $this->assertSameFigures(
                        $this->liveDiscountByKind(from: $from, to: $to, businessModule: $module, sellerIs: $sellerIs),
                        $summary->getProductDiscountByType(from: $from, to: $to, businessModule: $module, sellerIs: $sellerIs),
                    );

                    foreach ([AnalyticsPeriod::INTERVAL_DAILY, AnalyticsPeriod::INTERVAL_WEEKLY, AnalyticsPeriod::INTERVAL_MONTHLY, AnalyticsPeriod::INTERVAL_YEARLY] as $interval) {
                        $this->assertSameFigures(
                            $this->liveDiscountTrend(from: $from, to: $to, bucket: $summary->intervalBucketExpression(interval: $interval, column: 'orders.created_at'), businessModule: $module, sellerIs: $sellerIs),
                            $summary->getProductDiscountTrend(from: $from, to: $to, interval: $interval, businessModule: $module, sellerIs: $sellerIs),
                        );
                    }
                }
            }
        }
    }

    public function test_a_refund_on_a_past_order_refreshes_that_day(): void
    {
        $line = $this->requireFixture(
            DB::table('order_details')
                ->join('orders', 'orders.id', '=', 'order_details.order_id')
                ->where('order_details.discount', '>', 0)
                ->whereNotIn('order_details.refund_request', OrderDetailService::REFUND_REQUESTS_ACCEPTED)
                ->where('orders.created_at', '<', Carbon::today())
                ->select('order_details.id', 'order_details.order_id', 'orders.created_at')
                ->first(),
            'a past discounted order line',
        );
        $summary = app(OrderDiscountDailySummaryAnalyticsService::class);
        $day = Carbon::parse($line->created_at)->format('Y-m-d');
        $summary->refreshDays(days: [$day]);
        $discountBefore = (float) OrderDiscountDailySummary::query()->whereDate('summary_date', $day)->sum('discount');

        DB::table('order_details')->where('id', $line->id)->update(['refund_request' => OrderDetailService::REFUND_REQUEST_APPROVED]);
        event(new OrderFiguresChangedEvent(orderIds: [(int) $line->order_id]));

        $discountAfter = (float) OrderDiscountDailySummary::query()->whereDate('summary_date', $day)->sum('discount');
        $this->assertLessThan($discountBefore, $discountAfter);

        AppCache::forgetGroup(CacheGroup::REPORTS);
        $from = Carbon::parse($day);
        $to = Carbon::parse($day)->endOfDay();

        $this->assertSameFigures(
            $this->liveDiscountByKind(from: $from, to: $to),
            $summary->getProductDiscountByType(from: $from, to: $to),
        );
    }

    private function liveDiscountByKind(Carbon $from, Carbon $to, ?string $businessModule = null, ?string $sellerIs = null): array
    {
        return $this->discountedLines(from: $from, to: $to, businessModule: $businessModule, sellerIs: $sellerIs)
            ->selectRaw(OrderDiscountDailySummaryAnalyticsService::DISCOUNT_KIND_EXPRESSION.' AS discount_kind, COUNT(DISTINCT order_details.order_id) AS orders, SUM(order_details.discount) AS discount, SUM(order_details.price * order_details.qty - order_details.discount) AS sales')
            ->groupBy('discount_kind')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->discount_kind => ['orders' => (int) $row->orders, 'discount' => (float) $row->discount, 'sales' => (float) $row->sales]])
            ->all();
    }

    private function liveDiscountTrend(Carbon $from, Carbon $to, string $bucket, ?string $businessModule, ?string $sellerIs): array
    {
        return $this->discountedLines(from: $from, to: $to, businessModule: $businessModule, sellerIs: $sellerIs)
            ->selectRaw("{$bucket} AS bucket, SUM(order_details.discount) AS discount, SUM(order_details.price * order_details.qty - order_details.discount) AS sales")
            ->groupBy('bucket')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->bucket => ['discount' => (float) $row->discount, 'sales' => (float) $row->sales]])
            ->all();
    }

    private function discountedLines(Carbon $from, Carbon $to, ?string $businessModule, ?string $sellerIs): Builder
    {
        return DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->whereIn('orders.order_status', OrderAnalyticsService::salesStatuses())
            ->whereNotIn('order_details.refund_request', OrderDetailService::REFUND_REQUESTS_ACCEPTED)
            ->where('order_details.discount', '>', 0)
            ->when($businessModule !== null, fn ($query) => $query->where('orders.business_module', $businessModule))
            ->when($sellerIs !== null, fn ($query) => $query->where('orders.seller_is', $sellerIs));
    }

    private function assertSameFigures(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);

        $this->assertEqualsWithDelta($expected, $actual, self::DELTA);
    }
}
