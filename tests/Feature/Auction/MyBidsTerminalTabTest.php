<?php

namespace Tests\Feature\Auction;

use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class MyBidsTerminalTabTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const CLAIM_MINUTES = 60;

    private const TERMINAL_TABS = [
        ProductService::BID_STATUS_WON,
        ProductService::BID_STATUS_CLAIMED,
        ProductService::BID_STATUS_LOST,
        ProductService::BID_STATUS_CLAIM_EXPIRED_LOST,
    ];

    protected string $apiPrefix = 'api/v6';

    protected function setUp(): void
    {
        parent::setUp();

        $this->putAuctionSetting(type: 'auction_winner_claim_time_limit', value: ['status' => '1', 'value' => (string) self::CLAIM_MINUTES, 'unit' => 'minute']);
        $this->putAuctionSetting(type: 'auction_expired_visibility_duration', value: ['status' => '0', 'value' => '10', 'unit' => 'day']);
    }

    #[Test]
    public function a_sole_bidder_whose_claim_window_passed_before_any_winner_was_assigned_is_listed_under_claim_expired(): void
    {
        $customerId = $this->actingAsApiCustomer();
        $auction = $this->seedUnsoldAuction(winnerId: null);
        $this->seedBid(auctionId: $auction->id, userId: $customerId, amount: 120);

        $this->assertSame([ProductService::BID_STATUS_CLAIM_EXPIRED_LOST], $this->getTerminalTabsListing(userId: $customerId, auctionId: $auction->id));

        $response = $this->apiGet('auction/products/my-bids?status=claim_expired_lost&limit=10&offset=1')->assertOk();
        $row = collect($response->json('content.data'))->firstWhere('id', $auction->id);

        $this->assertNotNull($row);
        $this->assertSame(ProductService::BID_STATUS_CLAIM_EXPIRED_LOST, $row['my_auction_status']);
        $this->assertGreaterThanOrEqual(1, $response->json('content.counts.claim_expired_lost'));
    }

    #[Test]
    public function a_winner_whose_claim_expired_before_the_rollover_ran_is_listed_under_claim_expired_only(): void
    {
        $customerId = $this->actingAsApiCustomer();
        $auction = $this->seedUnsoldAuction(winnerId: $customerId);
        $bidId = $this->seedBid(auctionId: $auction->id, userId: $customerId, amount: 120, claimStartTime: now()->subMinutes(self::CLAIM_MINUTES * 2));
        DB::table('auction_products')->where('id', $auction->id)->update(['winning_bid_id' => $bidId]);

        $this->assertSame([ProductService::BID_STATUS_CLAIM_EXPIRED_LOST], $this->getTerminalTabsListing(userId: $customerId, auctionId: $auction->id));
    }

    #[Test]
    public function a_bidder_left_without_a_winner_on_an_unsold_auction_is_listed_under_lost(): void
    {
        $customerId = $this->actingAsApiCustomer();
        $topBidderId = $customerId + 9999;
        $auction = $this->seedUnsoldAuction(winnerId: null);
        $this->seedBid(auctionId: $auction->id, userId: $customerId, amount: 110);
        $this->seedBid(auctionId: $auction->id, userId: $topBidderId, amount: 130);

        $this->assertSame([ProductService::BID_STATUS_LOST], $this->getTerminalTabsListing(userId: $customerId, auctionId: $auction->id));
        $this->assertSame([ProductService::BID_STATUS_CLAIM_EXPIRED_LOST], $this->getTerminalTabsListing(userId: $topBidderId, auctionId: $auction->id));

        $row = collect($this->apiGet('auction/products/my-bids?status=lost&limit=10&offset=1')->assertOk()->json('content.data'))->firstWhere('id', $auction->id);

        $this->assertSame(ProductService::BID_STATUS_LOST, $row['my_auction_status'] ?? null);
    }

    #[Test]
    public function a_top_bidder_still_inside_the_claim_window_is_not_listed_as_expired_or_lost(): void
    {
        $customerId = $this->actingAsApiCustomer();
        $auction = $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subMinutes(5),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
        ]);
        $this->seedBid(auctionId: $auction->id, userId: $customerId, amount: 120);

        $this->assertSame([], $this->getTerminalTabsListing(userId: $customerId, auctionId: $auction->id));
    }

    #[Test]
    public function a_runner_up_whose_rolled_over_claim_expired_stays_under_claim_expired(): void
    {
        $customerId = $this->actingAsApiCustomer();
        $topBidderId = $customerId + 9999;
        $auction = $this->seedUnsoldAuction(winnerId: null);
        $this->seedBid(auctionId: $auction->id, userId: $customerId, amount: 110, claimStartTime: now()->subMinutes(self::CLAIM_MINUTES + 5));
        $this->seedBid(auctionId: $auction->id, userId: $topBidderId, amount: 130, claimStartTime: now()->subMinutes(self::CLAIM_MINUTES * 3));

        $this->assertSame([ProductService::BID_STATUS_CLAIM_EXPIRED_LOST], $this->getTerminalTabsListing(userId: $customerId, auctionId: $auction->id));
        $this->assertSame([ProductService::BID_STATUS_CLAIM_EXPIRED_LOST], $this->getTerminalTabsListing(userId: $topBidderId, auctionId: $auction->id));
    }

    private function getTerminalTabsListing(int $userId, int $auctionId): array
    {
        $productService = app(ProductService::class);

        return array_values(array_filter(self::TERMINAL_TABS, fn (string $tab): bool => $productService
            ->getParticipationBoard(userId: $userId, status: $tab, dataLimit: 100, claimDurationMinutes: self::CLAIM_MINUTES)
            ->getCollection()
            ->contains('id', $auctionId)));
    }

    private function seedUnsoldAuction(?int $winnerId): object
    {
        return $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subMinutes(self::CLAIM_MINUTES * 4),
            'auction_current_status' => AuctionStatus::UNSOLD,
            'winner_user_id' => $winnerId,
        ]);
    }

    private function seedBid(int $auctionId, int $userId, float $amount, mixed $claimStartTime = null): int
    {
        return (int) DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_auto_bid' => 0,
            'is_withdraw_bid' => 0,
            'is_rollback_bid' => 0,
            'bid_time' => now()->subDays(1),
            'claim_start_time' => $claimStartTime,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
