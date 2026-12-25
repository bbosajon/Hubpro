<?php

namespace App\Services\New\Ledger;

use Alimrun\Ledger\Enums\AccountType;
use Alimrun\Ledger\Enums\JournalOrigin;
use Alimrun\Ledger\Support\Table;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Models\LedgerJournalFigure;
use App\Services\BaseService;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LedgerJournalFigureService extends BaseService
{
    use ComparablePeriodTrait;

    private const SYNC_CHUNK = 5000;

    private const GAP_SCAN_RANGE = 50000;

    private const READ_SYNC_LIMIT = 20000;

    private const SOURCE_CHUNK = 2000;

    private const NON_TRADING_ORIGINS = [JournalOrigin::Closing->value, JournalOrigin::Opening->value];

    private const ACTIVE_DATE_INDEX = 'ledger_journal_figures_active_date_index';

    private const VENDOR_LINE_INDEX = 'ledger_journal_figures_vendor_line_index';

    private const EARNING_FLAGS_INDEX = 'ledger_journal_figures_earning_flags_index';

    private bool $figureTableExists = false;

    public function __construct(LedgerJournalFigure $ledgerJournalFigure)
    {
        parent::__construct($ledgerJournalFigure);
    }

    public function isCaughtUp(): bool
    {
        $this->syncNewJournals(limit: self::READ_SYNC_LIMIT);

        if (DB::table(Table::name('journals'))->where('id', '>', $this->lastSyncedJournalId())->exists()) {
            return false;
        }

        return DB::table(Table::name('journals'))->count() === $this->query()->count();
    }

    public function syncNewJournals(?int $limit = null): int
    {
        $synced = 0;

        while ($limit === null || $synced < $limit) {
            $journalIds = DB::table(Table::name('journals'))
                ->where('id', '>', $this->lastSyncedJournalId())
                ->orderBy('id')
                ->limit(self::SYNC_CHUNK)
                ->pluck('id')
                ->all();

            if ($journalIds === []) {
                break;
            }

            $synced += $this->syncJournals(journalIds: $journalIds);
        }

        return $synced;
    }

    public function syncMissingJournals(): int
    {
        $lastJournalId = (int) DB::table(Table::name('journals'))->max('id');
        $synced = 0;

        for ($rangeStart = 1; $rangeStart <= $lastJournalId; $rangeStart += self::GAP_SCAN_RANGE) {
            $missingIds = DB::table(Table::name('journals').' AS journals')
                ->leftJoin($this->model->getTable().' AS figures', 'figures.journal_id', '=', 'journals.id')
                ->whereBetween('journals.id', [$rangeStart, $rangeStart + self::GAP_SCAN_RANGE - 1])
                ->whereNull('figures.journal_id')
                ->pluck('journals.id')
                ->all();

            foreach (array_chunk($missingIds, self::SYNC_CHUNK) as $journalIds) {
                $synced += $this->syncJournals(journalIds: $journalIds);
            }
        }

        return $synced;
    }

    public function syncJournals(array $journalIds): int
    {
        if ($journalIds === [] || ! $this->isFigureTableAvailable()) {
            return 0;
        }

        $reversedIds = DB::table(Table::name('journals'))->whereIn('id', $journalIds)->whereNotNull('reversal_of_id')->pluck('reversal_of_id')->all();
        $affectedIds = array_values(array_unique(array_map('intval', [...$journalIds, ...$reversedIds])));

        DB::transaction(function () use ($affectedIds): void {
            $this->upsertFigures(journalIds: $affectedIds);
            $this->refreshRepeatedMoney(journalIds: $affectedIds);
        });

        return count($journalIds);
    }

    private function isFigureTableAvailable(): bool
    {
        return $this->figureTableExists = $this->figureTableExists || Schema::hasTable($this->model->getTable());
    }

    public function getJournalTotalsByEvent(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, bool $moneyMovementsOnly = false): array
    {
        return $this->activeQuery(from: $from, to: $to, businessModule: $businessModule)
            ->when($moneyMovementsOnly, fn (QueryBuilder $query) => $this->moneyMovementsOnly(query: $query))
            ->groupBy('event')
            ->selectRaw('event, COUNT(*) AS journals, COALESCE(SUM(amount), 0) AS amount')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->event => ['journals' => (int) $row->journals, 'amount' => (float) $row->amount]])
            ->all();
    }

    public function getJournalTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, array $events = [], bool $moneyMovementsOnly = false): array
    {
        return $this->activeQuery(from: $from, to: $to, businessModule: $businessModule)
            ->when($events !== [], fn (QueryBuilder $query) => $query->whereIn('event', $events))
            ->when($moneyMovementsOnly, fn (QueryBuilder $query) => $this->moneyMovementsOnly(query: $query))
            ->groupBy('bucket')
            ->selectRaw($this->intervalBucketExpression(interval: $interval, column: 'occurred_at').' AS bucket, COUNT(*) AS transactions, COALESCE(SUM(amount), 0) AS amount')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->bucket => ['transactions' => (int) $row->transactions, 'amount' => (float) $row->amount]])
            ->all();
    }

    /** @return array{ids: array<int, int>, total: int} */
    public function getJournalPage(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, array $events, int|string $dataLimit, ?int $page = null): array
    {
        $journals = $this->activeQuery(from: $from, to: $to, businessModule: $businessModule)
            ->when($events !== [], fn (QueryBuilder $query) => $query->whereIn('event', $events));

        return [
            'ids' => (clone $journals)
                ->orderByDesc('occurred_at')
                ->orderByDesc('journal_id')
                ->forPage($page ?? Paginator::resolveCurrentPage(), (int) $dataLimit)
                ->pluck('journal_id')
                ->map(fn (mixed $journalId): int => (int) $journalId)
                ->all(),
            'total' => (clone $journals)->count(),
        ];
    }

    public function getEarningJournalList(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, string $scope, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null): LengthAwarePaginator
    {
        $vendorEvents = LedgerEvent::vendorEarningEvents();

        return $this->earningQuery(from: $from, to: $to, businessModule: $businessModule, scope: $scope)
            ->selectRaw('journal_id AS id, number, event, source_type, source_id, occurred_at, segment, admin_amount')
            ->selectRaw('CASE WHEN event IN ('.$this->placeholders(values: $vendorEvents).') THEN vendor_line_amount ELSE 0 END AS vendor_amount', $vendorEvents)
            ->orderByDesc('occurred_at')
            ->orderByDesc('journal_id')
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function getVendorEarningTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): array
    {
        $byOrder = [];
        $other = 0.0;

        $this->earningQuery(from: $from, to: $to, businessModule: $businessModule, scope: LedgerReportService::EARNING_SCOPE_VENDOR)
            ->groupBy('source_type', 'source_id')
            ->selectRaw('source_type, source_id, SUM(vendor_line_amount) AS vendor_amount')
            ->get()
            ->each(function (object $row) use (&$byOrder, &$other): void {
                if ($row->source_type === 'order') {
                    $byOrder[(int) $row->source_id] = ($byOrder[(int) $row->source_id] ?? 0.0) + (float) $row->vendor_amount;
                } else {
                    $other += (float) $row->vendor_amount;
                }
            });

        return ['total' => array_sum($byOrder) + $other, 'by_order' => $byOrder, 'other' => $other];
    }

    /** @return array{total: float, order_total: float} */
    public function getVendorEarningSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): array
    {
        $row = $this->earningQuery(from: $from, to: $to, businessModule: $businessModule, scope: LedgerReportService::EARNING_SCOPE_VENDOR)
            ->selectRaw("COALESCE(SUM(vendor_line_amount), 0) AS total, COALESCE(SUM(CASE WHEN source_type = 'order' THEN vendor_line_amount ELSE 0 END), 0) AS order_total")
            ->first();

        return ['total' => (float) $row->total, 'order_total' => (float) $row->order_total];
    }

    public function getVendorEarningTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null): array
    {
        return $this->activeQuery(from: $from, to: $to, businessModule: $businessModule)
            ->forceIndex(self::VENDOR_LINE_INDEX)
            ->where('has_vendor_line', true)
            ->whereIn('event', LedgerEvent::vendorEarningEvents())
            ->groupBy('bucket')
            ->selectRaw($this->intervalBucketExpression(interval: $interval, column: 'occurred_at').' AS bucket, COALESCE(SUM(vendor_line_amount), 0) AS amount')
            ->pluck('amount', 'bucket')
            ->map(fn (mixed $amount): float => (float) $amount)
            ->all();
    }

    private function activeQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule): QueryBuilder
    {
        return $this->query()->toBase()
            ->forceIndex(self::ACTIVE_DATE_INDEX)
            ->where('is_active', true)
            ->whereBetween('occurred_at', [$from, $to])
            ->where('origin', '!=', JournalOrigin::Closing->value)
            ->when($businessModule !== null, fn (QueryBuilder $query) => $query->where('segment', $businessModule));
    }

    private function earningQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, string $scope): QueryBuilder
    {
        $vendorEvents = LedgerEvent::vendorEarningEvents();
        $vendorLine = fn (QueryBuilder $query) => $query->where('has_vendor_line', true)->whereIn('event', $vendorEvents);

        return $this->activeQuery(from: $from, to: $to, businessModule: $businessModule)
            ->forceIndex($scope === LedgerReportService::EARNING_SCOPE_VENDOR ? self::VENDOR_LINE_INDEX : self::EARNING_FLAGS_INDEX)
            ->whereNotIn('origin', self::NON_TRADING_ORIGINS)
            ->when($scope === LedgerReportService::EARNING_SCOPE_ADMIN, fn (QueryBuilder $query) => $query->where('has_revenue_line', true))
            ->when($scope === LedgerReportService::EARNING_SCOPE_VENDOR, $vendorLine)
            ->when($scope === LedgerReportService::EARNING_SCOPE_ALL, fn (QueryBuilder $query) => $query->where(fn (QueryBuilder $earning) => $earning->where('has_revenue_line', true)->orWhere($vendorLine)));
    }

    private function moneyMovementsOnly(QueryBuilder $query): QueryBuilder
    {
        return $query->whereNotIn('event', LedgerEvent::WITHOUT_MONEY_MOVEMENT)->where('repeats_money', false);
    }

    private function lastSyncedJournalId(): int
    {
        return (int) $this->query()->max('journal_id');
    }

    private function upsertFigures(array $journalIds): void
    {
        $figures = $this->model->getTable();
        $journals = Table::name('journals');
        $columns = ['number', 'occurred_at', 'segment', 'event', 'origin', 'source_type', 'source_id', 'is_active', 'has_revenue_line', 'has_vendor_line', 'amount', 'admin_amount', 'vendor_line_amount'];
        $revenue = AccountType::Revenue->value;
        $vendorLine = 'accounts.code = ? AND entries.party_type = ?';

        DB::statement(
            "INSERT INTO {$figures} (journal_id, ".implode(', ', $columns).')
            SELECT journals.id, journals.number, journals.occurred_at, journals.segment, journals.event, journals.origin, journals.source_type, journals.source_id,
                CASE WHEN journals.reversal_of_id IS NULL AND NOT EXISTS (SELECT 1 FROM '.$journals.' AS reversals WHERE reversals.reversal_of_id = journals.id) THEN 1 ELSE 0 END,
                MAX(CASE WHEN accounts.type = ? THEN 1 ELSE 0 END),
                MAX(CASE WHEN '.$vendorLine.' THEN 1 ELSE 0 END),
                GREATEST(MAX(entries.debit), MAX(entries.credit)),
                COALESCE(SUM(CASE WHEN accounts.type = ? THEN entries.credit - entries.debit ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN '.$vendorLine.' THEN entries.credit - entries.debit ELSE 0 END), 0)
            FROM '.$journals.' AS journals
            JOIN '.Table::name('entries').' AS entries ON entries.journal_id = journals.id
            JOIN '.Table::name('accounts').' AS accounts ON accounts.id = entries.account_id
            WHERE journals.id IN ('.$this->placeholders(values: $journalIds).')
            GROUP BY journals.id, journals.number, journals.occurred_at, journals.segment, journals.event, journals.origin, journals.source_type, journals.source_id, journals.reversal_of_id
            ON DUPLICATE KEY UPDATE '.implode(', ', array_map(fn (string $column): string => "{$column} = VALUES({$column})", $columns)),
            [$revenue, LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::PARTY_SELLER, $revenue, LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::PARTY_SELLER, ...$journalIds],
        );
    }

    private function refreshRepeatedMoney(array $journalIds): void
    {
        $figures = $this->model->getTable();
        $repeatedEventCases = implode(' ', array_map(fn (): string => 'WHEN ? THEN ?', LedgerEvent::REPEATS_MONEY_OF));
        $repeatedEventBindings = array_merge(...array_map(fn (string $repeating, string $original): array => [$repeating, $original], array_keys(LedgerEvent::REPEATS_MONEY_OF), LedgerEvent::REPEATS_MONEY_OF));
        $originalEvents = array_values(array_unique(LedgerEvent::REPEATS_MONEY_OF));

        $sources = $this->query()->toBase()
            ->whereIn('journal_id', $journalIds)
            ->whereNotNull('source_type')
            ->whereNotNull('source_id')
            ->distinct()
            ->get(['source_type', 'source_id'])
            ->groupBy('source_type');

        foreach ($sources as $sourceType => $sourceRows) {
            foreach (array_chunk($sourceRows->pluck('source_id')->all(), self::SOURCE_CHUNK) as $sourceIds) {
                $sourcePlaceholders = $this->placeholders(values: $sourceIds);

                DB::statement(
                    "UPDATE {$figures} AS figures
                    LEFT JOIN (
                        SELECT DISTINCT source_type, source_id, event FROM {$figures}
                        WHERE is_active = 1 AND source_type = ? AND source_id IN ({$sourcePlaceholders}) AND event IN (".$this->placeholders(values: $originalEvents).")
                    ) AS originals ON originals.source_type = figures.source_type AND originals.source_id = figures.source_id
                        AND originals.event = CASE figures.event {$repeatedEventCases} END
                    SET figures.repeats_money = CASE WHEN originals.event IS NULL THEN 0 ELSE 1 END
                    WHERE figures.source_type = ? AND figures.source_id IN ({$sourcePlaceholders})",
                    [$sourceType, ...$sourceIds, ...$originalEvents, ...$repeatedEventBindings, $sourceType, ...$sourceIds],
                );
            }
        }
    }

    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
