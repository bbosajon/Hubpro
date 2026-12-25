<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService;
use App\Services\New\RefundRequestService;
use App\Services\New\WithdrawRequestService;
use Closure;

class WalletBuilder extends Builder
{
    public const DAYS_PER_WEEK = 7;

    private const DAYS_BEFORE_UNIX_EPOCH = 719528;

    private const PAYMENT_METHOD_POS_CASH = 'cash';

    public const CASH_PAYMENT_METHODS = [OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, self::PAYMENT_METHOD_POS_CASH];

    public const SECONDS_PER_DAY = 86400;

    private const PARTY_CHUNK_SIZE = 500;

    private const DELIVERY_MAN_SHARE = 0.15;

    private const DECIDED_STATUS_WEIGHTS = [WithdrawRequestService::APPROVAL_APPROVED => 88, WithdrawRequestService::APPROVAL_DENIED => 12];

    private const PENDING_WINDOW_DAYS = 21;

    private const PENDING_SHARE = 0.6;

    private const MINIMUM_WITHDRAW = 20.0;

    private const MINIMUM_CASH_COLLECTION = 10.0;

    public const DELIVERY_MAN_COLLECTION_DAYS = 3;

    public function name(): string
    {
        return 'wallets';
    }

    public function primaryTable(): string
    {
        return 'withdraw_requests';
    }

    public function tables(): array
    {
        return ['withdraw_requests', 'vendor_cash_collections'];
    }

    public function plannedRowCount(): int
    {
        return $this->volume->count('withdraw_requests') + $this->volume->count('vendor_cash_collections');
    }

    public function build(): void
    {
        $this->buildMissingSteps();
    }

    protected function steps(): array
    {
        return [
            'withdraw_requests' => function (): void {
                $this->buildSellerWithdraws();
                $this->buildDeliveryManWallets();
            },
            'vendor_cash_collections' => fn () => $this->buildVendorCashCollections(),
        ];
    }

    public static function weekStart(int $week): int
    {
        return mktime(0, 0, 0, 1, 1 + $week * self::DAYS_PER_WEEK - self::DAYS_BEFORE_UNIX_EPOCH, 1970);
    }

    public static function getDeliveryManCollectionDeadline(int $week): int
    {
        return self::weekStart(week: $week + 1) + self::DELIVERY_MAN_COLLECTION_DAYS * self::SECONDS_PER_DAY;
    }

    private function buildSellerWithdraws(): void
    {
        $odds = min(1.0, $this->volume->count('withdraw_requests') * (1 - self::DELIVERY_MAN_SHARE) / max(1, $this->countSellerEarningWeeks()));

        $this->eachSellerWeeks(simulate: fn (int $sellerId, array $weeks, float $refunds): array => $this->simulateSellerWithdraws(sellerId: $sellerId, weeks: $weeks, refunds: $refunds, odds: $odds));
    }

    private function buildVendorCashCollections(): void
    {
        $odds = min(1.0, $this->volume->count('vendor_cash_collections') / max(1, $this->countVendorCashWeeks()));

        $this->eachSellerWeeks(simulate: fn (int $sellerId, array $weeks, float $refunds): array => $this->simulateVendorCashCollections(sellerId: $sellerId, weeks: $weeks, odds: $odds));
    }

    private function eachSellerWeeks(Closure $simulate): void
    {
        foreach (array_chunk($this->registry->allSellerIds(), self::PARTY_CHUNK_SIZE) as $chunk) {
            $refundsBySeller = $this->getSellerRefunds(fromId: min($chunk), toId: max($chunk));
            $wallets = [];

            foreach ($this->getSellerWeeks(fromId: min($chunk), toId: max($chunk)) as $sellerId => $weeks) {
                $wallets[] = $simulate(sellerId: $sellerId, weeks: $weeks, refunds: $refundsBySeller[$sellerId] ?? 0.0);
            }

            $this->writer->flushAll();
            $this->upsertWallets(table: 'seller_wallets', key: 'seller_id', wallets: $wallets);
        }
    }

    private function simulateSellerWithdraws(int $sellerId, array $weeks, float $refunds, float $odds): array
    {
        $state = ['earned' => 0.0, 'approved' => 0.0, 'pending' => 0.0, 'delivery_charge' => 0.0, 'tax' => 0.0];

        foreach ($weeks as $week => $figures) {
            $state['earned'] += $figures['earning'];
            $state['delivery_charge'] += $figures['delivery_charge'];
            $state['tax'] += $figures['tax'];
            $requestedAt = $this->momentInWeek(week: $week + 1, earliestDay: 1);

            if ($requestedAt !== null && $this->random->chance($odds)) {
                $state = $this->requestSellerWithdraw(sellerId: $sellerId, state: $state, available: $state['earned'] - $refunds - $state['approved'] - $state['pending'], requestedAt: $requestedAt);
            }
        }

        return [
            'seller_id' => $sellerId,
            'total_earning' => $this->money(max(0.0, $state['earned'] - $refunds - $state['approved'] - $state['pending'])),
            'withdrawn' => $this->money($state['approved']),
            'pending_withdraw' => $this->money($state['pending']),
            'delivery_charge_earned' => $this->money($state['delivery_charge']),
            'total_tax_collected' => $this->money($state['tax']),
        ];
    }

