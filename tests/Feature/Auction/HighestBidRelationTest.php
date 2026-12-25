<?php

namespace Tests\Feature\Auction;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Models\AuctionProduct;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class HighestBidRelationTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const VIEWER_ID = 910001;

    private const OTHER_BIDDER_ID = 910002;

    #[Test]
    public function the_eager_load_returns_the_highest_live_bid_per_product_in_one_query(): void
    {
        $first = $this->seedAuction();
        $second = $this->seedAuction();
        $untouched = $this->seedAuction();

        $this->placeBid($first->id, self::OTHER_BIDDER_ID, 100);
        $firstTieOne = $this->placeBid($first->id, self::OTHER_BIDDER_ID, 150);
        $firstTieTwo = $this->placeBid($first->id, self::VIEWER_ID, 150);
        $this->placeBid($first->id, self::VIEWER_ID, 900, withdrawn: true);
        $secondTop = $this->placeBid($second->id, self::VIEWER_ID, 120);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $products = AuctionProduct::with('highestBid')->whereIn('id', [$first->id, $second->id, $untouched->id])->get()->keyBy('id');

        $bidQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'auction_bids'));

        $this->assertCount(1, $bidQueries);
        $this->assertSame($firstTieTwo, $products[$first->id]->highestBid->id);
        $this->assertGreaterThan($firstTieOne, $firstTieTwo);
        $this->assertSame($secondTop, $products[$second->id]->highestBid->id);
        $this->assertNull($products[$untouched->id]->highestBid);
    }

    #[Test]
    public function my_bid_is_the_highest_live_bid_of_the_signed_in_customer_only(): void
    {
        $auction = $this->seedAuction();

        $this->placeBid($auction->id, self::OTHER_BIDDER_ID, 500);
        $this->placeBid($auction->id, self::VIEWER_ID, 200);
        $viewerTop = $this->placeBid($auction->id, self::VIEWER_ID, 300);
        $this->placeBid($auction->id, self::VIEWER_ID, 800, withdrawn: true);

        $this->actingAs($this->customerFor(self::VIEWER_ID), 'customer');

        $product = AuctionProduct::with(['highestBid', 'myBid'])->find($auction->id);

        $this->assertSame($viewerTop, $product->myBid->id);
        $this->assertSame(self::OTHER_BIDDER_ID, (int) $product->highestBid->user_id);
        $this->assertTrue($product->is_outbid);
    }

    #[Test]
    public function a_guest_has_no_own_bid(): void
    {
        $auction = $this->seedAuction();
        $this->placeBid($auction->id, self::OTHER_BIDDER_ID, 500);

        $product = AuctionProduct::with(['highestBid', 'myBid'])->find($auction->id);

        $this->assertNull($product->myBid);
        $this->assertNotNull($product->highestBid);
    }

    private function placeBid(int $auctionId, int $userId, float $amount, bool $withdrawn = false): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_withdraw_bid' => $withdrawn ? 1 : 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function customerFor(int $id): User
    {
        return (new User)->forceFill(['id' => $id]);
    }
}
