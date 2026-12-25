<?php

namespace Tests\Feature\Ledger;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Models\Admin;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\Ledger\LedgerPostingService;
use App\Utils\RequestMemo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Events\AuctionClaimExpiredEvent;
use Modules\Auction\app\Events\AuctionClaimPaymentStatusUpdateRequestedEvent;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionClaimRequestedEvent;
use Modules\Auction\app\Events\AuctionClaimSubmittedEvent;
use Modules\Auction\app\Events\AuctionItemClaimedEvent;
use Modules\Auction\app\Events\AuctionNextBidderEligibleEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Events\AuctionWithdrawalStatusChangedEvent;
use Modules\Auction\app\Listeners\AuctionLedgerBackfillListener;
use Modules\Auction\app\Models\AuctionBid;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Observers\ClaimPaymentLedgerObserver;
use Modules\Auction\app\Observers\PayoutLedgerObserver;
use Modules\Auction\app\Services\New\Bid\LeadBidderService;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\ProductService;
use Modules\TaxModule\app\Models\SystemTaxSetup;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AuctionOwnerPayableTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const WINNING_BID = 300.0;

    private const RUNNER_UP_BID = 250.0;

    private const COMMISSION = 25.0;

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            AuctionClaimSubmittedEvent::class,
            AuctionItemClaimedEvent::class,
            AuctionPaymentRefundDueEvent::class,
            AuctionClaimExpiredEvent::class,
            AuctionClaimPaymentVerifiedEvent::class,
            AuctionNextBidderEligibleEvent::class,
            AuctionWithdrawalStatusChangedEvent::class,
        ]);
        $this->useSetting(type: 'wallet_status', value: 1);
        $this->useSetting(type: 'auction_winner_claim_time_limit', value: ['status' => 0, 'value' => 0, 'unit' => 'hour']);
    }

    #[Test]
    public function a_gateway_claim_on_a_seller_auction_moves_the_money_from_gateway_clearing_to_the_owner_payable_once(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $paymentData = $this->gatewayPayment(auction: $auction, payer: $winner);

        auction_claim_payment_success($paymentData);
        auction_claim_payment_success($paymentData);

        $claim = $this->claimTransaction(auction: $auction);
        $this->assertSame([
            [LedgerAccount::PAYMENT_GATEWAY_CLEARING, self::WINNING_BID, 0.0, null, null],
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, 0.0, self::WINNING_BID, LedgerAccount::PARTY_SELLER, (string) $sellerId],
        ], $this->journalLines(key: 'auction_claim:'.$claim->id));
        $this->assertSame(LedgerEvent::AUCTION_CLAIM_PAID, $this->journal(key: 'auction_claim:'.$claim->id)->event);
        $this->assertSame(1, DB::table('ledger_journals')->where('source_type', 'auction_transaction')->where('source_id', (string) $claim->id)->count());
    }

    #[Test]
    public function a_gateway_claim_on_an_admin_auction_is_in_house_sales(): void
    {
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner));

        $this->assertSame([
            [LedgerAccount::PAYMENT_GATEWAY_CLEARING, self::WINNING_BID, 0.0, null, null],
            [LedgerAccount::INHOUSE_SALES, 0.0, self::WINNING_BID, null, null],
        ], $this->journalLines(key: 'auction_claim:'.$this->claimTransaction(auction: $auction)->id));
    }

    #[Test]
    public function a_wallet_claim_is_credited_to_the_owner_once_through_the_wallet_journal(): void
    {
        $this->pinAuctionTaxOff();
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $eligibleBid = $this->eligibleBid(auction: $auction, winner: $winner);

        $this->assertSame(ClaimService::OUTCOME_OK, $this->requestClaim(auction: $auction, winner: $winner, eligibleBid: $eligibleBid, paymentMethod: ClaimService::METHOD_WALLET));

        $claim = $this->claimTransaction(auction: $auction);
        $this->assertNull($this->journal(key: 'auction_claim:'.$claim->id));
        $this->assertSame(self::WINNING_BID, (float) $claim->amount);
        $this->assertSame(self::WINNING_BID, $this->ownerPayable(sellerId: $sellerId));
    }

    #[Test]
    public function a_refund_due_claim_payment_is_not_posted_as_a_claim(): void
    {
        [$auction, $winner, $runnerUp] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $this->seller());
        $this->requestClaim(auction: $auction, winner: $winner, eligibleBid: $this->eligibleBid(auction: $auction, winner: $winner), paymentMethod: ClaimService::METHOD_WALLET);

        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $runnerUp, bid: AuctionBid::query()->where(['auction_product_id' => $auction->id, 'user_id' => $runnerUp->id])->firstOrFail()));

        $refundDue = AuctionTransaction::query()->where(['auction_product_id' => $auction->id, 'user_id' => $runnerUp->id])->whereIn('payment_status', PaymentStatus::REFUND_STATUSES)->firstOrFail();
        $this->assertNull($this->journal(key: 'auction_claim:'.$refundDue->id));
        $this->assertNotNull($this->journal(key: 'auction_refund_due:'.$refundDue->id));
        $this->assertNotNull($this->journal(key: 'auction_refund_due:'.$refundDue->id.':to_wallet'));
    }

    #[Test]
    public function an_offline_claim_is_banked_for_the_owner_once_the_admin_approves_it(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: ClaimService::METHOD_OFFLINE, status: PaymentStatus::UNPAID);

        $this->assertNull($this->journal(key: 'auction_claim:'.$claim->id));

        $claim->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertSame([
            [LedgerAccount::BANK, self::WINNING_BID, 0.0, null, null],
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, 0.0, self::WINNING_BID, LedgerAccount::PARTY_SELLER, (string) $sellerId],
        ], $this->journalLines(key: 'auction_claim:'.$claim->id));
    }

    #[Test]
    public function a_cash_on_delivery_claim_collected_by_the_owner_posts_nothing(): void
    {
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $this->seller());
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::UNPAID);

        $claim->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertSame(0, DB::table('ledger_journals')->where('source_type', 'auction_transaction')->where('source_id', (string) $claim->id)->count());
    }

    #[Test]
    public function a_cash_on_delivery_claim_on_an_admin_auction_is_cash_on_hand_and_in_house_sales(): void
    {
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::UNPAID);

        $this->assertSame(0, $this->claimJournalCount(claimId: $claim->id));

        $claim->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertSame([
            [LedgerAccount::CASH_ON_HAND, (float) $claim->amount, 0.0, null, null],
            [LedgerAccount::INHOUSE_SALES, 0.0, (float) $claim->amount, null, null],
        ], $this->journalLines(key: 'auction_claim:'.$claim->id));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->replayClaim(claim: $claim));
    }

    #[Test]
    public function un_paying_a_cash_on_delivery_claim_on_an_admin_auction_takes_it_back_out_of_cash_on_hand(): void
    {
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::PAID);

        $claim->update(['payment_status' => PaymentStatus::UNPAID]);

        $this->assertSame([], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame(0.0, $this->claimNet(accountCode: LedgerAccount::CASH_ON_HAND, claimId: $claim->id));
        $this->assertSame(0.0, $this->claimNet(accountCode: LedgerAccount::INHOUSE_SALES, claimId: $claim->id));
    }

    #[Test]
    public function the_backfill_posts_admin_cash_on_delivery_claims_and_skips_the_ones_owners_collect(): void
    {
        config(['ledger.live_posting' => false]);
        [$adminAuction, $adminWinner] = $this->endedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $adminClaim = $this->insertClaim(auction: $adminAuction, customer: $adminWinner, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::PAID);
        [$sellerAuction, $sellerWinner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $this->seller());
        $sellerClaim = $this->insertClaim(auction: $sellerAuction, customer: $sellerWinner, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::PAID);
        config(['ledger.live_posting' => true]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $adminClaim->id));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $adminClaim->id));
        $this->assertNull($this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $sellerClaim->id));
        $this->assertSame(0, $this->claimJournalCount(claimId: $sellerClaim->id));
    }

    #[Test]
    public function a_paid_out_seller_auction_with_the_commission_withheld_leaves_nothing_owed_to_the_seller(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner));
        $auction->update(['auction_current_status' => AuctionStatus::DELIVERED, 'admin_commission' => self::COMMISSION, 'admin_commission_given' => 0]);
        $withdrawId = $this->pendingWithdraw(auction: $auction, sellerId: $sellerId);

        $this->approveWithdraw(withdrawId: $withdrawId)->assertRedirect();

        $payout = AuctionTransaction::query()->where(['auction_product_id' => $auction->id, 'type' => TransactionType::WITHDRAW_PAYOUT])->firstOrFail();
        $deductionId = (int) DB::table('auction_commission_payments')->where(['auction_product_id' => $auction->id, 'payment_method' => CommissionService::METHOD_PAYOUT_DEDUCTION])->value('id');
        $this->assertSame([
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, self::WINNING_BID - self::COMMISSION, 0.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
            [LedgerAccount::BANK, 0.0, self::WINNING_BID - self::COMMISSION, null, null],
        ], $this->journalLines(key: 'auction_payout:'.$payout->id));
        $this->assertSame(LedgerEvent::AUCTION_PAYOUT, $this->journal(key: 'auction_payout:'.$payout->id)->event);
        $this->assertSame([
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, self::COMMISSION, 0.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
            [LedgerAccount::AUCTION_COMMISSION_REVENUE, 0.0, self::COMMISSION, null, null],
        ], $this->journalLines(key: 'auction_commission:'.$deductionId));
        $this->assertSame(0.0, $this->ownerPayable(sellerId: $sellerId));
    }

    #[Test]
    public function replaying_the_observers_posts_nothing_twice(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: 'stripe', status: PaymentStatus::PAID);
        $payout = $this->insertPayout(auction: $auction, sellerId: $sellerId, amount: self::WINNING_BID);

        $claimReplay = app(ClaimPaymentLedgerObserver::class)->recordClaimPayment(transaction: $claim->fresh(), origin: LedgerPostingService::ORIGIN_LIVE);
        $payoutReplay = app(PayoutLedgerObserver::class)->recordPayout(transaction: $payout->fresh(), origin: LedgerPostingService::ORIGIN_LIVE);

        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $claimReplay[0]['result'] ?? null);
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $payoutReplay[0]['result'] ?? null);
        $this->assertSame(0.0, $this->ownerPayable(sellerId: $sellerId));
    }

    #[Test]
    public function the_backfill_posts_claims_payouts_and_withheld_commissions_once(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $claimId = $this->insertRow(table: 'auction_transactions', row: ['auction_product_id' => $auction->id, 'user_id' => $winner->id, 'type' => TransactionType::AUCTION_PAYMENT, 'amount' => self::WINNING_BID, 'payment_method' => 'stripe', 'payment_status' => PaymentStatus::PAID]);
        $walletClaimId = $this->insertRow(table: 'auction_transactions', row: ['auction_product_id' => $auction->id, 'user_id' => $winner->id, 'type' => TransactionType::AUCTION_PAYMENT, 'amount' => self::WINNING_BID, 'payment_method' => ClaimService::METHOD_WALLET, 'payment_status' => PaymentStatus::PAID]);
        $payoutId = $this->insertRow(table: 'auction_transactions', row: ['auction_product_id' => $auction->id, 'user_id' => $sellerId, 'type' => TransactionType::WITHDRAW_PAYOUT, 'amount' => self::WINNING_BID - self::COMMISSION, 'payment_method' => 'cash', 'payment_status' => PaymentStatus::PAID]);
        $deductionId = $this->insertRow(table: 'auction_commission_payments', row: ['auction_product_id' => $auction->id, 'owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId, 'amount' => self::COMMISSION, 'payment_method' => 'others', 'payment_status' => CommissionPaymentStatus::PAID]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $claimId));
        $this->assertSame(LedgerPostingService::RESULT_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_PAYOUTS, rowId: $payoutId));
        $this->assertSame(LedgerPostingService::RESULT_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_COMMISSIONS, rowId: $deductionId));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $claimId));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_PAYOUTS, rowId: $payoutId));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_COMMISSIONS, rowId: $deductionId));
        $this->assertNull($this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $walletClaimId));
        $this->assertContains(AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, LedgerBackfillBatchRequestedEvent::domains());
        $this->assertContains(AuctionLedgerBackfillListener::DOMAIN_PAYOUTS, LedgerBackfillBatchRequestedEvent::domains());
        $this->assertSame(0.0, $this->ownerPayable(sellerId: $sellerId));
    }

    #[Test]
    public function un_paying_a_gateway_claim_reverses_its_journal_and_paying_it_again_posts_a_new_one(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: 'stripe', status: PaymentStatus::PAID);
        $original = $this->journal(key: 'auction_claim:'.$claim->id);

        $claim->update(['payment_status' => PaymentStatus::UNPAID]);

        $reversal = $this->journal(key: 'reversal:'.$original->id);
        $this->assertNotNull($reversal);
        $this->assertSame((int) $original->id, (int) $reversal->reversal_of_id);
        $this->assertSame(LedgerEvent::AUCTION_CLAIM_PAYMENT_WITHDRAWN, $reversal->event);
        $this->assertSame([], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame(0.0, $this->ownerPayable(sellerId: $sellerId));
        $this->assertSame(0.0, $this->claimNet(accountCode: LedgerAccount::PAYMENT_GATEWAY_CLEARING, claimId: $claim->id));
        $this->assertSame(LedgerPostingService::RESULT_NOTHING_TO_POST, $this->replayClaim(claim: $claim));
        $this->assertSame(LedgerPostingService::RESULT_NOTHING_TO_POST, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $claim->id));
        $this->assertSame(2, $this->claimJournalCount(claimId: $claim->id));

        $claim->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertSame(['auction_claim:'.$claim->id.':2'], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame([
            [LedgerAccount::PAYMENT_GATEWAY_CLEARING, self::WINNING_BID, 0.0, null, null],
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, 0.0, self::WINNING_BID, LedgerAccount::PARTY_SELLER, (string) $sellerId],
        ], $this->journalLines(key: 'auction_claim:'.$claim->id.':2'));
        $this->assertSame(self::WINNING_BID, $this->ownerPayable(sellerId: $sellerId));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->replayClaim(claim: $claim));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $claim->id));

        $claim->update(['payment_status' => PaymentStatus::UNPAID]);
        $claim->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertSame(['auction_claim:'.$claim->id.':3'], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame(self::WINNING_BID, $this->ownerPayable(sellerId: $sellerId));
        $this->assertSame(self::WINNING_BID, $this->claimNet(accountCode: LedgerAccount::PAYMENT_GATEWAY_CLEARING, claimId: $claim->id));
        $this->assertSame(5, $this->claimJournalCount(claimId: $claim->id));
    }

    #[Test]
    public function the_admin_claim_payment_override_cannot_un_pay_a_gateway_claim_or_reverse_its_journal(): void
    {
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        auction_claim_payment_success($this->gatewayPayment(auction: $auction, payer: $winner));
        app(ProductService::class)->reconcileAuctionStatus(claimDurationMinutes: null, ids: [$auction->id]);
        $claim = $this->claimTransaction(auction: $auction);
        $statusUpdate = new AuctionClaimPaymentStatusUpdateRequestedEvent(
            auctionProductId: $auction->id,
            ownerParams: ['owner_type' => OwnerType::ADMIN],
            paymentStatus: PaymentStatus::UNPAID,
        );

        event($statusUpdate);

        $this->assertSame(ProductService::REASON_CLAIM_PAYMENT_CAPTURED, $statusUpdate->outcome);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame(['auction_claim:'.$claim->id], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame(1, $this->claimJournalCount(claimId: $claim->id));
    }

    #[Test]
    public function denying_a_paid_claim_reverses_its_journal_once(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: 'stripe', status: PaymentStatus::PAID);

        $claim->update(['payment_status' => PaymentStatus::DENIED]);

        $this->assertSame([], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame(0.0, $this->ownerPayable(sellerId: $sellerId));
        $this->assertSame(LedgerPostingService::RESULT_NOTHING_TO_POST, $this->replayClaim(claim: $claim));
        $this->assertSame(2, $this->claimJournalCount(claimId: $claim->id));
    }

    #[Test]
    public function un_paying_an_approved_offline_claim_takes_it_back_out_of_the_bank(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: ClaimService::METHOD_OFFLINE, status: PaymentStatus::UNPAID);
        $claim->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertSame(self::WINNING_BID, $this->claimNet(accountCode: LedgerAccount::BANK, claimId: $claim->id));

        $claim->update(['payment_status' => PaymentStatus::UNPAID]);

        $this->assertSame([], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame(0.0, $this->claimNet(accountCode: LedgerAccount::BANK, claimId: $claim->id));
        $this->assertSame(0.0, $this->ownerPayable(sellerId: $sellerId));
    }

    #[Test]
    public function un_paying_a_claim_on_an_admin_auction_takes_it_back_out_of_in_house_sales(): void
    {
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $claim = $this->insertClaim(auction: $auction, customer: $winner, method: 'stripe', status: PaymentStatus::PAID);

        $claim->update(['payment_status' => PaymentStatus::UNPAID]);

        $this->assertSame([], $this->liveClaimKeys(claimId: $claim->id));
        $this->assertSame(0.0, $this->claimNet(accountCode: LedgerAccount::INHOUSE_SALES, claimId: $claim->id));
    }

    #[Test]
    public function the_backfill_leaves_one_live_claim_journal_for_a_paid_row_and_none_for_an_unpaid_one(): void
    {
        $sellerId = $this->seller();
        [$auction, $winner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $repaidClaim = $this->insertClaim(auction: $auction, customer: $winner, method: 'stripe', status: PaymentStatus::PAID);
        $repaidClaim->update(['payment_status' => PaymentStatus::UNPAID]);
        [$otherAuction, $otherWinner] = $this->endedAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        $unpaidClaim = $this->insertClaim(auction: $otherAuction, customer: $otherWinner, method: 'stripe', status: PaymentStatus::PAID);

        config(['ledger.live_posting' => false]);
        $repaidClaim->update(['payment_status' => PaymentStatus::PAID]);
        $unpaidClaim->update(['payment_status' => PaymentStatus::UNPAID]);
        config(['ledger.live_posting' => true]);

        $this->assertSame([], $this->liveClaimKeys(claimId: $repaidClaim->id));
        $this->assertSame(['auction_claim:'.$unpaidClaim->id], $this->liveClaimKeys(claimId: $unpaidClaim->id));

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $repaidClaim->id));
        $this->assertSame(LedgerPostingService::RESULT_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $unpaidClaim->id));
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $repaidClaim->id));
        $this->assertSame(LedgerPostingService::RESULT_NOTHING_TO_POST, $this->backfillResult(domain: AuctionLedgerBackfillListener::DOMAIN_CLAIM_PAYMENTS, rowId: $unpaidClaim->id));

        $this->assertSame(['auction_claim:'.$repaidClaim->id.':2'], $this->liveClaimKeys(claimId: $repaidClaim->id));
        $this->assertSame([], $this->liveClaimKeys(claimId: $unpaidClaim->id));
        $this->assertSame(self::WINNING_BID, $this->ownerPayable(sellerId: $sellerId));
    }

    private function pinAuctionTaxOff(): void
    {
        SystemTaxSetup::query()->where('business_module', BusinessModule::AUCTION)->delete();
        AppCache::forgetAll();
        RequestMemo::flush();
    }

    private function seller(): int
    {
        return (int) $this->seedApiSeller()['id'];
    }

    /** @return array{0: AuctionProduct, 1: User, 2: User} */
    private function endedAuction(string $ownerType, int $ownerId): array
    {
        $winner = $this->customerWithWallet();
        $runnerUp = $this->customerWithWallet();

        $auctionId = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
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

    private function eligibleBid(AuctionProduct $auction, User $winner): AuctionBid
    {
        return app(LeadBidderService::class)->resolveClaimEligibleBid($auction, (int) $winner->id);
    }

    private function requestClaim(AuctionProduct $auction, User $winner, AuctionBid $eligibleBid, string $paymentMethod): string
    {
        $claimRequest = new AuctionClaimRequestedEvent(
            auctionProductId: $auction->id,
            customer: $winner,
            eligibleBid: $eligibleBid,
            paymentMethod: $paymentMethod,
            totalPayable: app(ClaimService::class)->getPayableAmount($auction, $eligibleBid),
            addresses: [],
        );

        event($claimRequest);

        return (string) $claimRequest->outcome;
    }

    /** @return array<string, mixed> */
    private function gatewayPayment(AuctionProduct $auction, User $payer, ?AuctionBid $bid = null): array
    {
        $bid ??= $this->eligibleBid(auction: $auction, winner: $payer);

        return [
            'id' => 'owner-payable-request-'.$auction->id.'-'.$payer->id,
            'is_paid' => 1,
            'payer_id' => $payer->id,
            'payment_method' => 'stripe',
            'payment_amount' => (float) $bid->bid_amount,
            'transaction_id' => 'owner-payable-gateway-'.$auction->id.'-'.$payer->id,
            'created_at' => now(),
            'additional_data' => json_encode([
                'auction_product_id' => $auction->id,
                'winning_bid_id' => $bid->id,
                'base_amount' => (float) $bid->bid_amount,
            ]),
        ];
    }

    private function insertClaim(AuctionProduct $auction, User $customer, string $method, string $status): AuctionTransaction
    {
        return AuctionTransaction::query()->create([
            'auction_product_id' => $auction->id,
            'user_id' => $customer->id,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => self::WINNING_BID,
            'payment_method' => $method,
            'payment_status' => $status,
        ]);
    }

    private function insertPayout(AuctionProduct $auction, int $sellerId, float $amount): AuctionTransaction
    {
        return AuctionTransaction::query()->create([
            'auction_product_id' => $auction->id,
            'user_id' => $sellerId,
            'type' => TransactionType::WITHDRAW_PAYOUT,
            'amount' => $amount,
            'payment_method' => 'cash',
            'payment_status' => PaymentStatus::PAID,
        ]);
    }

    private function insertRow(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function pendingWithdraw(AuctionProduct $auction, int $sellerId): int
    {
        return $this->insertRow(table: 'auction_withdraws', row: [
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $sellerId,
            'auction_product_id' => $auction->id,
            'amount' => self::WINNING_BID - self::COMMISSION,
            'commission_amount' => self::COMMISSION,
            'request_time' => now(),
            'status' => WithdrawStatus::PENDING,
        ]);
    }

    private function approveWithdraw(int $withdrawId): mixed
    {
        return $this->actingAs($this->superAdmin(), 'admin')->post(
            route('admin.people.vendors.withdraw-list.auction.status', $withdrawId),
            ['status' => WithdrawStatus::APPROVED, 'payment_method' => 'cash', 'payment_info' => 'Payout ref '.$withdrawId],
        );
    }

    private function backfillResult(string $domain, int $rowId): ?string
    {
        $event = new LedgerBackfillBatchRequestedEvent(domain: $domain, afterId: $rowId - 1, limit: 1, origin: LedgerPostingService::ORIGIN_BACKFILL);
        event($event);

        $entry = collect($event->entries)->first(fn (array $entry): bool => str_ends_with($entry['subject'], '#'.$rowId));

        return $entry['result'] ?? null;
    }

    private function claimTransaction(AuctionProduct $auction): AuctionTransaction
    {
        return AuctionTransaction::query()
            ->where(['auction_product_id' => $auction->id, 'type' => TransactionType::AUCTION_PAYMENT])
            ->whereIn('payment_status', PaymentStatus::VALID)
            ->firstOrFail();
    }

    private function replayClaim(AuctionTransaction $claim): ?string
    {
        return app(ClaimPaymentLedgerObserver::class)->recordClaimPayment(transaction: $claim->fresh(), origin: LedgerPostingService::ORIGIN_LIVE)[0]['result'] ?? null;
    }

    private function claimJournals(int $claimId): Builder
    {
        return DB::table('ledger_journals')->where('source_type', 'auction_transaction')->where('source_id', (string) $claimId);
    }

    private function claimJournalCount(int $claimId): int
    {
        return $this->claimJournals(claimId: $claimId)->count();
    }

    /** @return array<int, string> */
    private function liveClaimKeys(int $claimId): array
    {
        return $this->claimJournals(claimId: $claimId)
            ->where('event', LedgerEvent::AUCTION_CLAIM_PAID)
            ->whereNull('reversal_of_id')
            ->whereNotExists(fn ($reversal) => $reversal->from('ledger_journals AS reversals')->whereColumn('reversals.reversal_of_id', 'ledger_journals.id'))
            ->orderBy('id')
            ->pluck('idempotency_key')
            ->all();
    }

    private function claimNet(string $accountCode, int $claimId): float
    {
        return (float) DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_journals.source_type', 'auction_transaction')
            ->where('ledger_journals.source_id', (string) $claimId)
            ->where('ledger_accounts.code', $accountCode)
            ->sum(DB::raw('ledger_entries.debit - ledger_entries.credit'));
    }

    private function ownerPayable(int $sellerId): float
    {
        return app(LedgerPostingService::class)->getPartyBalance(accountCode: LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, party: [LedgerAccount::PARTY_SELLER, $sellerId])->toFloat();
    }

    private function journal(string $key): ?object
    {
        return DB::table('ledger_journals')->where('idempotency_key', $key)->first();
    }

    private function journalLines(string $key): array
    {
        return DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_journals.idempotency_key', $key)
            ->orderBy('ledger_entries.line_no')
            ->get(['ledger_accounts.code', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.party_type', 'ledger_entries.party_id'])
            ->map(fn (object $line): array => [$line->code, (float) $line->debit, (float) $line->credit, $line->party_type, $line->party_id])
            ->all();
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

    private function customerWithWallet(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Owner Payable Customer',
            'f_name' => 'Owner',
            'l_name' => 'Payable',
            'email' => "auction.owner.payable.{$batch}@example.test",
            'phone' => '+1700300'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'wallet_balance' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Owner Payable Admin', 'email' => 'owner.payable.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    private function useSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => is_array($value) ? json_encode($value) : $value]);
        AppCache::forgetAll();
        RequestMemo::flush();
    }
}