    private function simulateVendorCashCollections(int $sellerId, array $weeks, float $odds): array
    {
        $state = ['commission_given' => 0.0, 'commission_due' => 0.0, 'cash' => 0.0];

        foreach ($weeks as $week => $figures) {
            $state['commission_given'] += $figures['commission_given'];
            $state['commission_due'] += $figures['commission_due'];
            $state['cash'] += $figures['vendor_cash'];
            $collectedAt = $this->momentInWeek(week: $week + 1, earliestDay: 0);

            if ($collectedAt !== null && $state['cash'] >= self::MINIMUM_CASH_COLLECTION && $this->random->chance($odds)) {
                $state = $this->collectVendorCash(sellerId: $sellerId, state: $state, collectedAt: $collectedAt);
            }
        }

        return [
            'seller_id' => $sellerId,
            'commission_given' => $this->money($state['commission_given']),
            'commission_due' => $this->money($state['commission_due']),
            'collected_cash' => $this->money($state['cash']),
        ];
    }

    private function requestSellerWithdraw(int $sellerId, array $state, float $available, int $requestedAt): array
    {
        $amount = $this->floorMoney($available * $this->random->float(0.3, 0.8));

        if ($amount < self::MINIMUM_WITHDRAW) {
            return $state;
        }

        $status = $this->addWithdrawRequest(party: ['seller_id' => $sellerId, 'delivery_man_id' => null], amount: $amount, requestedAt: $requestedAt);
        $state[$status === WithdrawRequestService::APPROVAL_APPROVED ? 'approved' : 'pending'] += $status === WithdrawRequestService::APPROVAL_DENIED ? 0.0 : $amount;

        return $state;
    }

    private function collectVendorCash(int $sellerId, array $state, int $collectedAt): array
    {
        $amount = $this->floorMoney(min($state['cash'], max($state['commission_due'], $state['cash'] * $this->random->float(0.4, 1.0))));
        $settledCommission = min($amount, max(0.0, $state['commission_due']));
        $adminIds = $this->registry->adminIds();

        $this->writer->add('vendor_cash_collections', [
            'seller_id' => $sellerId,
            'amount' => $amount,
            'collected_by' => $adminIds === [] ? null : $this->random->pick($adminIds),
            'note' => $this->random->chance(0.4) ? 'Cash collected during the weekly settlement.' : null,
            ...$this->timestamps($collectedAt),
        ]);

        $state['cash'] -= $amount;
        $state['commission_due'] -= $settledCommission;
        $state['commission_given'] += $settledCommission;

        return $state;
    }

    private function buildDeliveryManWallets(): void
    {
        $deliveryMenIds = array_merge(...array_values($this->registry->deliveryMenByOwner()) ?: [[]]);
        $weekCount = $this->countDeliveryManWeeks();

        if ($deliveryMenIds === [] || $weekCount === 0) {
            return;
        }

        sort($deliveryMenIds);
        $odds = min(1.0, $this->volume->count('withdraw_requests') * self::DELIVERY_MAN_SHARE / $weekCount);

        foreach (array_chunk($deliveryMenIds, self::PARTY_CHUNK_SIZE) as $chunk) {
            $wallets = [];

            foreach ($this->getDeliveryManWeeks(fromId: min($chunk), toId: max($chunk)) as $deliveryManId => $weeks) {
                $wallets[] = $this->simulateDeliveryManWallet(deliveryManId: $deliveryManId, weeks: $weeks, odds: $odds);
            }

            $this->writer->flushAll();
            $this->upsertWallets(table: 'deliveryman_wallets', key: 'delivery_man_id', wallets: $wallets);
        }
    }

