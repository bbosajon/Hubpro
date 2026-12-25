<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionClaimExpiredEvent;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Events\AuctionNextBidderEligibleEvent;
use Modules\Auction\app\Jobs\ProcessAuctionClaimJob;
use Modules\Auction\app\Models\AuctionEditHistory;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class ClaimedAuctionWinnerGuardTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private const CLAIM_DAYS = 2;

    private const WINNING_BID = 480.0;

    private const DELIVERED_LOCK_MESSAGE = 'Payment status cannot be changed once the auction is delivered';

    private const REPAIR_MIGRATION = 'Modules/Auction/database/migrations/2026_11_23_120000_restore_winners_cleared_from_claimed_auctions.php';

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('business_settings')->updateOrInsert(['type' => 'auction_entry_fee_amount_status'], ['value' => 0]);
        $this->putAuctionSetting(type: 'auction_winner_claim_time_limit', value: ['status' => 1, 'value' => self::CLAIM_DAYS, 'unit' => 'day']);

        Event::fake([
            AuctionClaimExpiredEvent::class,
            AuctionNextBidderEligibleEvent::class,
            AuctionClaimPaymentVerifiedEvent::class,
            AuctionDeliveryStatusChangedEvent::class,
        ]);
    }

    #[Test]
    public function the_claim_pass_never_dispatches_a_rollover_for_a_delivered_auction_whose_claim_row_is_missing(): void
    {
        Queue::fake();
        $auction = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);

        Artisan::call('auction:process-expired-claims');

        Queue::assertNotPushed(ProcessAuctionClaimJob::class, fn (ProcessAuctionClaimJob $job): bool => $job->auctionProductId === $auction->id);
        $this->assertNotContains($auction->id, app(ProductService::class)->getClaimRolloverDueAuctions(claimDurationMinutes: self::CLAIM_DAYS * 1440)->pluck('id')->all());
    }

    #[Test]
    public function a_queued_rollover_leaves_the_winner_of_a_delivered_auction_in_place(): void
    {
        $auction = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);

        ProcessAuctionClaimJob::dispatchSync($auction->id);

        $fresh = $auction->fresh();
        $this->assertSame((int) $auction->winner_user_id, (int) $fresh->winner_user_id);
        $this->assertSame((int) $auction->winning_bid_id, (int) $fresh->winning_bid_id);
        $this->assertSame(0, $this->claimExpiredHistoryCount(auctionId: $auction->id));
        Event::assertNotDispatched(AuctionClaimExpiredEvent::class);
    }

    #[Test]
    public function a_rollover_still_hands_an_unclaimed_auction_to_the_next_bidder(): void
    {
        $auction = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $runnerUp = $this->customer();
        DB::table('auction_products')->where('id', $auction->id)->update([
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'delivery_status' => null,
        ]);
        $this->insertBid(auctionId: $auction->id, userId: (int) $runnerUp->id, amount: self::WINNING_BID - 50);

        ProcessAuctionClaimJob::dispatchSync($auction->id);

        $this->assertSame((int) $runnerUp->id, (int) $auction->fresh()->winner_user_id);
    }

    #[Test]
    public function a_delivered_claim_cannot_be_set_back_to_unpaid_from_any_channel(): void
    {
        $seller = $this->seedV6Seller();
        $vendorAuction = $this->deliveredAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $vendorClaim = $this->insertClaim(auction: $vendorAuction);

        $v6Response = $this->putJson(
            $this->url("auction/seller/products/{$vendorAuction->id}/payment-status"),
            ['payment_status' => PaymentStatus::UNPAID],
            $this->bearer($seller['token']) + ['Accept' => 'application/json'],
        );
        $v6Response->assertStatus(409);
        $this->assertSame('auction_claim_payment_delivered_409', $v6Response->json('identical_code'));

        $this->actingAs(Seller::query()->findOrFail($seller['id']), 'seller')
            ->postJson(route('vendor.auction.products.claim-payment.status'), ['id' => $vendorAuction->id, 'payment_status' => PaymentStatus::UNPAID])
            ->assertOk()
            ->assertJson(['status' => 0, 'message' => self::DELIVERED_LOCK_MESSAGE]);

        $this->assertSame(PaymentStatus::PAID, $vendorClaim->fresh()->payment_status);

        $owner = $this->customer();
        $customerAuction = $this->deliveredAuction(ownerType: OwnerType::CUSTOMER, ownerId: (int) $owner->id);
        $customerClaim = $this->insertClaim(auction: $customerAuction);

        $this->actingAs($owner, 'customer')
            ->postJson(route('auction.payment-status.update'), ['auction_product_id' => $customerAuction->id, 'payment_status' => PaymentStatus::UNPAID])
            ->assertStatus(409)
            ->assertJson(['message' => self::DELIVERED_LOCK_MESSAGE]);

        $this->assertSame(PaymentStatus::PAID, $customerClaim->fresh()->payment_status);

        $adminAuction = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $adminClaim = $this->insertClaim(auction: $adminAuction);

        $this->actingAs($this->superAdmin(), 'admin')
            ->postJson(route('admin.auction.products.claim-payment.status'), ['id' => $adminAuction->id, 'payment_status' => PaymentStatus::UNPAID])
            ->assertOk()
            ->assertJson(['status' => 0, 'message' => self::DELIVERED_LOCK_MESSAGE]);

        $this->assertSame(PaymentStatus::PAID, $adminClaim->fresh()->payment_status);
    }

    #[Test]
    public function a_cash_on_delivery_claim_before_delivery_can_still_be_set_back_to_unpaid(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->deliveredAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        DB::table('auction_products')->where('id', $auction->id)->update(['delivery_status' => DeliveryStatus::ON_THE_WAY]);
        $claim = $this->insertClaim(auction: $auction);

        $this->putJson(
            $this->url("auction/seller/products/{$auction->id}/payment-status"),
            ['payment_status' => PaymentStatus::UNPAID],
            $this->bearer($seller['token']) + ['Accept' => 'application/json'],
        )->assertOk();

        $this->assertSame(PaymentStatus::UNPAID, $claim->fresh()->payment_status);
    }

    #[Test]
    public function the_shared_settled_claim_check_counts_open_cash_and_offline_claims_but_never_refund_rows(): void
    {
        $transactionService = app(TransactionService::class);
        $cases = [
            [ClaimService::METHOD_CASH_ON_DELIVERY, PaymentStatus::UNPAID, true],
            [ClaimService::METHOD_OFFLINE, PaymentStatus::PENDING, true],
            ['stripe', PaymentStatus::PAID, true],
            [ClaimService::METHOD_OFFLINE, PaymentStatus::DENIED, false],
            [ClaimService::METHOD_CASH_ON_DELIVERY, PaymentStatus::REFUND_DUE, false],
            [null, PaymentStatus::UNPAID, false],
        ];

        foreach ($cases as [$method, $status, $isSettled]) {
            $auction = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
            $this->insertClaim(auction: $auction, method: $method, status: $status);

            $this->assertSame($isSettled, $transactionService->hasSettledClaim(auctionProductId: $auction->id, customerId: $auction->winner_user_id), "{$method} {$status}");
            $this->assertSame($isSettled, AuctionProduct::query()->whereKey($auction->id)->whereHas('transactions', fn ($query) => $query->whereSettledClaim())->exists());
        }
    }

    #[Test]
    public function the_repair_migration_restores_the_winner_the_claim_pass_cleared_and_drops_the_false_expiry(): void
    {
        $auction = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $winnerId = (int) $auction->winner_user_id;
        $winningBidId = (int) $auction->winning_bid_id;
        $runnerUp = $this->customer();
        $this->insertBid(auctionId: $auction->id, userId: (int) $runnerUp->id, amount: self::WINNING_BID + 100, isWithdrawn: true);
        $this->insertHistory(auctionId: $auction->id, type: AuctionEditHistory::TYPE_WIN, userId: $winnerId, at: now()->subDays(3));
        $this->insertHistory(auctionId: $auction->id, type: 'delivered', userId: 1, at: now()->subDays(3)->addHour());
        $falseExpiryId = $this->insertHistory(auctionId: $auction->id, type: AuctionEditHistory::TYPE_CLAIM_EXPIRED, userId: $winnerId, at: now()->subDay(), meta: [
            'reason' => 'reassignment_after_claim_expiry',
            'previous_winning_bid_id' => $winningBidId,
            'new_winning_bid_id' => null,
        ]);
        DB::table('auction_products')->where('id', $auction->id)->update(['winner_user_id' => null, 'winning_bid_id' => null]);

        $this->runRepairMigration();

        $repaired = $auction->fresh();
        $this->assertSame($winnerId, (int) $repaired->winner_user_id);
        $this->assertSame($winningBidId, (int) $repaired->winning_bid_id);
        $this->assertFalse(DB::table('auction_edit_histories')->where('id', $falseExpiryId)->exists());
        $this->assertSame('winner', $repaired->bidBadgeState(['id' => $winningBidId, 'bid_amount' => self::WINNING_BID, 'is_withdraw_bid' => 0]));

        $this->runRepairMigration();

        $this->assertSame($winnerId, (int) $auction->fresh()->winner_user_id);
    }

    #[Test]
    public function the_repair_migration_falls_back_to_the_settled_claim_and_then_the_highest_bid(): void
    {
        $claimed = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $claimer = (int) $claimed->winner_user_id;
        $this->insertClaim(auction: $claimed, method: ClaimService::METHOD_CASH_ON_DELIVERY);
        $outbid = $this->customer();
        $this->insertBid(auctionId: $claimed->id, userId: (int) $outbid->id, amount: self::WINNING_BID - 10);

        $bidOnly = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $bidOnlyWinner = (int) $bidOnly->winner_user_id;

        DB::table('auction_products')->whereIn('id', [$claimed->id, $bidOnly->id])->update(['winner_user_id' => null, 'winning_bid_id' => null]);

        $this->runRepairMigration();

        $this->assertSame($claimer, (int) $claimed->fresh()->winner_user_id);
        $this->assertSame($bidOnlyWinner, (int) $bidOnly->fresh()->winner_user_id);
    }

    #[Test]
    public function the_repair_migration_leaves_unsold_and_cancelled_auctions_alone(): void
    {
        $unsold = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $cancelled = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        DB::table('auction_products')->where('id', $unsold->id)->update(['winner_user_id' => null, 'winning_bid_id' => null, 'auction_current_status' => AuctionStatus::UNSOLD, 'delivery_status' => null]);
        DB::table('auction_products')->where('id', $cancelled->id)->update(['winner_user_id' => null, 'winning_bid_id' => null, 'is_canceled' => 1]);

        $this->runRepairMigration();

        $this->assertNull($unsold->fresh()->winner_user_id);
        $this->assertNull($cancelled->fresh()->winner_user_id);
    }

    private function runRepairMigration(): void
    {
        (require base_path(self::REPAIR_MIGRATION))->up();
    }

    private function deliveredAuction(string $ownerType, int $ownerId): AuctionProduct
    {
        $winner = $this->customer();
        $auctionId = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'start_time' => now()->subDays(6),
            'end_time' => now()->subDays(5),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'delivery_status' => DeliveryStatus::DELIVERED,
            'current_highest_bid_amount' => self::WINNING_BID,
            'winner_user_id' => $winner->id,
        ])->id;
        $bidId = $this->insertBid(auctionId: $auctionId, userId: (int) $winner->id, amount: self::WINNING_BID, claimStartedAt: now()->subDays(5));
        DB::table('auction_products')->where('id', $auctionId)->update(['winning_bid_id' => $bidId]);

        return AuctionProduct::query()->findOrFail($auctionId);
    }

    private function insertBid(int $auctionId, int $userId, float $amount, mixed $claimStartedAt = null, bool $isWithdrawn = false): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_withdraw_bid' => $isWithdrawn ? 1 : 0,
            'claim_start_time' => $claimStartedAt,
            'bid_time' => now()->subDays(5)->subHour(),
            'created_at' => now()->subDays(5)->subHour(),
            'updated_at' => now()->subDays(5)->subHour(),
        ]);
    }

    private function insertClaim(AuctionProduct $auction, ?string $method = ClaimService::METHOD_CASH_ON_DELIVERY, string $status = PaymentStatus::PAID): AuctionTransaction
    {
        return AuctionTransaction::query()->create([
            'auction_product_id' => $auction->id,
            'user_id' => $auction->winner_user_id,
            'bid_id' => $auction->winning_bid_id,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => self::WINNING_BID,
            'payment_method' => $method,
            'payment_status' => $status,
        ]);
    }

    private function insertHistory(int $auctionId, string $type, int $userId, mixed $at, ?array $meta = null): int
    {
        return DB::table('auction_edit_histories')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'user_type' => OwnerType::CUSTOMER,
            'type' => $type,
            'meta' => $meta === null ? null : json_encode($meta),
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function claimExpiredHistoryCount(int $auctionId): int
    {
        return DB::table('auction_edit_histories')->where('auction_product_id', $auctionId)->where('type', AuctionEditHistory::TYPE_CLAIM_EXPIRED)->count();
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Winner Guard Customer',
            'f_name' => 'Winner',
            'l_name' => 'Guard',
            'email' => "auction.winner.guard.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700500'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::query()->where('admin_role_id', 1)->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no master admin.');
        }

        return $admin;
    }
}
