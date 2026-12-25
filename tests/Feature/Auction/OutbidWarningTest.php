<?php

namespace Tests\Feature\Auction;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Services\New\Bid\BidService;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class OutbidWarningTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const VIEWER_ID = 910101;

    private const OTHER_BIDDER_ID = 910102;

    private const DETAIL_RELATIONS = ['highestBid', 'myBid', 'myParticipation'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    #[Test]
    public function withdrawing_the_leading_bid_shows_no_outbid_warning(): void
    {
        $auction = $this->seedAuction(['current_highest_bid_amount' => 150, 'total_bids' => 2]);
        $this->joinAuction(auctionId: $auction->id, userId: self::VIEWER_ID);
        $this->placeBid(auctionId: $auction->id, userId: self::OTHER_BIDDER_ID, amount: 120);
        $this->placeBid(auctionId: $auction->id, userId: self::VIEWER_ID, amount: 150);

        $outcome = app(BidService::class)->withdraw(
            auction: app(ProductService::class)->findBy(params: ['id' => $auction->id]),
            userId: self::VIEWER_ID,
        );

        $this->assertSame(BidService::OUTCOME_OK, $outcome['outcome']);

        $card = $this->cardFlagsFor(auctionId: $auction->id);

        $this->assertFalse($card['hasBid']);
        $this->assertFalse($card['hasPlacedBid']);
        $this->assertFalse($card['isBelowHighestBid']);
    }

    #[Test]
    public function a_bidder_overtaken_by_another_customer_still_sees_the_outbid_warning(): void
    {
        $auction = $this->seedAuction(['current_highest_bid_amount' => 200, 'total_bids' => 2]);
        $this->joinAuction(auctionId: $auction->id, userId: self::VIEWER_ID);
        $this->placeBid(auctionId: $auction->id, userId: self::VIEWER_ID, amount: 150);
        $this->placeBid(auctionId: $auction->id, userId: self::OTHER_BIDDER_ID, amount: 200);

        $card = $this->cardFlagsFor(auctionId: $auction->id);

        $this->assertTrue($card['hasPlacedBid']);
        $this->assertTrue($card['isBelowHighestBid']);
    }

    #[Test]
    public function the_leading_bidder_sees_no_outbid_warning(): void
    {
        $auction = $this->seedAuction(['current_highest_bid_amount' => 150, 'total_bids' => 2]);
        $this->joinAuction(auctionId: $auction->id, userId: self::VIEWER_ID);
        $this->placeBid(auctionId: $auction->id, userId: self::OTHER_BIDDER_ID, amount: 120);
        $this->placeBid(auctionId: $auction->id, userId: self::VIEWER_ID, amount: 150);

        $card = $this->cardFlagsFor(auctionId: $auction->id);

        $this->assertTrue($card['hasPlacedBid']);
        $this->assertFalse($card['isBelowHighestBid']);
    }

    private function cardFlagsFor(int $auctionId): array
    {
        $this->actingAs((new User)->forceFill(['id' => self::VIEWER_ID]), 'customer');

        $productService = app(ProductService::class);
        $product = $productService->findBy(params: ['id' => $auctionId], relations: self::DETAIL_RELATIONS);

        return $productService->buildCardFlags(product: $product, customerId: self::VIEWER_ID);
    }

    private function joinAuction(int $auctionId, int $userId): void
    {
        DB::table('auction_participants')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'entry_fee_paid_status' => 'paid',
            'entry_fee_payment_status' => 'paid',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function placeBid(int $auctionId, int $userId, float $amount): void
    {
        DB::table('auction_bids')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
