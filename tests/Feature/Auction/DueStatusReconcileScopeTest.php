<?php

namespace Tests\Feature\Auction;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\BidService;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class DueStatusReconcileScopeTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const PAGE_URL = 'api/v6/categories';

    private const BIDDER_ID = 920011;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionNewParticipationEvent::class]);
    }

    #[Test]
    public function a_view_after_a_window_passes_moves_only_the_auctions_whose_window_passed(): void
    {
        $ended = $this->seedAuction(['start_time' => now()->subDay(), 'end_time' => now()->subMinute(), 'auction_current_status' => AuctionStatus::LIVE]);
        $started = $this->seedAuction(['start_time' => now()->subMinute(), 'end_time' => now()->addDay(), 'auction_current_status' => AuctionStatus::UPCOMING]);
        $running = $this->seedAuction(['start_time' => now()->subHour(), 'end_time' => now()->addDay(), 'auction_current_status' => AuctionStatus::LIVE]);
        $staleClaim = $this->seedAuction(['start_time' => now()->subDays(10), 'end_time' => now()->subDays(9), 'auction_current_status' => AuctionStatus::READY_TO_CLAIM]);

        $updates = $this->auctionStatusUpdatesDuring(fn () => $this->getJson(self::PAGE_URL));

        $this->assertSame(AuctionStatus::UNSOLD, $this->storedStatus(id: $ended->id));
        $this->assertSame(AuctionStatus::LIVE, $this->storedStatus(id: $started->id));
        $this->assertSame(AuctionStatus::LIVE, $this->storedStatus(id: $running->id));
        $this->assertSame(AuctionStatus::READY_TO_CLAIM, $this->storedStatus(id: $staleClaim->id));
        $this->assertCount(1, $updates);
        $this->assertStringContainsString('p.id IN (', $updates[0]);
    }

    #[Test]
    public function a_view_never_runs_a_bulk_status_update(): void
    {
        $running = $this->seedAuction(['start_time' => now()->subHour(), 'end_time' => now()->addDay(), 'auction_current_status' => AuctionStatus::LIVE]);
        $staleClaim = $this->seedAuction(['start_time' => now()->subDays(10), 'end_time' => now()->subDays(9), 'auction_current_status' => AuctionStatus::READY_TO_CLAIM]);

        foreach ($this->auctionStatusUpdatesDuring(fn () => $this->getJson(self::PAGE_URL)) as $update) {
            $this->assertStringContainsString('p.id IN (', $update);
        }

        $this->assertSame(AuctionStatus::LIVE, $this->storedStatus(id: $running->id));
        $this->assertSame(AuctionStatus::READY_TO_CLAIM, $this->storedStatus(id: $staleClaim->id));
    }

    #[Test]
    public function the_scheduled_reconcile_still_settles_what_a_view_leaves_alone(): void
    {
        $staleClaim = $this->seedAuction(['start_time' => now()->subDays(10), 'end_time' => now()->subDays(9), 'auction_current_status' => AuctionStatus::READY_TO_CLAIM]);

        $this->getJson(self::PAGE_URL);
        $this->assertSame(AuctionStatus::READY_TO_CLAIM, $this->storedStatus(id: $staleClaim->id));

        app(ProductService::class)->reconcileAuctionStatus(claimDurationMinutes: null, dueOnly: true);

        $this->assertSame(AuctionStatus::UNSOLD, $this->storedStatus(id: $staleClaim->id));
    }

    #[Test]
    public function a_bid_on_an_auction_whose_end_passed_is_refused_before_its_status_moves(): void
    {
        $ended = $this->seedAuction(['start_time' => now()->subDay(), 'end_time' => now()->subMinute(), 'auction_current_status' => AuctionStatus::LIVE, 'entry_fee_required' => 0]);
        $auction = AuctionProduct::query()->withoutGlobalScopes()->findOrFail($ended->id);

        $outcome = app(BidService::class)->place(auction: $auction, userId: self::BIDDER_ID, bidAmount: 500, isShopClosed: false);

        $this->assertSame(BidService::REASON_NOT_LIVE, $outcome['outcome']);
        $this->assertSame(0, DB::table('auction_bids')->where('auction_product_id', $ended->id)->count());
    }

    private function auctionStatusUpdatesDuring(callable $request): array
    {
        $updates = [];
        DB::listen(function (QueryExecuted $query) use (&$updates): void {
            if (str_starts_with(ltrim($query->sql), 'UPDATE auction_products')) {
                $updates[] = $query->sql;
            }
        });

        $this->assertLessThan(500, $request()->status());

        return $updates;
    }

    private function storedStatus(int $id): ?string
    {
        return DB::table('auction_products')->where('id', $id)->value('auction_current_status');
    }
}
