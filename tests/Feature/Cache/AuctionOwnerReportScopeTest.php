<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Models\Seller;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\BidService;
use Modules\Auction\app\Services\New\DashboardService;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AuctionOwnerReportScopeTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const VERSION_KEY_PREFIX = AppCache::PREFIX.'ver:';

    private array $rotatedGroups = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionNewBidPlacedEvent::class]);
        AppCache::groupVersions(...CacheGroup::ALL);

        Event::listen(KeyWritten::class, function (KeyWritten $event): void {
            if (str_starts_with($event->key, self::VERSION_KEY_PREFIX)) {
                $this->rotatedGroups[] = substr($event->key, strlen(self::VERSION_KEY_PREFIX));
            }
        });
    }

    #[Test]
    public function a_bid_on_one_vendors_auction_rotates_admin_reports_and_only_that_vendors_scope(): void
    {
        $sellerId = $this->seedApiSeller()['id'];
        $otherSellerId = $this->seedApiSeller()['id'];
        $auction = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId]);

        $rotated = $this->rotationsDuring(fn () => $this->placeBid(auctionId: $auction->id));

        $this->assertContains(CacheGroup::AUCTION_REPORTS, $rotated);
        $this->assertContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $sellerId), $rotated);
        $this->assertNotContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $otherSellerId), $rotated, 'Another vendor\'s Auction dashboard must stay cached.');
        $this->assertNotContains(CacheGroup::AUCTION_OWNER_REPORTS, $rotated, 'One bid must not clear every owner.');
    }

    #[Test]
    public function a_bid_on_an_admin_auction_touches_no_owner_scope(): void
    {
        $auction = $this->seedAuction();

        $rotated = $this->rotationsDuring(fn () => $this->placeBid(auctionId: $auction->id));

        $this->assertContains(CacheGroup::AUCTION_REPORTS, $rotated);
        $this->assertSame([], $this->ownerScopesIn(groups: $rotated));
    }

    #[Test]
    public function a_vendors_dashboard_figures_rebuild_after_a_bid_on_their_auction_and_stay_cached_for_another_vendor(): void
    {
        $sellerId = $this->seedApiSeller()['id'];
        $otherSellerId = $this->seedApiSeller()['id'];
        $auction = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId]);
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $otherSellerId]);
        $dashboardService = $this->app->make(DashboardService::class);

        $this->assertSame(0, $dashboardService->getCachedBidActivity(ownerType: OwnerType::SELLER, ownerId: $sellerId)['total_bids']);
        $this->assertSame(0, $dashboardService->getCachedBidActivity(ownerType: OwnerType::SELLER, ownerId: $otherSellerId)['total_bids']);

        $this->placeBid(auctionId: $auction->id);
        RequestMemo::flush();

        $this->assertSame(1, $dashboardService->getCachedBidActivity(ownerType: OwnerType::SELLER, ownerId: $sellerId)['total_bids']);
        $this->assertSame(0, $this->queriesDuring(fn () => $dashboardService->getCachedBidActivity(ownerType: OwnerType::SELLER, ownerId: $otherSellerId)), 'The other vendor\'s figures must come from the cache.');
    }

    #[Test]
    public function withdrawing_bids_on_a_customer_listing_rotates_that_customers_scope_only(): void
    {
        $ownerId = $this->actingAsApiCustomer();
        $otherCustomerId = $this->actingAsApiCustomer();
        $auction = $this->seedAuction(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $ownerId]);
        $bidderId = $this->placeBid(auctionId: $auction->id);

        $rotated = $this->rotationsDuring(fn () => $this->app->make(BidService::class)->withdraw(auction: AuctionProduct::query()->findOrFail($auction->id), userId: $bidderId));

        $this->assertContains(CacheGroup::AUCTION_REPORTS, $rotated);
        $this->assertContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::CUSTOMER, ownerId: $ownerId), $rotated);
        $this->assertNotContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::CUSTOMER, ownerId: $otherCustomerId), $rotated);
        $this->assertNotContains(CacheGroup::AUCTION_OWNER_REPORTS, $rotated);
    }

    #[Test]
    public function moving_an_auction_to_another_vendor_rotates_both_vendors_scopes(): void
    {
        $sellerId = $this->seedApiSeller()['id'];
        $newSellerId = $this->seedApiSeller()['id'];
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->id);

        $rotated = $this->rotationsDuring(fn () => $auction->update(['owner_id' => $newSellerId]));

        $this->assertContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $sellerId), $rotated);
        $this->assertContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $newSellerId), $rotated);
    }

    #[Test]
    public function a_status_sweep_of_named_auctions_rotates_their_owners_and_a_full_sweep_rotates_every_owner(): void
    {
        $sellerId = $this->seedApiSeller()['id'];
        $otherSellerId = $this->seedApiSeller()['id'];
        $dueOverrides = ['auction_current_status' => AuctionStatus::UPCOMING, 'start_time' => now()->subHour(), 'end_time' => now()->addDay()];
        $auction = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId] + $dueOverrides);
        $productService = $this->app->make(ProductService::class);

        $rotated = $this->rotationsDuring(fn () => $productService->reconcileAuctionStatus(claimDurationMinutes: null, ids: [$auction->id]));

        $this->assertContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $sellerId), $rotated);
        $this->assertNotContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $otherSellerId), $rotated);
        $this->assertNotContains(CacheGroup::AUCTION_OWNER_REPORTS, $rotated);

        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $otherSellerId] + $dueOverrides);

        $rotated = $this->rotationsDuring(fn () => $productService->reconcileAuctionStatus(claimDurationMinutes: null));

        $this->assertContains(CacheGroup::AUCTION_REPORTS, $rotated);
        $this->assertContains(CacheGroup::AUCTION_OWNER_REPORTS, $rotated, 'A sweep without ids cannot name its owners, so every owner rebuilds.');
    }

    #[Test]
    public function renaming_a_vendor_rotates_that_vendors_auction_scope(): void
    {
        $sellerId = $this->seedApiSeller()['id'];
        $otherSellerId = $this->seedApiSeller()['id'];

        $rotated = $this->rotationsDuring(fn () => Seller::query()->findOrFail($sellerId)->update(['f_name' => 'Renamed']));

        $this->assertContains(CacheGroup::AUCTION_REPORTS, $rotated);
        $this->assertContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $sellerId), $rotated);
        $this->assertNotContains(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: $otherSellerId), $rotated);
    }

    #[Test]
    public function only_a_single_vendor_or_customer_owner_reads_from_an_owner_scope(): void
    {
        $this->assertSame(CacheGroup::auctionOwnerReports(ownerType: OwnerType::SELLER, ownerId: 7), OwnerType::reportCacheGroup(ownerType: OwnerType::SELLER, ownerId: 7));
        $this->assertSame(CacheGroup::auctionOwnerReports(ownerType: OwnerType::CUSTOMER, ownerId: 7), OwnerType::reportCacheGroup(ownerType: [OwnerType::CUSTOMER], ownerId: '7'));
        $this->assertSame(CacheGroup::AUCTION_REPORTS, OwnerType::reportCacheGroup(ownerType: OwnerType::ADMIN, ownerId: 1));
        $this->assertSame(CacheGroup::AUCTION_REPORTS, OwnerType::reportCacheGroup(ownerType: OwnerType::SELLER, ownerId: null));
        $this->assertSame(CacheGroup::AUCTION_REPORTS, OwnerType::reportCacheGroup(ownerType: [OwnerType::SELLER, OwnerType::CUSTOMER], ownerId: 7));
        $this->assertSame(CacheGroup::AUCTION_REPORTS, OwnerType::reportCacheGroup(ownerType: null, ownerId: null));
    }

    private function placeBid(int $auctionId): int
    {
        $bidderId = $this->actingAsApiCustomer();

        DB::table('auction_participants')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $bidderId,
            'entry_fee_paid_status' => PaymentStatus::PAID,
            'entry_fee_paid_amount' => 0,
            'entry_fee_payment_status' => PaymentStatus::PAID,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $this->app->make(BidService::class)->place(
            auction: AuctionProduct::query()->findOrFail($auctionId),
            userId: $bidderId,
            bidAmount: 150.0,
            isShopClosed: false,
        );

        $this->assertSame(BidService::OUTCOME_OK, $result['outcome']);

        return $bidderId;
    }

    private function rotationsDuring(Closure $write): array
    {
        $this->rotatedGroups = [];

        $write();

        return array_values(array_unique($this->rotatedGroups));
    }

    private function ownerScopesIn(array $groups): array
    {
        return array_values(array_filter($groups, fn (string $group): bool => str_starts_with($group, CacheGroup::AUCTION_OWNER_REPORTS)));
    }

    private function queriesDuring(Closure $read): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $read();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
