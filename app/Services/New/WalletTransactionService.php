<?php

namespace App\Services\New;

use Alimrun\Ledger\Support\Table;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Events\WalletTransactionRecordedEvent;
use App\Models\WalletTransaction;
use App\Services\BaseService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Utils\Convert;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

class WalletTransactionService extends BaseService
{
    public const FILTER_CREATED_BETWEEN = 'created_between';

    public const SORT_NEWEST_ID = 'newest-id';

    public const TRANSACTION_TYPE_ADD_FUND_BY_ADMIN = 'add_fund_by_admin';

    public const FILTER_ENTRY_TYPE = 'entry_type';

    public const FILTER_HAS_BONUS = 'has_bonus';

    public const ENTRY_CREDIT = 'credit';

    public const ENTRY_DEBIT = 'debit';

    public const ENTRY_ALL = 'all';

    public const ENTRY_TYPES = [self::ENTRY_ALL, self::ENTRY_CREDIT, self::ENTRY_DEBIT];

    public const REFERENCE_TYPES = [
        'added_via_payment_method' => 'add_funds_to_wallet',
        'earned_by_referral' => 'earned_by_referral',
    ];

    public const FILTER_CUSTOMER_TRANSACTION_TYPES = 'customer_transaction_types';

    public const SYSTEM_REFERENCES = [
        self::REFERENCE_TYPES[self::TYPE_ADDED_VIA_PAYMENT_METHOD],
        self::REFERENCE_TYPES[self::TYPE_EARNED_BY_REFERRAL],
        self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
        self::TRANSACTION_TYPE_ORDER_REFUND,
        LoyaltyPointTransactionService::TRANSACTION_TYPE_POINT_TO_WALLET,
    ];

    public const TRANSACTION_TYPE_ADD_FUND = 'add_fund';

    public const TRANSACTION_TYPE_ORDER_REFUND = 'order_refund';

    public const TRANSACTION_TYPE_LOYALTY_POINT = 'loyalty_point';

    public const TRANSACTION_TYPE_ORDER_PLACE = 'order_place';

    public const TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER = 'due_payment_for_order';

    public const TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_ADMIN = 'return_order_amount_by_admin';

    public const TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_SELLER = 'return_order_amount_by_seller';

    public const TRANSACTION_TYPE_AUCTION_ENTRY_FEE = 'auction_entry_fee';

    public const TRANSACTION_TYPE_OPENING_BALANCE = 'opening_balance';

    public const TRANSACTION_TYPE_AUCTION_CLAIM_PAYMENT = 'auction_claim_payment';

    public const TRANSACTION_TYPE_AUCTION_COMMISSION_PAYMENT = 'auction_commission_payment';

    public const TRANSACTION_TYPE_AUCTION_REFUND = 'auction_refund';

    public const CUSTOMER_FILTER_AUCTION = 'auction';

    public const AUCTION_DEBIT_TRANSACTION_TYPES = [
        self::TRANSACTION_TYPE_AUCTION_ENTRY_FEE,
        self::TRANSACTION_TYPE_AUCTION_CLAIM_PAYMENT,
        self::TRANSACTION_TYPE_AUCTION_COMMISSION_PAYMENT,
    ];

    public const AUCTION_TRANSACTION_TYPES = [
        ...self::AUCTION_DEBIT_TRANSACTION_TYPES,
        self::TRANSACTION_TYPE_AUCTION_REFUND,
    ];

    public const REASON_WALLET_DISABLED = 'wallet_disabled';

    private const CUSTOMER_FILTER_KEY = 'user_id';

