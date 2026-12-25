<?php

namespace Tests\Unit\LoadTest;

use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\Timeline;
use PHPUnit\Framework\TestCase;

class TimelineMomentTest extends TestCase
{
    private const SECONDS_PER_DAY = 86400;

    private const NOW = '2026-06-15 12:00:00';

    public function test_monthly_volume_grows_three_to_five_times_from_the_first_to_the_last_full_month(): void
    {
        $timeline = $this->timeline(seed: 6);
        $perMonth = [];

        for ($draw = 0; $draw < 150000; $draw++) {
            $month = date('Y-m', $timeline->moment());
            $perMonth[$month] = ($perMonth[$month] ?? 0) + 1;
        }

        $growth = $this->dailyRate(perMonth: $perMonth, month: '2026-05') / $this->dailyRate(perMonth: $perMonth, month: '2024-07');

        $this->assertGreaterThanOrEqual(3.0, $growth);
        $this->assertLessThanOrEqual(5.0, $growth);
    }

    public function test_moment_after_stays_between_the_earliest_time_and_now(): void
    {
        $timeline = $this->timeline(seed: 7);
        $earliestTimes = [
            $timeline->startOfHistory() - 30 * self::SECONDS_PER_DAY,
            $timeline->startOfHistory(),
            $timeline->startOfHistory() + 1,
            $timeline->daysAgo(400) + 3600 * 5 + 17,
            $timeline->daysAgo(1),
            $timeline->now() - 600,
            $timeline->now() - 1,
        ];

        foreach ($earliestTimes as $earliest) {
            for ($draw = 0; $draw < 400; $draw++) {
                $moment = $timeline->momentAfter($earliest);

                $this->assertGreaterThanOrEqual(max($earliest, $timeline->startOfHistory()), $moment);
                $this->assertLessThanOrEqual($timeline->now(), $moment);
            }
        }
    }

    public function test_moment_after_now_or_later_returns_now(): void
    {
        $timeline = $this->timeline(seed: 8);

        $this->assertSame($timeline->now(), $timeline->momentAfter($timeline->now()));
        $this->assertSame($timeline->now(), $timeline->momentAfter($timeline->now() + 90 * self::SECONDS_PER_DAY));
    }

    public function test_moment_after_follows_the_growth_curve_after_the_earliest_time_without_a_lump_on_the_first_day(): void
    {
        $timeline = $this->timeline(seed: 9);
        $earliest = strtotime('2025-06-15 12:00:00');
        $sampleCount = 60000;
        $perMonth = [];
        $firstDay = 0;

        for ($draw = 0; $draw < $sampleCount; $draw++) {
            $moment = $timeline->momentAfter($earliest);
            $month = date('Y-m', $moment);
            $perMonth[$month] = ($perMonth[$month] ?? 0) + 1;
            $firstDay += $moment < $earliest + self::SECONDS_PER_DAY ? 1 : 0;
        }

        $growth = $this->dailyRate(perMonth: $perMonth, month: '2026-05') / $this->dailyRate(perMonth: $perMonth, month: '2025-07');
        $averageDay = $sampleCount / (($timeline->now() - $earliest) / self::SECONDS_PER_DAY);

        $this->assertGreaterThanOrEqual(1.2, $growth);
        $this->assertLessThanOrEqual(2.2, $growth);
        $this->assertLessThanOrEqual(3 * $averageDay, $firstDay);
    }

    public function test_recent_moment_after_stays_inside_the_window_and_after_the_earliest_time(): void
    {
        $timeline = $this->timeline(seed: 10);
        $windowStart = $timeline->daysAgo(30);
        $cases = [
            $timeline->startOfHistory() - self::SECONDS_PER_DAY,
            $timeline->daysAgo(400),
            $timeline->daysAgo(10),
            $timeline->now() - 1,
        ];

        foreach ($cases as $earliest) {
            for ($draw = 0; $draw < 300; $draw++) {
                $moment = $timeline->recentMomentAfter(earliest: $earliest, withinDays: 30);

                $this->assertGreaterThanOrEqual(max($earliest, $windowStart), $moment);
                $this->assertLessThanOrEqual($timeline->now(), $moment);
            }
        }
    }

    public function test_recent_moment_after_an_earliest_time_in_the_future_returns_now(): void
    {
        $timeline = $this->timeline(seed: 12);

        $this->assertSame($timeline->now(), $timeline->recentMomentAfter(earliest: $timeline->now() + self::SECONDS_PER_DAY, withinDays: 30));
        $this->assertSame($timeline->now(), $timeline->recentMomentAfter(earliest: $timeline->daysAgo(5), withinDays: 0));
    }

    private function timeline(int $seed): Timeline
    {
        return new Timeline(random: new RandomSource(seed: $seed), now: strtotime(self::NOW));
    }

    private function dailyRate(array $perMonth, string $month): float
    {
        return ($perMonth[$month] ?? 0) / (int) date('t', strtotime($month.'-01'));
    }
}
