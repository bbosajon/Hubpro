<?php

namespace Tests\Feature\Payment;

use App\Enums\BusinessModule;
use App\Events\AddFundToWalletEvent;
use App\Events\OrderEditDuePaymentEvent;
use App\Events\WalletTransactionRecordedEvent;
use App\Models\PaymentRequest;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Utils\Convert;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionCommissionPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionItemClaimedEvent;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class PaymentHookReplayTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use SeedsAuctions;

    private const ADD_FUND_AMOUNT = 100;

    private const ADD_FUND_BONUS = 7;

    private const EDIT_DUE_AMOUNT = 50;

    private const AUCTION_BID_AMOUNT = 500;

    private const AUCTION_COMMISSION = 25;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_a_replayed_add_fund_payment_credits_the_wallet_and_bonus_once(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 1]);
        DB::table('add_fund_bonus_categories')->update(['is_active' => 0]);
        DB::table('add_fund_bonus_categories')->insert([
            'title' => 'Replay bonus', 'bonus_type' => 'fixed', 'bonus_amount' => self::ADD_FUND_BONUS, 'min_add_money_amount' => 0, 'max_bonus_amount' => 0,
            'start_date_time' => now()->subDay(), 'end_date_time' => now()->addDay(), 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customerId = $this->insertCustomer(walletBalance: 0);
        $paymentRequest = $this->paidPaymentRequest(payerId: $customerId, successHook: 'add_fund_to_wallet_success', amount: self::ADD_FUND_AMOUNT, additionalData: ['payment_mode' => 'web']);
        $expectedCredit = (float) Convert::usdPaymentModule(self::ADD_FUND_AMOUNT, 'USD');

        add_fund_to_wallet_success($paymentRequest);
        $balanceAfterPayment = $this->walletBalance(customerId: $customerId);
        add_fund_to_wallet_success($paymentRequest->fresh());

        $this->assertEqualsWithDelta($expectedCredit + self::ADD_FUND_BONUS, $balanceAfterPayment, 0.0001);
        $this->assertEqualsWithDelta($balanceAfterPayment, $this->walletBalance(customerId: $customerId), 0.0001);
        $this->assertSame(1, DB::table('ledger_journals')->where('idempotency_key', 'wallet:'.$paymentRequest->id)->count());
        $this->assertSame(3, DB::table('ledger_entries')->whereIn('journal_id', DB::table('ledger_journals')->where('idempotency_key', 'wallet:'.$paymentRequest->id)->pluck('id'))->count());
        Event::assertDispatchedTimes(AddFundToWalletEvent::class, 1);
    }

    public function test_a_replayed_due_payment_settles_the_order_and_notifies_once(): void
    {
        if (! Schema::hasColumn('orders', 'business_module')) {
            $this->markTestSkipped('Test database predates the business module columns.');
        }

        $sellerId = (int) DB::table('sellers')->value('id');

        if ($sellerId === 0) {
            $this->markTestSkipped('Test database has no seller.');
        }

        Event::fake([OrderEditDuePaymentEvent::class, WalletTransactionRecordedEvent::class]);
        $this->mock(LedgerPostingService::class)->shouldReceive('postOrderEditDueCollected')->once()->andReturn(LedgerPostingService::RESULT_POSTED);
        $customerId = $this->insertCustomer(walletBalance: 0);
        $orderId = $this->insertOrderWithUnpaidEditDue(customerId: $customerId, sellerId: $sellerId);
        $ledgerJournalsBeforePayment = $this->ledgerJournalCount();
        $paymentRequest = $this->paidPaymentRequest(payerId: $customerId, successHook: 'customer_order_edit_pay_due_amount_success', amount: self::EDIT_DUE_AMOUNT, additionalData: ['order_id' => $orderId, 'order_amount' => 100 + self::EDIT_DUE_AMOUNT]);

        customer_order_edit_pay_due_amount_success($paymentRequest);
        $dueStateAfterPayment = $this->editDueState(orderId: $orderId);
        customer_order_edit_pay_due_amount_success($paymentRequest->fresh());

        $this->assertEquals(100 + self::EDIT_DUE_AMOUNT, $dueStateAfterPayment['order_amount']);
        $this->assertEquals(0, $dueStateAfterPayment['edit_due_amount']);
        $this->assertSame('paid', $dueStateAfterPayment['order_due_payment_status']);
        $this->assertSame($paymentRequest->transaction_id, $dueStateAfterPayment['order_due_transaction_ref']);
        $this->assertNull(DB::table('payment_requests')->where('id', $paymentRequest->id)->value('unapplied_reason'));
        $this->assertSame($dueStateAfterPayment, $this->editDueState(orderId: $orderId));
        $this->assertSame($ledgerJournalsBeforePayment, $this->ledgerJournalCount());
        Event::assertDispatchedTimes(OrderEditDuePaymentEvent::class, 1);
    }

    public function test_a_replayed_auction_entry_fee_joins_the_auction_once(): void
    {
        $this->requireAuctionAddon();
        Event::fake([AuctionNewParticipationEvent::class, WalletTransactionRecordedEvent::class]);
        $customerId = $this->insertCustomer(walletBalance: 0);
        $auction = $this->seedAuction(['total_participants' => 0]);
        $paymentRequest = $this->paidPaymentRequest(payerId: $customerId, successHook: 'auction_entry_fee_success', amount: 10, additionalData: ['auction_product_id' => $auction->id, 'base_amount' => 10]);

        auction_entry_fee_success($paymentRequest);
        auction_entry_fee_success($paymentRequest->fresh());

        $this->assertSame(1, DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customerId])->count());
        $this->assertSame(1, DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customerId, 'type' => 'entry_fee'])->count());
        $this->assertSame(1, (int) DB::table('auction_products')->where('id', $auction->id)->value('total_participants'));
        Event::assertDispatchedTimes(AuctionNewParticipationEvent::class, 1);
    }

    public function test_a_replayed_auction_commission_payment_settles_once(): void
    {
        $this->requireAuctionAddon();
        Event::fake([AuctionCommissionPaymentVerifiedEvent::class, WalletTransactionRecordedEvent::class]);
        $customerId = $this->insertCustomer(walletBalance: 0);
        $auction = $this->seedAuction(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customerId, 'auction_current_status' => AuctionStatus::DELIVERED, 'admin_commission' => self::AUCTION_COMMISSION, 'admin_commission_given' => 0]);
        $paymentRequest = $this->paidPaymentRequest(payerId: $customerId, successHook: 'auction_cod_commission_success', amount: self::AUCTION_COMMISSION, additionalData: ['auction_product_id' => $auction->id]);

        auction_cod_commission_success($paymentRequest);
        auction_cod_commission_success($paymentRequest->fresh());

        $this->assertSame(1, DB::table('auction_commission_payments')->where('auction_product_id', $auction->id)->count());
        $this->assertSame(1, DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'type' => TransactionType::COMMISSION_PAYMENT])->count());
        $this->assertSame(1, (int) DB::table('auction_products')->where('id', $auction->id)->value('admin_commission_given'));
        Event::assertDispatchedTimes(AuctionCommissionPaymentVerifiedEvent::class, 1);
    }

    public function test_a_replayed_auction_claim_payment_claims_the_item_once(): void
    {
        $this->requireAuctionAddon();
        Event::fake([AuctionItemClaimedEvent::class, WalletTransactionRecordedEvent::class]);
        $customerId = $this->insertCustomer(walletBalance: 0);
        $auction = $this->seedAuction(['start_time' => now()->subDays(2), 'end_time' => now()->subHour()]);
        $winningBidId = (int) DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auction->id, 'user_id' => $customerId, 'bid_amount' => self::AUCTION_BID_AMOUNT,
            'is_withdraw_bid' => 0, 'bid_time' => now()->subHours(2), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $paymentRequest = $this->paidPaymentRequest(payerId: $customerId, successHook: 'auction_claim_payment_success', amount: self::AUCTION_BID_AMOUNT, additionalData: [
            'auction_product_id' => $auction->id,
            'winning_bid_id' => $winningBidId,
            'base_amount' => self::AUCTION_BID_AMOUNT,
        ]);

        auction_claim_payment_success($paymentRequest);
        auction_claim_payment_success($paymentRequest->fresh());

        $this->assertSame(1, DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customerId, 'type' => TransactionType::AUCTION_PAYMENT, 'payment_status' => PaymentStatus::PAID])->count());
        $this->assertSame($customerId, (int) DB::table('auction_products')->where('id', $auction->id)->value('winner_user_id'));
        Event::assertDispatchedTimes(AuctionItemClaimedEvent::class, 1);
    }

    private function requireAuctionAddon(): void
    {
        if (! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }
    }

    private function insertCustomer(float $walletBalance): int
    {
        return (int) DB::table('users')->insertGetId([
            'name' => 'Payment replay customer', 'f_name' => 'Payment', 'l_name' => 'Replay', 'email' => 'payment-replay-'.Str::lower(Str::random(10)).'@example.com',
            'phone' => '01'.random_int(100000000, 999999999), 'password' => bcrypt(Str::random(16)), 'wallet_balance' => $walletBalance, 'loyalty_point' => 0,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function paidPaymentRequest(int $payerId, string $successHook, float $amount, array $additionalData): PaymentRequest
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => (string) $payerId,
            'receiver_id' => '100',
            'payment_amount' => $amount,
            'success_hook' => $successHook,
            'failure_hook' => str_replace('_success', '_fail', $successHook),
            'transaction_id' => 'replay-'.Str::lower(Str::random(16)),
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'additional_data' => json_encode($additionalData),
            'is_paid' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($paymentRequestId);
    }

    private function walletBalance(int $customerId): float
    {
        return (float) DB::table('users')->where('id', $customerId)->value('wallet_balance');
    }

    private function ledgerJournalCount(): int
    {
        return DB::table('ledger_journals')->count();
    }

    private function editDueState(int $orderId): array
    {
        $order = DB::table('orders')->where('id', $orderId)->first(['order_amount', 'edit_due_amount', 'payment_status']);
        $editHistory = DB::table('order_edit_histories')->where('order_id', $orderId)->orderByDesc('id')->first(['order_due_payment_status', 'order_due_transaction_ref']);

        return [
            'order_amount' => $order->order_amount,
            'edit_due_amount' => $order->edit_due_amount,
            'payment_status' => $order->payment_status,
            'order_due_payment_status' => $editHistory->order_due_payment_status,
            'order_due_transaction_ref' => $editHistory->order_due_transaction_ref,
        ];
    }

    private function insertOrderWithUnpaidEditDue(int $customerId, int $sellerId): int
    {
        $orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);

        DB::table('orders')->insert([
            'id' => $orderId, 'business_module' => BusinessModule::RETAIL, 'customer_id' => $customerId, 'is_guest' => 0,
            'seller_id' => $sellerId, 'seller_is' => 'seller', 'order_type' => 'default_type', 'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID, 'payment_method' => 'digital_payment', 'order_amount' => 100,
            'edit_due_amount' => self::EDIT_DUE_AMOUNT, 'edit_return_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_edit_histories')->insert([
            'order_id' => $orderId, 'edit_by' => 'admin', 'order_amount' => 100 + self::EDIT_DUE_AMOUNT, 'order_due_amount' => self::EDIT_DUE_AMOUNT,
            'order_due_payment_status' => 'unpaid', 'order_due_payment_method' => 'stripe', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $orderId;
    }
}
