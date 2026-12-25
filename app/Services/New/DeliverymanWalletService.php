<?php

namespace App\Services\New;

use App\Models\DeliverymanWallet;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DeliverymanWalletService extends BaseService
{
    private const CASH_TOLERANCE = 0.000001;

    private const SETTLEABLE_CASH_SQL = 'LEAST(cash_in_hand, GREATEST(current_balance - pending_withdraw, 0))';

    public function __construct(DeliverymanWallet $deliverymanWallet)
    {
        parent::__construct($deliverymanWallet);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $query = $this->query()->with($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create([
            'delivery_man_id' => $data['delivery_man_id'],
            'current_balance' => $data['current_balance'] ?? 0,
            'cash_in_hand' => $data['cash_in_hand'] ?? 0,
            'pending_withdraw' => $data['pending_withdraw'] ?? 0,
            'total_withdraw' => $data['total_withdraw'] ?? 0,
        ]);
    }

    public function updateWhere(array $params, array $data): int
    {
        return $this->query()->where($params)->update($data);
    }

    public function incrementBalances(int $deliveryManId, float $currentBalance, float $cashInHand): int
    {
        return $this->query()
            ->where('delivery_man_id', $deliveryManId)
            ->increment('current_balance', $currentBalance, [
                'cash_in_hand' => DB::raw('cash_in_hand + '.$cashInHand),
            ]);
    }

    public function creditDeliveryEarning(int $deliverymanId, float $deliverymanCharge, float $cashInHand): void
    {
        $this->query()->insertOrIgnore([
            'delivery_man_id' => $deliverymanId,
            'current_balance' => 0,
            'cash_in_hand' => 0,
            'pending_withdraw' => 0,
            'total_withdraw' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->incrementBalances(deliveryManId: $deliverymanId, currentBalance: $deliverymanCharge, cashInHand: $cashInHand);
    }

    /**
     * @return array{current_balance: float, cash_in_hand: float, pending_withdraw: float, total_withdraw: float, withdrawable_balance: float, total_earn: float, adjustable_amount: float, collectable_cash: float}
     */
    public function getBalanceSummary(int $deliverymanId): array
    {
        return $this->balancesOf(wallet: $this->findBy(params: ['delivery_man_id' => $deliverymanId]));
    }

    /**
     * @return array{current_balance: float, cash_in_hand: float, pending_withdraw: float, total_withdraw: float, withdrawable_balance: float, total_earn: float, adjustable_amount: float, collectable_cash: float}
     */
    private function balancesOf(?Model $wallet): array
    {
        $currentBalance = (float) ($wallet->current_balance ?? 0);
        $cashInHand = (float) ($wallet->cash_in_hand ?? 0);
        $pendingWithdraw = (float) ($wallet->pending_withdraw ?? 0);
        $totalWithdraw = (float) ($wallet->total_withdraw ?? 0);

        $adjustableAmount = $this->adjustableAmount(currentBalance: $currentBalance, cashInHand: $cashInHand, pendingWithdraw: $pendingWithdraw);

        return [
            'current_balance' => $currentBalance,
            'cash_in_hand' => $cashInHand,
            'pending_withdraw' => $pendingWithdraw,
            'total_withdraw' => $totalWithdraw,
            'withdrawable_balance' => max(0, $currentBalance - ($cashInHand + $pendingWithdraw)),
            'total_earn' => $currentBalance + $totalWithdraw,
            'adjustable_amount' => $adjustableAmount,
            'collectable_cash' => max(0, $cashInHand - $adjustableAmount),
        ];
    }

    public function adjustableAmount(float $currentBalance, float $cashInHand, float $pendingWithdraw): float
    {
        $amount = min($cashInHand, max(0, $currentBalance - $pendingWithdraw));

        return $amount > self::CASH_TOLERANCE ? $amount : 0.0;
    }

    public function settleWithdraw(int $deliverymanId, float $amount, bool $isApproved): bool
    {
        $query = $this->query()
            ->where('delivery_man_id', $deliverymanId)
            ->where('pending_withdraw', '>=', $amount);

        if (! $isApproved) {
            return $query->decrement('pending_withdraw', $amount) > 0;
        }

        return $query->where('current_balance', '>=', $amount)->update([
            'pending_withdraw' => DB::raw('pending_withdraw - '.$amount),
            'current_balance' => DB::raw('current_balance - '.$amount),
            'total_withdraw' => DB::raw('total_withdraw + '.$amount),
        ]) > 0;
    }

    public function deductCashInHand(int $deliverymanId, float $amount): bool
    {
        return $this->query()
            ->where('delivery_man_id', $deliverymanId)
            ->where('cash_in_hand', '>=', $amount - self::CASH_TOLERANCE)
            ->whereRaw('cash_in_hand - '.self::SETTLEABLE_CASH_SQL.' >= ?', [$amount - self::CASH_TOLERANCE])
            ->update(['cash_in_hand' => DB::raw('GREATEST(cash_in_hand - '.$amount.', 0)')]) > 0;
    }

    public function settleEarningsAgainstHeldCash(int $deliverymanId): ?string
    {
        $wallet = $this->query()
            ->where('delivery_man_id', $deliverymanId)
            ->select('id')
            ->selectRaw(self::SETTLEABLE_CASH_SQL.' as settleable_cash')
            ->selectRaw('cash_in_hand - '.self::SETTLEABLE_CASH_SQL.' as collectable_cash')
            ->lockForUpdate()
            ->first();

        $settleableCash = (string) ($wallet?->settleable_cash ?? '0');

        if ($wallet === null || ! is_numeric($settleableCash) || (float) $settleableCash <= self::CASH_TOLERANCE || (float) $wallet->collectable_cash > self::CASH_TOLERANCE) {
            return null;
        }

        $this->query()->whereKey($wallet->id)->update([
            'cash_in_hand' => 0,
            'current_balance' => DB::raw('GREATEST(current_balance - '.$settleableCash.', 0)'),
            'total_withdraw' => DB::raw('total_withdraw + '.$settleableCash),
        ]);

        return $settleableCash;
    }

    public function cashToCollect(int $deliverymanId, float $requestedAmount): ?float
    {
        $wallet = $this->findBy(params: ['delivery_man_id' => $deliverymanId]);

        if ($wallet === null) {
            return null;
        }

        return $this->collectableCash(
            cashInHand: $this->balancesOf(wallet: $wallet)['collectable_cash'],
            requestedAmount: $requestedAmount,
            usdPerDisplayUnit: (float) currencyConverter(amount: 1),
        );
    }

    public function collectableCash(float $cashInHand, float $requestedAmount, float $usdPerDisplayUnit): ?float
    {
        $usdPerDisplayUnit = $usdPerDisplayUnit > 0 ? $usdPerDisplayUnit : 1;
        $shownCashInHand = roundCurrencyHalfUp(amount: $cashInHand / $usdPerDisplayUnit);
        $requested = roundCurrencyHalfUp(amount: $requestedAmount);

        if ($requested <= 0 || $requested > $shownCashInHand) {
            return null;
        }

        if ($requested >= $shownCashInHand) {
            return $cashInHand;
        }

        return min($requested * $usdPerDisplayUnit, $cashInHand);
    }

    public function reservePendingWithdraw(int $deliverymanId, float $amount): bool
    {
        return $this->query()
            ->where('delivery_man_id', $deliverymanId)
            ->whereRaw('(current_balance - cash_in_hand - pending_withdraw) >= ?', [$amount])
            ->increment('pending_withdraw', $amount) > 0;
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
        $query = $this->query()->with($relations)->withCount($withCount)->latest();

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }
}
