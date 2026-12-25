<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Events\AuctionParticipationPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AdminPaymentDecisionLockTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private const ENTRY_FEE = 20.0;

    private const CLAIM_TOTAL = 130.0;

    private const DECISION_VERIFY = 'verify';

    private const DECISION_DENY = 'deny';

    private const NO_LONGER_PENDING_MESSAGE = 'This payment is no longer waiting for verification';

    private const ALREADY_PAID_MESSAGE = 'Payment status already paid';

    private const NO_LONGER_REFUND_DUE_MESSAGE = 'This payment is no longer waiting for a refund';

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            AuctionParticipationPaymentVerifiedEvent::class,
            AuctionClaimPaymentVerifiedEvent::class,
            AuctionDeliveryStatusChangedEvent::class,
            AuctionPaymentRefundDueEvent::class,
        ]);
    }

    public static function entryFeeDecisions(): array
    {
        return [
            self::DECISION_VERIFY => [self::DECISION_VERIFY],
            self::DECISION_DENY => [self::DECISION_DENY],
        ];
    }

    #[Test]
    #[DataProvider('entryFeeDecisions')]
    public function an_offline_entry_fee_decision_locks_the_auction_then_the_entry_fee_then_the_participant(string $decision): void
    {
        $pending = $this->pendingOfflineEntryFee();

        $queries = $this->recordQueries(fn () => $this->decideEntryFee(decision: $decision, participantId: $pending['participant_id'])->assertRedirect());

        $this->assertLockOrder(queries: $queries, tables: ['auction_products', 'auction_transactions', 'auction_participants']);
        $this->assertAuctionLockedBeforeFirstWrite(queries: $queries);

        $participant = DB::table('auction_participants')->find($pending['participant_id']);
        $entryFee = DB::table('auction_transactions')->find($pending['transaction_id']);
        $auction = DB::table('auction_products')->find($pending['auction_id']);

        if ($decision === self::DECISION_VERIFY) {
            $this->assertSame(PaymentStatus::VERIFIED, $participant->entry_fee_payment_status);
            $this->assertSame(PaymentStatus::PAID, $participant->entry_fee_paid_status);
            $this->assertSame(PaymentStatus::PAID, $entryFee->payment_status);
            $this->assertSame(1, (int) $auction->total_participants);
            Event::assertDispatchedTimes(AuctionParticipationPaymentVerifiedEvent::class, 1);

            return;
        }

        $this->assertSame(PaymentStatus::DENIED, $participant->entry_fee_payment_status);
        $this->assertSame('Slip unreadable', $participant->entry_fee_denied_note);
        $this->assertSame(PaymentStatus::DENIED, $entryFee->payment_status);
        $this->assertSame(0, (int) $auction->total_participants);
    }

    #[Test]
    #[DataProvider('entryFeeDecisions')]
    public function an_entry_fee_paid_while_the_admin_waited_for_the_lock_is_not_decided_again(string $decision): void
    {
        $pending = $this->pendingOfflineEntryFee();

        $this->runBeforeTheFirstLock(fn () => $this->settleEntryFeeElsewhere(pending: $pending));
        $queries = $this->recordQueries(fn () => $this->decideEntryFee(decision: $decision, participantId: $pending['participant_id'])->assertRedirect());

        $this->assertSessionToast(message: self::NO_LONGER_PENDING_MESSAGE);
        $this->assertNoWriteTo(queries: $queries, tables: ['auction_participants', 'auction_transactions', 'auction_products']);
        $this->assertSame(PaymentStatus::VERIFIED, DB::table('auction_participants')->where('id', $pending['participant_id'])->value('entry_fee_payment_status'));
        $this->assertSame(PaymentStatus::PAID, DB::table('auction_transactions')->where('id', $pending['transaction_id'])->value('payment_status'));
        Event::assertNotDispatched(AuctionParticipationPaymentVerifiedEvent::class);
    }

    #[Test]
    public function an_offline_entry_fee_on_an_auction_cancelled_while_the_admin_waited_is_not_verified(): void
    {
        $pending = $this->pendingOfflineEntryFee();

        $this->runBeforeTheFirstLock(fn () => DB::table('auction_products')->where('id', $pending['auction_id'])->update(['is_canceled' => 1]));
        $this->decideEntryFee(decision: self::DECISION_VERIFY, participantId: $pending['participant_id'])->assertRedirect();

        $this->assertSessionToast(message: self::NO_LONGER_PENDING_MESSAGE);
        $this->assertSame(PaymentStatus::PENDING, DB::table('auction_participants')->where('id', $pending['participant_id'])->value('entry_fee_payment_status'));
        $this->assertSame(PaymentStatus::PENDING, DB::table('auction_transactions')->where('id', $pending['transaction_id'])->value('payment_status'));
    }

    #[Test]
    public function marking_a_claim_paid_locks_the_auction_then_the_claim_and_pays_it_once(): void
    {
        $auction = $this->claimedAuction();
        $claim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID);

        $queries = $this->recordQueries(fn () => $this->markClaimPaid(auction: $auction)->assertRedirect());
        $this->markClaimPaid(auction: $auction)->assertRedirect();

        $this->assertLockOrder(queries: $queries, tables: ['auction_products', 'auction_transactions']);
        $this->assertAuctionLockedBeforeFirstWrite(queries: $queries);
        $this->assertSessionToast(message: self::ALREADY_PAID_MESSAGE);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame(self::CLAIM_TOTAL, (float) $claim->fresh()->amount);
        $this->assertSame(DeliveryStatus::READY_TO_DELIVERY, $auction->fresh()->delivery_status);
        Event::assertDispatchedTimes(AuctionClaimPaymentVerifiedEvent::class, 1);
    }

    public static function claimsNotAwaitingPayment(): array
    {
        return [
            'denied offline claim' => [PaymentStatus::DENIED, ClaimService::METHOD_OFFLINE],
            'pending offline claim' => [PaymentStatus::PENDING, ClaimService::METHOD_OFFLINE],
            'unpaid gateway claim' => [PaymentStatus::UNPAID, 'stripe'],
            'unpaid claim without a method' => [PaymentStatus::UNPAID, null],
        ];
    }

    #[Test]
    #[DataProvider('claimsNotAwaitingPayment')]
    public function marking_paid_is_refused_for_a_claim_that_is_not_waiting_for_a_payment(string $status, ?string $method): void
    {
        $auction = $this->claimedAuction();
        $claim = $this->insertClaim(auction: $auction, status: $status, method: $method);

        $this->markClaimPaid(auction: $auction)->assertRedirect();

        $this->assertSessionToast(message: 'This claim is not waiting for a payment to be confirmed');
        $this->assertSame($status, $claim->fresh()->payment_status);
        $this->assertNull($auction->fresh()->delivery_status);
        Event::assertNotDispatched(AuctionClaimPaymentVerifiedEvent::class);
    }

    #[Test]
    public function marking_paid_is_refused_on_a_cancelled_auction(): void
    {
        $auction = $this->claimedAuction(overrides: ['is_canceled' => 1]);
        $claim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID);

        $this->markClaimPaid(auction: $auction)->assertRedirect();

        $this->assertSessionToast(message: 'Auction is already canceled');
        $this->assertSame(PaymentStatus::UNPAID, $claim->fresh()->payment_status);
        Event::assertNotDispatched(AuctionClaimPaymentVerifiedEvent::class);
    }

    #[Test]
    public function marking_paid_confirms_an_unpaid_cash_on_delivery_claim(): void
    {
        $auction = $this->claimedAuction();
        $claim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID, method: ClaimService::METHOD_CASH_ON_DELIVERY);

        $this->markClaimPaid(auction: $auction)->assertRedirect();

        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        Event::assertDispatchedTimes(AuctionClaimPaymentVerifiedEvent::class, 1);
    }

    #[Test]
    public function a_claim_paid_while_the_admin_waited_for_the_lock_is_not_marked_paid_again(): void
    {
        $auction = $this->claimedAuction();
        $claim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID);

        $this->runBeforeTheFirstLock(fn () => DB::table('auction_transactions')->where('id', $claim->id)->update(['payment_status' => PaymentStatus::PAID]));
        $queries = $this->recordQueries(fn () => $this->markClaimPaid(auction: $auction)->assertRedirect());

        $this->assertSessionToast(message: self::ALREADY_PAID_MESSAGE);
        $this->assertNoWriteTo(queries: $queries, tables: ['auction_transactions', 'auction_products']);
        $this->assertNull($auction->fresh()->delivery_status);
        Event::assertNotDispatched(AuctionClaimPaymentVerifiedEvent::class);
    }

    #[Test]
    public function delivering_a_cash_on_delivery_claim_locks_the_auction_then_the_claim_and_pays_it_once(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(overrides: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'delivery_status' => DeliveryStatus::ON_THE_WAY]);
        $claim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID, method: ClaimService::METHOD_CASH_ON_DELIVERY);

        $queries = $this->recordQueries(fn () => $this->updateDeliveryStatus(seller: $seller, auction: $auction)->assertOk());
        $this->updateDeliveryStatus(seller: $seller, auction: $auction)->assertOk();

        $this->assertLockOrder(queries: $queries, tables: ['auction_products', 'auction_transactions']);
        $this->assertAuctionLockedBeforeFirstWrite(queries: $queries);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame(DeliveryStatus::DELIVERED, $auction->fresh()->delivery_status);
        Event::assertDispatchedTimes(AuctionClaimPaymentVerifiedEvent::class, 1);
        Event::assertDispatchedTimes(AuctionDeliveryStatusChangedEvent::class, 1);
    }

    #[Test]
    public function a_delivered_auction_cannot_be_stepped_back_by_its_owner(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(overrides: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'delivery_status' => DeliveryStatus::DELIVERED]);
        $this->insertClaim(auction: $auction, status: PaymentStatus::PAID, method: ClaimService::METHOD_CASH_ON_DELIVERY);

        $this->putJson(
            $this->url("auction/seller/products/{$auction->id}/delivery-status"),
            ['delivery_status' => DeliveryStatus::ON_THE_WAY],
            $this->bearer($seller['token']) + ['Accept' => 'application/json'],
        )->assertUnprocessable();

        $this->assertSame(DeliveryStatus::DELIVERED, $auction->fresh()->delivery_status);
        Event::assertNotDispatched(AuctionDeliveryStatusChangedEvent::class);
    }

    #[Test]
    public function delivering_a_cash_on_delivery_claim_pays_the_winners_claim_and_not_a_newer_claim_from_another_bidder(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(overrides: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'delivery_status' => DeliveryStatus::ON_THE_WAY]);
        $winnerClaim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID, method: ClaimService::METHOD_CASH_ON_DELIVERY);
        $otherClaim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID, method: ClaimService::METHOD_CASH_ON_DELIVERY);
        $otherClaim->forceFill(['user_id' => $this->customer()->id, 'created_at' => now()->addMinute()])->save();

        $this->updateDeliveryStatus(seller: $seller, auction: $auction)->assertOk();

        $this->assertSame(PaymentStatus::PAID, $winnerClaim->fresh()->payment_status);
        $this->assertSame(PaymentStatus::UNPAID, $otherClaim->fresh()->payment_status);
        Event::assertDispatchedTimes(AuctionClaimPaymentVerifiedEvent::class, 1);
    }

    #[Test]
    public function a_cash_on_delivery_claim_paid_while_delivery_waited_for_the_lock_is_not_paid_again(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(overrides: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'delivery_status' => DeliveryStatus::ON_THE_WAY]);
        $claim = $this->insertClaim(auction: $auction, status: PaymentStatus::UNPAID, method: ClaimService::METHOD_CASH_ON_DELIVERY);

        $this->runBeforeTheFirstLock(fn () => DB::table('auction_transactions')->where('id', $claim->id)->update(['payment_status' => PaymentStatus::PAID]));
        $queries = $this->recordQueries(fn () => $this->updateDeliveryStatus(seller: $seller, auction: $auction)->assertOk());

        $this->assertNoWriteTo(queries: $queries, tables: ['auction_transactions']);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame(DeliveryStatus::DELIVERED, $auction->fresh()->delivery_status);
        Event::assertNotDispatched(AuctionClaimPaymentVerifiedEvent::class);
    }

    #[Test]
    public function marking_a_payment_refunded_locks_the_auction_before_the_refund_row(): void
    {
        $refundDue = $this->refundDuePayment();

        $queries = $this->recordQueries(fn () => $this->markRefunded(refundDue: $refundDue, reference: 'BANK-REF-1')->assertRedirect());

        $this->assertLockOrder(queries: $queries, tables: ['auction_products', 'auction_transactions']);
        $this->assertAuctionLockedBeforeFirstWrite(queries: $queries);
        $this->assertSame(PaymentStatus::REFUNDED, $refundDue->fresh()->payment_status);
        $this->assertSame('BANK-REF-1', $refundDue->fresh()->payment_info[TransactionService::PAYMENT_INFO_REFUND_REFERENCE] ?? null);
    }

    #[Test]
    public function a_payment_refunded_while_the_admin_waited_for_the_lock_is_not_refunded_again(): void
    {
        $refundDue = $this->refundDuePayment();

        $this->runBeforeTheFirstLock(fn () => DB::table('auction_transactions')->where('id', $refundDue->id)->update([
            'payment_status' => PaymentStatus::REFUNDED,
            'payment_info' => json_encode([TransactionService::PAYMENT_INFO_REFUND_REFERENCE => 'FIRST-REF']),
        ]));
        $queries = $this->recordQueries(fn () => $this->markRefunded(refundDue: $refundDue, reference: 'SECOND-REF')->assertRedirect());

        $this->assertSessionToast(message: self::NO_LONGER_REFUND_DUE_MESSAGE);
        $this->assertNoWriteTo(queries: $queries, tables: ['auction_transactions']);
        $this->assertSame('FIRST-REF', $refundDue->fresh()->payment_info[TransactionService::PAYMENT_INFO_REFUND_REFERENCE] ?? null);
    }

    #[Test]
    public function refunding_a_payment_to_the_wallet_locks_the_auction_then_the_refund_row_then_the_customer(): void
    {
        $refundDue = $this->refundDuePayment();

        $queries = $this->recordQueries(fn () => $this->refundToWallet(refundDue: $refundDue)->assertRedirect());

        $this->assertLockOrder(queries: $queries, tables: ['auction_products', 'auction_transactions', 'users']);
        $this->assertAuctionLockedBeforeFirstWrite(queries: $queries);
        $this->assertSame(PaymentStatus::REFUNDED, $refundDue->fresh()->payment_status);
        $this->assertSame(self::CLAIM_TOTAL, (float) User::query()->findOrFail($refundDue->user_id)->wallet_balance);
    }

    #[Test]
    public function a_payment_refunded_while_the_admin_waited_for_the_lock_is_not_credited_to_the_wallet(): void
    {
        $refundDue = $this->refundDuePayment();

        $this->runBeforeTheFirstLock(fn () => DB::table('auction_transactions')->where('id', $refundDue->id)->update([
            'payment_status' => PaymentStatus::REFUNDED,
            'payment_info' => json_encode([TransactionService::PAYMENT_INFO_REFUND_REFERENCE => 'FIRST-REF']),
        ]));
        $queries = $this->recordQueries(fn () => $this->refundToWallet(refundDue: $refundDue)->assertRedirect());

        $this->assertSessionToast(message: self::NO_LONGER_REFUND_DUE_MESSAGE);
        $this->assertNoWriteTo(queries: $queries, tables: ['auction_transactions', 'users']);
        $this->assertSame('FIRST-REF', $refundDue->fresh()->payment_info[TransactionService::PAYMENT_INFO_REFUND_REFERENCE] ?? null);
        $this->assertSame(0.0, (float) User::query()->findOrFail($refundDue->user_id)->wallet_balance);
    }

    private function refundToWallet(AuctionTransaction $refundDue): TestResponse
    {
        return $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.refund-due-payments.refund-to-wallet'), ['id' => $refundDue->id]);
    }

    private function decideEntryFee(string $decision, int $participantId): TestResponse
    {
        return $decision === self::DECISION_VERIFY
            ? $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.entry-fee-payments.verify'), ['id' => $participantId])
            : $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.entry-fee-payments.deny'), ['id' => $participantId, 'entry_fee_denied_note' => 'Slip unreadable']);
    }

    private function markClaimPaid(AuctionProduct $auction): TestResponse
    {
        return $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.products.claim-payment.mark-paid'), ['auction_product_id' => $auction->id]);
    }

    private function updateDeliveryStatus(array $seller, AuctionProduct $auction): TestResponse
    {
        return $this->putJson(
            $this->url("auction/seller/products/{$auction->id}/delivery-status"),
            ['delivery_status' => DeliveryStatus::DELIVERED],
            $this->bearer($seller['token']) + ['Accept' => 'application/json'],
        );
    }

    private function markRefunded(AuctionTransaction $refundDue, string $reference): TestResponse
    {
        return $this->actingAs($this->superAdmin(), 'admin')->post(route('admin.auction.refund-due-payments.mark-refunded'), [
            'id' => $refundDue->id,
            'refund_reference' => $reference,
        ]);
    }

    /** @return array{auction_id: int, participant_id: int, transaction_id: int, customer_id: int} */
    private function pendingOfflineEntryFee(): array
    {
        $customer = $this->customer();
        $auctionId = (int) $this->seedAuction(['total_participants' => 0])->id;

        $transactionId = (int) DB::table('auction_transactions')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $customer->id,
            'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE,
            'amount' => self::ENTRY_FEE,
            'payment_method' => EntryFeeService::METHOD_OFFLINE,
            'payment_status' => PaymentStatus::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $participantId = (int) DB::table('auction_participants')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $customer->id,
            'entry_fee_paid_status' => PaymentStatus::UNPAID,
            'entry_fee_paid_amount' => self::ENTRY_FEE,
            'entry_fee_payment_method' => EntryFeeService::METHOD_OFFLINE,
            'entry_fee_payment_status' => PaymentStatus::PENDING,
            'transaction_id' => $transactionId,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['auction_id' => $auctionId, 'participant_id' => $participantId, 'transaction_id' => $transactionId, 'customer_id' => (int) $customer->id];
    }

    /** @param array{auction_id: int, participant_id: int, transaction_id: int, customer_id: int} $pending */
    private function settleEntryFeeElsewhere(array $pending): void
    {
        DB::table('auction_transactions')->where('id', $pending['transaction_id'])->update([
            'payment_method' => 'stripe',
            'payment_status' => PaymentStatus::PAID,
        ]);
        DB::table('auction_participants')->where('id', $pending['participant_id'])->update([
            'entry_fee_paid_status' => PaymentStatus::PAID,
            'entry_fee_payment_method' => 'stripe',
            'entry_fee_payment_status' => PaymentStatus::VERIFIED,
        ]);
    }

    private function claimedAuction(array $overrides = []): AuctionProduct
    {
        $winner = $this->customer();

        $auctionId = $this->seedAuction(array_merge([
            'owner_type' => OwnerType::ADMIN,
            'owner_id' => 1,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'current_highest_bid_amount' => 100,
            'shipping_fee' => 20,
            'total_tax_amount' => 10,
            'winner_user_id' => $winner->id,
        ], $overrides))->id;

        $bidId = DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $winner->id,
            'bid_amount' => 100,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2)->subHour(),
            'created_at' => now()->subDays(2)->subHour(),
            'updated_at' => now()->subDays(2)->subHour(),
        ]);

        DB::table('auction_products')->where('id', $auctionId)->update(['winning_bid_id' => $bidId]);

        return AuctionProduct::query()->findOrFail($auctionId);
    }

    private function insertClaim(AuctionProduct $auction, string $status, ?string $method = ClaimService::METHOD_OFFLINE): AuctionTransaction
    {
        return AuctionTransaction::query()->create([
            'auction_product_id' => $auction->id,
            'user_id' => $auction->winner_user_id,
            'bid_id' => $auction->winning_bid_id,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => self::CLAIM_TOTAL,
            'payment_method' => $method,
            'payment_status' => $status,
        ]);
    }

    private function refundDuePayment(): AuctionTransaction
    {
        return app(TransactionService::class)->recordRefundDue(
            auctionProductId: $this->seedAuction()->id,
            customerId: $this->customer()->id,
            type: TransactionType::AUCTION_PAYMENT,
            amount: self::CLAIM_TOTAL,
            paymentMethod: 'stripe',
            transactionRef: 'decision-lock-refund-'.self::$customerBatch,
            paymentRequestId: null,
            reason: 'not-eligible',
        );
    }

    private function runBeforeTheFirstLock(callable $concurrentWrite): void
    {
        $hasRun = false;

        DB::beforeExecuting(function (string $query) use (&$hasRun, $concurrentWrite): void {
            if ($hasRun || ! str_contains(strtolower($query), 'for update')) {
                return;
            }

            $hasRun = true;
            $concurrentWrite();
        });
    }

    /** @return list<array{sql: string, in_transaction: bool}> */
    private function recordQueries(callable $operation): array
    {
        $outerTransactionLevel = DB::transactionLevel();
        $queries = [];

        DB::listen(function (QueryExecuted $query) use ($outerTransactionLevel, &$queries): void {
            $queries[] = ['sql' => strtolower($query->sql), 'in_transaction' => $query->connection->transactionLevel() > $outerTransactionLevel];
        });

        $operation();

        return $queries;
    }

    /**
     * @param  list<array{sql: string, in_transaction: bool}>  $queries
     * @param  list<string>  $tables
     */
    private function assertLockOrder(array $queries, array $tables): void
    {
        $locks = collect($queries)->filter(fn (array $query): bool => $query['in_transaction'] && str_contains($query['sql'], 'for update'))->values();

        $this->assertGreaterThanOrEqual(count($tables), $locks->count(), 'The decision takes fewer row locks than expected.');

        foreach ($tables as $position => $table) {
            $this->assertStringContainsString("from `{$table}`", $locks[$position]['sql'], "Lock #{$position} is not on `{$table}`.");
        }
    }

    /** @param list<array{sql: string, in_transaction: bool}> $queries */
    private function assertAuctionLockedBeforeFirstWrite(array $queries): void
    {
        $recorded = collect($queries);
        $firstWriteIndex = $recorded->search(fn (array $query): bool => preg_match('/^\s*(insert into|update|delete from) `auction_/', $query['sql']) === 1);
        $auctionLockIndex = $recorded->search(
            fn (array $query): bool => $query['in_transaction'] && str_contains($query['sql'], 'for update') && str_contains($query['sql'], 'from `auction_products`'),
        );

        $this->assertNotFalse($auctionLockIndex, 'The decision never locks the auction row.');
        $this->assertNotFalse($firstWriteIndex, 'The decision wrote nothing.');
        $this->assertLessThan($firstWriteIndex, $auctionLockIndex, 'The decision writes before it locks the auction row.');
    }

    /**
     * @param  list<array{sql: string, in_transaction: bool}>  $queries
     * @param  list<string>  $tables
     */
    private function assertNoWriteTo(array $queries, array $tables): void
    {
        $firstLockIndex = collect($queries)->search(fn (array $query): bool => $query['in_transaction'] && str_contains($query['sql'], 'for update'));

        $this->assertNotFalse($firstLockIndex, 'The decision takes no row lock.');

        foreach (array_slice($queries, $firstLockIndex) as $query) {
            foreach ($tables as $table) {
                $this->assertDoesNotMatchRegularExpression("/^\\s*(insert into|update|delete from) `{$table}`/", $query['sql'], "The refused decision wrote to `{$table}`.");
            }
        }
    }

    private function assertSessionToast(string $message): void
    {
        $toasts = json_encode(session()->all());

        $this->assertStringContainsString($message, (string) $toasts);
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Decision Lock Customer',
            'f_name' => 'Decision',
            'l_name' => 'Lock',
            'email' => "auction.decision.lock.{$batch}@example.test",
            'phone' => '+1700600'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Decision Lock Admin', 'email' => 'decision.lock.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }
}
