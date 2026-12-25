<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Models\Journal;
use App\Enums\LedgerAccount;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\WithdrawRequest;
use App\Observers\Ledger\LoyaltyPointTransactionLedgerObserver;
use App\Observers\Ledger\OrderLedgerObserver;
use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Observers\Ledger\WithdrawRequestLedgerObserver;
use App\Services\New\Ledger\LedgerOutboxService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\LoyaltyPointTransactionService;
use App\Services\New\RefundRequestService;
use App\Services\New\WithdrawRequestService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionRefundToWalletRequestedEvent;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Observers\EntryFeeLedgerObserver;
use Modules\Auction\app\Observers\PaymentRefundLedgerObserver;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class LedgerOutboxObserversTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['ledger.live_posting' => true, 'ledger.enabled' => true]);
    }

    public function test_an_order_marked_paid_posts_through_the_outbox(): void
    {
        $orderId = $this->insertOrder(orderStatus: 'pending', paymentStatus: 'unpaid');

        DB::transaction(fn () => Order::query()->findOrFail($orderId)->update(['payment_status' => 'paid']));

        $this->assertNotNull($this->entry(event: OrderLedgerObserver::OUTBOX_EVENT_ORDER, sourceId: $orderId)->posted_at);
        $this->assertSame(1, Journal::query()->where('idempotency_key', 'payment:order:'.$orderId)->count());
    }

    public function test_a_delivered_order_whose_journal_cannot_post_keeps_the_delivery_and_waits_on_the_outbox(): void
    {
        $orderId = $this->insertOrder(orderStatus: 'pending', paymentStatus: 'unpaid');

        DB::transaction(fn () => Order::query()->findOrFail($orderId)->update(['order_status' => 'delivered']));

        $entry = $this->entry(event: OrderLedgerObserver::OUTBOX_EVENT_ORDER, sourceId: $orderId);
        $this->assertSame('delivered', DB::table('orders')->where('id', $orderId)->value('order_status'));
        $this->assertNull($entry->posted_at);
        $this->assertStringContainsString(LedgerPostingService::RESULT_AMOUNT_MISMATCH, (string) $entry->last_error);
    }

    public function test_a_withdraw_request_and_its_deletion_post_through_the_outbox(): void
    {
        $sellerId = (int) (DB::table('sellers')->orderBy('id')->value('id') ?? 1);
        $withdraw = DB::transaction(fn (): Model => WithdrawRequest::query()->forceCreate([
            'seller_id' => $sellerId, 'amount' => 25, 'approved' => WithdrawRequestService::APPROVAL_PENDING,
        ]));

        $this->assertNotNull($this->entry(event: WithdrawRequestLedgerObserver::OUTBOX_EVENT_PAYOUT, sourceId: $withdraw->id)->posted_at);
        $this->assertSame(1, Journal::query()->where('idempotency_key', 'like', 'payout:seller:'.$withdraw->id.':requested%')->count());

        DB::transaction(fn () => $withdraw->delete());

        $this->assertNotNull($this->entry(event: WithdrawRequestLedgerObserver::OUTBOX_EVENT_PAYOUT_REVERSAL, sourceId: $withdraw->id)->posted_at);
        $requested = Journal::query()->where('idempotency_key', 'like', 'payout:seller:'.$withdraw->id.':requested%')->firstOrFail();
        $this->assertTrue($requested->reversal()->exists());
    }

    public function test_a_refund_status_change_posts_through_the_outbox(): void
    {
        $orderId = $this->insertOrder(orderStatus: 'delivered', paymentStatus: 'paid', paymentMethod: 'cash_on_delivery');
        $detailId = DB::table('order_details')->insertGetId(['order_id' => $orderId, 'product_id' => 1, 'seller_id' => 1, 'qty' => 1, 'price' => 40, 'tax' => 0, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $refundId = DB::table('refund_requests')->insertGetId([
            'order_details_id' => $detailId, 'customer_id' => $this->customerId(), 'status' => 'pending', 'amount' => 40,
            'product_id' => 1, 'order_id' => $orderId, 'refund_reason' => 'Damaged', 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::transaction(fn () => RefundRequest::query()->findOrFail($refundId)->update(['status' => RefundRequestService::STATUS_APPROVED]));

        $this->assertNotNull($this->entry(event: RefundRequestLedgerObserver::OUTBOX_EVENT_REFUND_STATUS, sourceId: $refundId)->posted_at);
        $this->assertSame(1, Journal::query()->where('idempotency_key', 'refund:'.$refundId.':approved')->count());
    }

    public function test_a_wholesale_refund_to_wallet_follows_the_wholesale_refund_to_wallet_setting(): void
    {
        $this->pinBusinessSettings(['wallet_status' => 1, 'wallet_add_refund' => 0, 'wholesale_wallet_add_refund' => 1]);
        Cache::flush();
        $orderId = $this->insertOrder(orderStatus: 'delivered', paymentStatus: 'paid', paymentMethod: 'cash_on_delivery', businessModule: 'wholesale');
        $detailId = DB::table('order_details')->insertGetId(['order_id' => $orderId, 'product_id' => 1, 'seller_id' => 1, 'qty' => 1, 'price' => 40, 'tax' => 0, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $refundId = DB::table('refund_requests')->insertGetId([
            'order_details_id' => $detailId, 'customer_id' => $this->customerId(), 'status' => 'approved', 'amount' => 40,
            'product_id' => 1, 'order_id' => $orderId, 'refund_reason' => 'Damaged', 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::transaction(fn () => RefundRequest::query()->findOrFail($refundId)->update([
            'status' => RefundRequestService::STATUS_REFUNDED,
            'payment_method' => RefundRequestService::PAYMENT_METHOD_CUSTOMER_WALLET,
            'payment_status' => RefundRequestService::PAYMENT_STATUS_PAID,
        ]));

        $creditsCustomerWallet = Journal::query()->where('idempotency_key', 'like', 'refund:'.$refundId.':%')->get()
            ->contains(fn (Journal $journal): bool => $journal->entries()->where('credit', '>', 0)->whereHas('account', fn ($account) => $account->where('code', LedgerAccount::CUSTOMER_WALLET))->exists());

        $this->assertTrue($creditsCustomerWallet);
    }

    public function test_an_auction_entry_fee_posts_through_the_outbox(): void
    {
        if (! class_exists(AuctionTransaction::class)) {
            $this->markTestSkipped('The Auction module is not installed.');
        }

        $fee = DB::transaction(fn (): Model => AuctionTransaction::query()->create([
            'auction_product_id' => 1, 'user_id' => $this->customerId(), 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE,
            'amount' => 15, 'currency_code' => 'USD', 'payment_method' => 'stripe', 'payment_status' => PaymentStatus::PAID,
        ]));

        if (DB::table('ledger_outbox')->where('idempotency_key', EntryFeeLedgerObserver::OUTBOX_EVENT_ENTRY_FEE.':'.$fee->id)->doesntExist()) {
            $this->markTestSkipped('The Auction observers are not registered (addon unpublished).');
        }

        $this->assertNotNull($this->entry(event: EntryFeeLedgerObserver::OUTBOX_EVENT_ENTRY_FEE, sourceId: $fee->id)->posted_at);
        $this->assertSame(1, Journal::query()->where('idempotency_key', 'auction_entry_fee:'.$fee->id)->count());
    }

    public function test_an_auction_refund_paid_to_the_wallet_in_the_same_transaction_posts_both_legs_from_one_outbox_row(): void
    {
        if (! class_exists(AuctionTransaction::class)) {
            $this->markTestSkipped('The Auction module is not installed.');
        }

        $this->pinBusinessSetting(type: 'wallet_status', value: 1);
        $customerId = $this->customerId();

        $refund = DB::transaction(function () use ($customerId): AuctionTransaction {
            $refundDue = app(TransactionService::class)->recordRefundDue(
                auctionProductId: 990990,
                customerId: $customerId,
                type: TransactionType::AUCTION_PAYMENT,
                amount: 15,
                paymentMethod: 'stripe',
                transactionRef: null,
                paymentRequestId: 'outbox-refund-'.Str::uuid(),
                reason: 'not-eligible',
            );
            event(new AuctionRefundToWalletRequestedEvent(auctionTransactionId: $refundDue->id));

            return $refundDue->refresh();
        });

        if (DB::table('ledger_outbox')->where('idempotency_key', PaymentRefundLedgerObserver::OUTBOX_EVENT_PAYMENT_REFUND.':'.$refund->id)->doesntExist()) {
            $this->markTestSkipped('The Auction observers are not registered (addon unpublished).');
        }

        $this->assertSame(PaymentStatus::REFUNDED, $refund->payment_status);
        $this->assertNotNull($this->entry(event: PaymentRefundLedgerObserver::OUTBOX_EVENT_PAYMENT_REFUND, sourceId: $refund->id)->posted_at);
        $this->assertSame(1, Journal::query()->where('idempotency_key', 'auction_refund_due:'.$refund->id)->count());
        $this->assertSame(1, Journal::query()->where('idempotency_key', 'auction_refund_due:'.$refund->id.':to_wallet')->count());
        $this->assertSame(0, Journal::query()->where('idempotency_key', 'auction_refund_due:'.$refund->id.':refunded')->count());
        $this->assertSame(15.0, (float) DB::table('users')->where('id', $customerId)->value('wallet_balance'));
    }

    public function test_a_source_changed_while_posting_is_posted_again(): void
    {
        $outboxService = app(LedgerOutboxService::class);
        $first = $outboxService->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: 'revision.test', sourceId: '1');
        $second = $outboxService->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: 'revision.test', sourceId: '1');

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame($first['revision'] + 1, $second['revision']);
        $this->assertFalse($outboxService->markPosted(id: $first['id'], revision: $first['revision']));
        $this->assertNull($outboxService->find(id: $first['id'])->posted_at);
        $this->assertTrue($outboxService->markPosted(id: $second['id'], revision: $second['revision']));
    }

    public function test_a_change_arriving_during_the_post_keeps_the_row_open(): void
    {
        $outboxService = app(LedgerOutboxService::class);
        $observer = new class(app(LedgerPostingService::class), app(LoyaltyPointTransactionService::class)) extends LoyaltyPointTransactionLedgerObserver
        {
            public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
            {
                app(LedgerOutboxService::class)->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: $event, sourceId: $sourceId);

                return [['domain' => 'loyalty', 'subject' => 'test', 'result' => LedgerPostingService::RESULT_POSTED]];
            }
        };
        $entry = $outboxService->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: 'revision.during', sourceId: '2');

        $this->assertTrue($observer->postOutboxEntry(entryId: $entry['id']));
        $this->assertNull($outboxService->find(id: $entry['id'])->posted_at);
    }

    public function test_re_arming_keeps_the_attempts_until_posted(): void
    {
        $outboxService = app(LedgerOutboxService::class);
        $entry = $outboxService->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: 'rearm.test', sourceId: '3');
        $outboxService->markFailed(id: $entry['id'], revision: $entry['revision'], error: 'first failure');
        $rearmed = $outboxService->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: 'rearm.test', sourceId: '3');

        $this->assertSame(1, $outboxService->find(id: $entry['id'])->attempts);
        $this->assertTrue($outboxService->find(id: $entry['id'])->next_attempt_at->isFuture());

        $outboxService->markPosted(id: $rearmed['id'], revision: $rearmed['revision']);
        $outboxService->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: 'rearm.test', sourceId: '3');

        $this->assertSame(0, $outboxService->find(id: $entry['id'])->attempts);
        $this->assertNull($outboxService->find(id: $entry['id'])->posted_at);
    }

    public function test_an_unknown_observer_row_backs_off_without_stalling_the_worker(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: 10);
        DB::table('ledger_outbox')->insert([
            'observer' => 'App\\Observers\\Ledger\\MissingObserver', 'event' => 'unknown', 'source_id' => '1', 'idempotency_key' => 'unknown:'.Str::random(8),
            'payload' => '[]', 'revision' => 1, 'attempts' => 0, 'next_attempt_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unknownId = (int) DB::table('ledger_outbox')->where('observer', 'App\\Observers\\Ledger\\MissingObserver')->latest('id')->value('id');
        $throwing = app(LedgerOutboxService::class)->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: LoyaltyPointTransactionLedgerObserver::OUTBOX_EVENT_LOYALTY, sourceId: '999999999');
        DB::table('ledger_outbox')->whereIn('id', [$throwing['id']])->update(['next_attempt_at' => now()->subMinute()]);
        $this->app->instance(LoyaltyPointTransactionLedgerObserver::class, Mockery::mock(LoyaltyPointTransactionLedgerObserver::class, function ($mock): void {
            $mock->shouldReceive('postOutboxEntry')->andThrow(new RuntimeException('observer exploded'));
        }));

        $this->artisan('ledger:post-outbox')->assertSuccessful();

        $unknown = app(LedgerOutboxService::class)->find(id: $unknownId);
        $exploded = app(LedgerOutboxService::class)->find(id: $throwing['id']);
        $this->assertSame(1, $unknown->attempts);
        $this->assertStringContainsString('Unknown ledger observer', (string) $unknown->last_error);
        $this->assertTrue($unknown->next_attempt_at->isFuture());
        $this->assertSame(1, $exploded->attempts);
        $this->assertStringContainsString('observer exploded', (string) $exploded->last_error);
    }

    public function test_a_missing_outbox_table_falls_back_to_posting_after_commit(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: 10);
        $this->partialMock(LedgerOutboxService::class, fn ($mock) => $mock->shouldReceive('isAvailable')->andReturnFalse());
        $rowsBefore = DB::table('ledger_outbox')->count();

        $pointRow = DB::transaction(fn (): Model => app(LoyaltyPointTransactionService::class)->createPointEntry(
            customerId: $this->customerId(),
            currentPoint: 0,
            amount: 30,
            transactionType: LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            reference: 'no outbox table',
        ));

        $this->assertSame($rowsBefore, DB::table('ledger_outbox')->count());
        $this->assertSame(1, Journal::query()->where('idempotency_key', 'loyalty:'.$pointRow->id)->count());
    }

    private function entry(string $event, int|string $sourceId): Model
    {
        $id = DB::table('ledger_outbox')->where('idempotency_key', $event.':'.$sourceId)->value('id');
        $this->assertNotNull($id, $event.':'.$sourceId);

        return app(LedgerOutboxService::class)->find(id: $id);
    }

    private function insertOrder(string $orderStatus, string $paymentStatus, string $paymentMethod = 'digital_payment', string $businessModule = 'retail'): int
    {
        $orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);

        DB::table('orders')->insert([
            'id' => $orderId, 'business_module' => $businessModule, 'customer_id' => $this->customerId(), 'is_guest' => 0, 'customer_type' => 'customer',
            'seller_id' => 1, 'seller_is' => 'admin', 'order_type' => 'default_type', 'order_status' => $orderStatus,
            'payment_status' => $paymentStatus, 'payment_method' => $paymentMethod, 'order_amount' => 40,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $orderId;
    }

    private function customerId(): int
    {
        return (int) DB::table('users')->insertGetId([
            'f_name' => 'Outbox', 'l_name' => 'Observer', 'email' => 'outbox-observer-'.Str::random(10).'@example.test', 'phone' => '+88013'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
