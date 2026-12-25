<?php

namespace App\Services\New;

use App\Models\SellerWallet;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class VendorWalletService extends BaseService
{
    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public const DIRECTION_CREDIT = 1;

    public const DIRECTION_DEBIT = -1;

    public const ACTION_PAY_DUE = 'pay_due';

    public const ACTION_WALLET_ADJUSTMENT = 'wallet_adjustment';

    public const ACTION_WITHDRAW = 'withdraw';

    public const ACTION_NONE = 'none';

    public const AMOUNT_EPSILON = 0.000001;

    private const OPENING_BALANCES = [
        'withdrawn' => 0,
        'commission_given' => 0,
        'commission_due' => 0,
        'total_earning' => 0,
        'pending_withdraw' => 0,
        'delivery_charge_earned' => 0,
        'collected_cash' => 0,
    ];

    public function __construct(SellerWallet $sellerWallet)
    {
        parent::__construct($sellerWallet);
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
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->whereHas('seller', function (Builder $seller) use ($searchValue): void {
                $seller->where('f_name', 'like', "%{$searchValue}%")
                    ->orWhere('l_name', 'like', "%{$searchValue}%");
            }));

        match ($sortBy) {
            self::SORT_LATEST => $query->latest(),
            self::SORT_OLDEST => $query->oldest(),
            default => $query->latest(),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($this->walletColumns($data));
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update($this->walletColumns($data));

        return $record->refresh();
    }

    public function createForSeller(int $sellerId): ?Model
    {
        return $this->query()->firstOrCreate(['seller_id' => $sellerId], self::OPENING_BALANCES);
    }

    public function applySettlementDeltas(int $sellerId, array $deltas, int $direction): void
    {
        DB::transaction(function () use ($sellerId, $deltas, $direction): void {
            $wallet = $this->lockOrOpenForSeller(sellerId: $sellerId);

            if ($direction === self::DIRECTION_DEBIT && isset($deltas['commission_due'])) {
                $deltas = $this->withPaidCommissionDueReversedFromGiven(wallet: $wallet, deltas: $deltas);
            }

            foreach ($deltas as $column => $amount) {
                $wallet->{$column} += $direction * $amount;
            }

            $wallet->save();
        });
    }

    private function withPaidCommissionDueReversedFromGiven(Model $wallet, array $deltas): array
    {
        $reversibleDue = min((float) $deltas['commission_due'], max(0, (float) $wallet->commission_due));
        $deltas['commission_given'] = ($deltas['commission_given'] ?? 0) + (float) $deltas['commission_due'] - $reversibleDue;
        $deltas['commission_due'] = $reversibleDue;

        return $deltas;
    }

    private function lockOrOpenForSeller(int $sellerId): Model
    {
        if (! $this->exists(params: ['seller_id' => $sellerId])) {
            $this->query()->upsert(values: [['seller_id' => $sellerId] + self::OPENING_BALANCES], uniqueBy: ['seller_id'], update: ['seller_id']);
        }

        return $this->query()->where('seller_id', $sellerId)->lockForUpdate()->first();
    }

    public function getSummary(int $sellerId, ?array $auctionWallet, float $payableCommissionDue = 0.0, bool $isCommissionDuePaymentInReview = false): array
    {
        $wallet = $this->findBy(params: ['seller_id' => $sellerId]);
        $withdrawableBalance = (float) ($wallet?->total_earning ?? 0);
        $commissionGiven = (float) ($wallet?->commission_given ?? 0) + (float) ($auctionWallet['commission_paid_outside_vendor_wallet'] ?? 0);
        $auctionCommissionDue = (float) ($auctionWallet['commission_due'] ?? 0);
        $commissionDue = (float) ($wallet?->commission_due ?? 0) + $auctionCommissionDue;
        $auctionBalance = $auctionWallet === null ? null : (float) $auctionWallet['auction_balance'];
        $isWithdrawLocked = $auctionWallet !== null && ($auctionCommissionDue > 0 || $auctionBalance > 0);
        $adjustableBalance = $withdrawableBalance + max(0.0, (float) $auctionBalance);
        $canPayCommissionDueFromBalance = $payableCommissionDue >= self::AMOUNT_EPSILON && $adjustableBalance + self::AMOUNT_EPSILON >= $payableCommissionDue;

        return [
            'withdrawableBalance' => $withdrawableBalance,
            'pendingWithdraw' => (float) ($wallet?->pending_withdraw ?? 0),
            'withdrawn' => (float) ($wallet?->withdrawn ?? 0),
            'commissionTotal' => $commissionGiven + $commissionDue,
            'commissionGiven' => $commissionGiven,
            'commissionDue' => $commissionDue,
            'auctionCommissionDue' => $auctionCommissionDue,
            'auctionBalance' => $auctionBalance,
            'isWithdrawLocked' => $isWithdrawLocked,
            'withdrawAction' => match (true) {
                $auctionCommissionDue > 0 => self::ACTION_PAY_DUE,
                $isWithdrawLocked => self::ACTION_WALLET_ADJUSTMENT,
                $commissionDue >= self::AMOUNT_EPSILON => self::ACTION_PAY_DUE,
                $withdrawableBalance > 0 => self::ACTION_WITHDRAW,
                default => self::ACTION_NONE,
            },
            'deliveryChargeEarned' => (float) ($wallet?->delivery_charge_earned ?? 0),
            'totalTaxCollected' => (float) ($wallet?->total_tax_collected ?? 0),
            'collectedCash' => (float) ($wallet?->collected_cash ?? 0),
            'hasCommissionDue' => $commissionDue >= self::AMOUNT_EPSILON,
            'payableCommissionDue' => $payableCommissionDue,
            'canPayCommissionDue' => $payableCommissionDue >= self::AMOUNT_EPSILON && ! $isCommissionDuePaymentInReview,
            'canPayCommissionDueFromBalance' => $canPayCommissionDueFromBalance,
            'balanceAfterAdjustment' => $canPayCommissionDueFromBalance ? max(0.0, $adjustableBalance - $payableCommissionDue) : null,
            'isCommissionDuePaymentInReview' => $isCommissionDuePaymentInReview,
        ];
    }

    public function getLockedTotalEarning(int $sellerId): float
    {
        return (float) $this->lockOrOpenForSeller(sellerId: $sellerId)->total_earning;
    }

    public function findLockedForSeller(int $sellerId): Model
    {
        return $this->lockOrOpenForSeller(sellerId: $sellerId);
    }

    public function payCommissionDue(int $sellerId, float $amount, bool $isPaidFromBalance): bool
    {
        if ($amount < self::AMOUNT_EPSILON) {
            return true;
        }

        return DB::transaction(function () use ($sellerId, $amount, $isPaidFromBalance): bool {
            $wallet = $this->lockOrOpenForSeller(sellerId: $sellerId);

            if ($amount > (float) $wallet->commission_due + self::AMOUNT_EPSILON) {
                return false;
            }

            if ($isPaidFromBalance && $amount > (float) $wallet->total_earning + self::AMOUNT_EPSILON) {
                return false;
            }

            $wallet->commission_due = max(0, (float) $wallet->commission_due - $amount);
            $wallet->commission_given += $amount;
            $wallet->collected_cash = max(0, (float) $wallet->collected_cash - $amount);

            if ($isPaidFromBalance) {
                $wallet->total_earning -= $amount;
            }

            $wallet->save();
            $this->forgetEarningReportsWhenWritten(writtenCount: 1);

            return true;
        });
    }

    public function payCommissionFromEarning(int $sellerId, float $amount): bool
    {
        return DB::transaction(function () use ($sellerId, $amount): bool {
            $isPaid = $this->query()
                ->where('seller_id', $sellerId)
                ->where('total_earning', '>=', $amount)
                ->decrement('total_earning', $amount) > 0;

            if ($isPaid) {
                $this->query()->where('seller_id', $sellerId)->increment('commission_given', $amount);
                $this->forgetEarningReportsWhenWritten(writtenCount: 1);
            }

            return $isPaid;
        });
    }

    public function incrementTotalEarning(int $sellerId, float|int $amount): int
    {
        return $this->forgetEarningReportsWhenWritten(writtenCount: $this->query()->where('seller_id', $sellerId)->increment('total_earning', $amount));
    }

    public function decrementTotalEarning(int $sellerId, float|int $amount): int
    {
        return $this->forgetEarningReportsWhenWritten(writtenCount: $this->query()->where('seller_id', $sellerId)->decrement('total_earning', $amount));
    }

    public function deductCollectedCash(int $sellerId, float $amount): bool
    {
        return $this->query()
            ->where('seller_id', $sellerId)
            ->where('collected_cash', '>=', $amount)
            ->decrement('collected_cash', $amount) > 0;
    }

    public function settleCommissionDueFromCollectedCash(int $sellerId, float $collectedAmount): float
    {
        return DB::transaction(function () use ($sellerId, $collectedAmount): float {
            $wallet = $this->lockOrOpenForSeller(sellerId: $sellerId);
            $paidCommission = min($collectedAmount, max(0, (float) $wallet->commission_due));

            if ($paidCommission > 0) {
                $wallet->commission_due -= $paidCommission;
                $wallet->commission_given += $paidCommission;
                $wallet->save();
            }

            return $paidCommission;
        });
    }

    public function addCollectedCash(int $sellerId, float $amount): int
    {
        return $this->query()->where('seller_id', $sellerId)->increment('collected_cash', $amount);
    }

    public function getCollectedCash(int $sellerId): float
    {
        return (float) ($this->query()->where('seller_id', $sellerId)->value('collected_cash') ?? 0);
    }

    public function reserveWithdraw(int $sellerId, float $amount): bool
    {
        return DB::transaction(function () use ($sellerId, $amount): bool {
            $isReserved = $this->query()
                ->where('seller_id', $sellerId)
                ->where('total_earning', '>=', $amount)
                ->decrement('total_earning', $amount) > 0;

            if ($isReserved) {
                $this->query()->where('seller_id', $sellerId)->increment('pending_withdraw', $amount);
                $this->forgetEarningReportsWhenWritten(writtenCount: 1);
            }

            return $isReserved;
        });
    }

    public function settleWithdraw(int $sellerId, float $amount, bool $isApproved): bool
    {
        if (! $isApproved) {
            return $this->releaseWithdraw(sellerId: $sellerId, amount: $amount);
        }

        return DB::transaction(function () use ($sellerId, $amount): bool {
            $isSettled = $this->query()
                ->where('seller_id', $sellerId)
                ->where('pending_withdraw', '>=', $amount)
                ->decrement('pending_withdraw', $amount) > 0;

            if ($isSettled) {
                $this->query()->where('seller_id', $sellerId)->increment('withdrawn', $amount);
            }

            return $isSettled;
        });
    }

    public function releaseWithdraw(int $sellerId, float $amount): bool
    {
        return DB::transaction(function () use ($sellerId, $amount): bool {
            $isReleased = $this->query()
                ->where('seller_id', $sellerId)
                ->where('pending_withdraw', '>=', $amount)
                ->decrement('pending_withdraw', $amount) > 0;

            if ($isReleased) {
                $this->incrementTotalEarning(sellerId: $sellerId, amount: $amount);
            }

            return $isReleased;
        });
    }

    public function updateWhere(array $params, array $data): int
    {
        $updatedCount = $this->query()->where($params)->update($data);

        return array_key_exists('total_earning', $data) ? $this->forgetEarningReportsWhenWritten(writtenCount: $updatedCount) : $updatedCount;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $isWritten = (bool) $this->query()->updateOrInsert($params, $data);

        if ($isWritten && array_key_exists('total_earning', $data)) {
            $this->forgetEarningReportsWhenWritten(writtenCount: 1);
        }

        return $isWritten;
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $record->delete();
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function hasCommissionDue(int $sellerId): bool
    {
        return (float) ($this->query()->where('seller_id', $sellerId)->value('commission_due') ?? 0) >= self::AMOUNT_EPSILON;
    }

    public function isAdminCommissionCleared(int $sellerId, float|int $adminCommissionEarned): bool
    {
        return $adminCommissionEarned >= ($this->findBy(params: ['seller_id' => $sellerId])?->admin_commission ?? 0);
    }

    private function walletColumns(array $data): array
    {
        return array_filter([
            'seller_id' => $data['seller_id'] ?? null,
            'total_earning' => $data['total_earning'] ?? null,
            'withdrawn' => $data['withdrawn'] ?? null,
            'commission_given' => $data['commission_given'] ?? null,
            'commission_due' => $data['commission_due'] ?? null,
            'pending_withdraw' => $data['pending_withdraw'] ?? null,
            'delivery_charge_earned' => $data['delivery_charge_earned'] ?? null,
            'collected_cash' => $data['collected_cash'] ?? null,
            'total_tax_collected' => $data['total_tax_collected'] ?? null,
        ], static fn ($value) => $value !== null);
    }

    private function forgetEarningReportsWhenWritten(int $writtenCount): int
    {
        if ($writtenCount > 0) {
            CacheGroupObserver::forgetGroupsOf(model: SellerWallet::class, changedColumns: ['total_earning']);
        }

        return $writtenCount;
    }
}
