<?php

namespace Database\Seeders\LoadTest\Scenario;

use Alimrun\Ledger\Support\Amount;
use Alimrun\Ledger\Support\Table;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\WalletTransactionService;
use Closure;
use Database\Seeders\LoadTest\Scenario\Builders\WalletBuilder;
use Illuminate\Database\Connection;

class LedgerFundingPoster
{
    private const CUSTOMER_CHUNK_SIZE = 5000;

    private const ROW_CHUNK_SIZE = 1000;

    private const DELIVERY_MAN_CHUNK_SIZE = 200;

    private const TOP_UP_GATEWAYS = ['ssl_commerz', 'stripe', 'paypal', 'razor_pay'];

    private const TOP_UP_SOURCE_WEIGHTS = ['gateway' => 70, 'admin' => 30];

    private const SPLIT_TOP_UP_SHARE = 0.35;

    private const TOP_UP_ROUNDING = 10;

    private const TOP_UP_LEAD_SECONDS = 600;

    private const TOP_UP_WINDOW_DAYS = 30;

    private const COLLECTION_EARLIEST_HOURS = 8;

    private const DELIVERY_MAN_PARTY_TYPE = LedgerAccount::PARTY_DELIVERY_MAN;

    private const CASH_COLLECTION_PREFIX = 'loadtest-cash-';

    private readonly Connection $connection;

    public function __construct(
        private readonly Registry $registry,
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly RandomSource $random,
        private readonly int $now,
    ) {
        $this->connection = $registry->connection();
    }

    public function postCustomerTopUps(Closure $progress): array
    {
        $range = $this->getWalletCustomerRange();
        $results = [];

        for ($fromId = $range['from']; $range['to'] > 0 && $fromId <= $range['to']; $fromId += self::CUSTOMER_CHUNK_SIZE) {
            $spenders = $this->getWalletSpenders(fromId: $fromId, toId: $fromId + self::CUSTOMER_CHUNK_SIZE - 1);
            $results = $this->postInTransaction(results: $results, posts: function () use ($spenders): array {
                $chunkResults = [];

                foreach ($spenders as $spender) {
                    foreach ($this->planTopUps(spender: $spender) as $topUp) {
                        $chunkResults[] = $this->ledgerPostingService->postWalletTransaction(walletRow: $topUp, origin: LedgerPostingService::ORIGIN_BACKFILL);
                    }
                }

                return $chunkResults;
            });
            $progress(done: min($fromId + self::CUSTOMER_CHUNK_SIZE - 1, $range['to']), total: $range['to']);
        }

        return $results;
    }

    public function postReferralEarnings(Closure $progress): array
    {
        $results = [];
        $afterId = $this->registry->baseline('referral_customers');

        do {
            $referrals = $this->getDeliveredReferrals(afterId: $afterId);
            $results = $this->postInTransaction(results: $results, posts: fn (): array => array_map(fn (object $referral): string => $this->ledgerPostingService->postWalletTransaction(walletRow: [
                'user_id' => (int) $referral->refer_by,
                'transaction_id' => $this->walletTransactionService->getReferralEarningTransactionId(referredCustomerId: (int) $referral->user_id),
                'transaction_type' => WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
                'reference' => WalletTransactionService::REFERENCE_TYPES[WalletTransactionService::TYPE_EARNED_BY_REFERRAL],
                'business_module' => null,
                'payment_method' => null,
                'credit' => (string) $referral->amount,
                'debit' => 0,
                'admin_bonus' => 0,
                'created_at' => (string) $referral->delivered_at,
            ], origin: LedgerPostingService::ORIGIN_BACKFILL), $referrals));
            $afterId = $referrals === [] ? $afterId : (int) end($referrals)->id;
            $progress(done: count($results), total: null);
        } while (count($referrals) === self::ROW_CHUNK_SIZE);

        return $results;
    }

