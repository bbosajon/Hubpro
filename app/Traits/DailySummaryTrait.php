<?php

namespace App\Traits;

use App\Services\Cache\AppCache;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait DailySummaryTrait
{
    public const BUCKET_MONTH = 'month';

    public const BUCKET_DAY = 'day';

    public const BUCKET_DAY_OF_WEEK = 'day_of_week';

    public const MIDNIGHT_GRACE_MINUTES = 10;

    private const DAY_FORMAT = 'Y-m-d';

    private const EARLIEST_SUMMARY_DAY = '2000-01-01';

    private const DATE_TIME_FORMAT = 'Y-m-d H:i:s';

    private const DAY_MARKER_SCOPE = ['business_module' => '', 'seller_is' => ''];

    private const REFRESH_CHUNK_DAYS = 31;

    private const INSERT_CHUNK_ROWS = 500;

    private const REFRESH_ATTEMPTS = 3;

    private const FILL_LOCK_SECONDS = 120;

    private const FILL_LOCK_PREFIX = 'daily-summary-fill:';

    private static array $daysAwaitingRefresh = [];

    private bool $summaryTableExists = false;

    abstract protected function getSourceRowsBetween(string $fromDay, string $untilDay): array;

    abstract protected function dayMarkerRow(): array;

    protected function dayMarkerScope(): array
    {
        return self::DAY_MARKER_SCOPE;
    }

    public static function getPastDays(array $days): array
    {
        $today = Carbon::today()->format(self::DAY_FORMAT);
        $pastDays = [];

        foreach ($days as $day) {
            $formattedDay = $day === null || $day === '' ? null : Carbon::parse($day)->format(self::DAY_FORMAT);

            if ($formattedDay !== null && $formattedDay < $today) {
                $pastDays[$formattedDay] = $formattedDay;
            }
        }

        ksort($pastDays);

        return array_values($pastDays);
    }

    public function refreshDays(array $days): int
    {
        $writtenRows = 0;

        foreach ($this->groupConsecutiveDays(days: self::getPastDays(days: $days)) as [$fromDay, $untilDay]) {
            $writtenRows += $this->refreshPeriod(fromDay: $fromDay, untilDay: $untilDay);
        }

        return $writtenRows;
    }

    public function refreshDaysAfterCommit(array $days): void
    {
        $pastDays = self::getPastDays(days: $days);

        if ($pastDays === []) {
            return;
        }

        self::$daysAwaitingRefresh = [...self::$daysAwaitingRefresh, ...array_combine($pastDays, $pastDays)];

        DB::afterCommit(function (): void {
            $awaitingDays = array_values(self::$daysAwaitingRefresh);
            self::$daysAwaitingRefresh = [];

            if ($awaitingDays !== []) {
                rescue(fn (): int => $this->refreshDays(days: $awaitingDays));
            }
        });
    }

    public function refreshPeriod(string $fromDay, string $untilDay): int
    {
        if (! $this->isSummaryTableAvailable()) {
            return 0;
        }

        $chunkStart = Carbon::parse($fromDay)->startOfDay();
        $periodEnd = min(Carbon::parse($untilDay)->startOfDay(), Carbon::today());
        $writtenRows = 0;

        while ($chunkStart->lt($periodEnd)) {
            $chunkEnd = min($chunkStart->copy()->addDays(self::REFRESH_CHUNK_DAYS), $periodEnd);
            $writtenRows += $this->replaceSummaryRows(fromDay: $chunkStart->format(self::DAY_FORMAT), untilDay: $chunkEnd->format(self::DAY_FORMAT));
            $chunkStart = $chunkEnd;
        }

        return $writtenRows;
    }

    protected function sumPeriodAmounts(
        QueryBuilder $summaryQuery,
        string $summaryAmountColumn,
        QueryBuilder $sourceQuery,
        string $sourceAmountColumn,
        string $sourceCreatedAtColumn,
        string|CarbonInterface $from,
        string|CarbonInterface $until,
        string $bucket,
    ): Collection {
        $summaryBucket = $this->bucketExpression(bucket: $bucket, column: 'summary_date');
        $sourceBucket = $this->bucketExpression(bucket: $bucket, column: $sourceCreatedAtColumn);

        if ($summaryBucket === null || $sourceBucket === null || Carbon::parse($from)->gte(Carbon::parse($until))) {
            return collect();
        }

        $period = $this->splitPeriod(from: $from, until: $until);
        $parts = [];

        if ($period['summary_days'] !== null) {
            [$fromDay, $untilDay] = $period['summary_days'];
            $unsummarisedDays = $this->fillMissingDays(fromDay: $fromDay, untilDay: $untilDay);
            $period['source_ranges'] = [...$period['source_ranges'], ...$this->getDayRanges(days: $unsummarisedDays)];
            $parts[] = $summaryQuery
                ->selectRaw("{$summaryBucket} AS bucket, SUM({$summaryAmountColumn}) AS amount")
                ->where('summary_date', '>=', $fromDay)
                ->where('summary_date', '<', $untilDay)
                ->when($unsummarisedDays !== [], fn (QueryBuilder $query) => $query->whereNotIn('summary_date', $unsummarisedDays))
                ->groupBy('bucket');
        }

        if ($period['source_ranges'] !== []) {
            $parts[] = $sourceQuery
                ->selectRaw("{$sourceBucket} AS bucket, SUM({$sourceAmountColumn}) AS amount")
                ->where(function (QueryBuilder $ranges) use ($period, $sourceCreatedAtColumn): void {
                    foreach ($period['source_ranges'] as [$rangeStart, $rangeEnd]) {
                        $ranges->orWhere(fn (QueryBuilder $range) => $range->where($sourceCreatedAtColumn, '>=', $rangeStart)->where($sourceCreatedAtColumn, '<', $rangeEnd));
                    }
                })
                ->groupBy('bucket');
        }

        $periodAmounts = array_shift($parts);

        foreach ($parts as $part) {
            $periodAmounts->unionAll($part);
        }

        return DB::query()
            ->fromSub($periodAmounts, 'period_amounts')
            ->selectRaw("bucket AS {$bucket}, SUM(amount) AS sums")
            ->groupBy('bucket')
            ->get()
            ->map(fn (object $row): array => (array) $row);
    }

    protected function sumPeriodFigures(
        QueryBuilder $summaryQuery,
        QueryBuilder $sourceQuery,
        string $sourceCreatedAtColumn,
        CarbonInterface $from,
        CarbonInterface $to,
        array $groups,
        array $sums,
        bool $canReadSummary = true,
    ): array {
        $periodStart = Carbon::parse($from)->microsecond === 0 ? Carbon::parse($from) : Carbon::parse($from)->startOfSecond()->addSecond();
        $periodUntil = Carbon::parse($to)->startOfSecond()->addSecond();

        if ($periodStart->gte($periodUntil)) {
            return [];
        }

        $period = $canReadSummary
            ? $this->splitPeriod(from: $periodStart, until: $periodUntil)
            : ['summary_days' => null, 'source_ranges' => [[$periodStart->format(self::DATE_TIME_FORMAT), $periodUntil->format(self::DATE_TIME_FORMAT)]]];
        $parts = [];

        if ($period['summary_days'] !== null) {
            [$fromDay, $untilDay] = $period['summary_days'];
            $unsummarisedDays = $this->fillMissingDays(fromDay: $fromDay, untilDay: $untilDay);
            $period['source_ranges'] = [...$period['source_ranges'], ...$this->getDayRanges(days: $unsummarisedDays)];
            $parts[] = $this->figureColumns(query: $summaryQuery, groups: $groups, sums: $sums, side: 'summary')
                ->where('summary_date', '>=', $fromDay)
                ->where('summary_date', '<', $untilDay)
                ->when($unsummarisedDays !== [], fn (QueryBuilder $query) => $query->whereNotIn('summary_date', $unsummarisedDays));
        }

        if ($period['source_ranges'] !== []) {
            $parts[] = $this->figureColumns(query: $sourceQuery, groups: $groups, sums: $sums, side: 'source')
                ->where(function (QueryBuilder $ranges) use ($period, $sourceCreatedAtColumn): void {
                    foreach ($period['source_ranges'] as [$rangeStart, $rangeEnd]) {
                        $ranges->orWhere(fn (QueryBuilder $range) => $range->where($sourceCreatedAtColumn, '>=', $rangeStart)->where($sourceCreatedAtColumn, '<', $rangeEnd));
                    }
                });
        }

        $periodFigures = array_shift($parts);

        foreach ($parts as $part) {
            $periodFigures->unionAll($part);
        }

        return DB::query()
            ->fromSub($periodFigures, 'period_figures')
            ->selectRaw(implode(', ', [
                ...array_map(fn (string $alias): string => "`{$alias}`", array_keys($groups)),
                ...array_map(fn (string $alias, array $expressions): string => ($expressions['outer'] ?? 'SUM')."(`{$alias}`) AS `{$alias}`", array_keys($sums), $sums),
            ]))
            ->when($groups !== [], fn (QueryBuilder $query) => $query->groupBy(array_keys($groups)))
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    protected function sumAllTimeFigure(
        QueryBuilder $summaryQuery,
        string $summaryFigure,
        QueryBuilder $sourceQuery,
        string $sourceFigure,
        string $sourceCreatedAtColumn,
        ?string $groupColumn = null,
    ): array {
        $summarisedRanges = $this->getDayRanges(days: $this->getSummarisedDaysBefore(untilDay: $this->getFirstLiveDay()->format(self::DAY_FORMAT)));
        $groupExpression = $groupColumn ?? "''";
        $parts = [];

        if ($summarisedRanges !== []) {
            $parts[] = $summaryQuery
                ->selectRaw("{$groupExpression} AS figure_group, SUM({$summaryFigure}) AS figure")
                ->where(function (QueryBuilder $ranges) use ($summarisedRanges): void {
                    foreach ($summarisedRanges as [$rangeStart, $rangeEnd]) {
                        $ranges->orWhere(fn (QueryBuilder $range) => $range->where('summary_date', '>=', substr($rangeStart, 0, 10))->where('summary_date', '<', substr($rangeEnd, 0, 10)));
                    }
                })
                ->groupBy('figure_group');
        }

        $parts[] = $sourceQuery
            ->selectRaw("{$groupExpression} AS figure_group, {$sourceFigure} AS figure")
            ->when($summarisedRanges !== [], fn (QueryBuilder $query) => $query->where(function (QueryBuilder $unsummarised) use ($summarisedRanges, $sourceCreatedAtColumn): void {
                $unsummarised->whereNull($sourceCreatedAtColumn)->orWhere(function (QueryBuilder $outsideRanges) use ($summarisedRanges, $sourceCreatedAtColumn): void {
                    foreach ($summarisedRanges as [$rangeStart, $rangeEnd]) {
                        $outsideRanges->where(fn (QueryBuilder $outside) => $outside->where($sourceCreatedAtColumn, '<', $rangeStart)->orWhere($sourceCreatedAtColumn, '>=', $rangeEnd));
                    }
                });
            }))
            ->groupBy('figure_group');

        $allTimeFigures = array_shift($parts);

        foreach ($parts as $part) {
            $allTimeFigures->unionAll($part);
        }

        return DB::query()
            ->fromSub($allTimeFigures, 'all_time_figures')
            ->selectRaw('figure_group, SUM(figure) AS figure')
            ->groupBy('figure_group')
            ->pluck('figure', 'figure_group')
            ->map(fn (mixed $figure): int => (int) $figure)
            ->all();
    }

    protected function isSummaryTableAvailable(): bool
    {
        return $this->summaryTableExists = $this->summaryTableExists || Schema::hasTable($this->model->getTable());
    }

    private function getSummarisedDaysBefore(string $untilDay): array
    {
        return $this->query()
            ->toBase()
            ->where($this->dayMarkerScope())
            ->where('summary_date', '<', $untilDay)
            ->orderBy('summary_date')
            ->pluck('summary_date')
            ->map(fn (mixed $day): string => Carbon::parse($day)->format(self::DAY_FORMAT))
            ->all();
    }

    private function figureColumns(QueryBuilder $query, array $groups, array $sums, string $side): QueryBuilder
    {
        return $query
            ->selectRaw(implode(', ', [
                ...array_map(fn (string $alias, array $expressions): string => "{$expressions[$side]} AS `{$alias}`", array_keys($groups), $groups),
                ...array_map(fn (string $alias, array $expressions): string => "{$expressions[$side]} AS `{$alias}`", array_keys($sums), $sums),
            ]))
            ->when($groups !== [], fn (QueryBuilder $grouped) => $grouped->groupBy(array_keys($groups)));
    }

    private function fillMissingDays(string $fromDay, string $untilDay): array
    {
        $missingDays = $this->getUnsummarisedDays(fromDay: $fromDay, untilDay: $untilDay);

        if ($missingDays === []) {
            return [];
        }

        rescue(fn (): mixed => AppCache::lock(
            key: self::FILL_LOCK_PREFIX.$this->model->getTable().':'.$fromDay.':'.$untilDay,
            seconds: self::FILL_LOCK_SECONDS,
            callback: fn (): int => $this->refreshDays(days: $missingDays),
        ));

        return $this->getUnsummarisedDays(fromDay: $fromDay, untilDay: $untilDay);
    }

    private function getUnsummarisedDays(string $fromDay, string $untilDay): array
    {
        $summarisedDays = $this->query()
            ->toBase()
            ->where($this->dayMarkerScope())
            ->where('summary_date', '>=', $fromDay)
            ->where('summary_date', '<', $untilDay)
            ->pluck('summary_date')
            ->map(fn (mixed $day): string => Carbon::parse($day)->format(self::DAY_FORMAT))
            ->all();

        return array_values(array_diff($this->getDaysBetween(fromDay: $fromDay, untilDay: $untilDay), $summarisedDays));
    }

    private function replaceSummaryRows(string $fromDay, string $untilDay): int
    {
        return DB::transaction(function () use ($fromDay, $untilDay): int {
            $this->query()->where('summary_date', '>=', $fromDay)->where('summary_date', '<', $untilDay)->delete();

            $stampedAt = Carbon::now()->format(self::DATE_TIME_FORMAT);
            $dayMarkers = array_map(fn (string $day): array => ['summary_date' => $day, ...$this->dayMarkerRow(), ...$this->dayMarkerScope()], $this->getDaysBetween(fromDay: $fromDay, untilDay: $untilDay));
            $rows = array_map(
                fn (array $row): array => [...$row, 'created_at' => $stampedAt, 'updated_at' => $stampedAt],
                [...$this->getSourceRowsBetween(fromDay: $fromDay, untilDay: $untilDay), ...$dayMarkers],
            );

            foreach (array_chunk($rows, self::INSERT_CHUNK_ROWS) as $chunk) {
                $this->query()->insert($chunk);
            }

            return count($rows);
        }, attempts: self::REFRESH_ATTEMPTS);
    }

    private function splitPeriod(string|CarbonInterface $from, string|CarbonInterface $until): array
    {
        $from = Carbon::parse($from);
        $until = Carbon::parse($until);
        $summaryStart = $from->copy()->startOfDay()->eq($from) ? $from->copy() : $from->copy()->startOfDay()->addDay();
        $summaryEnd = min($until->copy()->startOfDay(), $this->getFirstLiveDay());

        if ($summaryEnd->lte($summaryStart)) {
            return ['summary_days' => null, 'source_ranges' => [[$from->format(self::DATE_TIME_FORMAT), $until->format(self::DATE_TIME_FORMAT)]]];
        }

        $sourceRanges = array_filter(
            [[$from, $summaryStart], [$summaryEnd, $until]],
            fn (array $range): bool => $range[0]->lt($range[1]),
        );

        return [
            'summary_days' => [$summaryStart->format(self::DAY_FORMAT), $summaryEnd->format(self::DAY_FORMAT)],
            'source_ranges' => array_values(array_map(fn (array $range): array => [$range[0]->format(self::DATE_TIME_FORMAT), $range[1]->format(self::DATE_TIME_FORMAT)], $sourceRanges)),
        ];
    }

    private function getFirstLiveDay(): Carbon
    {
        $today = Carbon::today();

        return Carbon::now()->lt($today->copy()->addMinutes(self::MIDNIGHT_GRACE_MINUTES)) ? $today->subDay() : $today;
    }

    private function bucketExpression(string $bucket, string $column): ?string
    {
        return match ($bucket) {
            self::BUCKET_MONTH => "MONTH({$column})",
            self::BUCKET_DAY => "DAY({$column})",
            self::BUCKET_DAY_OF_WEEK => "DAYNAME({$column})",
            default => null,
        };
    }

    private function getDayRanges(array $days): array
    {
        return array_map(
            fn (array $period): array => [$period[0].' 00:00:00', $period[1].' 00:00:00'],
            $this->groupConsecutiveDays(days: $days),
        );
    }

    private function groupConsecutiveDays(array $days): array
    {
        $periods = [];

        foreach ($days as $day) {
            $nextDay = Carbon::parse($day)->addDay()->format(self::DAY_FORMAT);
            $lastIndex = array_key_last($periods);

            if ($lastIndex !== null && $periods[$lastIndex][1] === $day) {
                $periods[$lastIndex][1] = $nextDay;

                continue;
            }

            $periods[] = [$day, $nextDay];
        }

        return $periods;
    }

    private function getDaysBetween(string $fromDay, string $untilDay): array
    {
        $days = [];
        $day = Carbon::parse($fromDay)->startOfDay();
        $end = Carbon::parse($untilDay)->startOfDay();

        while ($day->lt($end)) {
            $days[] = $day->format(self::DAY_FORMAT);
            $day->addDay();
        }

        return $days;
    }
}