    private const LEDGER_TYPES_BY_EVENT = [
        LedgerEvent::ORDER_PAID => self::TRANSACTION_TYPE_ORDER_PLACE,
        LedgerEvent::REFUND_APPROVED => self::TRANSACTION_TYPE_ORDER_REFUND,
        LedgerEvent::REFUND_PAID_TO_WALLET => self::TRANSACTION_TYPE_ORDER_REFUND,
        LedgerEvent::WALLET_TOPUP => self::TRANSACTION_TYPE_ADD_FUND,
        LedgerEvent::WALLET_ADMIN_CREDIT => self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
        LedgerEvent::REFERRAL_EARNED => self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
        LedgerEvent::LOYALTY_CONVERTED => self::TRANSACTION_TYPE_LOYALTY_POINT,
        LedgerEvent::WALLET_ORDER_DUE_PAID => self::TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER,
        LedgerEvent::WALLET_ORDER_AMOUNT_RETURNED => self::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_ADMIN,
        LedgerEvent::AUCTION_ENTRY_FEE => self::TRANSACTION_TYPE_AUCTION_ENTRY_FEE,
        LedgerEvent::AUCTION_CLAIM_PAID => self::TRANSACTION_TYPE_AUCTION_CLAIM_PAYMENT,
        LedgerEvent::AUCTION_COMMISSION_PAID => self::TRANSACTION_TYPE_AUCTION_COMMISSION_PAYMENT,
        LedgerEvent::OPENING_BALANCE => self::TRANSACTION_TYPE_OPENING_BALANCE,
        LedgerEvent::OPENING_ALIGNMENT => self::TRANSACTION_TYPE_OPENING_BALANCE,
    ];

    public const REASON_INSUFFICIENT_WALLET_BALANCE = 'insufficient_wallet_balance';

    public const REASON_WALLET_ENTRY_NOT_RECORDED = 'wallet_entry_not_recorded';

    public const REASON_WALLET_OWNER_MISSING = 'wallet_owner_missing';

    public const DEBIT_TRANSACTION_TYPES = [
        self::TRANSACTION_TYPE_ORDER_PLACE,
        self::TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER,
        ...self::AUCTION_DEBIT_TRANSACTION_TYPES,
    ];

    public const MODULE_CREDIT_TRANSACTION_TYPES = [
        self::TRANSACTION_TYPE_AUCTION_REFUND,
    ];

    private const CUSTOMER_CREDIT_TRANSACTION_TYPES = [
        self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
        self::TRANSACTION_TYPE_ADD_FUND,
        self::TRANSACTION_TYPE_ORDER_REFUND,
        self::TRANSACTION_TYPE_LOYALTY_POINT,
        self::TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER,
        self::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_ADMIN,
        self::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_SELLER,
        self::TRANSACTION_TYPE_AUCTION_REFUND,
    ];

    private const CUSTOMER_FILTERABLE_TRANSACTION_TYPES = [
        self::TRANSACTION_TYPE_ORDER_REFUND,
        self::TRANSACTION_TYPE_ORDER_PLACE,
        self::TRANSACTION_TYPE_LOYALTY_POINT,
        self::TRANSACTION_TYPE_ADD_FUND,
        self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
        self::TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER,
        self::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_ADMIN,
        self::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_SELLER,
        ...self::AUCTION_TRANSACTION_TYPES,
    ];

    public const TYPE_ADDED_VIA_PAYMENT_METHOD = 'added_via_payment_method';

    public const TYPE_EARNED_BY_REFERRAL = 'earned_by_referral';

    public const CUSTOMER_TRANSACTION_TYPE_FILTERS = [
        ...self::CUSTOMER_FILTERABLE_TRANSACTION_TYPES,
        self::TYPE_ADDED_VIA_PAYMENT_METHOD,
        self::TYPE_EARNED_BY_REFERRAL,
        self::CUSTOMER_FILTER_AUCTION,
    ];