    public function postVendorCashCollections(Closure $progress): array
    {
        $results = [];
        $afterId = $this->registry->baseline('vendor_cash_collections');

        do {
            $collections = $this->connection->table('vendor_cash_collections')->where('id', '>', $afterId)->orderBy('id')->limit(self::ROW_CHUNK_SIZE)->get(['id', 'seller_id', 'amount', 'created_at'])->all();
            $results = $this->postInTransaction(results: $results, posts: fn (): array => array_map(fn (object $collection): string => $this->ledgerPostingService->postVendorCashCollected(collection: [
                'id' => (int) $collection->id,
                'seller_id' => (int) $collection->seller_id,
                'amount' => (string) $collection->amount,
                'collected_at' => (string) $collection->created_at,
            ], origin: LedgerPostingService::ORIGIN_BACKFILL), $collections));
            $afterId = $collections === [] ? $afterId : (int) end($collections)->id;
            $progress(done: count($results), total: null);
        } while (count($collections) === self::ROW_CHUNK_SIZE);

        return $results;
    }

    public function postDeliveryManCashCollections(Closure $progress): array
    {
        $deliveryMenIds = $this->getDeliveryMenHoldingCash();
        $owners = $this->connection->table('delivery_men')->pluck('seller_id', 'id')->all();
        $adminId = (int) ($this->registry->adminIds()[0] ?? 1);
        $results = [];

        foreach (array_chunk($deliveryMenIds, self::DELIVERY_MAN_CHUNK_SIZE) as $index => $chunk) {
            $weeks = $this->getDeliveredCashWeeks(deliveryMenIds: $chunk);
            $collectedWeeks = $this->getCollectedCashWeeks(deliveryMenIds: $chunk);
            $results = $this->postInTransaction(results: $results, posts: function () use ($weeks, $collectedWeeks, $owners, $adminId): array {
                $chunkResults = [];

                foreach ($weeks as $week) {
                    $collection = $this->planCashCollection(
                        week: $week,
                        collected: $collectedWeeks[$this->getCashWeekKey(deliveryManId: (int) $week->delivery_man_id, week: (int) $week->week)] ?? null,
                        ownerId: (int) ($owners[(int) $week->delivery_man_id] ?? Registry::ADMIN_DELIVERY_OWNER_ID),
                        adminId: $adminId,
                    );

                    if ($collection !== null) {
                        $chunkResults[] = $this->ledgerPostingService->postCashCollected(collection: $collection, origin: LedgerPostingService::ORIGIN_BACKFILL);
                    }
                }

                return $chunkResults;
            });
            $progress(done: min(($index + 1) * self::DELIVERY_MAN_CHUNK_SIZE, count($deliveryMenIds)), total: count($deliveryMenIds));
        }

        return $results;
    }

    private function postInTransaction(array $results, Closure $posts): array
    {
        foreach ($this->connection->transaction($posts) as $result) {
            $results[$result] = ($results[$result] ?? 0) + 1;
        }

        return $results;
    }

    private function planTopUps(object $spender): array
    {
        $total = (float) (ceil((float) $spender->spend * $this->random->float(1.05, 1.6) / self::TOP_UP_ROUNDING) * self::TOP_UP_ROUNDING);
        $amounts = $this->random->chance(self::SPLIT_TOP_UP_SHARE) ? $this->splitAmount(total: $total) : [$total];
        $firstOrderAt = (int) strtotime((string) $spender->first_order_at);
        $moments = $this->getTopUpMoments(joinedAt: (int) (strtotime((string) $spender->joined_at) ?: $firstOrderAt), firstOrderAt: $firstOrderAt, count: count($amounts));
        $topUps = [];

        foreach ($amounts as $index => $amount) {
            $topUps[] = $this->buildTopUp(customerId: (int) $spender->customer_id, sequence: $index + 1, amount: $amount, createdAt: $moments[$index]);
        }

        return $topUps;
    }

    private function splitAmount(float $total): array
    {
        $first = floor($total * $this->random->float(0.5, 0.8));

        return [$first, $total - $first];
    }

    private function getTopUpMoments(int $joinedAt, int $firstOrderAt, int $count): array
    {
        $latest = $firstOrderAt - self::TOP_UP_LEAD_SECONDS;
        $earliest = min(max($joinedAt, $latest - self::TOP_UP_WINDOW_DAYS * WalletBuilder::SECONDS_PER_DAY), $latest);
        $moments = [];

        for ($index = 0; $index < $count; $index++) {
            $moments[] = $latest <= $earliest ? $latest : $this->random->int($earliest, $latest);
        }

        sort($moments);

        return $moments;
    }

