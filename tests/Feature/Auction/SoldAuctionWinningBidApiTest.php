<?php

namespace Tests\Feature\Auction;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class SoldAuctionWinningBidApiTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    protected string $apiPrefix = 'api/v6';

    private const EXPIRED_TOP_BID = 80;

    private const RUNNER_UP_WINNING_BID = 75;

    private static int $customerBatch = 0;

    private bool $validatedKeyPermissions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validatedKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatedKeyPermissions;

        parent::tearDown();
    }

    #[Test]
    public function the_participation_view_of_a_sold_auction_sends_the_reassigned_winners_bid(): void
    {
        $auction = $this->seedReassignedSale(expiredBidderId: $this->seedCustomer()['id'], winnerId: $this->seedCustomer()['id']);

        $response = $this->apiGet('auction/products/'.$auction->slug)->assertOk();

        $this->assertSame((float) self::RUNNER_UP_WINNING_BID, (float) $response->json('content.data.sold_bid_amount'));
        $this->assertSame((float) self::RUNNER_UP_WINNING_BID, (float) $response->json('content.data.billing_info.winning_bid'));
        $this->assertSame((float) self::EXPIRED_TOP_BID, (float) $response->json('content.data.current_highest_bid_amount'));
        $this->assertSame((float) self::EXPIRED_TOP_BID, (float) $response->json('content.data.highest_bid_amount'));
    }

    #[Test]
    public function the_creator_view_of_a_sold_auction_sends_the_reassigned_winners_bid(): void
    {
        $owner = $this->seedCustomer();
        $auction = $this->seedReassignedSale(
            expiredBidderId: $this->seedCustomer()['id'],
            winnerId: $this->seedCustomer()['id'],
            overrides: ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $owner['id']],
        );

        $response = $this->apiGet('auction/products/'.$auction->slug.'?view=creator', ['Authorization' => 'Bearer '.$owner['token']])->assertOk();

        $this->assertSame((float) self::RUNNER_UP_WINNING_BID, (float) $response->json('content.data.sold_bid_amount'));
        $this->assertSame((float) self::EXPIRED_TOP_BID, (float) $response->json('content.data.highest_bid_amount'));
    }

    #[Test]
    public function a_live_auction_sends_no_sold_bid_amount(): void
    {
        $auction = $this->seedAuction();

        $response = $this->apiGet('auction/products/'.$auction->slug)->assertOk();

        $this->assertArrayHasKey('sold_bid_amount', $response->json('content.data'));
        $this->assertNull($response->json('content.data.sold_bid_amount'));
    }

    private function seedReassignedSale(int $expiredBidderId, int $winnerId, array $overrides = []): object
    {
        $auction = $this->seedAuction([
            'start_time' => now()->subHours(3),
            'end_time' => now()->subMinutes(10),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            ...$overrides,
        ]);

        $this->seedBid(auctionId: $auction->id, userId: $expiredBidderId, amount: self::EXPIRED_TOP_BID, claimStartedAt: now()->subHours(2));
        $winningBidId = $this->seedBid(auctionId: $auction->id, userId: $winnerId, amount: self::RUNNER_UP_WINNING_BID, claimStartedAt: now()->subMinutes(5));

        DB::table('auction_products')->where('id', $auction->id)->update([
            'current_highest_bid_amount' => self::EXPIRED_TOP_BID,
            'winner_user_id' => $winnerId,
            'winning_bid_id' => $winningBidId,
        ]);

        return $auction;
    }

    private function seedBid(int $auctionId, int $userId, float $amount, mixed $claimStartedAt): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_auto_bid' => 0,
            'is_withdraw_bid' => 0,
            'is_rollback_bid' => 0,
            'claim_start_time' => $claimStartedAt,
            'bid_time' => now()->subHours(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedCustomer(): array
    {
        $batch = ++self::$customerBatch;

        $id = DB::table('users')->insertGetId([
            'name' => 'Sold Auction Customer',
            'f_name' => 'Sold',
            'l_name' => 'Customer',
            'email' => "sold.auction.{$batch}.".uniqid().'@example.test',
            'phone' => '+1600'.random_int(1000000, 9999999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['id' => $id, 'token' => User::find($id)->createToken('sold-auction')->accessToken];
    }
}
