<?php

namespace Tests\Feature\Auction;

use App\Enums\LedgerAccount;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Models\Admin;
use App\Models\User;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Modules\Auction\app\Enums\AuctionNotificationKey;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Listeners\AuctionLedgerBackfillListener;
use Modules\Auction\app\Listeners\AuctionPaymentRefundDueListener;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\CustomerAccountDeletionGuard;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class RefundDuePaymentTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const AMOUNT = 120.0;

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionPaymentRefundDueEvent::class]);
    }

    #[Test]
    public function a_refund_due_payment_moves_the_money_from_gateway_clearing_to_refunds_payable(): void
    {
        $transaction = $this->refundDuePayment(auctionProductId: $this->seedAuction()->id, customer: $this->customer());

        $journal = $this->journal(key: 'auction_refund_due:'.$transaction->id);

        $this->assertNotNull($journal, 'No ledger journal was posted for the payment owed back to the customer.');
        $this->assertSame([
            ['code' => LedgerAccount::PAYMENT_GATEWAY_CLEARING, 'debit' => self::AMOUNT, 'credit' => 0.0, 'party_id' => null],
            ['code' => LedgerAccount::REFUNDS_PAYABLE, 'debit' => 0.0, 'credit' => self::AMOUNT, 'party_id' => (string) $transaction->user_id],
        ], $this->journalLines(journalId: $journal->id));
    }

    #[Test]
    public function marking_a_payment_refunded_records_who_and_pays_it_out_once(): void
    {
        $auctionId = $this->seedAuction()->id;
        $transaction = $this->refundDuePayment(auctionProductId: $auctionId, customer: $this->customer());
        $admin = $this->superAdmin();

        $first = $this->actingAs($admin, 'admin')->post(route('admin.auction.refund-due-payments.mark-refunded'), ['id' => $transaction->id, 'refund_reference' => 'BANK-REF-77']);
        $second = $this->actingAs($admin, 'admin')->post(route('admin.auction.refund-due-payments.mark-refunded'), ['id' => $transaction->id, 'refund_reference' => 'BANK-REF-78']);

        $first->assertRedirect();
        $second->assertRedirect();
        $stored = $transaction->fresh();
        $this->assertSame(PaymentStatus::REFUNDED, $stored->payment_status);
        $this->assertSame((string) $admin->id, $stored->payment_info[TransactionService::PAYMENT_INFO_REFUNDED_BY] ?? null);
        $this->assertSame('BANK-REF-77', $stored->payment_info[TransactionService::PAYMENT_INFO_REFUND_REFERENCE] ?? null);
        $this->assertNotEmpty($stored->payment_info[TransactionService::PAYMENT_INFO_REFUNDED_AT] ?? null);
        $this->assertSame(1, DB::table('ledger_journals')->where('idempotency_key', 'auction_refund_due:'.$transaction->id.':refunded')->count());
        $this->assertSame([
            ['code' => LedgerAccount::REFUNDS_PAYABLE, 'debit' => self::AMOUNT, 'credit' => 0.0, 'party_id' => (string) $transaction->user_id],
            ['code' => LedgerAccount::BANK, 'debit' => 0.0, 'credit' => self::AMOUNT, 'party_id' => null],
        ], $this->journalLines(journalId: $this->journal(key: 'auction_refund_due:'.$transaction->id.':refunded')->id));
        $this->assertCount(0, app(TransactionService::class)->getRefundDueForAuction(auctionProductId: $auctionId));
    }

    #[Test]
    public function a_commission_owed_back_to_a_seller_is_booked_and_paid_out_against_the_seller(): void
    {
        $sellerId = (int) DB::table('sellers')->insertGetId([
            'f_name' => 'Refund', 'l_name' => 'Seller', 'phone' => '+17003999'.str_pad((string) ++self::$customerBatch, 3, '0', STR_PAD_LEFT),
            'email' => 'auction.refund.seller.'.self::$customerBatch.'@example.test', 'password' => bcrypt('password'), 'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $transaction = app(TransactionService::class)->recordRefundDue(
            auctionProductId: $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->id,
            customerId: $sellerId,
            type: TransactionType::COMMISSION_PAYMENT,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: 'commission-refund-'.$sellerId,
            paymentRequestId: null,
            reason: 'already-paid',
            payerType: OwnerType::SELLER,
        );

        $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.refund-due-payments.mark-refunded'), ['id' => $transaction->id, 'refund_reference' => 'SELLER-REF-1'])->assertRedirect();

        $seller = [LedgerAccount::PARTY_SELLER, (string) $sellerId];
        $this->assertSame([[LedgerAccount::PAYMENT_GATEWAY_CLEARING, null], [LedgerAccount::REFUNDS_PAYABLE, $seller]], $this->journalParties(key: 'auction_refund_due:'.$transaction->id));
        $this->assertSame([[LedgerAccount::REFUNDS_PAYABLE, $seller], [LedgerAccount::BANK, null]], $this->journalParties(key: 'auction_refund_due:'.$transaction->id.':refunded'));
        $this->assertSame(PaymentStatus::REFUNDED, $transaction->fresh()->payment_status);
    }

    #[Test]
    public function a_customer_refund_due_payment_keeps_the_customer_party(): void
    {
        $transaction = $this->refundDuePayment(auctionProductId: $this->seedAuction()->id, customer: $this->customer());

        $this->assertSame(
            [[LedgerAccount::PAYMENT_GATEWAY_CLEARING, null], [LedgerAccount::REFUNDS_PAYABLE, [LedgerAccount::PARTY_CUSTOMER, (string) $transaction->user_id]]],
            $this->journalParties(key: 'auction_refund_due:'.$transaction->id),
        );
    }

    #[Test]
    public function marking_a_payment_refunded_needs_an_admin_with_the_auction_finance_permission(): void
    {
        $transaction = $this->refundDuePayment(auctionProductId: $this->seedAuction()->id, customer: $this->customer());

        $refused = $this->actingAs($this->adminWithoutFinanceAccess(), 'admin')->post(route('admin.auction.refund-due-payments.mark-refunded'), ['id' => $transaction->id]);

        $this->assertContains($refused->status(), [302, 403]);
        $this->assertSame(PaymentStatus::REFUND_DUE, $transaction->fresh()->payment_status, 'An admin without the auction finance permission marked a payment refunded.');

        $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.refund-due-payments.mark-refunded'), [])->assertSessionHasErrors('id');

        $this->assertSame(PaymentStatus::REFUND_DUE, $transaction->fresh()->payment_status);
    }

    #[Test]
    public function the_backfill_posts_refund_journals_for_rows_that_have_none(): void
    {
        $customer = $this->customer();
        $transactionId = (int) DB::table('auction_transactions')->insertGetId([
            'auction_product_id' => 990301, 'user_id' => $customer->id, 'type' => TransactionType::AUCTION_PAYMENT, 'amount' => self::AMOUNT,
            'payment_method' => 'stripe', 'payment_status' => PaymentStatus::REFUNDED,
            'payment_info' => json_encode([TransactionService::PAYMENT_INFO_REFUNDED_AT => now()->toDateTimeString()]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $first = $this->backfill(afterId: $transactionId - 1);
        $second = $this->backfill(afterId: $transactionId - 1);

        $this->assertContains(AuctionLedgerBackfillListener::DOMAIN_PAYMENT_REFUNDS, LedgerBackfillBatchRequestedEvent::domains());
        $this->assertSame([LedgerPostingService::RESULT_POSTED, LedgerPostingService::RESULT_POSTED], array_column($first, 'result'));
        $this->assertSame([LedgerPostingService::RESULT_ALREADY_POSTED, LedgerPostingService::RESULT_ALREADY_POSTED], array_column($second, 'result'));
    }

    #[Test]
    public function an_auction_owing_a_refund_cannot_be_deleted(): void
    {
        $auctionId = $this->seedAuction(['auction_current_status' => AuctionStatus::UNSOLD, 'end_time' => now()->subDay()])->id;
        $this->refundDuePayment(auctionProductId: $auctionId, customer: $this->customer());

        $outcome = app(ProductService::class)->delete(params: ['id' => $auctionId]);

        $this->assertSame(ProductService::REASON_PAID_RECORDS, $outcome);
        $this->assertTrue(DB::table('auction_products')->where('id', $auctionId)->exists());
        $this->assertSame(1, DB::table('auction_transactions')->where('auction_product_id', $auctionId)->count());
    }

    #[Test]
    public function a_customer_owed_a_refund_cannot_delete_the_account(): void
    {
        $customer = $this->customer();
        $this->refundDuePayment(auctionProductId: 990302, customer: $customer);

        $this->assertSame(CustomerAccountDeletionGuard::REASON_PAYMENT_IN_REVIEW, app(CustomerAccountDeletionGuard::class)->blockingReason(customerId: (int) $customer->id));
    }

    #[Test]
    public function a_commission_owed_back_to_a_seller_does_not_block_the_customer_with_the_same_id(): void
    {
        $customer = $this->customer();
        app(TransactionService::class)->recordRefundDue(
            auctionProductId: 990306,
            customerId: $customer->id,
            type: TransactionType::COMMISSION_PAYMENT,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: null,
            paymentRequestId: 'seller-commission-'.$customer->id,
            reason: 'already-paid',
            payerType: OwnerType::SELLER,
        );

        $this->assertNull(app(CustomerAccountDeletionGuard::class)->blockingReason(customerId: (int) $customer->id));
    }

    #[Test]
    public function admins_are_told_about_a_refund_due_payment_whose_auction_no_longer_exists(): void
    {
        Http::fake();
        $transaction = $this->refundDuePayment(auctionProductId: 990303, customer: $this->customer());

        app(AuctionPaymentRefundDueListener::class)->handle(new AuctionPaymentRefundDueEvent(transaction: $transaction));

        $this->assertTrue(DB::table('auction_notifications')->where([
            'type' => AuctionNotificationKey::PAYMENT_REFUND_DUE,
            'sender_id' => $transaction->user_id,
            'receiver_type' => 'admin',
        ])->whereNull('auction_product_id')->exists(), 'The admin notification was dropped because the auction is gone.');
    }

    #[Test]
    public function the_admin_is_told_a_vendor_commission_is_owed_back_not_a_customer_payment(): void
    {
        Http::fake();
        $seller = $this->customer();
        $commission = app(TransactionService::class)->recordRefundDue(
            auctionProductId: 990307,
            customerId: $seller->id,
            type: TransactionType::COMMISSION_PAYMENT,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: null,
            paymentRequestId: 'seller-commission-wording-'.$seller->id,
            reason: 'already-paid',
            payerType: OwnerType::SELLER,
        );
        $customerPayment = $this->refundDuePayment(auctionProductId: 990308, customer: $this->customer());

        app(AuctionPaymentRefundDueListener::class)->handle(new AuctionPaymentRefundDueEvent(transaction: $commission));
        app(AuctionPaymentRefundDueListener::class)->handle(new AuctionPaymentRefundDueEvent(transaction: $customerPayment));

        $messages = DB::table('auction_notifications')
            ->where('type', AuctionNotificationKey::PAYMENT_REFUND_DUE)
            ->whereIn('sender_id', [$commission->user_id, $customerPayment->user_id])
            ->pluck('message', 'sender_type')
            ->all();

        $this->assertSame(translate('A vendor commission payment for an auction could not be applied and must be refunded'), $messages[OwnerType::SELLER] ?? null);
        $this->assertSame(translate('A customer payment for an auction could not be applied and must be refunded'), $messages[OwnerType::CUSTOMER] ?? null);
    }

    #[Test]
    public function a_queue_retry_of_the_refund_due_notification_stores_no_second_row(): void
    {
        Http::fake();
        $transaction = $this->refundDuePayment(auctionProductId: 990304, customer: $this->customer());
        $event = new AuctionPaymentRefundDueEvent(transaction: $transaction);

        app(AuctionPaymentRefundDueListener::class)->handle($event);
        app(AuctionPaymentRefundDueListener::class)->handle($event);

        $this->assertSame(1, DB::table('auction_notifications')->where([
            'type' => AuctionNotificationKey::PAYMENT_REFUND_DUE,
            'sender_id' => $transaction->user_id,
        ])->count());
    }

    #[Test]
    public function the_payments_to_refund_page_no_longer_exists(): void
    {
        $this->actingAs($this->superAdmin(), 'admin')->get('/admin/auction/refund-due-payments')->assertNotFound();
        $this->actingAs($this->superAdmin(), 'admin')->get('/admin/auction/refund-due-payments?status='.PaymentStatus::REFUNDED)->assertNotFound();
        $this->assertFalse(Route::has('admin.auction.refund-due-payments.index'));
    }

    private function refundDuePayment(int|string $auctionProductId, User $customer): AuctionTransaction
    {
        return app(TransactionService::class)->recordRefundDue(
            auctionProductId: $auctionProductId,
            customerId: $customer->id,
            type: TransactionType::AUCTION_PAYMENT,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: null,
            paymentRequestId: 'refund-test-'.$auctionProductId.'-'.$customer->id,
            reason: 'not-eligible',
        );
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
            ->get(['ledger_accounts.code', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.party_id'])
            ->map(fn (object $line): array => ['code' => (string) $line->code, 'debit' => (float) $line->debit, 'credit' => (float) $line->credit, 'party_id' => $line->party_id === null ? null : (string) $line->party_id])
            ->all();
    }

    private function journalParties(string $key): array
    {
        return DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_entries.journal_id', $this->journal(key: $key)?->id)
            ->orderBy('ledger_entries.line_no')
            ->get(['ledger_accounts.code', 'ledger_entries.party_type', 'ledger_entries.party_id'])
            ->map(fn (object $line): array => [(string) $line->code, $line->party_type === null ? null : [$line->party_type, (string) $line->party_id]])
            ->all();
    }

    private function backfill(int $afterId): array
    {
        $event = new LedgerBackfillBatchRequestedEvent(domain: AuctionLedgerBackfillListener::DOMAIN_PAYMENT_REFUNDS, afterId: $afterId, limit: 1, origin: LedgerPostingService::ORIGIN_BACKFILL);
        event($event);

        return $event->entries;
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Refund Admin', 'email' => 'refund.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    private function adminWithoutFinanceAccess(): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Auction catalog only', 'module_access' => json_encode(['auction.catalog']), 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Admin::query()->findOrFail(DB::table('admins')->insertGetId([
            'name' => 'Catalog Admin', 'email' => 'catalog.admin@example.test', 'password' => bcrypt('password'),
            'admin_role_id' => $roleId, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Refund Customer',
            'f_name' => 'Refund',
            'l_name' => 'Customer',
            'email' => "auction.refund.{$batch}@example.test",
            'phone' => '+1700300'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
