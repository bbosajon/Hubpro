<?php

namespace Database\Seeders\LoadTest\Scenario;

use Alimrun\Ledger\Support\Amount;
use Alimrun\Ledger\Support\Table;
use App\Enums\LedgerAccount;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Connection;

class WalletLedgerAlignment
{
    private const UPSERT_CHUNK_SIZE = 1000;

    private const USER_RANGE_SIZE = 10000;

    private const SELLER_ACCOUNTS = [LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::CASH_HELD_BY_VENDORS, LedgerAccount::VENDOR_PAYOUTS_IN_PROCESS];

    private const DELIVERY_MAN_ACCOUNTS = [LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, LedgerAccount::PAYABLE_TO_DELIVERY_MEN, LedgerAccount::DELIVERY_MAN_PAYOUTS_IN_PROCESS];

    private readonly Connection $connection;

    public function __construct(
        private readonly Registry $registry,
        private readonly OrderService $orderService,
        private readonly RefundRequestService $refundRequestService,
    ) {
        $this->connection = $registry->connection();
    }

    public function alignCustomerWallets(): int
    {
        $lastId = $this->registry->maxId('users');
        $aligned = 0;

        for ($fromId = $this->registry->baseline('users') + 1; $fromId <= $lastId; $fromId += self::USER_RANGE_SIZE) {
            $aligned += $this->alignCustomerWalletRange(fromId: $fromId, toId: min($fromId + self::USER_RANGE_SIZE - 1, $lastId));
        }

        return $aligned;
    }

    public function alignSellerWallets(): int
    {
        $balances = $this->getPartyBalances(partyType: LedgerAccount::PARTY_SELLER, accountCodes: self::SELLER_ACCOUNTS);
        $cashCommission = $this->orderService->getCashCommissionOwedBySeller();
        $posSales = $this->orderService->getVendorPosSalesBySeller();
        $approvedRefunds = $this->refundRequestService->getApprovedUnpaidVendorRefundsBySeller();
        $wallets = [];

        foreach ($this->getGeneratedPartyIds(table: 'seller_wallets', column: 'seller_id') as $sellerId) {
            $balance = $balances[$sellerId] ?? [];
            $wallets[] = [
                'seller_id' => $sellerId,
                'total_earning' => (string) $this->creditBalance(balance: $balance, accountCodes: [LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::CASH_HELD_BY_VENDORS])->plus(Amount::of($cashCommission[$sellerId] ?? '0'))->plus(Amount::of($approvedRefunds[$sellerId] ?? '0')),
                'pending_withdraw' => (string) $this->creditBalance(balance: $balance, accountCodes: [LedgerAccount::VENDOR_PAYOUTS_IN_PROCESS]),
                'collected_cash' => (string) $this->creditBalance(balance: $balance, accountCodes: [LedgerAccount::CASH_HELD_BY_VENDORS])->negated()->minus(Amount::of($posSales[$sellerId] ?? '0')),
            ];
        }

        return $this->upsertWallets(table: 'seller_wallets', key: 'seller_id', wallets: $wallets);
    }

    public function alignDeliveryManWallets(): int
    {
        $balances = $this->getPartyBalances(partyType: LedgerAccount::PARTY_DELIVERY_MAN, accountCodes: self::DELIVERY_MAN_ACCOUNTS);
        $wallets = [];

        foreach ($this->getGeneratedPartyIds(table: 'deliveryman_wallets', column: 'delivery_man_id') as $deliveryManId) {
            $balance = $balances[$deliveryManId] ?? [];
            $wallets[] = [
                'delivery_man_id' => $deliveryManId,
                'cash_in_hand' => (string) $this->creditBalance(balance: $balance, accountCodes: [LedgerAccount::CASH_HELD_BY_DELIVERY_MEN])->negated(),
                'pending_withdraw' => (string) $this->creditBalance(balance: $balance, accountCodes: [LedgerAccount::DELIVERY_MAN_PAYOUTS_IN_PROCESS]),
                'current_balance' => (string) $this->creditBalance(balance: $balance, accountCodes: [LedgerAccount::PAYABLE_TO_DELIVERY_MEN, LedgerAccount::DELIVERY_MAN_PAYOUTS_IN_PROCESS]),
            ];
        }

        return $this->upsertWallets(table: 'deliveryman_wallets', key: 'delivery_man_id', wallets: $wallets);
    }

    private function alignCustomerWalletRange(int $fromId, int $toId): int
    {
        return $this->connection->update(
            'UPDATE users u
            LEFT JOIN '.Table::name('accounts').' a ON a.code = ?
            LEFT JOIN '.Table::name('balances').' b ON b.account_id = a.id AND b.party_type = ? AND b.party_id = CONCAT(u.id)
            SET u.wallet_balance = COALESCE(b.credit_total - b.debit_total, 0)
            WHERE u.id BETWEEN ? AND ?',
            [LedgerAccount::CUSTOMER_WALLET, LedgerAccount::PARTY_CUSTOMER, $fromId, $toId],
        );
    }

    private function getPartyBalances(string $partyType, array $accountCodes): array
    {
        $rows = $this->connection->table(Table::name('balances').' as b')
            ->join(Table::name('accounts').' as a', 'a.id', '=', 'b.account_id')
            ->where('b.party_type', $partyType)
            ->whereIn('a.code', $accountCodes)
            ->get(['b.party_id', 'a.code', 'b.debit_total', 'b.credit_total']);
        $balances = [];

        foreach ($rows as $row) {
            $balances[(int) $row->party_id][(string) $row->code] = Amount::of((string) $row->credit_total)->minus(Amount::of((string) $row->debit_total));
        }

        return $balances;
    }

    private function creditBalance(array $balance, array $accountCodes): BigDecimal
    {
        return array_reduce($accountCodes, static fn (BigDecimal $sum, string $code): BigDecimal => $sum->plus($balance[$code] ?? Amount::zero()), Amount::zero());
    }

    private function getGeneratedPartyIds(string $table, string $column): array
    {
        return $this->connection->table($table)
            ->where('id', '>', $this->registry->baseline($table))
            ->orderBy($column)
            ->pluck($column)
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function upsertWallets(string $table, string $key, array $wallets): int
    {
        $now = date('Y-m-d H:i:s');

        foreach (array_chunk($wallets, self::UPSERT_CHUNK_SIZE) as $chunk) {
            $rows = array_map(static fn (array $wallet): array => $wallet + ['updated_at' => $now], $chunk);
            $this->connection->table($table)->upsert(values: $rows, uniqueBy: [$key], update: array_keys($rows[0]));
        }

        return count($wallets);
    }
}
