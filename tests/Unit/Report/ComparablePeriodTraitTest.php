<?php

namespace Tests\Unit\Report;

use App\Enums\AnalyticsPeriod;
use App\Traits\ComparablePeriodTrait;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class ComparablePeriodTraitTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_last_30_days_compares_with_the_30_days_before(): void
    {
        Carbon::setTestNow('2026-10-17 15:00:00');

        $period = $this->subject()->resolveComparablePeriod(period: AnalyticsPeriod::LAST_30_DAYS);

        $this->assertSame('2026-09-18 00:00:00', $period['start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-17 23:59:59', $period['end']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-19 00:00:00', $period['previous_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-17 23:59:59', $period['previous_end']->format('Y-m-d H:i:s'));
    }

    public function test_this_year_compares_with_the_same_dates_last_year(): void
    {
        Carbon::setTestNow('2026-11-16 15:00:00');

        $period = $this->subject()->resolveComparablePeriod(period: AnalyticsPeriod::THIS_YEAR);

        $this->assertSame('2026-01-01 00:00:00', $period['start']->format('Y-m-d H:i:s'));
        $this->assertSame('2025-01-01 00:00:00', $period['previous_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2025-11-16 23:59:59', $period['previous_end']->format('Y-m-d H:i:s'));
    }

    public function test_this_month_compares_with_the_same_dates_last_month(): void
    {
        Carbon::setTestNow('2026-11-16 15:00:00');

        $period = $this->subject()->resolveComparablePeriod(period: AnalyticsPeriod::THIS_MONTH);

        $this->assertSame('2026-10-01 00:00:00', $period['previous_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-16 23:59:59', $period['previous_end']->format('Y-m-d H:i:s'));
    }

    public function test_this_month_on_the_31st_ends_the_previous_window_on_the_last_day_of_a_shorter_month(): void
    {
        Carbon::setTestNow('2026-03-31 10:00:00');

        $period = $this->subject()->resolveComparablePeriod(period: AnalyticsPeriod::THIS_MONTH);

        $this->assertSame('2026-02-01 00:00:00', $period['previous_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28 23:59:59', $period['previous_end']->format('Y-m-d H:i:s'));
    }

    public function test_custom_range_previous_window_has_the_same_length(): void
    {
        $period = $this->subject()->resolveComparablePeriod(period: AnalyticsPeriod::CUSTOM, from: '2026-03-01', to: '2026-03-10');

        $this->assertSame('2026-02-19', $period['previous_start']->format('Y-m-d'));
        $this->assertSame('2026-02-28', $period['previous_end']->format('Y-m-d'));
    }

    public function test_today_compares_with_yesterday(): void
    {
        Carbon::setTestNow('2026-10-17 09:00:00');

        $period = $this->subject()->resolveComparablePeriod(period: AnalyticsPeriod::TODAY);

        $this->assertSame('2026-10-16 00:00:00', $period['previous_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-16 23:59:59', $period['previous_end']->format('Y-m-d H:i:s'));
    }

    public function test_monthly_buckets_cover_every_month_in_range(): void
    {
        $buckets = $this->subject()->intervalBuckets(start: Carbon::parse('2026-01-15'), end: Carbon::parse('2026-04-02'), interval: AnalyticsPeriod::INTERVAL_MONTHLY);

        $this->assertSame(['2026-01' => 'Jan', '2026-02' => 'Feb', '2026-03' => 'Mar', '2026-04' => 'Apr'], $buckets);
    }

    public function test_weekly_buckets_start_on_monday(): void
    {
        $buckets = $this->subject()->intervalBuckets(start: Carbon::parse('2026-10-01'), end: Carbon::parse('2026-10-14'), interval: AnalyticsPeriod::INTERVAL_WEEKLY);

        $this->assertSame(['2026-09-28', '2026-10-05', '2026-10-12'], array_keys($buckets));
    }

    public function test_weekly_labels_are_week_ranges_clipped_to_the_period(): void
    {
        $buckets = $this->subject()->intervalBuckets(start: Carbon::parse('2026-10-17'), end: Carbon::parse('2026-11-15 23:59:59'), interval: AnalyticsPeriod::INTERVAL_WEEKLY);

        $this->assertSame([
            '2026-10-12' => '17–18 Oct',
            '2026-10-19' => '19–25 Oct',
            '2026-10-26' => '26 Oct – 01 Nov',
            '2026-11-02' => '02–08 Nov',
            '2026-11-09' => '09–15 Nov',
        ], $buckets);
    }

    public function test_a_weekly_bucket_of_one_day_is_labelled_with_that_day(): void
    {
        $buckets = $this->subject()->intervalBuckets(start: Carbon::parse('2026-10-18'), end: Carbon::parse('2026-10-19 23:59:59'), interval: AnalyticsPeriod::INTERVAL_WEEKLY);

        $this->assertSame(['2026-10-12' => '18 Oct', '2026-10-19' => '19 Oct'], $buckets);
    }

    public function test_growth_percent_handles_zero_previous(): void
    {
        $subject = $this->subject();

        $this->assertSame(19.3, $subject->growthPercent(current: 134100, previous: 112400));
        $this->assertNull($subject->growthPercent(current: 10, previous: 0));
        $this->assertSame(0.0, $subject->growthPercent(current: 0, previous: 0));
        $this->assertSame(50.0, $subject->growthPercent(current: -5, previous: -10));
    }

    private function subject(): object
    {
        return new class
        {
            use ComparablePeriodTrait;
        };
    }
}
