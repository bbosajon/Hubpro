<?php

namespace Tests\Feature\Auction;

use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Modules\Auction\app\Models\AuctionBid;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\BidService;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class BidPlacementTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const FIRST_BIDDER_ID = 920001;

    private const SECOND_BIDDER_ID = 920002;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionNewBidPlacedEvent::class, AuctionNewParticipationEvent::class]);
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $this->useSetting(type: 'auction_entry_fee_amount_value', value: 0);
    }

    #[Test]
    public function the_first_bid_must_reach_the_starting_price(): void
    {
        $auction = $this->liveAuction();

        $rejected = $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 99, isShopClosed: false);
        $accepted = $this->bidService()->place(auction: $auction->fresh(), userId: self::FIRST_BIDDER_ID, bidAmount: 100, isShopClosed: false);

        $this->assertSame(BidService::REASON_BELOW_MINIMUM, $rejected['outcome']);
        $this->assertSame(100.0, (float) $rejected['minimum_bid_required']);
        $this->assertSame(BidService::OUTCOME_OK, $accepted['outcome']);
        $this->assertSame(1, DB::table('auction_bids')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    public function a_following_bid_must_beat_the_highest_bid_by_the_minimum_increment(): void
    {
        $auction = $this->liveAuction();
        $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 100, isShopClosed: false);

        $belowIncrement = $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 109.99, isShopClosed: false);
        $atIncrement = $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 110, isShopClosed: false);

        $this->assertSame(BidService::REASON_BELOW_MINIMUM, $belowIncrement['outcome']);
        $this->assertSame(110.0, (float) $belowIncrement['minimum_bid_required']);
        $this->assertSame(BidService::OUTCOME_OK, $atIncrement['outcome']);

        $stored = $auction->fresh();
        $this->assertSame(110.0, (float) $stored->current_highest_bid_amount);
        $this->assertSame(2, (int) $stored->total_bids);
        $this->assertSame(2, DB::table('auction_bid_logs')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    public function an_outbid_names_the_previous_leader_and_raises_the_next_minimum(): void
    {
        $auction = $this->liveAuction();
        $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 100, isShopClosed: false);

        $outbid = $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 150, isShopClosed: false);
        $staleCounter = $this->bidService()->place(auction: $auction->fresh(), userId: self::FIRST_BIDDER_ID, bidAmount: 155, isShopClosed: false);

        $this->assertSame(BidService::OUTCOME_OK, $outbid['outcome']);
        Event::assertDispatched(
            AuctionNewBidPlacedEvent::class,
            fn (AuctionNewBidPlacedEvent $event): bool => $event->bidderId === self::SECOND_BIDDER_ID && $event->previousHighBidderId === self::FIRST_BIDDER_ID,
        );
        $this->assertSame(BidService::REASON_BELOW_MINIMUM, $staleCounter['outcome']);
        $this->assertSame(160.0, (float) $staleCounter['minimum_bid_required']);
        $this->assertSame(150.0, (float) $auction->fresh()->current_highest_bid_amount);
    }

    #[Test]
    public function the_minimum_is_read_from_the_locked_row_not_the_callers_stale_copy(): void
    {
        $auction = $this->liveAuction();
        $staleCopy = AuctionProduct::query()->findOrFail($auction->id);

        $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 200, isShopClosed: false);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $outcome = $this->bidService()->place(auction: $staleCopy, userId: self::SECOND_BIDDER_ID, bidAmount: 120, isShopClosed: false);

        $lockQueries = collect(DB::getQueryLog())->filter(
            fn (array $query): bool => str_contains($query['query'], 'from `auction_products`') && str_contains($query['query'], 'for update'),
        );

        $this->assertCount(1, $lockQueries);
        $this->assertSame(BidService::REASON_BELOW_MINIMUM, $outcome['outcome']);
        $this->assertSame(210.0, (float) $outcome['minimum_bid_required']);
        $this->assertSame(200.0, (float) $auction->fresh()->current_highest_bid_amount);
    }

    #[Test]
    public function a_bid_after_the_end_time_is_refused_under_the_lock(): void
    {
        $auction = $this->liveAuction(['start_time' => now()->subDays(2), 'end_time' => now()->subMinute()]);

        $outcome = $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 500, isShopClosed: false);

        $this->assertSame(BidService::REASON_NOT_LIVE, $outcome['outcome']);
        $this->assertSame(0, DB::table('auction_bids')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    public function the_leader_cannot_lower_a_winning_bid_when_the_maximum_decrement_is_zero(): void
    {
        $auction = $this->liveAuction(['maximum_decrement_amount' => 0]);
        $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 100, isShopClosed: false);
        $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 200, isShopClosed: false);

        $throughPlace = $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 150, isShopClosed: false);
        $throughRollback = $this->bidService()->rollback(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, newAmount: 150, isShopClosed: false);

        $this->assertSame(BidService::REASON_ROLLBACK_NOT_ALLOWED, $throughPlace['outcome']);
        $this->assertSame(BidService::REASON_ROLLBACK_NOT_ALLOWED, $throughRollback['outcome']);
        $this->assertSame(200.0, (float) $auction->fresh()->current_highest_bid_amount);
        $this->assertFalse(DB::table('auction_bids')->where('auction_product_id', $auction->id)->where('is_rollback_bid', 1)->exists());
    }

    #[Test]
    public function a_blank_maximum_decrement_lets_the_leader_lower_the_bid_down_to_the_next_minimum_bid(): void
    {
        $auction = $this->liveAuction(['starting_price' => 100, 'minimum_increment_amount' => 10, 'maximum_decrement_amount' => null]);
        $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 110, isShopClosed: false);
        $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 150, isShopClosed: false);

        $shownMinimum = app(ProductService::class)->getMinimumAllowedRollbackBid(product: $auction->fresh(), userId: self::SECOND_BIDDER_ID);
        $leaderView = $auction->fresh()->setRelation('myBid', AuctionBid::query()->where('auction_product_id', $auction->id)->where('user_id', self::SECOND_BIDDER_ID)->where('is_withdraw_bid', 0)->first());
        $canRollback = app(ProductService::class)->canRollback(product: $leaderView, userId: self::SECOND_BIDDER_ID);
        $belowMinimum = $this->bidService()->rollback(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, newAmount: 119.99, isShopClosed: false);
        $toMinimum = $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 120, isShopClosed: false);
        $secondRollback = $this->bidService()->rollback(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, newAmount: 120, isShopClosed: false);

        $this->assertSame(120.0, $shownMinimum);
        $this->assertTrue($canRollback);
        $this->assertSame(BidService::REASON_ROLLBACK_BELOW_MINIMUM, $belowMinimum['outcome']);
        $this->assertSame(120.0, (float) $belowMinimum['minimum_allowed_bid']);
        $this->assertSame(BidService::OUTCOME_OK, $toMinimum['outcome']);
        $this->assertSame(120.0, (float) $auction->fresh()->current_highest_bid_amount);
        $this->assertSame(BidService::REASON_ROLLBACK_USED, $secondRollback['outcome']);
    }

    #[Test]
    public function a_rollback_cannot_lower_the_winning_bid_by_more_than_the_maximum_decrement(): void
    {
        $auction = $this->liveAuction(['maximum_decrement_amount' => 5]);
        $this->bidService()->place(auction: $auction, userId: self::FIRST_BIDDER_ID, bidAmount: 100, isShopClosed: false);
        $this->bidService()->place(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, bidAmount: 200, isShopClosed: false);

        $tooFar = $this->bidService()->rollback(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, newAmount: 194.99, isShopClosed: false);
        $shownMinimum = app(ProductService::class)->getMinimumAllowedRollbackBid(product: $auction->fresh(), userId: self::SECOND_BIDDER_ID);
        $withinLimit = $this->bidService()->rollback(auction: $auction->fresh(), userId: self::SECOND_BIDDER_ID, newAmount: 195, isShopClosed: false);

        $this->assertSame(BidService::REASON_ROLLBACK_BELOW_MINIMUM, $tooFar['outcome']);
        $this->assertSame(195.0, (float) $tooFar['minimum_allowed_bid']);
        $this->assertSame(195.0, $shownMinimum);
        $this->assertSame(BidService::OUTCOME_OK, $withinLimit['outcome']);
        $this->assertSame(195.0, (float) $auction->fresh()->current_highest_bid_amount);
    }

    private function liveAuction(array $overrides = []): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction($overrides)->id);
    }

    private function bidService(): BidService
    {
        return app(BidService::class);
    }

    private function useSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => is_array($value) ? json_encode($value) : $value]);
        AppCache::forgetAll();
        RequestMemo::flush();
    }
}
