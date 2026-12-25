<?php

namespace Tests\Feature\Auction;

use App\Models\User;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionClaimExpiredEvent;
use Modules\Auction\app\Events\AuctionClaimRequestedEvent;
use Modules\Auction\app\Events\AuctionClaimSubmittedEvent;
use Modules\Auction\app\Events\AuctionItemClaimedEvent;
use Modules\Auction\app\Events\AuctionNextBidderEligibleEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Jobs\ProcessAuctionClaimJob;
use Modules\Auction\app\Models\AuctionBid;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Bid\LeadBidderService;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class ClaimTest extends ContractTestCase
{
    use PinsBusinessSettings;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const WINNING_BID = 300;

    private const RUNNER_UP_BID = 250;

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionClaimSubmittedEvent::class, AuctionItemClaimedEvent::class, AuctionPaymentRefundDueEvent::class, AuctionClaimExpiredEvent::class, AuctionNextBidderEligibleEvent::class]);
        $this->useSetting(type: 'wallet_status', value: 1);
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $this->useSetting(type: 'auction_winner_claim_time_limit', value: ['status' => 0, 'value' => 0, 'unit' => 'hour']);
    }

    #[Test]
    public function only_the_highest_bidder_is_eligible_to_claim(): void
    {
        [$auction, $winner, $runnerUp] = $this->endedAuctionWithTwoBidders();

        $winnerBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $runnerUpBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $runnerUp->id);
        $leadBid = $this->leadBidderService()->resolveLeadBid($auction);

        $this->assertNotNull($winnerBid);
        $this->assertSame(self::WINNING_BID, (int) $winnerBid->bid_amount);
        $this->assertNull($runnerUpBid);
        $this->assertNull($this->claimService()->getBlockingReason(auction: $auction, customerId: (int) $winner->id, eligibleBid: $winnerBid, leadBid: $leadBid, shippingAddress: []));
        $this->assertSame(ClaimService::REASON_NOT_ELIGIBLE, $this->claimService()->getBlockingReason(auction: $auction, customerId: (int) $runnerUp->id, eligibleBid: $runnerUpBid, leadBid: $leadBid, shippingAddress: []));
    }

    #[Test]
    public function a_claim_before_the_auction_ends_is_refused(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders(['end_time' => now()->addHour(), 'auction_current_status' => AuctionStatus::LIVE]);
        $leadBid = $this->leadBidderService()->resolveLeadBid($auction);

        $blocked = $this->claimService()->getBlockingReason(auction: $auction, customerId: (int) $winner->id, eligibleBid: $leadBid, leadBid: $leadBid, shippingAddress: []);

        $this->assertSame(ClaimService::REASON_NOT_ENDED, $blocked);
    }

    #[Test]
    public function a_wallet_claim_debits_the_payable_amount_and_records_the_winner(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $payable = $this->claimService()->getPayableAmount($auction, $eligibleBid);

        $outcome = $this->claimByWallet(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: $payable);

        $this->assertSame(ClaimService::OUTCOME_OK, $outcome);
        $this->assertEqualsWithDelta(1000 - $payable, (float) $winner->fresh()->wallet_balance, 0.0001);

        $stored = $auction->fresh();
        $this->assertSame((int) $winner->id, (int) $stored->winner_user_id);
        $this->assertSame((int) $eligibleBid->id, (int) $stored->winning_bid_id);

        $claimTransactions = $this->claimTransactions(auction: $auction, customer: $winner);
        $this->assertCount(1, $claimTransactions);
        $this->assertSame(PaymentStatus::PAID, $claimTransactions->first()->payment_status);
        $this->assertEqualsWithDelta($payable, (float) $claimTransactions->first()->amount, 0.0001);
        Event::assertDispatchedTimes(AuctionItemClaimedEvent::class, 1);
    }

    #[Test]
    public function a_settled_claim_blocks_the_next_attempt_before_any_debit(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $payable = $this->claimService()->getPayableAmount($auction, $eligibleBid);
        $this->claimByWallet(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: $payable);

        $claimed = $auction->fresh();
        $secondEligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($claimed, (int) $winner->id);
        $blocked = $this->claimService()->getBlockingReason(
            auction: $claimed,
            customerId: (int) $winner->id,
            eligibleBid: $secondEligibleBid,
            leadBid: $this->leadBidderService()->resolveLeadBid($claimed),
            shippingAddress: [],
        );

        $this->assertNull($secondEligibleBid);
        $this->assertNotNull($blocked);
        $this->assertEqualsWithDelta(1000 - $payable, (float) $winner->fresh()->wallet_balance, 0.0001);
    }

    #[Test]
    public function a_repeated_wallet_claim_debits_the_wallet_only_once(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $payable = $this->claimService()->getPayableAmount($auction, $eligibleBid);

        $this->claimByWallet(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: $payable);
        $this->claimByWallet(auction: $auction->fresh(), winner: $winner->fresh(), eligibleBid: $eligibleBid, payable: $payable);

        $this->assertEqualsWithDelta(1000 - $payable, (float) $winner->fresh()->wallet_balance, 0.0001, 'The second claim() debited the wallet again: the settled claim is not re-checked under a lock on the auction row (S-43).');
    }

    #[Test]
    public function a_wallet_claim_locks_the_auction_row_before_the_debit(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $payable = $this->claimService()->getPayableAmount($auction, $eligibleBid);

        $queries = $this->recordQueries(fn () => $this->claimByWallet(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: $payable));

        $this->assertGuardedRowLockedBeforeFirstWrite(
            queries: $queries,
            guardedTables: ['auction_products'],
            message: 'claim() never reads the auction row with select ... for update inside its transaction before the debit, so two concurrent claims both pass the settled-claim check (S-43).',
        );
    }

    #[Test]
    public function an_insufficient_wallet_balance_records_no_claim(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders(winnerBalance: 10);
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);

        $outcome = $this->claimByWallet(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: $this->claimService()->getPayableAmount($auction, $eligibleBid));

        $this->assertSame(ClaimService::REASON_INSUFFICIENT_BALANCE, $outcome);
        $this->assertSame(10.0, (float) $winner->fresh()->wallet_balance);
        $this->assertNull($auction->fresh()->winner_user_id);
        $this->assertCount(0, $this->claimTransactions(auction: $auction, customer: $winner));
    }

    public static function claimRequestMethods(): array
    {
        return [
            'wallet' => [ClaimService::METHOD_WALLET],
            'cash on delivery' => [ClaimService::METHOD_CASH_ON_DELIVERY],
        ];
    }

    #[Test]
    #[DataProvider('claimRequestMethods')]
    public function a_settled_claim_moves_the_auction_to_purchase_complete_without_waiting_for_the_scheduler(string $paymentMethod): void
    {
        $this->pinBusinessSetting(type: 'cash_on_delivery', value: ['status' => 1]);
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $payable = $this->claimService()->getPayableAmount($auction, $eligibleBid);

        $outcome = $this->requestClaim(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: $payable, paymentMethod: $paymentMethod);

        $this->assertSame(ClaimService::OUTCOME_OK, $outcome);
        $this->assertSame(AuctionStatus::PURCHASE_COMPLETE, $auction->fresh()->auction_current_status);
    }

    #[Test]
    public function a_settled_gateway_claim_moves_the_auction_to_purchase_complete_without_waiting_for_the_scheduler(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $eligibleBid));

        $this->assertSame(AuctionStatus::PURCHASE_COMPLETE, $auction->fresh()->auction_current_status);
    }

    #[Test]
    public function a_replayed_gateway_claim_callback_settles_the_claim_once(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $paymentData = $this->gatewayPayment(auction: $auction, payer: $winner, bid: $eligibleBid);

        auction_claim_payment_success($paymentData);
        auction_claim_payment_success($paymentData);

        $this->assertCount(1, $this->claimTransactions(auction: $auction, customer: $winner));
        $this->assertSame((int) $winner->id, (int) $auction->fresh()->winner_user_id);
        Event::assertDispatchedTimes(AuctionItemClaimedEvent::class, 1);
    }

    #[Test]
    public function a_gateway_claim_callback_from_a_customer_who_is_not_the_winner_is_recorded_as_refund_due(): void
    {
        [$auction, $winner, $runnerUp] = $this->endedAuctionWithTwoBidders();
        $winningBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $this->claimByWallet(auction: $auction, winner: $winner, eligibleBid: $winningBid, payable: $this->claimService()->getPayableAmount($auction, $winningBid));
        $runnerUpBid = AuctionBid::query()->where(['auction_product_id' => $auction->id, 'user_id' => $runnerUp->id])->firstOrFail();

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $runnerUp, bid: $runnerUpBid));

        $stored = $auction->fresh();
        $this->assertSame((int) $winner->id, (int) $stored->winner_user_id, 'The gateway claim hook overwrote the winner with a customer who is not eligible (S-44).');
        $this->assertSame((int) $winningBid->id, (int) $stored->winning_bid_id);
        $this->assertCount(0, $this->claimTransactions(auction: $auction, customer: $runnerUp)->whereNotIn('payment_status', PaymentStatus::REFUND_STATUSES));
        $this->assertRefundDueRecorded(auction: $auction, payer: $runnerUp, reason: ClaimService::REASON_NOT_ELIGIBLE);
    }

    #[Test]
    public function a_gateway_claim_started_inside_the_payers_claim_window_is_honoured_after_the_window_closed(): void
    {
        [$auction, $winner, , $winnerBid] = $this->auctionPassedToTheRunnerUp();

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $winnerBid, requestedAt: now()->subMinutes(90)));

        $stored = $auction->fresh();
        $this->assertSame((int) $winner->id, (int) $stored->winner_user_id);
        $this->assertSame((int) $winnerBid->id, (int) $stored->winning_bid_id);
        $this->assertSame([PaymentStatus::PAID], $this->claimTransactions(auction: $auction, customer: $winner)->pluck('payment_status')->all());
        Event::assertDispatchedTimes(AuctionItemClaimedEvent::class, 1);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    #[Test]
    public function a_gateway_claim_started_after_the_payers_claim_window_closed_is_recorded_as_refund_due(): void
    {
        [$auction, $winner, $runnerUp, $winnerBid, $runnerUpBid] = $this->auctionPassedToTheRunnerUp();

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $winnerBid, requestedAt: now()->subMinutes(30)));

        $stored = $auction->fresh();
        $this->assertSame((int) $runnerUp->id, (int) $stored->winner_user_id, 'A payment started after the claim window closed displaced the current winner.');
        $this->assertSame((int) $runnerUpBid->id, (int) $stored->winning_bid_id);
        $this->assertRefundDueRecorded(auction: $auction, payer: $winner, reason: ClaimService::REASON_NOT_ELIGIBLE);
        Event::assertNotDispatched(AuctionItemClaimedEvent::class);
    }

    #[Test]
    public function a_gateway_payment_from_a_winner_with_a_pending_offline_claim_is_recorded_as_refund_due(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $offlineOutcome = $this->requestClaim(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: 300, paymentMethod: ClaimService::METHOD_OFFLINE);

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $eligibleBid));

        $this->assertSame(ClaimService::OUTCOME_OK, $offlineOutcome);
        $offlineClaim = $this->claimTransactions(auction: $auction, customer: $winner)->firstWhere('payment_method', ClaimService::METHOD_OFFLINE);
        $this->assertNotNull($offlineClaim, 'The gateway payment overwrote the pending offline claim.');
        $this->assertSame(PaymentStatus::UNPAID, $offlineClaim->payment_status);
        $this->assertSame((int) $winner->id, (int) $auction->fresh()->winner_user_id);
        $this->assertRefundDueRecorded(auction: $auction, payer: $winner, reason: ClaimService::REASON_ALREADY_CLAIMED);
        $this->assertSame(ClaimService::METHOD_OFFLINE, $auction->fresh()->claimTransaction->payment_method, 'The refund-due row became the auction\'s claim transaction.');
    }

    #[Test]
    public function a_gateway_claim_locks_the_auction_row_before_any_write(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);

        $queries = $this->recordQueries(fn () => auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $eligibleBid)));

        $this->assertGuardedRowLockedBeforeFirstWrite(
            queries: $queries,
            guardedTables: ['auction_products'],
            message: 'The gateway claim never locks the auction row before writing the claim.',
        );
    }

    #[Test]
    public function a_rollover_queued_before_an_honoured_late_payment_keeps_the_paid_winner(): void
    {
        [$auction, $winner, $runnerUp, $winnerBid] = $this->auctionWithAnExpiredWinnerWindow();

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $winnerBid, requestedAt: now()->subMinutes(90)));
        (new ProcessAuctionClaimJob(auctionProductId: (int) $auction->id))->handle(leadBidderService: $this->leadBidderService(), productService: app(ProductService::class));

        $stored = $auction->fresh();
        $this->assertSame((int) $winner->id, (int) $stored->winner_user_id, 'The queued rollover promoted the runner-up over the winner whose late payment was honoured.');
        $this->assertSame((int) $winnerBid->id, (int) $stored->winning_bid_id);
        $this->assertNull(AuctionBid::query()->where(['auction_product_id' => $auction->id, 'user_id' => $runnerUp->id])->value('claim_start_time'));
        Event::assertNotDispatched(AuctionNextBidderEligibleEvent::class);
        Event::assertNotDispatched(AuctionClaimExpiredEvent::class);
    }

    #[Test]
    public function an_honoured_late_payment_tells_the_promoted_runner_up_their_claim_ended(): void
    {
        [$auction, $winner, $runnerUp, $winnerBid] = $this->auctionPassedToTheRunnerUp();

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $winnerBid, requestedAt: now()->subMinutes(90)));

        Event::assertDispatchedTimes(AuctionClaimExpiredEvent::class, 1);
        Event::assertDispatched(AuctionClaimExpiredEvent::class, fn (AuctionClaimExpiredEvent $event): bool => $event->previousWinnerId === (int) $runnerUp->id && (int) $event->auctionProduct->id === (int) $auction->id);
    }

    #[Test]
    public function a_claim_job_loaded_before_an_honoured_late_payment_sends_the_displaced_runner_up_no_second_notice(): void
    {
        [$auction, $winner, $runnerUp, $winnerBid] = $this->auctionPassedToTheRunnerUp();
        $staleAuction = app(ProductService::class)->find(id: $auction->id, relations: ['winningBid']);

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $winnerBid, requestedAt: now()->subMinutes(90)));

        $productService = $this->partialMock(ProductService::class, fn ($mock) => $mock->shouldReceive('find')->andReturn($staleAuction));
        (new ProcessAuctionClaimJob(auctionProductId: (int) $auction->id))->handle(leadBidderService: $this->leadBidderService(), productService: $productService);

        $this->assertSame((int) $winner->id, (int) $auction->fresh()->winner_user_id);
        Event::assertDispatchedTimes(AuctionClaimExpiredEvent::class, 1);
        Event::assertDispatched(AuctionClaimExpiredEvent::class, fn (AuctionClaimExpiredEvent $event): bool => $event->previousWinnerId === (int) $runnerUp->id);
        Event::assertNotDispatched(AuctionNextBidderEligibleEvent::class);
    }

    #[Test]
    public function a_repeated_gateway_claim_callback_without_a_transaction_id_settles_once_and_owes_no_refund(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders();
        $eligibleBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $paymentData = $this->gatewayPayment(auction: $auction, payer: $winner, bid: $eligibleBid, hasTransactionId: false);

        auction_claim_payment_success($paymentData);
        auction_claim_payment_success($paymentData);

        $this->assertSame([PaymentStatus::PAID], $this->claimTransactions(auction: $auction, customer: $winner)->pluck('payment_status')->all(), 'The redirect and the notification of one gateway payment were applied twice, or the second became a refund.');
        Event::assertDispatchedTimes(AuctionItemClaimedEvent::class, 1);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    #[Test]
    public function two_refund_due_claim_payments_without_a_transaction_id_are_both_recorded(): void
    {
        [$auction, $winner, $runnerUp] = $this->endedAuctionWithTwoBidders();
        $winningBid = $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id);
        $this->claimByWallet(auction: $auction, winner: $winner, eligibleBid: $winningBid, payable: $this->claimService()->getPayableAmount($auction, $winningBid));
        $runnerUpBid = AuctionBid::query()->where(['auction_product_id' => $auction->id, 'user_id' => $runnerUp->id])->firstOrFail();

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $runnerUp, bid: $runnerUpBid, paymentRequestId: 'refund-request-one', hasTransactionId: false));
        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $runnerUp, bid: $runnerUpBid, paymentRequestId: 'refund-request-two', hasTransactionId: false));

        $refundDue = $this->claimTransactions(auction: $auction, customer: $runnerUp)->whereIn('payment_status', PaymentStatus::REFUND_STATUSES);
        $this->assertCount(2, $refundDue, 'Two captured payments with no gateway reference were merged into one refund row.');
        $this->assertEqualsCanonicalizing(
            ['refund-request-one', 'refund-request-two'],
            $refundDue->map(fn (object $row): ?string => json_decode((string) $row->payment_info, true)[TransactionService::PAYMENT_INFO_PAYMENT_REQUEST_ID] ?? null)->values()->all(),
        );
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    #[Test]
    public function a_gateway_claim_started_inside_the_window_of_an_auction_cancelled_before_the_callback_is_recorded_as_refund_due(): void
    {
        [$auction, $winner, , $winnerBid] = $this->auctionWithAnExpiredWinnerWindow();
        $auction->forceFill(['auction_current_status' => AuctionStatus::UNSOLD, 'winner_user_id' => null, 'winning_bid_id' => null])->save();
        $this->assertSame(ProductService::OUTCOME_OK, app(ProductService::class)->cancel(params: ['id' => $auction->id]));

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $winnerBid, requestedAt: now()->subMinutes(90)));

        $stored = $auction->fresh();
        $this->assertNull($stored->winner_user_id, 'A late gateway claim made the payer the winner of a cancelled auction.');
        $this->assertNull($stored->winning_bid_id);
        $this->assertCount(0, $this->claimTransactions(auction: $auction, customer: $winner)->whereNotIn('payment_status', PaymentStatus::REFUND_STATUSES), 'A late gateway claim recorded a paid claim on a cancelled auction.');
        $this->assertRefundDueRecorded(auction: $auction, payer: $winner, reason: ClaimService::REASON_NOT_ELIGIBLE);
        Event::assertNotDispatched(AuctionItemClaimedEvent::class);
    }

    #[Test]
    public function a_cancelled_auction_offers_no_claim_eligible_bid(): void
    {
        [$auction, $winner] = $this->endedAuctionWithTwoBidders(['is_canceled' => 1]);

        $this->assertNull($this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id));
    }

    #[Test]
    public function cancelling_an_auction_locks_the_auction_row_before_the_write(): void
    {
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction()->id);

        $queries = $this->recordQueries(fn () => app(ProductService::class)->cancel(params: ['id' => $auction->id]));

        $this->assertTrue((bool) $auction->fresh()->is_canceled);
        $this->assertGuardedRowLockedBeforeFirstWrite(
            queries: $queries,
            guardedTables: ['auction_products'],
            message: 'Cancelling an auction never locks the auction row, so a concurrent gateway claim can settle on a cancelled auction.',
        );
    }

    #[Test]
    public function an_auction_with_a_paid_claim_cannot_be_cancelled(): void
    {
        [$auction, $winner, , $winnerBid] = $this->auctionWithAnExpiredWinnerWindow();
        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner, bid: $winnerBid, requestedAt: now()->subMinutes(90)));
        $auction->forceFill(['auction_current_status' => AuctionStatus::UNSOLD])->save();

        $outcome = app(ProductService::class)->cancel(params: ['id' => $auction->id]);

        $this->assertSame(ProductService::REASON_STAGE_BLOCKED, $outcome, 'An auction whose claim was paid was cancelled.');
        $this->assertFalse((bool) $auction->fresh()->is_canceled);
    }

    /** @return array{0: AuctionProduct, 1: User, 2: User, 3: AuctionBid} */
    private function auctionWithAnExpiredWinnerWindow(): array
    {
        $this->useSetting(type: 'auction_winner_claim_time_limit', value: ['status' => 1, 'value' => 1, 'unit' => 'hour']);
        $this->app->forgetScopedInstances();

        [$auction, $winner, $runnerUp] = $this->endedAuctionWithTwoBidders(['end_time' => now()->subHours(3)]);
        $winnerBid = AuctionBid::query()->where(['auction_product_id' => $auction->id, 'user_id' => $winner->id])->firstOrFail();

        $winnerBid->forceFill(['claim_start_time' => now()->subHours(2)])->save();
        $auction->forceFill(['winner_user_id' => $winner->id, 'winning_bid_id' => $winnerBid->id])->save();

        return [$auction->fresh(), $winner, $runnerUp, $winnerBid->fresh()];
    }

    /** @return array{0: AuctionProduct, 1: User, 2: User, 3: AuctionBid, 4: AuctionBid} */
    private function auctionPassedToTheRunnerUp(): array
    {
        $this->useSetting(type: 'auction_winner_claim_time_limit', value: ['status' => 1, 'value' => 1, 'unit' => 'hour']);
        $this->app->forgetScopedInstances();

        [$auction, $winner, $runnerUp] = $this->endedAuctionWithTwoBidders(['end_time' => now()->subHours(3)]);
        $winnerBid = AuctionBid::query()->where(['auction_product_id' => $auction->id, 'user_id' => $winner->id])->firstOrFail();
        $runnerUpBid = AuctionBid::query()->where(['auction_product_id' => $auction->id, 'user_id' => $runnerUp->id])->firstOrFail();

        $winnerBid->forceFill(['claim_start_time' => now()->subHours(2)])->save();
        $runnerUpBid->forceFill(['claim_start_time' => now()->subMinutes(50)])->save();
        $auction->forceFill(['winner_user_id' => $runnerUp->id, 'winning_bid_id' => $runnerUpBid->id])->save();

        return [$auction->fresh(), $winner, $runnerUp, $winnerBid->fresh(), $runnerUpBid->fresh()];
    }

    private function assertRefundDueRecorded(AuctionProduct $auction, User $payer, string $reason): void
    {
        $refundDue = $this->claimTransactions(auction: $auction, customer: $payer)->whereIn('payment_status', PaymentStatus::REFUND_STATUSES);

        $this->assertCount(1, $refundDue, 'The captured gateway payment left no refund-due record.');
        $paymentInfo = json_decode((string) $refundDue->first()->payment_info, true);
        $this->assertSame($reason, $paymentInfo[TransactionService::PAYMENT_INFO_REFUND_REASON] ?? null);
        $this->assertSame(PaymentStatus::REFUNDED, $refundDue->first()->payment_status, 'With the wallet on, the payment owed back was not refunded to the wallet.');
        $this->assertSame(AuctionTransaction::REFUND_METHOD_WALLET, $paymentInfo[TransactionService::PAYMENT_INFO_REFUND_METHOD] ?? null);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    /** @return array{0: AuctionProduct, 1: User, 2: User} */
    private function endedAuctionWithTwoBidders(array $overrides = [], float $winnerBalance = 1000): array
    {
        $winner = $this->customerWithWallet(balance: $winnerBalance);
        $runnerUp = $this->customerWithWallet(balance: 1000);

        $auctionId = $this->seedAuction($overrides + [
            'product_type' => 'digital',
            'starting_price' => 100,
            'shipping_fee' => 0,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subMinute(),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'current_highest_bid_amount' => self::WINNING_BID,
            'total_bids' => 2,
        ])->id;

        $this->placeBid(auctionId: $auctionId, userId: (int) $runnerUp->id, amount: self::RUNNER_UP_BID);
        $this->placeBid(auctionId: $auctionId, userId: (int) $winner->id, amount: self::WINNING_BID);

        return [AuctionProduct::query()->findOrFail($auctionId), $winner, $runnerUp];
    }

    private function claimByWallet(AuctionProduct $auction, User $winner, AuctionBid $eligibleBid, float $payable): string
    {
        return $this->requestClaim(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, payable: $payable, paymentMethod: ClaimService::METHOD_WALLET);
    }

    private function requestClaim(AuctionProduct $auction, User $winner, AuctionBid $eligibleBid, float $payable, string $paymentMethod): string
    {
        $claimRequest = new AuctionClaimRequestedEvent(
            auctionProductId: $auction->id,
            customer: $winner,
            eligibleBid: $eligibleBid,
            paymentMethod: $paymentMethod,
            totalPayable: $payable,
            addresses: [],
        );

        event($claimRequest);

        return (string) $claimRequest->outcome;
    }

    /** @return array<string, mixed> */
    private function gatewayPayment(
        AuctionProduct $auction,
        User $payer,
        AuctionBid $bid,
        ?CarbonInterface $requestedAt = null,
        ?string $paymentRequestId = null,
        bool $hasTransactionId = true,
    ): array {
        return [
            'id' => $paymentRequestId ?? 'claim-request-'.$auction->id.'-'.$payer->id,
            'is_paid' => 1,
            'payer_id' => $payer->id,
            'payment_method' => 'stripe',
            'payment_amount' => (float) $bid->bid_amount,
            'transaction_id' => $hasTransactionId ? 'claim-gateway-'.$auction->id.'-'.$payer->id : null,
            'created_at' => $requestedAt ?? now(),
            'additional_data' => json_encode([
                'auction_product_id' => $auction->id,
                'winning_bid_id' => $bid->id,
                'base_amount' => (float) $bid->bid_amount,
            ]),
        ];
    }

    private function claimTransactions(AuctionProduct $auction, User $customer): Collection
    {
        return DB::table('auction_transactions')
            ->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id, 'type' => TransactionType::AUCTION_PAYMENT])
            ->get();
    }

    private function placeBid(int $auctionId, int $userId, float $amount): void
    {
        DB::table('auction_bids')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subHour(),
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);
    }

    private function customerWithWallet(float $balance): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Claim Customer',
            'f_name' => 'Claim',
            'l_name' => 'Customer',
            'email' => "auction.claim.{$batch}@example.test",
            'phone' => '+1700200'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'wallet_balance' => $balance,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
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

    /** @param list<array{sql: string, in_transaction: bool}> $queries */
    private function assertGuardedRowLockedBeforeFirstWrite(array $queries, array $guardedTables, string $message): void
    {
        $recorded = collect($queries);
        $firstWriteIndex = $recorded->search(fn (array $query): bool => preg_match('/^\s*(insert|update|delete)\b/', $query['sql']) === 1);
        $guardedLockIndex = $recorded->search(
            fn (array $query): bool => $query['in_transaction']
                && str_contains($query['sql'], 'for update')
                && collect($guardedTables)->contains(fn (string $table): bool => str_contains($query['sql'], "from `{$table}`")),
        );

        $this->assertNotFalse($guardedLockIndex, $message);
        $this->assertNotFalse($firstWriteIndex, 'The operation wrote nothing, so the lock order cannot be checked.');
        $this->assertLessThan($firstWriteIndex, $guardedLockIndex, $message);
    }

    private function leadBidderService(): LeadBidderService
    {
        return app(LeadBidderService::class);
    }

    private function claimService(): ClaimService
    {
        return app(ClaimService::class);
    }

    private function useSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => is_array($value) ? json_encode($value) : $value]);
        AppCache::forgetAll();
        RequestMemo::flush();
    }
}
