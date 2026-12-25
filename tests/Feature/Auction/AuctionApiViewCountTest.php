<?php

namespace Tests\Feature\Auction;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AuctionApiViewCountTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    #[Test]
    public function each_app_customer_opening_an_auction_counts_one_view_however_often_they_return(): void
    {
        $this->actingAsApiCustomer();
        $auction = $this->seedAuction(['total_views' => 4]);

        $this->apiGet('auction/products/'.$auction->slug)->assertOk();
        $this->apiGet('auction/products/'.$auction->slug)->assertOk();

        $this->assertSame(5, (int) DB::table('auction_products')->where('id', $auction->id)->value('total_views'));

        $this->actingAsApiCustomer();
        $this->apiGet('auction/products/'.$auction->slug)->assertOk();

        $this->assertSame(6, (int) DB::table('auction_products')->where('id', $auction->id)->value('total_views'));
    }

    #[Test]
    public function a_guest_opening_an_auction_in_the_app_is_not_counted(): void
    {
        $auction = $this->seedAuction(['total_views' => 4]);

        $this->apiGet('auction/products/'.$auction->slug)->assertOk();

        $this->assertSame(4, (int) DB::table('auction_products')->where('id', $auction->id)->value('total_views'));
    }
}
