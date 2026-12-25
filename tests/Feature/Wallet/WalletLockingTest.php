<?php

namespace Tests\Feature\Wallet;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Events\AddFundToWalletEvent;
use App\Events\OrderClosedWithoutDeliveryEvent;
use App\Events\OrderSettlementRequestedEvent;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Services\New\WithdrawRequestService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WalletLockingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ORDER_AMOUNT = 100;

    private const ADMIN_COMMISSION = 5;

    private const ADD_FUND_AMOUNT = 10;

    private const WITHDRAW_AMOUNT = 40;

    private const WALLET_TOTAL_EARNING = 500;

    private const SELLER_WALLET_SETTLEMENT_COLUMNS = ['total_earning', 'commission_given', 'collected_cash', 'delivery_charge_earned', 'total_tax_collected'];

    private const SELLER_WALLET_RELEASE_COLUMNS = ['total_earning', 'pending_withdraw'];

    private const CUSTOMER_WALLET_COLUMNS = ['wallet_balance'];

    private const API_WITHDRAWS = 'api/v6/seller/withdraws';

    private bool $isCapturing = false;

    private array $capturedQueries = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 1]);
        Cache::flush();
        RequestMemo::flush();

        DB::listen(function (QueryExecuted $query): void {
            if ($this->isCapturing) {
                $this->capturedQueries[] = $query->sql;
            }
        });
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_settlement_locks_the_seller_wallet_or_credits_it_with_a_column_expression(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createVendorOrder(seller: $seller, orderStatus: OrderService::STATUS_DELIVERED);

        $queries = $this->capture(fn () => event(new OrderSettlementRequestedEvent(order: $order, receivedBy: 'admin')));

        $this->assertWalletWriteIsAtomic(queries: $queries, table: 'seller_wallets', columns: self::SELLER_WALLET_SETTLEMENT_COLUMNS);
    }

    public function test_a_first_settlement_opens_the_missing_seller_wallet_without_a_locking_read_on_the_absent_row(): void
    {
        $seller = $this->approvedSeller();
        DB::table('seller_wallets')->where('seller_id', $seller->id)->delete();
        $order = $this->createVendorOrder(seller: $seller, orderStatus: OrderService::STATUS_DELIVERED);

        $queries = $this->capture(fn () => event(new OrderSettlementRequestedEvent(order: $order, receivedBy: 'admin')));

        $walletQueries = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, '`seller_wallets`')));
        $insertIndex = array_key_first(array_filter($walletQueries, fn (string $sql): bool => preg_match('/^\s*insert\s+into\s+`seller_wallets`/i', $sql) === 1));
        $firstLockIndex = array_key_first(array_filter($walletQueries, fn (string $sql): bool => $this->isLockedReadOf(sql: $sql, table: 'seller_wallets')));

        $this->assertNotNull($insertIndex, 'The missing seller wallet was not opened. Queries: '.implode(' | ', $walletQueries));
        $this->assertNotNull($firstLockIndex, 'The opened seller wallet was not read "for update". Queries: '.implode(' | ', $walletQueries));
        $this->assertLessThan($firstLockIndex, $insertIndex);
        $this->assertWalletWriteIsAtomic(queries: $queries, table: 'seller_wallets', columns: self::SELLER_WALLET_SETTLEMENT_COLUMNS);

        $wallet = DB::table('seller_wallets')->where('seller_id', $seller->id)->first();
        $this->assertSame(1, DB::table('seller_wallets')->where('seller_id', $seller->id)->count());
        $this->assertEqualsWithDelta(self::ORDER_AMOUNT - self::ADMIN_COMMISSION, (float) $wallet->total_earning, 0.0001);
        $this->assertEqualsWithDelta(self::ADMIN_COMMISSION, (float) $wallet->commission_given, 0.0001);
    }

    public function test_settlement_reversal_locks_the_seller_wallet_or_debits_it_with_a_column_expression(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createVendorOrder(seller: $seller, orderStatus: OrderService::STATUS_RETURNED);

        $this->createDisbursedTransaction(order: $order, seller: $seller);

        $queries = $this->capture(fn () => event(new OrderClosedWithoutDeliveryEvent(order: $order)));

        $this->assertWalletWriteIsAtomic(queries: $queries, table: 'seller_wallets', columns: self::SELLER_WALLET_SETTLEMENT_COLUMNS);
    }

    public function test_admin_add_fund_locks_the_customer_row_or_credits_it_with_a_column_expression(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        $customer = $this->createCustomer();

        $queries = $this->capture(fn () => $this->addFund(customer: $customer)->assertOk()->assertJsonMissingPath('errors'));

        $this->assertWalletWriteIsAtomic(queries: $queries, table: 'users', columns: self::CUSTOMER_WALLET_COLUMNS);
    }

    public function test_admin_add_fund_called_twice_applies_both_credits_exactly(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        $customer = $this->createCustomer();
        $credit = (float) currencyConverter(amount: self::ADD_FUND_AMOUNT);

        $this->addFund(customer: $customer)->assertOk()->assertJsonMissingPath('errors');
        $this->addFund(customer: $customer)->assertOk()->assertJsonMissingPath('errors');

        $this->assertEqualsWithDelta(2 * $credit, (float) DB::table('users')->where('id', $customer->id)->value('wallet_balance'), 0.0001);

        $walletCredits = DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_journals.event', LedgerEvent::WALLET_ADMIN_CREDIT)
            ->where('ledger_accounts.code', LedgerAccount::CUSTOMER_WALLET)
            ->where(['ledger_entries.party_type' => LedgerAccount::PARTY_CUSTOMER, 'ledger_entries.party_id' => (string) $customer->id])
            ->orderBy('ledger_entries.id')
            ->pluck('ledger_entries.credit')
            ->map(fn (mixed $amount): float => round((float) $amount, 4))
            ->all();

        $this->assertSame([round($credit, 4), round($credit, 4)], $walletCredits);
    }

    public function test_withdraw_release_returns_the_pending_amount_to_earnings_exactly(): void
    {
        $seller = $this->approvedSeller();
        $withdrawRequestId = $this->createPendingWithdraw(seller: $seller);

        $this->closeWithdraw(seller: $seller, withdrawRequestId: $withdrawRequestId)->assertRedirect();

        $wallet = DB::table('seller_wallets')->where('seller_id', $seller->id)->first();
        $this->assertEqualsWithDelta((float) self::WALLET_TOTAL_EARNING + self::WITHDRAW_AMOUNT, (float) $wallet->total_earning, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $wallet->pending_withdraw, 0.0001);
        $this->assertDatabaseMissing('withdraw_requests', ['id' => $withdrawRequestId]);
    }

    public function test_withdraw_release_locks_the_seller_wallet_or_credits_it_with_a_column_expression(): void
    {
        $seller = $this->approvedSeller();
        $withdrawRequestId = $this->createPendingWithdraw(seller: $seller);

        $queries = $this->capture(fn () => $this->closeWithdraw(seller: $seller, withdrawRequestId: $withdrawRequestId)->assertRedirect());

        $this->assertDatabaseMissing('withdraw_requests', ['id' => $withdrawRequestId]);
        $this->assertWalletWriteIsAtomic(queries: $queries, table: 'seller_wallets', columns: self::SELLER_WALLET_RELEASE_COLUMNS);
    }

    public function test_closing_the_same_withdraw_request_twice_releases_it_once(): void
    {
        $seller = $this->approvedSeller();
        $withdrawRequestId = $this->createPendingWithdraw(seller: $seller);
        $this->addPendingReservation(seller: $seller, amount: self::WITHDRAW_AMOUNT);

        $this->closeWithdraw(seller: $seller, withdrawRequestId: $withdrawRequestId)->assertRedirect();
        $this->closeWithdraw(seller: $seller, withdrawRequestId: $withdrawRequestId)->assertRedirect();

        $this->assertSellerWallet(seller: $seller, totalEarning: self::WALLET_TOTAL_EARNING + self::WITHDRAW_AMOUNT, pendingWithdraw: self::WITHDRAW_AMOUNT);
        $this->assertDatabaseMissing('withdraw_requests', ['id' => $withdrawRequestId]);
    }

    public function test_an_approved_withdraw_request_cannot_be_closed(): void
    {
        $seller = $this->approvedSeller();
        $withdrawRequestId = $this->createPendingWithdraw(seller: $seller);
        DB::table('withdraw_requests')->where('id', $withdrawRequestId)->update(['approved' => WithdrawRequestService::APPROVAL_APPROVED]);

        $this->closeWithdraw(seller: $seller, withdrawRequestId: $withdrawRequestId)->assertRedirect();

        $this->assertSellerWallet(seller: $seller, totalEarning: self::WALLET_TOTAL_EARNING, pendingWithdraw: self::WITHDRAW_AMOUNT);
        $this->assertDatabaseHas('withdraw_requests', ['id' => $withdrawRequestId, 'approved' => WithdrawRequestService::APPROVAL_APPROVED]);
    }

    public function test_withdraw_close_locks_the_request_before_releasing_the_wallet(): void
    {
        $seller = $this->approvedSeller();
        $withdrawRequestId = $this->createPendingWithdraw(seller: $seller);

        $queries = $this->capture(fn () => $this->closeWithdraw(seller: $seller, withdrawRequestId: $withdrawRequestId)->assertRedirect());

        $this->assertRequestLockedBeforeWalletWrite(queries: $queries);
    }

    public function test_api_withdraw_close_releases_once_and_refuses_a_second_close(): void
    {
        $seller = $this->approvedSeller();
        $withdrawRequestId = $this->createPendingWithdraw(seller: $seller);
        $this->addPendingReservation(seller: $seller, amount: self::WITHDRAW_AMOUNT);
        $headers = $this->sellerApiHeaders(seller: $seller);

        $queries = $this->capture(fn () => $this->deleteJson(self::API_WITHDRAWS.'/'.$withdrawRequestId, [], $headers)->assertOk());
        $this->deleteJson(self::API_WITHDRAWS.'/'.$withdrawRequestId, [], $headers)->assertNotFound();

        $this->assertRequestLockedBeforeWalletWrite(queries: $queries);
        $this->assertSellerWallet(seller: $seller, totalEarning: self::WALLET_TOTAL_EARNING + self::WITHDRAW_AMOUNT, pendingWithdraw: self::WITHDRAW_AMOUNT);
        $this->assertDatabaseMissing('withdraw_requests', ['id' => $withdrawRequestId]);
    }

    public function test_api_refuses_to_close_an_approved_withdraw_request(): void
    {
        $seller = $this->approvedSeller();
        $withdrawRequestId = $this->createPendingWithdraw(seller: $seller);
        DB::table('withdraw_requests')->where('id', $withdrawRequestId)->update(['approved' => WithdrawRequestService::APPROVAL_APPROVED]);

        $this->deleteJson(self::API_WITHDRAWS.'/'.$withdrawRequestId, [], $this->sellerApiHeaders(seller: $seller))->assertNotFound();

        $this->assertSellerWallet(seller: $seller, totalEarning: self::WALLET_TOTAL_EARNING, pendingWithdraw: self::WITHDRAW_AMOUNT);
        $this->assertDatabaseHas('withdraw_requests', ['id' => $withdrawRequestId, 'approved' => WithdrawRequestService::APPROVAL_APPROVED]);
    }

    private function assertRequestLockedBeforeWalletWrite(array $queries): void
    {
        $lockIndex = array_key_first(array_filter($queries, fn (string $sql): bool => $this->isLockedReadOf(sql: $sql, table: 'withdraw_requests')));
        $walletWriteIndex = array_key_first(array_filter($queries, fn (string $sql): bool => $this->isUpdateOf(sql: $sql, table: 'seller_wallets', columns: self::SELLER_WALLET_RELEASE_COLUMNS)));

        $this->assertNotNull($lockIndex, 'The withdraw request was not read "for update". Queries: '.implode(' | ', $queries));
        $this->assertNotNull($walletWriteIndex, 'The seller wallet was not released. Queries: '.implode(' | ', $queries));
        $this->assertLessThan($walletWriteIndex, $lockIndex);
    }

    private function assertSellerWallet(Seller $seller, float $totalEarning, float $pendingWithdraw): void
    {
        $wallet = DB::table('seller_wallets')->where('seller_id', $seller->id)->first();

        $this->assertEqualsWithDelta($totalEarning, (float) $wallet->total_earning, 0.0001);
        $this->assertEqualsWithDelta($pendingWithdraw, (float) $wallet->pending_withdraw, 0.0001);
    }

    private function addPendingReservation(Seller $seller, float $amount): void
    {
        DB::table('seller_wallets')->where('seller_id', $seller->id)->increment('pending_withdraw', $amount);
    }

    private function sellerApiHeaders(Seller $seller): array
    {
        $token = Str::random(40);
        DB::table('sellers')->where('id', $seller->id)->update(['auth_token' => hash('sha256', $token)]);

        return ['Authorization' => 'Bearer '.$token];
    }

    private function capture(callable $operation): array
    {
        $this->capturedQueries = [];
        $this->isCapturing = true;

        try {
            $operation();
        } finally {
            $this->isCapturing = false;
        }

        return $this->capturedQueries;
    }

    private function assertWalletWriteIsAtomic(array $queries, string $table, array $columns): void
    {
        $writeIndexes = array_keys(array_filter($queries, fn (string $sql): bool => $this->isUpdateOf(sql: $sql, table: $table, columns: $columns)));

        $this->assertNotSame([], $writeIndexes, 'No update of '.$table.' ('.implode(', ', $columns).') was issued. Queries: '.implode(' | ', $queries));

        $firstWriteIndex = $writeIndexes[0];
        $hasLockedRead = array_filter(
            array_slice($queries, 0, $firstWriteIndex),
            fn (string $sql): bool => $this->isLockedReadOf(sql: $sql, table: $table),
        ) !== [];

        $nonAtomicWrites = array_values(array_filter(
            array_map(fn (int $index): string => $queries[$index], $writeIndexes),
            fn (string $sql): bool => ! $this->assignsOnlyColumnExpressions(sql: $sql, columns: $columns),
        ));

        $this->assertTrue(
            $hasLockedRead || $nonAtomicWrites === [],
            'The '.$table.' write is a read-modify-write: no "for update" read precedes it and it assigns computed values. Writes: '.implode(' | ', $nonAtomicWrites),
        );
    }

    private function isUpdateOf(string $sql, string $table, array $columns): bool
    {
        if (preg_match('/^\s*update\s+`'.preg_quote($table, '/').'`\s+set\s/i', $sql) !== 1) {
            return false;
        }

        return array_intersect(array_keys($this->assignments(sql: $sql)), $columns) !== [];
    }

    private function isLockedReadOf(string $sql, string $table): bool
    {
        return preg_match('/^\s*select\b.*\bfrom\s+`'.preg_quote($table, '/').'`/is', $sql) === 1
            && preg_match('/\bfor\s+update\b/i', $sql) === 1;
    }

    private function assignsOnlyColumnExpressions(string $sql, array $columns): bool
    {
        foreach ($this->assignments(sql: $sql) as $column => $value) {
            if (in_array($column, $columns, true) && preg_match('/^`?(\w+`?\.`?)?'.preg_quote($column, '/').'`?\s*[+-]/', $value) !== 1) {
                return false;
            }
        }

        return true;
    }

    private function assignments(string $sql): array
    {
        if (preg_match('/\sset\s(.+?)(\swhere\s|$)/is', $sql, $setClause) !== 1) {
            return [];
        }

        preg_match_all('/`(\w+)`\s*=\s*(.+?)(?=,\s*`|$)/s', $setClause[1], $matches, PREG_SET_ORDER);

        $assignments = [];

        foreach ($matches as $match) {
            $assignments[$match[1]] = trim($match[2]);
        }

        return $assignments;
    }

    private function addFund(User $customer): TestResponse
    {
        return $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.wallet.add-fund'), ['customer_id' => $customer->id, 'amount' => self::ADD_FUND_AMOUNT, 'reference' => 'wallet locking test']);
    }

    private function closeWithdraw(Seller $seller, int $withdrawRequestId): TestResponse
    {
        return $this->actingAs($seller, 'seller')->post(route('vendor.business-settings.withdraw.close', ['id' => $withdrawRequestId]));
    }

    private function createPendingWithdraw(Seller $seller): int
    {
        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $seller->id], [
            'total_earning' => self::WALLET_TOTAL_EARNING,
            'withdrawn' => 0,
            'commission_given' => 0,
            'pending_withdraw' => self::WITHDRAW_AMOUNT,
            'delivery_charge_earned' => 0,
            'collected_cash' => 0,
            'total_tax_collected' => 0,
            'updated_at' => now(),
        ]);

        return (int) DB::table('withdraw_requests')->insertGetId([
            'seller_id' => $seller->id,
            'amount' => self::WITHDRAW_AMOUNT,
            'approved' => WithdrawRequestService::APPROVAL_PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createVendorOrder(Seller $seller, string $orderStatus): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->createCustomer()->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'wallet-locking-'.Str::lower(Str::random(16)),
            'order_status' => $orderStatus,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::ORDER_AMOUNT,
            'admin_commission' => self::ADMIN_COMMISSION,
            'shipping_cost' => 0,
            'is_shipping_free' => 0,
            'shipping_responsibility' => 'inhouse_shipping',
            'discount_amount' => 0,
            'discount_type' => null,
            'coupon_code' => null,
            'extra_discount' => 0,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'is_pause' => 0,
            'created_at' => now(),
        ])->saveQuietly();

        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->where('product_type', 'physical')->orderBy('id')->first(), 'physical product');

        DB::table('order_details')->insert([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $seller->id,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Wallet locking fixture', 'product_type' => 'physical']),
            'qty' => 2,
            'price' => self::ORDER_AMOUNT / 2,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => $orderStatus,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'variant' => '',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    private function createDisbursedTransaction(Order $order, Seller $seller): void
    {
        DB::table('order_transactions')->insert([
            'transaction_id' => 'wallet-locking-'.Str::lower(Str::random(16)),
            'customer_id' => $order->customer_id,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_id' => $order->id,
            'order_amount' => self::ORDER_AMOUNT,
            'seller_amount' => self::ORDER_AMOUNT - self::ADMIN_COMMISSION,
            'admin_commission' => self::ADMIN_COMMISSION,
            'received_by' => 'admin',
            'delivered_by' => 'admin',
            'status' => 'disburse',
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createCustomer(): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'wallet-locking-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => null,
            'wallet_balance' => 0,
            'is_active' => 1,
        ])->save();

        return $customer;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