    public function __construct(WalletTransaction $walletTransaction)
    {
        parent::__construct($walletTransaction);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->listQuery($searchValue, $filters)
            ->with($relations)
            ->withCount($withCount);

        match ($sortBy) {
            self::SORT_NEWEST_ID => $query->orderByDesc('id'),
            default => $query->latest(),
        };

        unset($filters[self::FILTER_CREATED_BETWEEN]);

        $transactions = $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));

        $this->stampRunningBalances(transactions: $transactions instanceof LengthAwarePaginator ? $transactions->getCollection() : $transactions);

        return $transactions;
    }

    public function eachChunkById(int $chunkSize, Closure $callback, array $relations = [], array $filters = []): void
    {
        $query = $this->walletLedgerQuery(customerId: $this->filteredCustomerId(filters: $filters), entryIds: $this->filteredEntryIds(filters: $filters))->with($relations);
        unset($filters[self::CUSTOMER_FILTER_KEY]);

        $this->chunkFilteredQueryById(query: $query, chunkSize: $chunkSize, callback: $callback, filters: $filters);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function create(array $data): ?Model
    {
        return $this->recordEntry(entry: $this->model->newInstance($data));
    }

    public function recordEntry(Model $entry): ?Model
    {
        $recorded = new WalletTransactionRecordedEvent(entry: $this->stampEntryRow(entry: $entry));

        event($recorded);

        return $this->isEntryBooked(entry: $recorded->entry, postingResult: $recorded->postingResult) ? $entry : null;
    }

    public function isEntryBooked(array $entry, ?string $postingResult): bool
    {
        if (in_array($postingResult, [LedgerPostingService::RESULT_POSTED, LedgerPostingService::RESULT_LEDGER_DISABLED], true) || in_array($entry['transaction_type'] ?? null, LedgerPostingService::WALLET_POSTED_ELSEWHERE, true)) {
            return true;
        }

        $movedAmount = (float) ($entry['credit'] ?? 0) + (float) ($entry['debit'] ?? 0) + (float) ($entry['admin_bonus'] ?? 0);

        return $postingResult === LedgerPostingService::RESULT_NOTHING_TO_POST && $movedAmount <= 0;
    }

    /** @return array{postingResult: ?string, entry: array<string, mixed>} */
    public function recordPaymentMethodTopUp(
        int|string $customerId,
        string $paymentId,
        float $currentBalance,
        float $amount,
        float $bonusAmount,
        ?string $paymentMethod = null,
    ): array {
        return $this->recordPostedEntry(attributes: [
            'user_id' => $customerId,
            'transaction_id' => $paymentId,
            'reference' => self::REFERENCE_TYPES[self::TYPE_ADDED_VIA_PAYMENT_METHOD],
            'transaction_type' => self::TRANSACTION_TYPE_ADD_FUND,
            'payment_method' => $paymentMethod,
            'business_module' => null,
            'credit' => $amount,
            'debit' => 0.0,
            'admin_bonus' => $bonusAmount,
            'balance' => $currentBalance + $amount,
        ]);
    }

    public function getReferralEarningTransactionId(int|string $referredCustomerId): string
    {
        return self::TYPE_EARNED_BY_REFERRAL.':'.$referredCustomerId;
    }

    /** @return array{postingResult: ?string, entry: array<string, mixed>} */
    public function recordReferralEarning(int|string $customerId, int|string $referredCustomerId, float $currentBalance, float $amount, ?string $businessModule = null): array
    {
        return $this->recordPostedEntry(attributes: [
            'user_id' => $customerId,
            'transaction_id' => $this->getReferralEarningTransactionId(referredCustomerId: $referredCustomerId),
            'reference' => self::REFERENCE_TYPES[self::TYPE_EARNED_BY_REFERRAL],
            'transaction_type' => self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
            'payment_method' => null,
            'business_module' => $businessModule,
            'credit' => $amount,
            'debit' => 0.0,
            'admin_bonus' => 0,
            'balance' => $currentBalance + $amount,
        ]);
    }

    /** @return array{postingResult: ?string, entry: array<string, mixed>} */
    private function recordPostedEntry(array $attributes): array
    {
        $recorded = new WalletTransactionRecordedEvent(entry: $this->stampEntryRow(entry: $this->model->newInstance($attributes)));

        event($recorded);

        return [
            'postingResult' => $recorded->postingResult,
            'entry' => $recorded->entry,
        ];
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        return $this->listQuery(null, $filters)->count();
    }

    public function getUsedTransactionTypes(int|string $customerId): array
    {
        return $this->walletLedgerQuery(customerId: (string) $customerId)
            ->where('user_id', $customerId)
            ->whereNotNull('transaction_type')
            ->distinct()
            ->pluck('transaction_type')
            ->all();
    }

    public function getTransactionTypes(): array
    {
        return [
            self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN => translate('Add fund by admin'),
            self::TRANSACTION_TYPE_ADD_FUND => translate('Add fund'),
            self::TRANSACTION_TYPE_ORDER_REFUND => translate('Order refund'),
            self::TRANSACTION_TYPE_LOYALTY_POINT => translate('Loyalty point'),
            self::TRANSACTION_TYPE_ORDER_PLACE => translate('Order place'),
            self::TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER => translate('Due payment for order'),
            self::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_ADMIN => translate('Return order amount by admin'),
            self::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_SELLER => translate('Return order amount by vendor'),
            self::TRANSACTION_TYPE_AUCTION_ENTRY_FEE => translate('Auction entry fee'),
            self::TRANSACTION_TYPE_AUCTION_CLAIM_PAYMENT => translate('Auction claim payment'),
            self::TRANSACTION_TYPE_AUCTION_COMMISSION_PAYMENT => translate('Auction commission payment'),
            self::TRANSACTION_TYPE_AUCTION_REFUND => translate('Auction refund'),
            self::TRANSACTION_TYPE_OPENING_BALANCE => translate('Opening balance'),
        ];
    }

    public function getFilterableTransactionTypes(): array
    {
        return array_diff_key($this->getTransactionTypes(), [self::TRANSACTION_TYPE_OPENING_BALANCE => true]);
    }

    public function isAdminWrittenReference(?string $transactionType, ?string $reference): bool
    {
        return $transactionType === self::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN
            && $reference !== null
            && $reference !== ''
            && ! in_array($reference, self::SYSTEM_REFERENCES, true);
    }

    public function createWalletEntry(
        int|string $customerId,
        float $currentBalance,
        float $amount,
        string $transactionType,
        ?string $reference = null,
        ?string $paymentMethod = null,
        ?float $loyaltyPointExchangeRate = null,
        float|int $addFundBonus = 0,
        ?string $businessModule = null,
        bool $isAmountInUsd = false,
        ?string $auctionOwnerType = null,
        int|string|null $auctionOwnerId = null,
    ): ?Model {
        if ($transactionType === self::TRANSACTION_TYPE_LOYALTY_POINT) {
            $creditAmount = $this->redeemedPointValue(point: $amount, pointsPerUsd: $loyaltyPointExchangeRate);

            if ($creditAmount === null) {
                return null;
            }

            $debitAmount = 0.0;
        } else {
            $credit = 0.0;
            $debit = 0.0;

            if (in_array($transactionType, self::DEBIT_TRANSACTION_TYPES, true)) {
                if ($amount <= 0) {
                    return null;
                }

                $debit = $amount;
            } elseif (in_array($transactionType, self::CUSTOMER_CREDIT_TRANSACTION_TYPES, true)) {
                if ($amount < 0) {
                    return null;
                }

                $credit = $amount;
            }

            $creditAmount = $isAmountInUsd ? $credit : Convert::usd($credit);
            $debitAmount = $isAmountInUsd ? $debit : Convert::usd($debit);
        }

        $entry = $this->model->newInstance([
            'user_id' => $customerId,
            'transaction_id' => (string) Str::uuid(),
            'transaction_type' => $transactionType,
            'business_module' => $businessModule,
            'reference' => $reference,
            'payment_method' => $paymentMethod,
            'admin_bonus' => $transactionType === self::TRANSACTION_TYPE_ADD_FUND ? $addFundBonus : 0,
            'credit' => $creditAmount,
            'debit' => $debitAmount,
            'balance' => $currentBalance + $creditAmount - $debitAmount,
        ]);

        if ($auctionOwnerType !== null && $auctionOwnerId !== null) {
            $entry->forceFill(['auction_owner_type' => $auctionOwnerType, 'auction_owner_id' => $auctionOwnerId]);
        }

        return $this->recordEntry(entry: $entry);
    }

    public function getBusinessModule(Model $transaction): string
    {
        if ($transaction['business_module'] !== null) {
            return $transaction['business_module'];
        }

        return in_array($transaction['transaction_type'], self::AUCTION_TRANSACTION_TYPES, true)
            ? BusinessModule::AUCTION
            : BusinessModule::RETAIL;
    }

    private function stampEntryRow(Model $entry): array
    {
        $entry->transaction_id = (string) ($entry->transaction_id ?: Str::uuid());
        $entry->created_at = $entry->created_at ?? now();
        $entry->updated_at = $entry->created_at;

        return [...$entry->getAttributes(), 'created_at' => (string) $entry->getAttributes()['created_at']];
    }

    private function redeemedPointValue(float $point, ?float $pointsPerUsd): ?float
    {
        if ($pointsPerUsd === null || $pointsPerUsd <= 0) {
            return null;
        }

        return $point / $pointsPerUsd;
    }

    public function getBonusSummary(?string $searchValue = null, array $filters = []): array
    {
        $totals = $this->listQuery($searchValue, [...$filters, self::FILTER_HAS_BONUS => true])
            ->selectRaw('COALESCE(SUM(admin_bonus), 0) as total_bonus, COALESCE(SUM(credit), 0) as total_top_up, COUNT(*) as top_up_count, COUNT(DISTINCT user_id) as customer_count')
            ->first();

        return [
            'total_bonus' => (float) ($totals?->total_bonus ?? 0),
            'total_top_up' => (float) ($totals?->total_top_up ?? 0),
            'top_up_count' => (int) ($totals?->top_up_count ?? 0),
            'customer_count' => (int) ($totals?->customer_count ?? 0),
        ];
    }

    public function getTransactionSummary(array $filters = []): array
    {
        $totals = $this->listQuery(null, $filters)
            ->selectRaw('sum(credit + admin_bonus) as total_credit, sum(debit) as total_debit')
            ->first();

        return [
            'credit' => (float) ($totals?->total_credit ?? 0),
            'debit' => (float) ($totals?->total_debit ?? 0),
        ];
    }

    private function applyCustomerTransactionTypes(Builder $query, array $requested): void
    {
        $referralReference = self::REFERENCE_TYPES[self::TYPE_EARNED_BY_REFERRAL];

        if (in_array(self::CUSTOMER_FILTER_AUCTION, $requested, true)) {
            $requested = [...$requested, ...self::AUCTION_TRANSACTION_TYPES];
        }

        $types = array_values(array_intersect(self::CUSTOMER_FILTERABLE_TRANSACTION_TYPES, $requested));
        $includesPaymentMethodFunds = in_array(self::TYPE_ADDED_VIA_PAYMENT_METHOD, $requested, true);
        $includesReferralEarnings = in_array(self::TYPE_EARNED_BY_REFERRAL, $requested, true);

        if ($types === [] && ! $includesPaymentMethodFunds && ! $includesReferralEarnings) {
            return;
        }

        $query->where(fn (Builder $inner) => $inner
            ->when($types !== [], fn (Builder $builder) => $builder->orWhere(fn (Builder $selected) => $selected
                ->whereIn('transaction_type', $types)
                ->where(fn (Builder $withoutReferralEarnings) => $withoutReferralEarnings
                    ->whereNull('reference')
                    ->orWhere('reference', '!=', $referralReference))))
            ->when($includesPaymentMethodFunds, fn (Builder $builder) => $builder
                ->orWhere('reference', self::REFERENCE_TYPES[self::TYPE_ADDED_VIA_PAYMENT_METHOD]))
            ->when($includesReferralEarnings, fn (Builder $builder) => $builder
                ->orWhere('reference', $referralReference)));
    }

    private function listQuery(?string $searchValue, array $filters): Builder
    {
        $createdBetween = $filters[self::FILTER_CREATED_BETWEEN] ?? [];
        $entryType = $filters[self::FILTER_ENTRY_TYPE] ?? null;
        $customerTransactionTypes = $filters[self::FILTER_CUSTOMER_TRANSACTION_TYPES] ?? [];
        $hasBonus = ! empty($filters[self::FILTER_HAS_BONUS]);
        unset(
            $filters[self::FILTER_CREATED_BETWEEN],
            $filters[self::FILTER_ENTRY_TYPE],
            $filters[self::FILTER_CUSTOMER_TRANSACTION_TYPES],
            $filters[self::FILTER_HAS_BONUS],
        );

        $query = $this->walletLedgerQuery(customerId: $this->filteredCustomerId(filters: $filters))
            ->when($hasBonus, fn (Builder $builder) => $builder->where('admin_bonus', '>', 0))
            ->when($entryType === self::ENTRY_DEBIT, fn (Builder $builder) => $builder->where('debit', '!=', 0))
            ->when($entryType === self::ENTRY_CREDIT, fn (Builder $builder) => $builder->where('debit', '=', 0))
            ->when($customerTransactionTypes, fn (Builder $builder) => $this->applyCustomerTransactionTypes($builder, (array) $customerTransactionTypes))
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('transaction_id', 'like', "%{$searchValue}%")
                    ->orWhere('reference', 'like', "%{$searchValue}%")
                    ->orWhereHas('user', function (Builder $user) use ($searchValue): void {
                        $user->where('f_name', 'like', "%{$searchValue}%")
                            ->orWhere('l_name', 'like', "%{$searchValue}%")
                            ->orWhereRaw("CONCAT(f_name, ' ', l_name) like ?", ["%{$searchValue}%"])
                            ->orWhere('email', 'like', "%{$searchValue}%");
                    });
            }))
            ->when($createdBetween[0] ?? null, fn (Builder $builder) => $builder->where('created_at', '>=', $createdBetween[0]))
            ->when($createdBetween[1] ?? null, fn (Builder $builder) => $builder->where('created_at', '<=', $createdBetween[1]));

        return $this->applyFilters($query, $filters);
    }

    private function filteredCustomerId(array $filters): ?string
    {
        $customerId = $filters[self::CUSTOMER_FILTER_KEY] ?? null;

        return is_int($customerId) || (is_string($customerId) && ctype_digit($customerId)) ? (string) $customerId : null;
    }

    private function filteredEntryIds(array $filters): ?array
    {
        $entryIds = $filters['id'] ?? null;

        return is_array($entryIds) && $entryIds !== [] ? array_values($entryIds) : null;
    }

    private function walletLedgerQuery(?string $customerId, ?array $entryIds = null): Builder
    {
        return $this->query()->fromSub($this->walletLedgerRows(customerId: $customerId, entryIds: $entryIds), $this->model->getTable());
    }

    private function walletLedgerRows(?string $customerId, ?array $entryIds = null): QueryBuilder
    {
        $journals = Table::name('journals');
        $bonus = 'COALESCE(journal_bonuses.amount, 0)';
        $journalBonuses = $this->model->getConnection()->table(Table::name('entries'))
            ->where('tag', LedgerTag::BONUS)
            ->when($entryIds !== null, fn (QueryBuilder $bonuses) => $bonuses->whereIn('journal_id', fn (QueryBuilder $journalIds) => $journalIds->select('journal_id')->from(Table::name('entries'))->whereIn('id', $entryIds)))
            ->groupBy('journal_id')
            ->selectRaw('journal_id, SUM(debit) AS amount');
        $posOrder = "EXISTS (SELECT 1 FROM orders o WHERE o.id = j.source_id AND o.order_type = 'POS')";
        $referenceByEvent = "CASE j.event WHEN '".LedgerEvent::REFERRAL_EARNED."' THEN '".self::TYPE_EARNED_BY_REFERRAL."'"
            ." WHEN '".LedgerEvent::ORDER_PAID."' THEN CASE WHEN {$posOrder} THEN 'order_place_in_pos' ELSE 'order payment' END"
            ." WHEN '".LedgerEvent::REFUND_APPROVED."' THEN '".self::TRANSACTION_TYPE_ORDER_REFUND."' WHEN '".LedgerEvent::REFUND_PAID_TO_WALLET."' THEN '".self::TRANSACTION_TYPE_ORDER_REFUND."' END";
        $typeByEvent = implode(' ', array_map(fn (string $event, string $type): string => "WHEN '{$event}' THEN '{$type}'", array_keys(self::LEDGER_TYPES_BY_EVENT), self::LEDGER_TYPES_BY_EVENT));

        return $this->model->getConnection()->table(Table::name('entries').' as e')
            ->join(Table::name('accounts').' as a', fn ($account) => $account->on('a.id', '=', 'e.account_id')->where('a.code', LedgerAccount::CUSTOMER_WALLET))
            ->join($journals.' as j', 'j.id', '=', 'e.journal_id')
            ->leftJoinSub($journalBonuses, 'journal_bonuses', 'journal_bonuses.journal_id', '=', 'j.id')
            ->where('e.party_type', LedgerAccount::PARTY_CUSTOMER)
            ->when($entryIds !== null, fn (QueryBuilder $rows) => $rows->whereIn('e.id', $entryIds))
            ->when($customerId !== null, fn ($rows) => $rows->where('e.party_id', $customerId), fn ($rows) => $rows->where('e.party_id', 'not like', 'guest:%'))
            ->whereRaw($this->activeJournalCondition(alias: 'j'))
            ->selectRaw('e.id AS id')
            ->selectRaw('CAST(e.party_id AS UNSIGNED) AS user_id')
            ->selectRaw("CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.wallet_transaction_id')), j.transaction_ref, j.number) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS transaction_id")
            ->selectRaw("CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.reference')), {$referenceByEvent}) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS reference")
            ->selectRaw("CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.wallet_type')), CASE j.event {$typeByEvent} ELSE j.event END) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS transaction_type")
            ->selectRaw('j.segment AS business_module')
            ->selectRaw("e.credit - {$bonus} AS credit")
            ->selectRaw('e.debit AS debit')
            ->selectRaw("{$bonus} AS admin_bonus")
            ->selectRaw('0 AS balance')
            ->selectRaw('j.payment_method AS payment_method')
            ->selectRaw('j.occurred_at AS created_at')
            ->selectRaw('j.occurred_at AS updated_at');
    }

    private function stampRunningBalances(Collection $transactions): void
    {
        if ($transactions->isEmpty()) {
            return;
        }

        $journals = Table::name('journals');
        $entries = Table::name('entries');
        $running = "(SELECT COALESCE(SUM(p.credit - p.debit), 0) FROM {$entries} p JOIN {$journals} pj ON pj.id = p.journal_id"
            .' WHERE p.account_id = e.account_id AND p.party_type = e.party_type AND p.party_id = e.party_id AND '.$this->activeJournalCondition(alias: 'pj')
            .' AND (pj.occurred_at < j.occurred_at OR (pj.occurred_at = j.occurred_at AND p.id <= e.id)))';

        $balances = $this->model->getConnection()->table($entries.' as e')
            ->join($journals.' as j', 'j.id', '=', 'e.journal_id')
            ->whereIn('e.id', $transactions->modelKeys())
            ->selectRaw("e.id AS id, {$running} AS balance")
            ->pluck('balance', 'id');

        $transactions->each(fn (Model $transaction) => $transaction->setAttribute('balance', $balances[$transaction->getKey()] ?? 0));
    }

    private function activeJournalCondition(string $alias): string
    {
        return "{$alias}.reversal_of_id IS NULL AND NOT EXISTS (SELECT 1 FROM ".Table::name('journals')." r_{$alias} WHERE r_{$alias}.reversal_of_id = {$alias}.id)";
    }

    public function chunkForLedgerBackfill(Closure $callback, int $chunkSize = 200): void
    {
        $this->query()->chunkById($chunkSize, $callback);
    }

    public function getForLedgerBackfill(int $afterId, int $limit): Collection
    {
        return $this->query()
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
