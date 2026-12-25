<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\BidService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AuctionBidWithdrawCacheTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    #[Test]
    public function withdrawing_bids_rotates_auction_reports_and_leaves_the_auction_group_alone(): void
    {
        $auction = $this->seedAuction(['total_bids' => 1, 'current_highest_bid_amount' => 150]);
        $customerId = $this->actingAsApiCustomer();

        DB::table('auction_bids')->insert([
            'auction_product_id' => $auction->id,
            'user_id' => $customerId,
            'bid_amount' => 150,
            'is_withdraw_bid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $builds = [CacheGroup::AUCTION => 0, CacheGroup::AUCTION_REPORTS => 0];
        $readEveryProbe = function () use (&$builds): void {
            foreach (array_keys($builds) as $group) {
                AppCache::remember(group: $group, key: 'probes.bid-withdraw', build: function () use (&$builds, $group): int {
                    return ++$builds[$group];
                });
            }
        };

        $readEveryProbe();

        $result = $this->app->make(BidService::class)->withdraw(
            auction: AuctionProduct::query()->findOrFail($auction->id),
            userId: $customerId,
        );

        $this->assertSame(BidService::OUTCOME_OK, $result['outcome']);
        $this->assertSame(1, $result['withdrawn_count']);

        $readEveryProbe();

        $this->assertSame(1, $builds[CacheGroup::AUCTION], 'A withdrawal only moves bid counter columns, which the auction group ignores.');
        $this->assertSame(2, $builds[CacheGroup::AUCTION_REPORTS], 'A withdrawal must rotate the auction reports group.');
    }
}
