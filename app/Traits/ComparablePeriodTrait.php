<?php

namespace App\Traits;

use App\Enums\AnalyticsPeriod;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

trait ComparablePeriodTrait
{
    public function resolveComparablePeriod(string $period, ?string $from = null, ?string $to = null): array
    {
        $now = Carbon::now();

        [$start, $end] = match ($period) {
            AnalyticsPeriod::TODAY => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            AnalyticsPeriod::LAST_7_DAYS => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
            AnalyticsPeriod::THIS_MONTH => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
            AnalyticsPeriod::THIS_YEAR => [$now->copy()->startOfYear(), $now->copy()->endOfDay()],
            AnalyticsPeriod::CUSTOM => [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()],
            default => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()],
        };

        [$previousStart, $previousEnd] = match ($period) {
            AnalyticsPeriod::THIS_MONTH => [$start->copy()->subMonthNoOverflow(), $end->copy()->subMonthNoOverflow()],
            AnalyticsPeriod::THIS_YEAR => [$start->copy()->subYearNoOverflow(), $end->copy()->subYearNoOverflow()],
            default => $this->daysJustBefore(start: $start, end: $end),
        };

        return ['start' => $start, 'end' => $end, 'previous_start' => $previousStart, 'previous_end' => $previousEnd];
    }

    private function daysJustBefore(Carbon $start, Carbon $end): array
    {
        $lengthInDays = (int) $start->diffInDays($end->copy()->addSecond());
        $previousEnd = $start->copy()->subSecond();

        return [$previousEnd->copy()->subDays(max($lengthInDays, 1) - 1)->startOfDay(), $previousEnd];
    }

    public function availableIntervals(Carbon $start, Carbon $end): array
    {
        $firstDay = $start->copy()->startOfDay();
        $days = (int) $firstDay->diffInDays($end->copy()->startOfDay()) + 1;
        $spansMoreThanOneYear = $end->greaterThanOrEqualTo($firstDay->copy()->addYear());

        return match (true) {
            $days <= 1 => [AnalyticsPeriod::INTERVAL_HOURLY],
            $days <= 7 => [AnalyticsPeriod::INTERVAL_DAILY],
            $days <= 30 => [AnalyticsPeriod::INTERVAL_DAILY, AnalyticsPeriod::INTERVAL_WEEKLY],
            $spansMoreThanOneYear => [AnalyticsPeriod::INTERVAL_YEARLY],
            default => [AnalyticsPeriod::INTERVAL_WEEKLY, AnalyticsPeriod::INTERVAL_MONTHLY],
        };
    }

    public function resolveInterval(Carbon $start, Carbon $end, ?string $requested): string
    {
        $intervals = $this->availableIntervals(start: $start, end: $end);

        return in_array($requested, $intervals, true) ? $requested : $intervals[0];
    }

    public function intervalBuckets(Carbon $start, Carbon $end, string $interval): array
    {
        $buckets = [];
        $spansYears = $start->year !== $end->year;
        $sameDay = $start->isSameDay($end);
        $cursor = match ($interval) {
            AnalyticsPeriod::INTERVAL_YEARLY => $start->copy()->startOfYear(),
            AnalyticsPeriod::INTERVAL_HOURLY => $start->copy()->startOfHour(),
            AnalyticsPeriod::INTERVAL_MONTHLY => $start->copy()->startOfMonth(),
            AnalyticsPeriod::INTERVAL_WEEKLY => $start->copy()->startOfWeek(weekStartsAt: Carbon::MONDAY),
            default => $start->copy()->startOfDay(),
        };

        while ($cursor->lte($end)) {
            $buckets[$this->intervalKey(date: $cursor, interval: $interval)] = match ($interval) {
                AnalyticsPeriod::INTERVAL_YEARLY => $cursor->format('Y'),
                AnalyticsPeriod::INTERVAL_HOURLY => $cursor->format($sameDay ? 'H:00' : 'd M H:00'),
                AnalyticsPeriod::INTERVAL_MONTHLY => $cursor->format($spansYears ? 'M Y' : 'M'),
                AnalyticsPeriod::INTERVAL_WEEKLY => $this->weekRangeLabel(weekStart: $cursor, periodStart: $start, periodEnd: $end),
                default => $cursor->format('d M'),
            };

            match ($interval) {
                AnalyticsPeriod::INTERVAL_YEARLY => $cursor->addYear(),
                AnalyticsPeriod::INTERVAL_HOURLY => $cursor->addHour(),
                AnalyticsPeriod::INTERVAL_MONTHLY => $cursor->addMonth(),
                AnalyticsPeriod::INTERVAL_WEEKLY => $cursor->addWeek(),
                default => $cursor->addDay(),
            };
        }

        return $buckets;
    }

    private function weekRangeLabel(Carbon $weekStart, Carbon $periodStart, Carbon $periodEnd): string
    {
        $from = $weekStart->copy()->max($periodStart->copy()->startOfDay());
        $to = $weekStart->copy()->addDays(6)->min($periodEnd->copy()->startOfDay());

        return match (true) {
            $from->isSameDay($to) => $from->format('d M'),
            $from->isSameMonth($to) => $from->format('d').'–'.$to->format('d M'),
            default => $from->format('d M').' – '.$to->format('d M'),
        };
    }

    public function intervalKey(Carbon $date, string $interval): string
    {
        return match ($interval) {
            AnalyticsPeriod::INTERVAL_YEARLY => $date->format('Y'),
            AnalyticsPeriod::INTERVAL_HOURLY => $date->format('Y-m-d H'),
            AnalyticsPeriod::INTERVAL_MONTHLY => $date->format('Y-m'),
            AnalyticsPeriod::INTERVAL_WEEKLY => $date->copy()->startOfWeek(weekStartsAt: Carbon::MONDAY)->format('Y-m-d'),
            default => $date->format('Y-m-d'),
        };
    }

    public function intervalBucketExpression(string $interval, string $column): string
    {
        return match ($interval) {
            AnalyticsPeriod::INTERVAL_YEARLY => "DATE_FORMAT({$column}, '%Y')",
            AnalyticsPeriod::INTERVAL_HOURLY => "DATE_FORMAT({$column}, '%Y-%m-%d %H')",
            AnalyticsPeriod::INTERVAL_MONTHLY => "DATE_FORMAT({$column}, '%Y-%m')",
            AnalyticsPeriod::INTERVAL_WEEKLY => "DATE_FORMAT(DATE_SUB({$column}, INTERVAL WEEKDAY({$column}) DAY), '%Y-%m-%d')",
            default => "DATE_FORMAT({$column}, '%Y-%m-%d')",
        };
    }

    public function countByInterval(Builder $query, string $column, string $interval): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: $column);

        return $query->selectRaw("{$bucket} AS bucket, COUNT(*) AS total")
            ->groupBy('bucket')
            ->toBase()
            ->pluck('total', 'bucket')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    public function comparableWindows(CarbonInterface $from, CarbonInterface $to, CarbonInterface $previousFrom, CarbonInterface $previousTo): array
    {
        return [AnalyticsPeriod::WINDOW_CURRENT => [$from, $to], AnalyticsPeriod::WINDOW_PREVIOUS => [$previousFrom, $previousTo]];
    }

    public function whereWithinAnyWindow(Builder $query, string $column, array $windows): Builder
    {
        return $query->where(function (Builder $within) use ($column, $windows): void {
            foreach ($windows as [$from, $to]) {
                $within->orWhereBetween($column, [$from, $to]);
            }
        });
    }

    public function selectWindowFlags(Builder $query, string $column, array $windows): Builder
    {
        foreach ($windows as $window => [$from, $to]) {
            $query->selectRaw("{$column} BETWEEN ? AND ? AS ".$this->windowFlagAlias(window: $window), [$from, $to]);
        }

        return $query;
    }

    public function splitRowsByWindow(Collection $rows, array $windows): array
    {
        $flags = array_map(fn (string $window): string => $this->windowFlagAlias(window: $window), array_combine(array_keys($windows), array_keys($windows)));
        $split = array_map(fn (string $flag): Collection => $rows->filter(fn (Model $row): bool => (bool) $row->getAttribute($flag))->values(), $flags);

        $rows->each(function (Model $row) use ($flags): void {
            foreach ($flags as $flag) {
                $row->offsetUnset($flag);
            }
        });

        return $split;
    }

    private function windowFlagAlias(string $window): string
    {
        return 'in_'.$window.'_window';
    }

    public function growthPercent(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.000001) {
            return abs($current) < 0.000001 ? 0.0 : null;
        }

        return round(($current - $previous) / abs($previous) * 100, 1);
    }
}
