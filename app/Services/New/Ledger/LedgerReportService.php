<?php

namespace App\Services\New\Ledger;

use Alimrun\Ledger\Enums\AccountType;
use Alimrun\Ledger\Enums\JournalOrigin;
use Alimrun\Ledger\Facades\Ledger;
use Alimrun\Ledger\Models\Entry;
use Alimrun\Ledger\Reports\IncomeStatement;
use Alimrun\Ledger\Reports\PartyBalances;
use Alimrun\Ledger\Support\Table;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Services\BaseService;
use App\Traits\ComparablePeriodTrait;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator as PagePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

class LedgerReportService extends BaseService
{
    private const ENTRY_JOURNAL_AMOUNT_INDEX = 'ledger_entries_journal_amount_index';

    use ComparablePeriodTrait;

    private const JOURNAL_AMOUNT = 'GREATEST(MAX(entries.debit), MAX(entries.credit))';

    private const NON_TRADING_ORIGINS = [JournalOrigin::Closing->value, JournalOrigin::Opening->value];

    private const ORDER_ID_CHUNK = 10000;

    public const EARNING_SCOPE_ALL = 'all';

    public const EARNING_SCOPE_ADMIN = 'admin';

    public const EARNING_SCOPE_VENDOR = 'vendor';

    public const OWNER_SOURCE_ORDER = 'order';

    public const OWNER_SOURCE_REFUND = 'refund';

    public const OWNER_SOURCE_WITHDRAW_REQUEST = 'withdraw_request';

    public function __construct(Entry $entry)
    {
        parent::__construct($entry);
    }

    public function getIncomeStatement(?CarbonInterface $from = null, ?CarbonInterface $to = null, ?string $businessModule = null): IncomeStatement
    {
        return Ledger::incomeStatement(from: $from, to: $to, segment: $businessModule);
    }