    private function buildTopUp(int $customerId, int $sequence, float $amount, int $createdAt): array
    {
        $isGateway = $this->random->weighted(self::TOP_UP_SOURCE_WEIGHTS) === 'gateway';

        return [
            'user_id' => $customerId,
            'transaction_id' => 'loadtest-topup-'.$customerId.'-'.$sequence,
            'transaction_type' => $isGateway ? WalletTransactionService::TRANSACTION_TYPE_ADD_FUND : WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
            'reference' => $isGateway ? WalletTransactionService::REFERENCE_TYPES[WalletTransactionService::TYPE_ADDED_VIA_PAYMENT_METHOD] : WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
            'business_module' => null,
            'payment_method' => $isGateway ? $this->random->pick(self::TOP_UP_GATEWAYS) : null,
            'credit' => number_format($amount, 2, '.', ''),
            'debit' => 0,
            'admin_bonus' => 0,
            'created_at' => date('Y-m-d H:i:s', $createdAt),
        ];
    }

    private function planCashCollection(object $week, ?array $collected, int $ownerId, int $adminId): ?array
    {
        $deadline = WalletBuilder::getDeliveryManCollectionDeadline(week: (int) $week->week);
        $outstanding = Amount::of((string) $week->amount)->minus($collected['amount'] ?? Amount::zero());

        if ($deadline > $this->now || ! $outstanding->isPositive()) {
            return null;
        }

        $id = $this->getCashCollectionId(week: $week, collectionCount: $collected['count'] ?? 0);
        $isSellerOwned = $ownerId !== Registry::ADMIN_DELIVERY_OWNER_ID;

        return [
            'id' => $id,
            'transaction_id' => $id,
            'delivery_man_id' => (int) $week->delivery_man_id,
            'amount' => (string) $outstanding,
            'collected_by' => $isSellerOwned ? LedgerPostingService::OWNER_VENDOR : LedgerPostingService::OWNER_ADMIN,
            'collector_id' => $isSellerOwned ? $ownerId : $adminId,
            'collected_at' => date('Y-m-d H:i:s', $this->random->int(WalletBuilder::weekStart(week: (int) $week->week + 1) + self::COLLECTION_EARLIEST_HOURS * 3600, $deadline - 1)),
        ];
    }

    private function getCashCollectionId(object $week, int $collectionCount): string
    {
        $id = self::CASH_COLLECTION_PREFIX.$this->getCashWeekKey(deliveryManId: (int) $week->delivery_man_id, week: (int) $week->week);

        return $collectionCount === 0 ? $id : $id.'-'.($collectionCount + 1);
    }

    private function getCashWeekKey(int $deliveryManId, int $week): string
    {
        return $deliveryManId.'-'.$week;
    }

    private function getWalletCustomerRange(): array
    {
        $range = $this->connection->table('orders')
            ->where('id', '>', $this->registry->baseline('orders'))
            ->where('is_guest', 0)
            ->whereIn('payment_method', OrderService::WALLET_PAYMENT_METHODS)
            ->selectRaw('COALESCE(MIN(customer_id), 0) AS from_id, COALESCE(MAX(customer_id), 0) AS to_id')
            ->first();

        return ['from' => (int) $range->from_id, 'to' => (int) $range->to_id];
    }

    private function getWalletSpenders(int $fromId, int $toId): array
    {
        return $this->connection->table('orders as o')
            ->join('users as u', 'u.id', '=', 'o.customer_id')
            ->where('o.id', '>', $this->registry->baseline('orders'))
            ->where('o.is_guest', 0)
            ->whereIn('o.payment_method', OrderService::WALLET_PAYMENT_METHODS)
            ->whereBetween('o.customer_id', [$fromId, $toId])
            ->groupBy('o.customer_id', 'u.created_at')
            ->orderBy('o.customer_id')
            ->selectRaw('o.customer_id, SUM(o.order_amount) AS spend, MIN(o.created_at) AS first_order_at, u.created_at AS joined_at')
            ->get()
            ->all();
    }

