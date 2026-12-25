<?php

namespace Database\Seeders\LoadTest\Scenario;

class Timeline
{
    public const HISTORY_DAYS = 730;

    private const SECONDS_PER_DAY = 86400;

    private const MONTH_SEASONALITY = [1 => 0.85, 2 => 0.85, 3 => 1.15, 4 => 1.2, 5 => 0.95, 6 => 1.1, 7 => 0.9, 8 => 0.9, 9 => 0.95, 10 => 1.05, 11 => 1.35, 12 => 1.5];

    private const WEEKDAY_FACTORS = [0 => 1.05, 1 => 0.95, 2 => 0.95, 3 => 0.95, 4 => 1.0, 5 => 1.2, 6 => 1.15];

    private const FIRST_DAY_GROWTH_SHARE = 0.2;

    private const HOUR_WEIGHTS = [2, 1, 1, 1, 1, 2, 3, 4, 5, 6, 7, 8, 8, 8, 7, 7, 8, 9, 10, 12, 13, 13, 10, 5];

    private readonly int $startOfHistory;

    private array $cumulativeDayWeights = [];

    private float $totalDayWeight = 0.0;

    private array $cumulativeHourWeights = [];

    public function __construct(
        private readonly RandomSource $random,
        private readonly int $now,
    ) {
        $this->startOfHistory = $now - self::HISTORY_DAYS * self::SECONDS_PER_DAY;
        $this->buildDayWeights();
        $this->buildHourWeights();
    }

    public function now(): int
    {
        return $this->now;
    }

    public function startOfHistory(): int
    {
        return $this->startOfHistory;
    }

    public function moment(): int
    {
        return $this->momentOnDay($this->sampleDay(skippedWeight: 0.0));
    }

    public function momentAfter(int $earliest): int
    {
        if ($earliest >= $this->now) {
            return $this->now;
        }

        if ($earliest <= $this->startOfHistory) {
            return $this->moment();
        }

        $firstDay = min(intdiv($earliest - $this->startOfHistory, self::SECONDS_PER_DAY), self::HISTORY_DAYS - 1);
        $skippedWeight = $firstDay > 0 ? $this->cumulativeDayWeights[$firstDay - 1] : 0.0;
        $moment = $this->momentOnDay($this->sampleDay(skippedWeight: $skippedWeight));

        return $moment >= $earliest ? $moment : $this->between($earliest, min($earliest + self::SECONDS_PER_DAY, $this->now));
    }

    public function recentMomentAfter(int $earliest, int $withinDays): int
    {
        return $this->between(min(max($earliest, $this->daysAgo($withinDays)), $this->now), $this->now);
    }

    public function between(int $from, int $to): int
    {
        return $to <= $from ? $from : $this->random->int($from, $to);
    }

    public function daysAgo(int $days): int
    {
        return $this->now - $days * self::SECONDS_PER_DAY;
    }

    public function plusHours(int $timestamp, int $minHours, int $maxHours): int
    {
        return min($timestamp + $this->random->int($minHours * 3600, $maxHours * 3600), $this->now);
    }

    public function format(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }

    public function formatDate(int $timestamp): string
    {
        return date('Y-m-d', $timestamp);
    }

    public function ageInDays(int $timestamp): float
    {
        return ($this->now - $timestamp) / self::SECONDS_PER_DAY;
    }

    private function momentOnDay(int $day): int
    {
        $timestamp = $this->startOfHistory + $day * self::SECONDS_PER_DAY;
        $dayStart = $timestamp - ($timestamp % self::SECONDS_PER_DAY);

        return min(max($dayStart + $this->sampleHour() * 3600 + $this->random->int(0, 3599), $this->startOfHistory), $this->now);
    }

    private function sampleDay(float $skippedWeight): int
    {
        $target = $skippedWeight + $this->random->unit() * ($this->totalDayWeight - $skippedWeight);
        $low = 0;
        $high = self::HISTORY_DAYS - 1;

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($this->cumulativeDayWeights[$middle] < $target) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    private function sampleHour(): int
    {
        $target = $this->random->unit() * end($this->cumulativeHourWeights);

        foreach ($this->cumulativeHourWeights as $hour => $cumulative) {
            if ($target < $cumulative) {
                return $hour;
            }
        }

        return 23;
    }

    private function buildDayWeights(): void
    {
        for ($day = 0; $day < self::HISTORY_DAYS; $day++) {
            $timestamp = $this->startOfHistory + $day * self::SECONDS_PER_DAY;
            $growth = self::FIRST_DAY_GROWTH_SHARE + (1 - self::FIRST_DAY_GROWTH_SHARE) * ($day / (self::HISTORY_DAYS - 1));
            $weight = $growth * self::MONTH_SEASONALITY[(int) date('n', $timestamp)] * self::WEEKDAY_FACTORS[(int) date('w', $timestamp)];
            $this->totalDayWeight += $weight;
            $this->cumulativeDayWeights[] = $this->totalDayWeight;
        }
    }

    private function buildHourWeights(): void
    {
        $running = 0;

        foreach (self::HOUR_WEIGHTS as $hour => $weight) {
            $running += $weight;
            $this->cumulativeHourWeights[$hour] = $running;
        }
    }
}