    private function simulateDeliveryManWallet(int $deliveryManId, array $weeks, float $odds): array
    {
        $earned = 0.0;
        $approved = 0.0;
        $pending = 0.0;
        $uncollectedCash = 0.0;

        foreach ($weeks as $week => $figures) {
            $earned += $figures['charge'];
            $requestedAt = $this->momentInWeek(week: $week + 1, earliestDay: self::DELIVERY_MAN_COLLECTION_DAYS);
            $uncollectedCash += self::getDeliveryManCollectionDeadline(week: $week) <= $this->timeline->now() ? 0.0 : $figures['cash'];

            if ($requestedAt === null || ! $this->random->chance($odds)) {
                continue;
            }

            $cashInHand = $weeks[$week + 1]['cash'] ?? 0.0;
            $amount = $this->floorMoney(($earned - $approved - $pending - $cashInHand) * $this->random->float(0.4, 0.9));

            if ($amount < self::MINIMUM_WITHDRAW) {
                continue;
            }

            $status = $this->addWithdrawRequest(party: ['seller_id' => null, 'delivery_man_id' => $deliveryManId], amount: $amount, requestedAt: $requestedAt);
            $approved += $status === WithdrawRequestService::APPROVAL_APPROVED ? $amount : 0.0;
            $pending += $status === WithdrawRequestService::APPROVAL_PENDING ? $amount : 0.0;
        }

        return [
            'delivery_man_id' => $deliveryManId,
            'current_balance' => $this->money($earned - $approved),
            'cash_in_hand' => $this->money($uncollectedCash),
            'pending_withdraw' => $this->money($pending),
            'total_withdraw' => $this->money($approved),
        ];
    }

    private function addWithdrawRequest(array $party, float $amount, int $requestedAt): int
    {
        $status = $this->resolveWithdrawStatus(requestedAt: $requestedAt);
        $adminIds = $this->registry->adminIds();

        $this->writer->add('withdraw_requests', [
            ...$party,
            'admin_id' => $status === WithdrawRequestService::APPROVAL_PENDING || $adminIds === [] ? null : $this->random->pick($adminIds),
            'amount' => $amount,
            'withdrawal_method_id' => $this->registry->withdrawalMethodId(),
            'withdrawal_method_fields' => $this->json(['account_name' => $this->firstName().' '.$this->lastName(), 'account_number' => (string) $this->random->int(100000000, 999999999)]),
            'transaction_note' => $status === WithdrawRequestService::APPROVAL_DENIED ? 'Account details do not match.' : null,
            'approved' => $status,
            'request_method_type' => WithdrawRequestService::REQUEST_METHOD_TYPE_SYSTEM,
            ...$this->timestamps($requestedAt, $status === WithdrawRequestService::APPROVAL_PENDING ? $requestedAt : $this->timeline->plusHours($requestedAt, 6, 96)),
        ]);

        return $status;
    }

    private function resolveWithdrawStatus(int $requestedAt): int
    {
        if ($this->timeline->ageInDays($requestedAt) <= self::PENDING_WINDOW_DAYS && $this->random->chance(self::PENDING_SHARE)) {
            return WithdrawRequestService::APPROVAL_PENDING;
        }

        return (int) $this->random->weighted(self::DECIDED_STATUS_WEIGHTS);
    }

    private function momentInWeek(int $week, int $earliestDay): ?int
    {
        $from = self::weekStart(week: $week) + $earliestDay * self::SECONDS_PER_DAY;

        if ($from > $this->timeline->now()) {
            return null;
        }

        return $this->timeline->between($from, min(self::weekStart(week: $week + 1) - 1, $this->timeline->now()));
    }

    private function getSellerWeeks(int $fromId, int $toId): array
    {
        $cashKept = $this->cashKeptBySellerCondition();
        $rows = $this->connection()->select(
            "SELECT t.seller_id, FLOOR(TO_DAYS(t.updated_at) / ?) AS week,
                SUM(IF({$cashKept}, 0, t.seller_amount)) AS earning,
                SUM(IF({$cashKept}, 0, t.admin_commission)) AS commission_given,
                SUM(IF({$cashKept}, t.admin_commission, 0)) AS commission_due,
                SUM(IF({$cashKept} AND o.delivery_man_id IS NULL, o.order_amount, 0)) AS vendor_cash,
                SUM(t.delivery_charge) AS delivery_charge,
                SUM(t.tax) AS tax
            FROM order_transactions t
            JOIN orders o ON o.id = t.order_id
            WHERE t.seller_id BETWEEN ? AND ? AND t.id > ? AND t.seller_is = ? AND t.status = ?
            GROUP BY t.seller_id, week
            ORDER BY t.seller_id, week",
            [self::DAYS_PER_WEEK, $fromId, $toId, $this->registry->baseline('order_transactions'), OrderTransactionService::SELLER_IS_SELLER, OrderTransactionService::STATUS_DISBURSE],
        );

        $weeks = [];

        foreach ($rows as $row) {
            $weeks[(int) $row->seller_id][(int) $row->week] = [
                'earning' => (float) $row->earning,
                'commission_given' => (float) $row->commission_given,
                'commission_due' => (float) $row->commission_due,
                'vendor_cash' => (float) $row->vendor_cash,
                'delivery_charge' => (float) $row->delivery_charge,
                'tax' => (float) $row->tax,
            ];
        }

        return $weeks;
    }