    public function getAccountTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?array $ownerScope = null): array
    {
        $totals = [AccountType::Revenue->value => [], AccountType::Expense->value => []];

        $this->entryQuery()
            ->whereIn('accounts.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->whereNotIn('entries.origin', self::NON_TRADING_ORIGINS)
            ->whereBetween('entries.occurred_at', [$from, $to])
            ->when($businessModule !== null, fn ($query) => $query->where('entries.segment', $businessModule))
            ->tap(fn ($query) => $this->scopeEntriesByOwner(query: $query, ownerScope: $ownerScope))
            ->groupBy('accounts.type', 'accounts.code')
            ->selectRaw('accounts.type AS type, accounts.code AS code, SUM(entries.credit) - SUM(entries.debit) AS net')
            ->get()
            ->each(function (object $row) use (&$totals): void {
                $totals[$row->type][(string) $row->code] = $row->type === AccountType::Revenue->value ? (float) $row->net : -1 * (float) $row->net;
            });

        return ['revenue' => $totals[AccountType::Revenue->value], 'expenses' => $totals[AccountType::Expense->value]];
    }

    public function getPartyBalance(string|array $accountCodes, ?array $party = null, string $side = 'credit', ?CarbonInterface $asOf = null): BigDecimal
    {
        return Ledger::balance($accountCodes, $party, asOf: $asOf, side: $side);
    }

    public function getPartyBalances(string $accountCode): PartyBalances
    {
        return Ledger::partyBalances($accountCode);
    }

    public function getTotalsByAccountAndTag(array $accountCodes = [], ?string $businessModule = null): Collection
    {
        return $this->entryQuery()
            ->when($accountCodes !== [], fn ($query) => $query->whereIn('accounts.code', $accountCodes))
            ->when($businessModule !== null, fn ($query) => $query->where('entries.segment', $businessModule))
            ->groupBy('accounts.code', 'entries.tag')
            ->selectRaw('accounts.code AS account, entries.tag AS tag, SUM(entries.debit) AS debit, SUM(entries.credit) AS credit, COUNT(*) AS line_count')
            ->get();
    }

    public function getTotalsByEvent(): Collection
    {
        return $this->entryQuery()
            ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
            ->groupBy('journals.event')
            ->selectRaw('journals.event AS event, COUNT(DISTINCT journals.id) AS journal_count, COUNT(*) AS line_count, SUM(entries.debit) AS debit')
            ->get();
    }

    public function getTotalsByPaymentMethod(string $accountCode, ?string $partyType = null): Collection
    {
        return $this->entryQuery()
            ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
            ->where('accounts.code', $accountCode)
            ->when($partyType !== null, fn ($query) => $query->where('entries.party_type', $partyType))
            ->groupBy('journals.payment_method')
            ->selectRaw('journals.payment_method AS payment_method, SUM(entries.debit) AS debit, SUM(entries.credit) AS credit, COUNT(*) AS line_count')
            ->get();
    }

    public function getPartyTotalsByTag(string $accountCode, string $partyType): Collection
    {
        return $this->entryQuery()
            ->where('accounts.code', $accountCode)
            ->where('entries.party_type', $partyType)
            ->groupBy('entries.party_id', 'entries.tag')
            ->selectRaw('entries.party_id AS party_id, entries.tag AS tag, SUM(entries.debit) AS debit, SUM(entries.credit) AS credit')
            ->get();
    }

    public function getOrderTotals(array $orderIds): Collection
    {
        return $this->entryQuery()
            ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
            ->where('journals.source_type', 'order')
            ->whereIn('journals.source_id', array_map('strval', $orderIds))
            ->groupBy('journals.source_id', 'accounts.code')
            ->selectRaw('journals.source_id AS order_id, accounts.code AS account, SUM(entries.debit) AS debit, SUM(entries.credit) AS credit')
            ->get();
    }

    public function getPartyLinesByTag(string $accountCode, string $partyType, int $partyId, CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, array $excludedEvents = []): array
    {
        return $this->partyPeriodQuery(accountCode: $accountCode, partyType: $partyType, partyId: $partyId, from: $from, to: $to, businessModule: $businessModule, excludedEvents: $excludedEvents)
            ->groupBy('entries.tag')
            ->selectRaw('entries.tag AS tag, SUM(entries.debit) AS debit, SUM(entries.credit) AS credit')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->tag => ['debit' => (float) $row->debit, 'credit' => (float) $row->credit]])
            ->all();
    }

    public function getPartyNetTrend(string $accountCode, string $partyType, int $partyId, CarbonInterface $from, CarbonInterface $to, string $interval, array $excludedTags = [], ?string $businessModule = null, array $excludedEvents = []): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'entries.occurred_at');

        return $this->partyPeriodQuery(accountCode: $accountCode, partyType: $partyType, partyId: $partyId, from: $from, to: $to, businessModule: $businessModule, excludedEvents: $excludedEvents)
            ->when($excludedTags !== [], fn ($query) => $query->whereNotIn('entries.tag', $excludedTags))
            ->groupBy('bucket')
            ->selectRaw("{$bucket} AS bucket, SUM(entries.credit) - SUM(entries.debit) AS net")
            ->pluck('net', 'bucket')
            ->map(fn (mixed $net): float => (float) $net)
            ->all();
    }

    public function getPartySourceDates(string $accountCode, string $partyType, int $partyId, CarbonInterface $from, CarbonInterface $to, string $event, ?string $businessModule = null, array $exceptReversedBy = []): array
    {
        return $this->getPartySourceIdQuery(accountCode: $accountCode, partyType: $partyType, partyId: $partyId, from: $from, to: $to, event: $event, businessModule: $businessModule, exceptReversedBy: $exceptReversedBy)
            ->pluck('occurred_at', 'journals.source_id')
            ->mapWithKeys(fn (mixed $occurredAt, mixed $sourceId): array => [(int) $sourceId => (string) $occurredAt])
            ->all();
    }

    public function getPartySourceIds(string $accountCode, string $partyType, int $partyId, CarbonInterface $from, CarbonInterface $to, string $event, ?string $businessModule = null, array $exceptReversedBy = []): array
    {
        return $this->getPartySourceIdQuery(accountCode: $accountCode, partyType: $partyType, partyId: $partyId, from: $from, to: $to, event: $event, businessModule: $businessModule, exceptReversedBy: $exceptReversedBy)
            ->pluck('journals.source_id')
            ->map(fn (mixed $sourceId): int => (int) $sourceId)
            ->values()
            ->all();
    }

    public function getPartyTagDebitOnCashHeldOrders(string $accountCode, string $partyType, int $partyId, string $tag, string $cashAccountCode, CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): float
    {
        $cashHeldOrderIds = $this->entryQuery()
            ->join(Table::name('journals').' AS cash_journals', 'cash_journals.id', '=', 'entries.journal_id')
            ->where('accounts.code', $cashAccountCode)
            ->where('entries.party_type', $partyType)
            ->where('entries.party_id', (string) $partyId)
            ->where('cash_journals.source_type', 'order')
            ->where('cash_journals.event', LedgerEvent::ORDER_DELIVERED)
            ->where('entries.debit', '>', 0)
            ->select('cash_journals.source_id');

        return (float) $this->partyPeriodQuery(accountCode: $accountCode, partyType: $partyType, partyId: $partyId, from: $from, to: $to, businessModule: $businessModule)
            ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
            ->where('entries.tag', $tag)
            ->where('journals.source_type', 'order')
            ->whereIn('journals.source_id', $cashHeldOrderIds)
            ->selectRaw('COALESCE(SUM(entries.debit) - SUM(entries.credit), 0) AS net')
            ->value('net');
    }

    public function getPartySourceIdQuery(string $accountCode, string $partyType, int $partyId, CarbonInterface $from, CarbonInterface $to, string $event, ?string $businessModule = null, array $exceptReversedBy = []): QueryBuilder
    {
        return $this->partyPeriodQuery(accountCode: $accountCode, partyType: $partyType, partyId: $partyId, from: $from, to: $to, businessModule: $businessModule)
            ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
            ->where('journals.event', $event)
            ->whereNotExists(fn ($reversal) => $reversal->selectRaw('1')
                ->from(Table::name('journals').' AS voiding_journals')
                ->whereColumn('voiding_journals.reversal_of_id', 'journals.id')
                ->where('voiding_journals.occurred_at', '<=', $to))
            ->when($exceptReversedBy !== [], fn ($query) => $query->whereNotExists(fn ($reversal) => $reversal->selectRaw('1')
                ->from(Table::name('journals').' AS reversal_journals')
                ->whereColumn('reversal_journals.source_type', 'journals.source_type')
                ->whereColumn('reversal_journals.source_id', 'journals.source_id')
                ->whereIn('reversal_journals.event', $exceptReversedBy)
                ->where('reversal_journals.occurred_at', '<=', $to)))
            ->groupBy('journals.source_id')
            ->select('journals.source_id')
            ->selectRaw('MAX(journals.occurred_at) AS occurred_at');
    }

    public function getPartyNetByOrder(string $accountCode, string $partyType, int $partyId, array $orderIds, array $excludedTags = [], array $tags = []): array
    {
        $netByOrder = [];

        foreach (array_chunk(array_map('strval', array_unique($orderIds)), self::ORDER_ID_CHUNK) as $orderIdChunk) {
            $netByOrder += $this->entryQuery()
                ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
                ->where('accounts.code', $accountCode)
                ->where('entries.party_type', $partyType)
                ->where('entries.party_id', (string) $partyId)
                ->whereNotIn('entries.origin', self::NON_TRADING_ORIGINS)
                ->where('journals.source_type', 'order')
                ->whereIn('journals.source_id', $orderIdChunk)
                ->when($excludedTags !== [], fn ($query) => $query->whereNotIn('entries.tag', $excludedTags))
                ->when($tags !== [], fn ($query) => $query->whereIn('entries.tag', $tags))
                ->groupBy('journals.source_id')
                ->selectRaw('journals.source_id AS order_id, SUM(entries.credit) - SUM(entries.debit) AS net')
                ->pluck('net', 'order_id')
                ->mapWithKeys(fn (mixed $net, mixed $orderId): array => [(int) $orderId => (float) $net])
                ->all();
        }

        return $netByOrder;
    }

    public function getPartyEventCredit(string $accountCode, string $partyType, int $partyId, string $event): float
    {
        return (float) $this->entryQuery()
            ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
            ->where('entries.party_type', $partyType)
            ->where('entries.party_id', (string) $partyId)
            ->where('accounts.code', $accountCode)
            ->where('journals.event', $event)
            ->whereNull('journals.reversal_of_id')
            ->whereNotExists(fn ($reversal) => $reversal->from(Table::name('journals').' AS reversals')->whereColumn('reversals.reversal_of_id', 'journals.id'))
            ->sum('entries.credit');
    }

    private function partyPeriodQuery(string $accountCode, string $partyType, int $partyId, CarbonInterface $from, CarbonInterface $to, ?string $businessModule, array $excludedEvents = [])
    {
        return $this->entryQuery()
            ->when($excludedEvents !== [], fn ($query) => $query->join(Table::name('journals').' AS excluded_event_journals', 'excluded_event_journals.id', '=', 'entries.journal_id')->whereNotIn('excluded_event_journals.event', $excludedEvents))
            ->where('accounts.code', $accountCode)
            ->where('entries.party_type', $partyType)
            ->where('entries.party_id', (string) $partyId)
            ->whereNotIn('entries.origin', self::NON_TRADING_ORIGINS)
            ->whereBetween('entries.occurred_at', [$from, $to])
            ->when($businessModule !== null, fn ($query) => $query->where('entries.segment', $businessModule));
    }

    private function entryQuery()
    {
        return $this->model->newQuery()->toBase()
            ->from(Table::name('entries').' AS entries')
            ->join(Table::name('accounts').' AS accounts', 'accounts.id', '=', 'entries.account_id');
    }

    public function getNetCreditsByAccountAndTag(CarbonInterface $from, CarbonInterface $to, array $accountCodes, ?string $businessModule = null, ?array $ownerScope = null): array
    {
        $totals = [];

        $this->entryQuery()
            ->whereIn('accounts.code', $accountCodes)
            ->whereNotIn('entries.origin', self::NON_TRADING_ORIGINS)
            ->whereBetween('entries.occurred_at', [$from, $to])
            ->when($businessModule !== null, fn ($query) => $query->where('entries.segment', $businessModule))
            ->tap(fn ($query) => $this->scopeEntriesByOwner(query: $query, ownerScope: $ownerScope))
            ->groupBy('accounts.code', 'entries.tag')
            ->selectRaw('accounts.code AS account, entries.tag AS tag, SUM(entries.credit) - SUM(entries.debit) AS net')
            ->get()
            ->each(function (object $row) use (&$totals): void {
                $totals[(string) $row->account][(string) $row->tag] = (float) $row->net;
            });

        return $totals;
    }

    public function getIncomeTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?array $ownerScope = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'entries.occurred_at');

        return $this->entryQuery()
            ->whereIn('accounts.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->whereNotIn('entries.origin', self::NON_TRADING_ORIGINS)
            ->whereBetween('entries.occurred_at', [$from, $to])
            ->when($businessModule !== null, fn ($query) => $query->where('entries.segment', $businessModule))
            ->tap(fn ($query) => $this->scopeEntriesByOwner(query: $query, ownerScope: $ownerScope))
            ->groupBy('bucket', 'accounts.type')
            ->selectRaw("{$bucket} AS bucket, accounts.type AS type, SUM(entries.credit) - SUM(entries.debit) AS net")
            ->get()
            ->groupBy('bucket')
            ->map(function (Collection $rows): array {
                $revenue = (float) ($rows->firstWhere('type', AccountType::Revenue->value)?->net ?? 0);
                $expenses = -1 * (float) ($rows->firstWhere('type', AccountType::Expense->value)?->net ?? 0);

                return ['revenue' => $revenue, 'expenses' => $expenses, 'profit' => $revenue - $expenses];
            })
            ->all();
    }

    public function getExpenseLines(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $searchValue, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?array $ownerScope = null): LengthAwarePaginator
    {
        return $this->entryQuery()
            ->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')
            ->where('accounts.type', AccountType::Expense->value)
            ->whereNotIn('entries.origin', self::NON_TRADING_ORIGINS)
            ->whereBetween('entries.occurred_at', [$from, $to])
            ->when($businessModule !== null, fn ($query) => $query->where('entries.segment', $businessModule))
            ->when($searchValue, fn ($query) => $query->where(fn ($matched) => $matched->where('journals.source_id', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')->orWhere('journals.transaction_ref', 'like', $this->escapeLikeWildcards($searchValue).'%')))
            ->tap(fn ($query) => $this->scopeEntriesByOwner(query: $query, ownerScope: $ownerScope))
            ->selectRaw('entries.id, entries.occurred_at, entries.segment, entries.tag, entries.debit - entries.credit AS amount, accounts.code AS account_code, accounts.name AS account_name, journals.event, journals.source_type, journals.source_id, journals.transaction_ref')
            ->orderByDesc('entries.occurred_at')
            ->orderByDesc('entries.id')
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function getJournalList(
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $businessModule = null,
        array $events = [],
        ?string $partyType = null,
        ?int $partyId = null,
        array $partyAccountCodes = [],
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        ?array $ownerScope = null,
    ): LengthAwarePaginator {
        $perPage = (int) $dataLimit;
        $page ??= Paginator::resolveCurrentPage();
        $matchingJournals = $this->applyJournalFilters(
            query: $this->model->newQuery()->toBase()->from(Table::name('journals').' AS journals'),
            from: $from,
            to: $to,
            businessModule: $businessModule,
            events: $events,
            partyType: $partyType,
            partyId: $partyId,
            searchValue: $searchValue,
            ownerScope: $ownerScope,
        );
        $pageJournalIds = (clone $matchingJournals)
            ->orderByDesc('journals.occurred_at')
            ->orderByDesc('journals.id')
            ->forPage($page, $perPage)
            ->pluck('journals.id')
            ->all();

        $rows = $pageJournalIds === [] ? new Collection : $this->selectJournalRows(query: $this->journalQuery(from: $from, to: $to, businessModule: $businessModule, events: $events, partyType: $partyType, partyId: $partyId, searchValue: $searchValue, ownerScope: $ownerScope)
            ->whereIn('journals.id', $pageJournalIds))
            ->when($partyType !== null && $partyId !== null, fn ($query) => $query->selectRaw(
                $this->partyAmountExpression(accountCodes: $partyAccountCodes).' AS party_amount',
                [$partyType, (string) $partyId, ...$partyAccountCodes],
            ))
            ->get();

        return new PagePaginator(
            items: $rows,
            total: (clone $matchingJournals)->count(),
            perPage: $perPage,
            currentPage: $page,
            options: ['path' => Paginator::resolveCurrentPath()],
        );
    }

    public function getJournalListPage(array $pageJournalIds, int $total, int|string $dataLimit, ?int $page = null): LengthAwarePaginator
    {
        $rows = new Collection;

        foreach (array_chunk($pageJournalIds, self::ORDER_ID_CHUNK) as $journalIdChunk) {
            $rows = $rows->concat($this->selectJournalRows(query: $this->entryQuery()->forceIndex(self::ENTRY_JOURNAL_AMOUNT_INDEX)->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id')->whereIn('journals.id', $journalIdChunk))->get());
        }

        return new PagePaginator(
            items: $rows,
            total: $total,
            perPage: (int) $dataLimit,
            currentPage: $page ?? Paginator::resolveCurrentPage(),
            options: ['path' => Paginator::resolveCurrentPath()],
        );
    }

    private function selectJournalRows($query)
    {
        return $query
            ->selectRaw('journals.id, journals.number, journals.event, journals.source_type, journals.source_id, journals.occurred_at, journals.segment, journals.origin, journals.payment_method, journals.transaction_ref,
                '.self::JOURNAL_AMOUNT.' AS amount,
                GROUP_CONCAT(DISTINCT CASE WHEN entries.debit > 0 THEN accounts.code END ORDER BY accounts.code) AS debit_accounts,
                GROUP_CONCAT(DISTINCT CASE WHEN entries.credit > 0 THEN accounts.code END ORDER BY accounts.code) AS credit_accounts')
            ->groupBy('journals.id', 'journals.number', 'journals.event', 'journals.source_type', 'journals.source_id', 'journals.occurred_at', 'journals.segment', 'journals.origin', 'journals.payment_method', 'journals.transaction_ref')
            ->orderByDesc('journals.occurred_at')
            ->orderByDesc('journals.id');
    }

    public function getJournalTotalsByEvent(
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $businessModule = null,
        ?string $partyType = null,
        ?int $partyId = null,
        array $partyAccountCodes = [],
        bool $moneyMovementsOnly = false,
        ?array $ownerScope = null,
    ): array {
        $isPartyScoped = $partyType !== null && $partyId !== null;
        $perJournal = $this->journalQuery(from: $from, to: $to, businessModule: $businessModule, events: [], partyType: $partyType, partyId: $partyId, searchValue: null, ownerScope: $ownerScope)
            ->when($moneyMovementsOnly, fn ($query) => $this->withoutRepeatedMoney(query: $query))
            ->selectRaw('journals.id, journals.event, '.($isPartyScoped ? $this->partyAmountExpression(accountCodes: $partyAccountCodes) : self::JOURNAL_AMOUNT).' AS amount', $isPartyScoped ? [$partyType, (string) $partyId, ...$partyAccountCodes] : [])
            ->groupBy('journals.id', 'journals.event');

        return $this->model->newQuery()->toBase()
            ->fromSub($perJournal, 'per_journal')
            ->selectRaw('event, COUNT(*) AS journals, COALESCE(SUM(amount), 0) AS amount')
            ->groupBy('event')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->event => ['journals' => (int) $row->journals, 'amount' => (float) $row->amount]])
            ->all();
    }

    public function getJournalTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, array $events = [], bool $moneyMovementsOnly = false, ?array $ownerScope = null): array
    {
        $perJournal = $this->journalQuery(from: $from, to: $to, businessModule: $businessModule, events: $events, partyType: null, partyId: null, searchValue: null, ownerScope: $ownerScope)
            ->when($moneyMovementsOnly, fn ($query) => $this->withoutRepeatedMoney(query: $query))
            ->selectRaw('journals.id, '.$this->intervalBucketExpression(interval: $interval, column: 'journals.occurred_at').' AS bucket, '.self::JOURNAL_AMOUNT.' AS amount')
            ->groupBy('journals.id', 'bucket');

        return $this->model->newQuery()->toBase()
            ->fromSub($perJournal, 'per_journal')
            ->selectRaw('bucket, COUNT(*) AS transactions, COALESCE(SUM(amount), 0) AS amount')
            ->groupBy('bucket')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->bucket => ['transactions' => (int) $row->transactions, 'amount' => (float) $row->amount]])
            ->all();
    }

    private function withoutRepeatedMoney($query)
    {
        $query->whereNotIn('journals.event', LedgerEvent::WITHOUT_MONEY_MOVEMENT);

        foreach (LedgerEvent::REPEATS_MONEY_OF as $repeatingEvent => $originalEvent) {
            $query->whereNot(fn ($repeat) => $repeat
                ->where('journals.event', $repeatingEvent)
                ->whereExists(fn ($original) => $original
                    ->from(Table::name('journals').' AS originals')
                    ->whereColumn('originals.source_type', 'journals.source_type')
                    ->whereColumn('originals.source_id', 'journals.source_id')
                    ->where('originals.event', $originalEvent)
                    ->whereNull('originals.reversal_of_id')
                    ->whereNotExists(fn ($reversal) => $reversal->from(Table::name('journals').' AS original_reversals')->whereColumn('original_reversals.reversal_of_id', 'originals.id'))));
        }

        return $query;
    }

    private function journalQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, array $events, ?string $partyType, ?int $partyId, ?string $searchValue, ?array $ownerScope = null)
    {
        return $this->applyJournalFilters(
            query: $this->entryQuery()->forceIndex(self::ENTRY_JOURNAL_AMOUNT_INDEX)->join(Table::name('journals').' AS journals', 'journals.id', '=', 'entries.journal_id'),
            from: $from,
            to: $to,
            businessModule: $businessModule,
            events: $events,
            partyType: $partyType,
            partyId: $partyId,
            searchValue: $searchValue,
            ownerScope: $ownerScope,
        );
    }

    private function applyJournalFilters($query, CarbonInterface $from, CarbonInterface $to, ?string $businessModule, array $events, ?string $partyType, ?int $partyId, ?string $searchValue, ?array $ownerScope)
    {
        return $query
            ->where('journals.origin', '!=', JournalOrigin::Closing->value)
            ->whereNull('journals.reversal_of_id')
            ->whereNotExists(fn ($reversal) => $reversal->from(Table::name('journals').' AS reversals')->whereColumn('reversals.reversal_of_id', 'journals.id'))
            ->whereBetween('journals.occurred_at', [$from, $to])
            ->when($businessModule !== null, fn ($query) => $query->where('journals.segment', $businessModule))
            ->when($events !== [], fn ($query) => $query->whereIn('journals.event', $events))
            ->when($partyType !== null && $partyId !== null, fn ($query) => $query->whereExists(fn ($party) => $party
                ->from(Table::name('entries').' AS party_entries')
                ->whereColumn('party_entries.journal_id', 'journals.id')
                ->where('party_entries.party_type', $partyType)
                ->where('party_entries.party_id', (string) $partyId)))
            ->when($searchValue, fn ($query) => $query->where(fn ($inner) => $inner
                ->where('journals.number', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')
                ->orWhere('journals.source_id', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')
                ->orWhere('journals.transaction_ref', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')))
            ->tap(fn ($query) => $this->scopeJournalsByOwner(query: $query, ownerScope: $ownerScope));
    }

    private function scopeEntriesByOwner($query, ?array $ownerScope): void
    {
        if ($ownerScope === null) {
            return;
        }

        $query->where(function ($owned) use ($ownerScope): void {
            $owned->whereIn('entries.journal_id', fn ($journals) => $this->ownedJournalIds(query: $journals, sources: $ownerScope['sources'] ?? []));

            if (($ownerScope['accounts'] ?? []) !== []) {
                $owned->orWhereIn('accounts.code', $ownerScope['accounts']);
            }
        });
    }

    private function scopeJournalsByOwner($query, ?array $ownerScope): void
    {
        if ($ownerScope === null) {
            return;
        }

        $query->where(function ($owned) use ($ownerScope): void {
            $owned->whereIn('journals.id', fn ($journals) => $this->ownedJournalIds(query: $journals, sources: $ownerScope['sources'] ?? []));

            if (($ownerScope['accounts'] ?? []) !== []) {
                $owned->orWhereExists(fn ($accountEntries) => $accountEntries
                    ->from(Table::name('entries').' AS account_entries')
                    ->join(Table::name('accounts').' AS owned_accounts', 'owned_accounts.id', '=', 'account_entries.account_id')
                    ->whereColumn('account_entries.journal_id', 'journals.id')
                    ->whereIn('owned_accounts.code', $ownerScope['accounts']));
            }
        });
    }

    private function ownedJournalIds($query, array $sources)
    {
        $query->from(Table::name('journals').' AS owned_journals')->select('owned_journals.id');

        if ($sources === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($bySource) use ($sources): void {
            foreach ($sources as $sourceType => $sourceIds) {
                $bySource->orWhere(fn ($source) => $source->where('owned_journals.source_type', $sourceType)->whereIn('owned_journals.source_id', $sourceIds));
            }
        });
    }

    private function partyAmountExpression(array $accountCodes): string
    {
        $accountFilter = $accountCodes === [] ? '' : ' AND accounts.code IN ('.implode(', ', array_fill(0, count($accountCodes), '?')).')';

        return 'COALESCE(SUM(CASE WHEN entries.party_type = ? AND entries.party_id = ?'.$accountFilter.' THEN entries.credit - entries.debit ELSE 0 END), 0)';
    }

    public function getEarningJournalList(
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $businessModule,
        string $scope,
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
    ): LengthAwarePaginator {
        return $this->earningJournalQuery(from: $from, to: $to, businessModule: $businessModule, scope: $scope, searchValue: $searchValue)
            ->selectRaw('journals.id, journals.number, journals.event, journals.source_type, journals.source_id, journals.occurred_at, journals.segment')
            ->groupBy('journals.id', 'journals.number', 'journals.event', 'journals.source_type', 'journals.source_id', 'journals.occurred_at', 'journals.segment')
            ->orderByDesc('journals.occurred_at')
            ->orderByDesc('journals.id')
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function getVendorEarningTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): array
    {
        $rows = $this->earningJournalQuery(from: $from, to: $to, businessModule: $businessModule, scope: self::EARNING_SCOPE_VENDOR, searchValue: null)
            ->selectRaw('journals.id, journals.source_type, journals.source_id')
            ->groupBy('journals.id', 'journals.source_type', 'journals.source_id')
            ->get();
        $byOrder = [];
        $other = 0.0;

        foreach ($rows as $row) {
            if ($row->source_type === 'order') {
                $byOrder[(int) $row->source_id] = ($byOrder[(int) $row->source_id] ?? 0.0) + (float) $row->vendor_amount;
            } else {
                $other += (float) $row->vendor_amount;
            }
        }

        return ['total' => array_sum($byOrder) + $other, 'by_order' => $byOrder, 'other' => $other];
    }

    public function getVendorEarningTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'entries.occurred_at');

        return $this->vendorEarningLines(query: $this->journalQuery(from: $from, to: $to, businessModule: $businessModule, events: [], partyType: null, partyId: null, searchValue: null))
            ->selectRaw($bucket.' AS bucket, COALESCE(SUM(entries.credit - entries.debit), 0) AS amount')
            ->groupBy('bucket')
            ->pluck('amount', 'bucket')
            ->map(fn (mixed $amount): float => (float) $amount)
            ->all();
    }

    private function earningJournalQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, string $scope, ?string $searchValue)
    {
        $vendorEvents = LedgerEvent::vendorEarningEvents();
        $vendorCondition = 'accounts.code = ? AND entries.party_type = ? AND journals.event IN ('.implode(', ', array_fill(0, count($vendorEvents), '?')).')';
        $vendorBindings = [LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::PARTY_SELLER, ...array_values($vendorEvents)];

        return $this->journalQuery(from: $from, to: $to, businessModule: $businessModule, events: [], partyType: null, partyId: null, searchValue: $searchValue)
            ->whereNotIn('journals.origin', self::NON_TRADING_ORIGINS)
            ->selectRaw('COALESCE(SUM(CASE WHEN accounts.type = ? THEN entries.credit - entries.debit ELSE 0 END), 0) AS admin_amount', [AccountType::Revenue->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN '.$vendorCondition.' THEN entries.credit - entries.debit ELSE 0 END), 0) AS vendor_amount', $vendorBindings)
            ->when($scope === self::EARNING_SCOPE_ADMIN, fn ($query) => $query->havingRaw('SUM(CASE WHEN accounts.type = ? THEN 1 ELSE 0 END) > 0', [AccountType::Revenue->value]))
            ->when($scope === self::EARNING_SCOPE_VENDOR, fn ($query) => $query->havingRaw('SUM(CASE WHEN '.$vendorCondition.' THEN 1 ELSE 0 END) > 0', $vendorBindings))
            ->when($scope === self::EARNING_SCOPE_ALL, fn ($query) => $query->havingRaw('SUM(CASE WHEN accounts.type = ? OR ('.$vendorCondition.') THEN 1 ELSE 0 END) > 0', [AccountType::Revenue->value, ...$vendorBindings]));
    }

    private function vendorEarningLines($query)
    {
        $vendorEvents = LedgerEvent::vendorEarningEvents();

        return $query->where('accounts.code', LedgerAccount::PAYABLE_TO_VENDORS)
            ->where('entries.party_type', LedgerAccount::PARTY_SELLER)
            ->whereIn('journals.event', array_values($vendorEvents));
    }

    public function getPartyIdsWithEntries(string $accountCode, string $partyType): array
    {
        return collect(Ledger::partyBalances(account: $accountCode, includeZero: true)->rows)
            ->filter(fn (array $row): bool => $row['party_type'] === $partyType)
            ->pluck('party_id')
            ->map(fn (mixed $partyId): string => (string) $partyId)
            ->values()
            ->all();
    }

    public function getAccountBalances(array $accountCodes): array
    {
        $accounts = Table::name('accounts');
        $totalsByAccount = $this->model->newQuery()->toBase()
            ->from(Table::name('entries').' as entries')
            ->whereIn('entries.account_id', fn ($account) => $account->from($accounts)->select('id')->whereIn('code', $accountCodes))
            ->groupBy('entries.account_id')
            ->selectRaw('entries.account_id, SUM(entries.debit) as debit, SUM(entries.credit) as credit');

        $totals = $this->model->newQuery()->toBase()
            ->fromSub($totalsByAccount, 'totals')
            ->join($accounts.' as accounts', 'accounts.id', '=', 'totals.account_id')
            ->groupBy('accounts.code', 'accounts.type')
            ->selectRaw('accounts.code, accounts.type, SUM(totals.debit) as debit, SUM(totals.credit) as credit')
            ->get()
            ->keyBy('code');

        return collect($accountCodes)->mapWithKeys(fn (string $code): array => [$code => isset($totals[$code])
            ? LedgerAccount::balanceEffect(accountType: (string) $totals[$code]->type, debit: (float) $totals[$code]->debit, credit: (float) $totals[$code]->credit)
            : 0.0,
        ])->all();
    }

    public function getOpenReconciliationIssues(): array
    {
        return $this->model->newQuery()->toBase()
            ->from(Table::name('reconciliation_issues'))
            ->whereNull('resolved_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function getJournalLines(array $journalIds): array
    {
        if ($journalIds === []) {
            return [];
        }

        return $this->entryQuery()
            ->whereIn('entries.journal_id', $journalIds)
            ->orderBy('entries.journal_id')
            ->orderBy('entries.line_no')
            ->get(['entries.journal_id', 'entries.line_no', 'entries.party_type', 'entries.party_id', 'entries.tag', 'entries.debit', 'entries.credit', 'accounts.code AS account_code', 'accounts.type AS account_type'])
            ->groupBy('journal_id')
            ->map(fn ($lines): array => $lines->all())
            ->all();
    }
}