    private function getDeliveredReferrals(int $afterId): array
    {
        return $this->connection->table('referral_customers as r')
            ->join('orders as o', function ($join): void {
                $join->on('o.customer_id', '=', 'r.user_id')
                    ->where('o.is_guest', 0)
                    ->where('o.order_status', OrderService::STATUS_DELIVERED)
                    ->where('o.payment_status', OrderService::PAYMENT_STATUS_PAID);
            })
            ->where('r.id', '>', $afterId)
            ->where('r.ref_by_earning_amount', '>', 0)
            ->where('r.refer_by', '>', 0)
            ->groupBy('r.id', 'r.user_id', 'r.refer_by', 'r.ref_by_earning_amount')
            ->orderBy('r.id')
            ->limit(self::ROW_CHUNK_SIZE)
            ->selectRaw('r.id, r.user_id, r.refer_by, r.ref_by_earning_amount AS amount, MIN(o.updated_at) AS delivered_at')
            ->get()
            ->all();
    }

    private function getDeliveryMenHoldingCash(): array
    {
        return $this->connection->table(Table::name('balances').' as b')
            ->join(Table::name('accounts').' as a', 'a.id', '=', 'b.account_id')
            ->where('a.code', LedgerAccount::CASH_HELD_BY_DELIVERY_MEN)
            ->where('b.party_type', self::DELIVERY_MAN_PARTY_TYPE)
            ->orderBy('b.party_id')
            ->pluck('b.party_id')
            ->all();
    }

    private function getDeliveredCashWeeks(array $deliveryMenIds): array
    {
        return $this->connection->table(Table::name('entries').' as e')
            ->join(Table::name('journals').' as j', 'j.id', '=', 'e.journal_id')
            ->join(Table::name('accounts').' as a', 'a.id', '=', 'e.account_id')
            ->where('a.code', LedgerAccount::CASH_HELD_BY_DELIVERY_MEN)
            ->where('e.party_type', self::DELIVERY_MAN_PARTY_TYPE)
            ->whereIn('e.party_id', array_map(strval(...), $deliveryMenIds))
            ->where('j.event', LedgerEvent::ORDER_DELIVERED)
            ->where('j.id', '>', $this->registry->baseline(Table::name('journals')))
            ->groupBy('e.party_id', 'week')
            ->orderBy('e.party_id')
            ->selectRaw('e.party_id AS delivery_man_id, FLOOR(TO_DAYS(j.occurred_at) / '.WalletBuilder::DAYS_PER_WEEK.') AS week, SUM(e.debit - e.credit) AS amount')
            ->get()
            ->all();
    }

    private function getCollectedCashWeeks(array $deliveryMenIds): array
    {
        $collections = $this->connection->table(Table::name('entries').' as e')
            ->join(Table::name('journals').' as j', 'j.id', '=', 'e.journal_id')
            ->join(Table::name('accounts').' as a', 'a.id', '=', 'e.account_id')
            ->where('a.code', LedgerAccount::CASH_HELD_BY_DELIVERY_MEN)
            ->where('e.party_type', self::DELIVERY_MAN_PARTY_TYPE)
            ->whereIn('e.party_id', array_map(strval(...), $deliveryMenIds))
            ->where('j.event', LedgerEvent::CASH_COLLECTED)
            ->where('j.source_id', 'like', self::CASH_COLLECTION_PREFIX.'%')
            ->where('j.id', '>', $this->registry->baseline(Table::name('journals')))
            ->groupBy('j.source_id')
            ->selectRaw('j.source_id, SUM(e.credit - e.debit) AS amount')
            ->get();
        $collectedWeeks = [];

        foreach ($collections as $collection) {
            [$deliveryManId, $week] = explode('-', substr((string) $collection->source_id, strlen(self::CASH_COLLECTION_PREFIX)));
            $key = $this->getCashWeekKey(deliveryManId: (int) $deliveryManId, week: (int) $week);
            $collectedWeeks[$key] = [
                'amount' => ($collectedWeeks[$key]['amount'] ?? Amount::zero())->plus(Amount::of((string) $collection->amount)),
                'count' => ($collectedWeeks[$key]['count'] ?? 0) + 1,
            ];
        }

        return $collectedWeeks;
    }
}