    private function getSellerRefunds(int $fromId, int $toId): array
    {
        $rows = $this->connection()->select(
            'SELECT o.seller_id, SUM(r.amount - COALESCE(r.admin_commission_share, 0) + COALESCE(r.platform_coupon_share, 0)) AS amount
            FROM orders o
            JOIN refund_requests r ON r.order_id = o.id
            WHERE o.seller_is = ? AND o.seller_id BETWEEN ? AND ? AND o.id > ? AND r.status IN (?, ?)
            GROUP BY o.seller_id',
            [OrderService::SELLER_IS_SELLER, $fromId, $toId, $this->registry->baseline('orders'), RefundRequestService::STATUS_APPROVED, RefundRequestService::STATUS_REFUNDED],
        );

        return array_combine(array_map(static fn (object $row): int => (int) $row->seller_id, $rows), array_map(static fn (object $row): float => (float) $row->amount, $rows));
    }

    private function getDeliveryManWeeks(int $fromId, int $toId): array
    {
        $cashMethods = implode(', ', array_fill(0, count(self::CASH_PAYMENT_METHODS), '?'));
        $rows = $this->connection()->select(
            "SELECT delivery_man_id, FLOOR(TO_DAYS(updated_at) / ?) AS week, SUM(deliveryman_charge) AS charge,
                SUM(IF(payment_method IN ({$cashMethods}), order_amount, 0)) AS cash
            FROM orders
            WHERE delivery_man_id BETWEEN ? AND ? AND id > ? AND order_status = ?
            GROUP BY delivery_man_id, week
            ORDER BY delivery_man_id, week",
            [self::DAYS_PER_WEEK, ...self::CASH_PAYMENT_METHODS, $fromId, $toId, $this->registry->baseline('orders'), OrderService::STATUS_DELIVERED],
        );

        $weeks = [];

        foreach ($rows as $row) {
            $weeks[(int) $row->delivery_man_id][(int) $row->week] = ['charge' => (float) $row->charge, 'cash' => (float) $row->cash];
        }

        return $weeks;
    }

    private function countSellerEarningWeeks(): int
    {
        return (int) $this->connection()->selectOne(
            'SELECT COUNT(DISTINCT seller_id, FLOOR(TO_DAYS(updated_at) / ?)) AS weeks FROM order_transactions WHERE id > ? AND seller_is = ? AND status = ?',
            [self::DAYS_PER_WEEK, $this->registry->baseline('order_transactions'), OrderTransactionService::SELLER_IS_SELLER, OrderTransactionService::STATUS_DISBURSE],
        )->weeks;
    }

    private function countVendorCashWeeks(): int
    {
        return (int) $this->connection()->selectOne(
            'SELECT COUNT(DISTINCT seller_id, FLOOR(TO_DAYS(updated_at) / ?)) AS weeks FROM orders
            WHERE id > ? AND seller_is = ? AND order_status = ? AND payment_method = ? AND shipping_responsibility = ? AND delivery_man_id IS NULL',
            [self::DAYS_PER_WEEK, $this->registry->baseline('orders'), OrderService::SELLER_IS_SELLER, OrderService::STATUS_DELIVERED, OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE],
        )->weeks;
    }

    private function countDeliveryManWeeks(): int
    {
        return (int) $this->connection()->selectOne(
            'SELECT COUNT(DISTINCT delivery_man_id, FLOOR(TO_DAYS(updated_at) / ?)) AS weeks FROM orders WHERE id > ? AND order_status = ? AND delivery_man_id IS NOT NULL',
            [self::DAYS_PER_WEEK, $this->registry->baseline('orders'), OrderService::STATUS_DELIVERED],
        )->weeks;
    }

    private function cashKeptBySellerCondition(): string
    {
        $connection = $this->connection();

        return 'o.payment_method = '.$connection->getPdo()->quote(OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY)
            .' AND o.shipping_responsibility = '.$connection->getPdo()->quote(OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE);
    }

    private function upsertWallets(string $table, string $key, array $wallets): void
    {
        if ($wallets === []) {
            return;
        }

        $now = $this->stamp($this->timeline->now());
        $rows = array_map(static fn (array $wallet): array => $wallet + ['created_at' => $now, 'updated_at' => $now], $wallets);

        $this->connection()->table($table)->upsert(values: $rows, uniqueBy: [$key], update: array_merge(array_diff(array_keys($wallets[0]), [$key]), ['updated_at']));
    }

    private function floorMoney(float $amount): float
    {
        return max(0.0, floor($amount * 100) / 100);
    }
}
