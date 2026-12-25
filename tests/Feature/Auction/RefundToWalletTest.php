<?php

namespace Tests\Feature\Auction;

use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Events\CustomerWalletCreditRequestedEvent;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Models\Admin;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\PaymentRequestService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\AuctionNotificationKey;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionClaimPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Listeners\AuctionLedgerBackfillListener;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class RefundToWalletTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const AMOUNT = 40.0;

    private const OPENING_BALANCE = 10.0;

    private const NO_LONGER_REFUND_DUE_MESSAGE = 'This payment is no longer waiting for a refund';

    private const WALLET_OFF_MESSAGE = 'The customer wallet is turned off, so this payment cannot be refunded to the wallet';

    private const PAYER_MISSING_MESSAGE = 'The payer account no longer exists, so this payment cannot be refunded to the wallet';

    private static int $batch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionPaymentRefundDueEvent::class]);
    }

    #[Test]
    public function a_gateway_entry_fee_for_a_cancelled_auction_is_refunded_to_the_customer_wallet_once(): void
    {
        $customer = $this->customer();
        $auction = $this->seedAuction(['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED, 'entry_fee_required' => 1]);
        $paymentData = $this->entryFeeGatewayPayment(auctionProductId: $auction->id, customer: $customer);

        auction_entry_fee_success($paymentData);
        auction_entry_fee_success($paymentData);

        $refund = $this->soleRefund(auctionProductId: $auction->id, customer: $customer);
        $this->assertSame(PaymentStatus::REFUNDED, $refund->payment_status);
        $this->assertSame(EntryFeeService::REASON_STAGE_BLOCKED, $refund->payment_info[TransactionService::PAYMENT_INFO_REFUND_REASON] ?? null);
        $this->assertTrue($refund->isRefundedAutomatically());
        $this->assertArrayNotHasKey(TransactionService::PAYMENT_INFO_REFUNDED_BY, $refund->payment_info);
        $this->assertNotEmpty($refund->payment_info[TransactionService::PAYMENT_INFO_REFUNDED_AT] ?? null);
        $this->assertSame(self::OPENING_BALANCE + self::AMOUNT, (float) $customer->fresh()->wallet_balance, 'A replayed gateway hook refunded the entry fee twice.');
        $this->assertCustomerWalletRefund(refund: $refund, customer: $customer);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    #[Test]
    public function a_gateway_claim_for_an_auction_that_no_longer_exists_is_refunded_to_the_customer_wallet(): void
    {
        $customer = $this->customer();

        event(new AuctionClaimPaymentReceivedEvent(
            auctionProductId: 990901,
            customerId: (int) $customer->id,
            winningBidId: 990901,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: 'claim-to-wallet-'.$customer->id,
            addresses: [],
            requestedAt: now(),
            paymentRequestId: 'claim-to-wallet-request-'.$customer->id,
        ));

        $refund = $this->soleRefund(auctionProductId: 990901, customer: $customer);
        $this->assertSame(TransactionType::AUCTION_PAYMENT, $refund->type);
        $this->assertTrue($refund->isRefundedAutomatically());
        $this->assertSame(self::OPENING_BALANCE + self::AMOUNT, (float) $customer->fresh()->wallet_balance);
        $this->assertCustomerWalletRefund(refund: $refund, customer: $customer);
    }

    #[Test]
    public function with_the_wallet_off_the_payment_stays_owed_and_can_still_be_marked_refunded_by_hand(): void
    {
        $this->putAuctionSetting(type: 'wallet_status', value: 0);
        $customer = $this->customer();
        $auction = $this->seedAuction(['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED, 'entry_fee_required' => 1]);

        auction_entry_fee_success($this->entryFeeGatewayPayment(auctionProductId: $auction->id, customer: $customer));

        $refund = $this->soleRefund(auctionProductId: $auction->id, customer: $customer);
        $this->assertSame(PaymentStatus::REFUND_DUE, $refund->payment_status, 'A refund was paid to a wallet that is turned off.');
        Event::assertDispatched(AuctionPaymentRefundDueEvent::class, fn (AuctionPaymentRefundDueEvent $event): bool => (int) $event->transaction->id === (int) $refund->id);
        $this->assertSame(self::OPENING_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertNull($this->journal(key: 'auction_refund_due:'.$refund->id.':to_wallet'));

        $this->refundToWallet(refund: $refund)->assertRedirect();
        $this->assertSessionToast(message: self::WALLET_OFF_MESSAGE);
        $this->assertSame(PaymentStatus::REFUND_DUE, $refund->fresh()->payment_status);

        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.auction.refund-due-payments.mark-refunded'), ['id' => $refund->id, 'refund_reference' => 'BANK-OFF-1'])
            ->assertRedirect();

        $stored = $refund->fresh();
        $this->assertSame(PaymentStatus::REFUNDED, $stored->payment_status);
        $this->assertFalse($stored->isRefundedToWallet());
        $this->assertSame(AuctionTransaction::REFUND_METHOD_MANUAL, $stored->payment_info[TransactionService::PAYMENT_INFO_REFUND_METHOD] ?? null);
        $this->assertSame(self::OPENING_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertNotNull($this->journal(key: 'auction_refund_due:'.$refund->id.':refunded'));
        $this->assertNull($this->journal(key: 'auction_refund_due:'.$refund->id.':to_wallet'));
    }

    #[Test]
    public function the_admin_refunds_an_old_row_to_the_wallet_once(): void
    {
        $admin = $this->superAdmin();
        $customer = $this->customer();
        $refund = $this->refundDueRow(customerId: $customer->id);

        $first = $this->refundToWallet(refund: $refund, admin: $admin);
        $second = $this->refundToWallet(refund: $refund, admin: $admin);

        $first->assertRedirect();
        $second->assertRedirect();
        $this->assertSessionToast(message: self::NO_LONGER_REFUND_DUE_MESSAGE);
        $stored = $refund->fresh();
        $this->assertSame(PaymentStatus::REFUNDED, $stored->payment_status);
        $this->assertTrue($stored->isRefundedToWallet());
        $this->assertFalse($stored->isRefundedAutomatically());
        $this->assertSame((string) $admin->id, $stored->payment_info[TransactionService::PAYMENT_INFO_REFUNDED_BY] ?? null);
        $this->assertSame(self::OPENING_BALANCE + self::AMOUNT, (float) $customer->fresh()->wallet_balance, 'A second click refunded the payment twice.');
        $this->assertCustomerWalletRefund(refund: $stored, customer: $customer);
    }

    #[Test]
    public function a_commission_owed_to_a_vendor_is_refunded_to_the_vendor_wallet(): void
    {
        $sellerId = $this->seller();
        DB::table('seller_wallets')->insert(['seller_id' => $sellerId, 'total_earning' => self::OPENING_BALANCE, 'withdrawn' => 0, 'commission_given' => 0, 'pending_withdraw' => 0, 'delivery_charge_earned' => 0, 'collected_cash' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $refund = $this->refundDueRow(customerId: $sellerId, type: TransactionType::COMMISSION_PAYMENT, payerType: OwnerType::SELLER);

        $this->refundToWallet(refund: $refund)->assertRedirect();

        $this->assertSame(PaymentStatus::REFUNDED, $refund->fresh()->payment_status);
        $this->assertSame(self::OPENING_BALANCE + self::AMOUNT, (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('total_earning'));
        $seller = [LedgerAccount::PARTY_SELLER, (string) $sellerId];
        $journal = $this->journal(key: 'auction_refund_due:'.$refund->id.':to_wallet');
        $this->assertSame(LedgerEvent::AUCTION_PAYMENT_REFUNDED_TO_WALLET, $journal?->event);
        $this->assertSame([
            [LedgerAccount::REFUNDS_PAYABLE, 'debit', $seller],
            [LedgerAccount::PAYABLE_TO_VENDORS, 'credit', $seller],
        ], $this->journalLines(journalId: (int) $journal->id));
    }

    #[Test]
    public function the_customer_is_notified_once_when_the_refund_reaches_the_wallet(): void
    {
        $customer = $this->customer();
        $refund = $this->refundDueRow(customerId: $customer->id);

        $this->refundToWallet(refund: $refund)->assertRedirect();
        $this->refundToWallet(refund: $refund)->assertRedirect();

        $notifications = $this->refundNotifications(receiverId: $customer->id, receiverType: OwnerType::CUSTOMER);
        $this->assertCount(1, $notifications, 'The customer was not told, or was told twice, that the refund reached the wallet.');
        $this->assertSame((int) $refund->auction_product_id, (int) $notifications->first()->auction_product_id);
        $this->assertNotSame('', (string) $notifications->first()->message);
    }

    #[Test]
    public function a_disabled_refund_message_leaves_no_blank_notification(): void
    {
        DB::table('notification_messages')->updateOrInsert(
            ['business_module' => 'auction', 'user_type' => 'customer', 'key' => AuctionNotificationKey::REFUNDED_TO_WALLET],
            ['message' => 'Your auction payment is back in your wallet', 'status' => 0, 'created_at' => now(), 'updated_at' => now()],
        );
        AppCache::forgetAll();
        $customer = $this->customer();

        $this->refundToWallet(refund: $this->refundDueRow(customerId: $customer->id))->assertRedirect();

        $this->assertCount(0, $this->refundNotifications(receiverId: $customer->id, receiverType: OwnerType::CUSTOMER));
    }

    #[Test]
    public function the_vendor_is_notified_when_a_commission_refund_reaches_the_vendor_wallet(): void
    {
        $sellerId = $this->seller();
        $refund = $this->refundDueRow(customerId: $sellerId, type: TransactionType::COMMISSION_PAYMENT, payerType: OwnerType::SELLER);

        $this->refundToWallet(refund: $refund)->assertRedirect();

        $this->assertCount(1, $this->refundNotifications(receiverId: $sellerId, receiverType: OwnerType::SELLER));
        $this->assertCount(0, $this->refundNotifications(receiverId: $sellerId, receiverType: OwnerType::CUSTOMER));
    }

    #[Test]
    public function a_refund_left_owed_sends_no_wallet_notification(): void
    {
        $this->putAuctionSetting(type: 'wallet_status', value: 0);
        $customer = $this->customer();
        $refund = $this->refundDueRow(customerId: $customer->id);

        $this->refundToWallet(refund: $refund)->assertRedirect();

        $this->assertSame(PaymentStatus::REFUND_DUE, $refund->fresh()->payment_status);
        $this->assertCount(0, $this->refundNotifications(receiverId: $customer->id, receiverType: OwnerType::CUSTOMER));
    }

    #[Test]
    public function a_payment_whose_customer_account_is_gone_stays_owed(): void
    {
        $refund = $this->refundDueRow(customerId: 99099001);

        $this->refundToWallet(refund: $refund)->assertRedirect();

        $this->assertSessionToast(message: self::PAYER_MISSING_MESSAGE);
        $this->assertSame(PaymentStatus::REFUND_DUE, $refund->fresh()->payment_status);
        $this->assertNull($this->journal(key: 'auction_refund_due:'.$refund->id.':to_wallet'));
    }

    #[Test]
    public function refunding_to_the_wallet_needs_the_auction_finance_permission(): void
    {
        $customer = $this->customer();
        $refund = $this->refundDueRow(customerId: $customer->id);

        $refused = $this->refundToWallet(refund: $refund, admin: $this->adminWithoutFinanceAccess());

        $this->assertContains($refused->status(), [302, 403]);
        $this->assertSame(PaymentStatus::REFUND_DUE, $refund->fresh()->payment_status);
        $this->assertSame(self::OPENING_BALANCE, (float) $customer->fresh()->wallet_balance);

        $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.refund-due-payments.refund-to-wallet'), [])->assertSessionHasErrors('id');
    }

    #[Test]
    public function a_wallet_refund_that_fails_after_the_gateway_commit_keeps_the_captured_payment_and_the_refund_due_row(): void
    {
        Exceptions::fake();
        Event::listen(CustomerWalletCreditRequestedEvent::class, function (): void {
            throw new RuntimeException('Lock wait timeout exceeded');
        });
        $customer = $this->customer();
        $auction = $this->seedAuction(['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED, 'entry_fee_required' => 1]);
        $paymentRequestId = $this->unpaidEntryFeePaymentRequest(auctionProductId: $auction->id, customer: $customer);

        DB::transaction(function () use ($paymentRequestId): void {
            $paymentRequestService = app(PaymentRequestService::class);

            if ($paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: ['transaction_id' => 'refund-failure-'.$paymentRequestId])) {
                $paymentRequestService->applySuccessHook(paymentRequest: $paymentRequestService->find(id: $paymentRequestId));
            }
        });

        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $paymentRequestId)->value('is_paid'), 'A failed wallet refund rolled back the captured gateway payment.');
        $refund = $this->soleRefund(auctionProductId: $auction->id, customer: $customer);
        $this->assertSame(PaymentStatus::REFUND_DUE, $refund->payment_status);
        $this->assertSame(self::OPENING_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertNull($this->journal(key: 'auction_refund_due:'.$refund->id.':to_wallet'));
        Exceptions::assertReported(RuntimeException::class);
        Event::assertDispatched(AuctionPaymentRefundDueEvent::class, fn (AuctionPaymentRefundDueEvent $event): bool => (int) $event->transaction->id === (int) $refund->id);
    }

    #[Test]
    public function the_gateway_refund_locks_the_auction_then_the_refund_row_then_the_customer(): void
    {
        $customer = $this->customer();
        $auction = $this->seedAuction(['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED, 'entry_fee_required' => 1]);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        auction_entry_fee_success($this->entryFeeGatewayPayment(auctionProductId: $auction->id, customer: $customer));

        $recorded = collect($queries);
        $refundRowInsert = $recorded->search(fn (string $sql): bool => str_starts_with($sql, 'insert into `auction_transactions`'));
        $this->assertNotFalse($refundRowInsert, 'No refund-due row was recorded.');
        $refundQueries = $recorded->slice($refundRowInsert + 1)->values();
        $locks = $refundQueries->filter(fn (string $sql): bool => str_contains($sql, 'for update') && preg_match('/from `(auction_products|auction_transactions|users)`/', $sql) === 1)->values();
        $firstWalletWrite = $refundQueries->search(fn (string $sql): bool => str_starts_with($sql, 'update `users`'));

        $this->assertGreaterThanOrEqual(3, $locks->count());
        foreach (['auction_products', 'auction_transactions', 'users'] as $position => $table) {
            $this->assertStringContainsString("from `{$table}`", $locks[$position], "Refund lock #{$position} is not on `{$table}`.");
        }
        $this->assertNotFalse($firstWalletWrite);
        $this->assertLessThan($firstWalletWrite, $refundQueries->search($locks[2]), 'The wallet was credited before the customer row was locked.');
        $this->assertSame(PaymentStatus::REFUNDED, $this->soleRefund(auctionProductId: $auction->id, customer: $customer)->payment_status);
    }

    #[Test]
    public function a_seller_with_no_wallet_row_gets_one_opened_with_the_refund(): void
    {
        $sellerId = $this->seller();
        $refund = $this->refundDueRow(customerId: $sellerId, type: TransactionType::COMMISSION_PAYMENT, payerType: OwnerType::SELLER);

        $this->refundToWallet(refund: $refund)->assertRedirect();

        $stored = $refund->fresh();
        $this->assertSame(PaymentStatus::REFUNDED, $stored->payment_status);
        $this->assertSame('auction_refund:'.$refund->id, $stored->refundReference());
        $this->assertSame(self::AMOUNT, (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('total_earning'));
        $this->assertSame(1, DB::table('seller_wallets')->where('seller_id', $sellerId)->count());
    }

    #[Test]
    public function a_commission_owed_to_a_vendor_that_no_longer_exists_stays_owed(): void
    {
        $refund = $this->refundDueRow(customerId: 99099002, type: TransactionType::COMMISSION_PAYMENT, payerType: OwnerType::SELLER);

        $this->refundToWallet(refund: $refund)->assertRedirect();

        $this->assertSessionToast(message: self::PAYER_MISSING_MESSAGE);
        $this->assertSame(PaymentStatus::REFUND_DUE, $refund->fresh()->payment_status);
        $this->assertFalse(DB::table('seller_wallets')->where('seller_id', 99099002)->exists());
        $this->assertNull($this->journal(key: 'auction_refund_due:'.$refund->id.':to_wallet'));
    }

    #[Test]
    public function the_wallet_credit_event_refuses_every_type_but_a_module_refund(): void
    {
        $customer = $this->customer();

        foreach ([WalletTransactionService::TRANSACTION_TYPE_LOYALTY_POINT, WalletTransactionService::TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER, WalletTransactionService::TRANSACTION_TYPE_ORDER_REFUND, WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN] as $transactionType) {
            $credit = new CustomerWalletCreditRequestedEvent(customerId: $customer->id, amount: self::AMOUNT, transactionType: $transactionType, reference: $transactionType);

            event($credit);

            $this->assertNull($credit->walletTransaction, "The wallet credit event accepted `{$transactionType}`.");
            $this->assertSame(WalletTransactionService::REASON_WALLET_ENTRY_NOT_RECORDED, $credit->failureReason);
        }

        $this->assertSame(self::OPENING_BALANCE, (float) $customer->fresh()->wallet_balance);
    }

    #[Test]
    public function the_backfill_posts_the_wallet_leg_for_a_row_refunded_to_the_wallet(): void
    {
        $customer = $this->customer();
        $transactionId = (int) DB::table('auction_transactions')->insertGetId([
            'auction_product_id' => 990915, 'user_id' => $customer->id, 'type' => TransactionType::AUCTION_PAYMENT, 'amount' => self::AMOUNT,
            'payment_method' => 'stripe', 'payment_status' => PaymentStatus::REFUNDED,
            'payment_info' => json_encode([
                TransactionService::PAYMENT_INFO_REFUND_METHOD => AuctionTransaction::REFUND_METHOD_WALLET,
                TransactionService::PAYMENT_INFO_REFUNDED_AT => now()->toDateTimeString(),
                TransactionService::PAYMENT_INFO_REFUND_REFERENCE => 'backfill-wallet-ref-'.$customer->id,
            ]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $first = $this->backfill(afterId: $transactionId - 1);
        $second = $this->backfill(afterId: $transactionId - 1);

        $this->assertSame([LedgerPostingService::RESULT_POSTED, LedgerPostingService::RESULT_POSTED], array_column($first, 'result'));
        $this->assertSame([LedgerPostingService::RESULT_ALREADY_POSTED, LedgerPostingService::RESULT_ALREADY_POSTED], array_column($second, 'result'));
        $this->assertNotNull($this->journal(key: 'auction_refund_due:'.$transactionId.':to_wallet'));
        $this->assertNull($this->journal(key: 'auction_refund_due:'.$transactionId.':refunded'));
    }

    private function backfill(int $afterId): array
    {
        $event = new LedgerBackfillBatchRequestedEvent(domain: AuctionLedgerBackfillListener::DOMAIN_PAYMENT_REFUNDS, afterId: $afterId, limit: 1, origin: LedgerPostingService::ORIGIN_BACKFILL);
        event($event);

        return $event->entries;
    }

    private function assertCustomerWalletRefund(AuctionTransaction $refund, User $customer): void
    {
        $customerParty = [LedgerAccount::PARTY_CUSTOMER, (string) $customer->id];
        $journal = $this->journal(key: 'auction_refund_due:'.$refund->id.':to_wallet');

        $this->assertNotNull($journal, 'The wallet refund posted no ledger journal.');
        $this->assertSame(LedgerEvent::AUCTION_PAYMENT_REFUNDED_TO_WALLET, $journal->event);
        $this->assertSame([
            [LedgerAccount::REFUNDS_PAYABLE, 'debit', $customerParty],
            [LedgerAccount::CUSTOMER_WALLET, 'credit', $customerParty],
        ], $this->journalLines(journalId: (int) $journal->id));

        $walletRows = DB::table('wallet_transactions')->where('user_id', $customer->id)->get();
        $this->assertCount(1, $walletRows, 'The wallet refund was booked twice in the wallet history.');
        $this->assertSame(WalletTransactionService::TRANSACTION_TYPE_AUCTION_REFUND, $walletRows->first()->transaction_type);
        $this->assertSame(self::AMOUNT, (float) $walletRows->first()->credit);
        $this->assertSame($refund->payment_info[TransactionService::PAYMENT_INFO_REFUND_REFERENCE] ?? null, $walletRows->first()->transaction_id);
        $this->assertSame(0, DB::table('ledger_journals')->where('idempotency_key', 'wallet:'.$walletRows->first()->transaction_id)->count());
    }

    private function soleRefund(int|string $auctionProductId, User $customer): AuctionTransaction
    {
        return AuctionTransaction::query()
            ->where(['auction_product_id' => $auctionProductId, 'user_id' => $customer->id])
            ->whereIn('payment_status', PaymentStatus::REFUND_STATUSES)
            ->sole();
    }

    private function refundDueRow(int|string $customerId, string $type = TransactionType::AUCTION_PAYMENT, ?string $payerType = null, int|string|null $auctionProductId = null): AuctionTransaction
    {
        return app(TransactionService::class)->recordRefundDue(
            auctionProductId: $auctionProductId ?? $this->seedAuction()->id,
            customerId: $customerId,
            type: $type,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: 'refund-to-wallet-'.(++self::$batch),
            paymentRequestId: null,
            reason: 'not-eligible',
            payerType: $payerType,
        );
    }

    private function entryFeeGatewayPayment(int|string $auctionProductId, User $customer): array
    {
        return [
            'id' => 'refund-to-wallet-fee-'.$auctionProductId.'-'.$customer->id,
            'is_paid' => 1,
            'payer_id' => $customer->id,
            'payment_method' => 'stripe',
            'payment_amount' => self::AMOUNT,
            'transaction_id' => 'refund-to-wallet-fee-gateway-'.$auctionProductId,
            'additional_data' => json_encode(['auction_product_id' => $auctionProductId, 'base_amount' => self::AMOUNT]),
        ];
    }

    private function unpaidEntryFeePaymentRequest(int|string $auctionProductId, User $customer): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => (string) $customer->id,
            'payment_amount' => self::AMOUNT,
            'success_hook' => 'auction_entry_fee_success',
            'failure_hook' => 'auction_entry_fee_fail',
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'additional_data' => json_encode(['auction_product_id' => $auctionProductId, 'base_amount' => self::AMOUNT]),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function refundToWallet(AuctionTransaction $refund, ?Admin $admin = null): TestResponse
    {
        return $this->actingAs($admin ?? $this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->post(route('admin.auction.refund-due-payments.refund-to-wallet'), ['id' => $refund->id]);
    }

    private function refundNotifications(int|string $receiverId, string $receiverType): Collection
    {
        return DB::table('auction_notifications')
            ->where('type', AuctionNotificationKey::REFUNDED_TO_WALLET)
            ->where('receiver_id', $receiverId)
            ->where('receiver_type', $receiverType)
            ->get();
    }

    private function journal(string $key): ?object
    {
        return DB::table('ledger_journals')->where('idempotency_key', $key)->first();
    }

    private function journalLines(int $journalId): array
    {
        return DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_entries.journal_id', $journalId)
            ->orderBy('ledger_entries.line_no')
            ->get(['ledger_accounts.code', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.party_type', 'ledger_entries.party_id'])
            ->map(fn (object $line): array => [(string) $line->code, (float) $line->debit > 0 ? 'debit' : 'credit', $line->party_type === null ? null : [$line->party_type, (string) $line->party_id]])
            ->all();
    }

    private function assertSessionToast(string $message): void
    {
        $this->assertStringContainsString($message, (string) json_encode(session()->all()));
    }

    private function customer(): User
    {
        $batch = ++self::$batch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Wallet Refund Customer',
            'f_name' => 'Wallet',
            'l_name' => 'Refund',
            'email' => "auction.wallet.refund.{$batch}@example.test",
            'phone' => '+1700700'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'wallet_balance' => self::OPENING_BALANCE,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function seller(): int
    {
        $batch = ++self::$batch;

        return (int) DB::table('sellers')->insertGetId([
            'f_name' => 'Wallet', 'l_name' => 'Seller', 'phone' => '+17007999'.str_pad((string) $batch, 3, '0', STR_PAD_LEFT),
            'email' => 'auction.wallet.seller.'.$batch.'@example.test', 'password' => bcrypt('password'), 'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Wallet Refund Admin', 'email' => 'wallet.refund.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    private function adminWithoutFinanceAccess(): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Auction catalog only', 'module_access' => json_encode(['auction.catalog']), 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Admin::query()->findOrFail(DB::table('admins')->insertGetId([
            'name' => 'Catalog Admin', 'email' => 'wallet.catalog.admin@example.test', 'password' => bcrypt('password'),
            'admin_role_id' => $roleId, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
