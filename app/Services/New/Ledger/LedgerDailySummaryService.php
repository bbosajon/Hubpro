<?php

namespace App\Services\New\Ledger;

use Alimrun\Ledger\Enums\AccountType;
use Alimrun\Ledger\Enums\JournalOrigin;
use Alimrun\Ledger\Support\Table;
use App\Enums\AnalyticsPeriod;
use App\Models\LedgerDailySummary;
use App\Services\BaseService;
use App\Traits\ComparablePeriodTrait;
use App\Traits\DailySummaryTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LedgerDailySummaryService extends BaseService
{
    use ComparablePeriodTrait;
    use DailySummaryTrait;

    private const NON_TRADING_ORIGINS = [JournalOrigin::Closing->value, JournalOrigin::Opening->value];

    private const LEDGER_DAY_MARKER_SCOPE = ['business_module' => '', 'account_code' => ''];

    private const SOURCE_DATE_COLUMN = 'entries.occurred_at';

    private const NET_SUMS = ['net' => ['summary' => 'SUM(credit) - SUM(debit)', 'source' => 'SUM(entries.credit) - SUM(entries.debit)']];

    public function __construct(LedgerDailySummary $ledgerDailySummary)
    {
        parent::__construct($ledgerDailySummary);
    }

    public function getAccountTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): array
    {
        $totals = [AccountType::Revenue->value => [], AccountType::Expense->value => []];
        $profitAndLossTypes = [AccountType::Revenue->value, AccountType::Expense->value];

        $rows = $this->sumPeriodFigures(
            summaryQuery: $this->summaryQuery(businessModule: $businessModule)->whereIn('account_type', $profitAndLossTypes),
            sourceQuery: $this->sourceQuery(businessModule: $businessModule)->whereIn('accounts.type', $profitAndLossTypes),
            sourceCreatedAtColumn: self::SOURCE_DATE_COLUMN,
            from: $from,
            to: $to,
            groups: [
                'type' => ['summary' => 'account_type', 'source' => 'accounts.type'],
                'code' => ['summary' => 'account_code', 'source' => 'accounts.code'],
            ],
            sums: self::NET_SUMS,
        );

        foreach ($rows as $row) {
            $totals[$row['type']][(string) $row['code']] = $row['type'] === AccountType::Revenue->value ? (float) $row['net'] : -1 * (float) $row['net'];
        }

        return ['revenue' => $totals[AccountType::Revenue->value], 'expenses' => $totals[AccountType::Expense->value]];
    }

    public function getNetCreditsByAccountAndTag(CarbonInterface $from, CarbonInterface $to, array $accountCodes, ?string $businessModule = null): array
    {
        $totals = [];

        $rows = $this->sumPeriodFigures(
            summaryQuery: $this->summaryQuery(businessModule: $businessModule)->whereIn('account_code', $accountCodes),
            sourceQuery: $this->sourceQuery(businessModule: $businessModule)->whereIn('accounts.code', $accountCodes),
            sourceCreatedAtColumn: self::SOURCE_DATE_COLUMN,
            from: $from,
            to: $to,
            groups: [
                'account' => ['summary' => 'account_code', 'source' => 'accounts.code'],
                'tag' => ['summary' => "NULLIF(tag, '')", 'source' => 'entries.tag'],
            ],
            sums: self::NET_SUMS,
        );

        foreach ($rows as $row) {
            $totals[(string) $row['account']][(string) $row['tag']] = (float) $row['net'];
        }

        return $totals;
    }

    public function getIncomeTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null): array
    {
        $profitAndLossTypes = [AccountType::Revenue->value, AccountType::Expense->value];

        return (new Collection($this->sumPeriodFigures(
            summaryQuery: $this->summaryQuery(businessModule: $businessModule)->whereIn('account_type', $profitAndLossTypes),
            sourceQuery: $this->sourceQuery(businessModule: $businessModule)->whereIn('accounts.type', $profitAndLossTypes),
            sourceCreatedAtColumn: self::SOURCE_DATE_COLUMN,
            from: $from,
            to: $to,
            groups: [
                'bucket' => ['summary' => $this->intervalBucketExpression(interval: $interval, column: 'summary_date'), 'source' => $this->intervalBucketExpression(interval: $interval, column: self::SOURCE_DATE_COLUMN)],
                'type' => ['summary' => 'account_type', 'source' => 'accounts.type'],
            ],
            sums: self::NET_SUMS,
            canReadSummary: $interval !== AnalyticsPeriod::INTERVAL_HOURLY,
        )))
            ->groupBy('bucket')
            ->map(function (Collection $rows): array {
                $revenue = (float) ($rows->firstWhere('type', AccountType::Revenue->value)['net'] ?? 0);
                $expenses = -1 * (float) ($rows->firstWhere('type', AccountType::Expense->value)['net'] ?? 0);

                return ['revenue' => $revenue, 'expenses' => $expenses, 'profit' => $revenue - $expenses];
            })
            ->all();
    }

    public function forgetDays(array $days): int
    {
        $pastDays = self::getPastDays(days: $days);

        if ($pastDays === [] || ! $this->isSummaryTableAvailable()) {
            return 0;
        }

        return $this->query()->whereIn('summary_date', $pastDays)->delete();
    }

    public function getFirstSourceDay(): ?string
    {
        $firstOccurredAt = DB::table(Table::name('entries'))->where('occurred_at', '>=', self::EARLIEST_SUMMARY_DAY)->min('occurred_at');

        return $firstOccurredAt === null ? null : substr((string) $firstOccurredAt, 0, 10);
    }

    protected function getSourceRowsBetween(string $fromDay, string $untilDay): array
    {
        return DB::table(Table::name('entries').' AS entries')
            ->join(Table::name('accounts').' AS accounts', 'accounts.id', '=', 'entries.account_id')
            ->whereIn('entries.account_id', $this->accountIds())
            ->where('entries.occurred_at', '>=', $fromDay)
            ->where('entries.occurred_at', '<', $untilDay)
            ->groupByRaw("DATE(entries.occurred_at), COALESCE(entries.segment, ''), accounts.code, accounts.type, COALESCE(entries.tag, ''), entries.origin")
            ->selectRaw("DATE(entries.occurred_at) AS summary_date, COALESCE(entries.segment, '') AS business_module, accounts.code AS account_code, accounts.type AS account_type,
                COALESCE(entries.tag, '') AS tag, entries.origin AS origin, COUNT(*) AS entry_count, SUM(entries.debit) AS debit, SUM(entries.credit) AS credit")
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    protected function dayMarkerRow(): array
    {
        return ['account_type' => '', 'tag' => '', 'origin' => '', 'entry_count' => 0, 'debit' => 0, 'credit' => 0];
    }

    protected function dayMarkerScope(): array
    {
        return self::LEDGER_DAY_MARKER_SCOPE;
    }

    private function summaryQuery(?string $businessModule): QueryBuilder
    {
        return $this->query()->toBase()
            ->whereNotIn('origin', self::NON_TRADING_ORIGINS)
            ->when($businessModule !== null, fn (QueryBuilder $query) => $query->where('business_module', $businessModule));
    }

    private function sourceQuery(?string $businessModule): QueryBuilder
    {
        return DB::table(Table::name('entries').' AS entries')
            ->join(Table::name('accounts').' AS accounts', 'accounts.id', '=', 'entries.account_id')
            ->whereIn('entries.account_id', $this->accountIds())
            ->whereNotIn('entries.origin', self::NON_TRADING_ORIGINS)
            ->when($businessModule !== null, fn (QueryBuilder $query) => $query->where('entries.segment', $businessModule));
    }

    private function accountIds(): array
    {
        return DB::table(Table::name('accounts'))->pluck('id')->all() ?: [0];
    }
}
