<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\ItemCondition;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\ProductStatus;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\BidService;
use Modules\Auction\app\Services\New\DashboardService;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\VatReportService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AuctionCacheKeysTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    #[Test]
    public function the_live_bound_and_the_all_time_bound_each_match_their_own_aggregate(): void
    {
        $baselineAllTimeMax = (float) (DB::table('auction_products')->max('starting_price') ?? 0);

        $allTimeOnlyPrice = $baselineAllTimeMax + 2000;
        $liveAndAllTimePrice = $baselineAllTimeMax + 1000;

        $this->seedAuction([
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'starting_price' => $allTimeOnlyPrice,
        ]);
        $this->seedAuction(['starting_price' => $liveAndAllTimePrice]);

        $productService = $this->app->make(ProductService::class);

        $liveMax = $productService->getCachedMaxLiveStartingPriceBound();
        $allTimeMax = $productService->getCachedMaxStartingPriceBound();

        $this->assertSame($liveAndAllTimePrice, $liveMax);
        $this->assertSame($allTimeOnlyPrice, $allTimeMax);
    }

    #[Test]
    public function bounds_cache_a_zero_result_and_the_second_call_runs_no_queries(): void
    {
        DB::table('auction_products')->update(['auction_current_status' => AuctionStatus::CANCELED]);

        $productService = $this->app->make(ProductService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $first = $productService->getCachedMaxLiveStartingPriceBound();

        $this->assertSame(0.0, $first);
        $this->assertNotEmpty(DB::getQueryLog());

        DB::flushQueryLog();

        $second = $productService->getCachedMaxLiveStartingPriceBound();

        $this->assertSame(0.0, $second);
        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();
    }

    #[Test]
    public function a_repeated_search_reuses_its_cached_list_total_until_the_group_rotates(): void
    {
        $productService = $this->app->make(ProductService::class);
        $countQueries = fn (): array => array_filter(
            DB::getQueryLog(),
            fn (array $entry): bool => str_contains($entry['query'], 'count(*) as aggregate'),
        );

        DB::enableQueryLog();

        $productService->getList(searchValue: 'no-auction-matches-this-search-term', dataLimit: 10);

        $this->assertCount(1, $countQueries());

        DB::flushQueryLog();

        $productService->getList(searchValue: 'no-auction-matches-this-search-term', dataLimit: 10);

        $this->assertCount(0, $countQueries());

        AppCache::forgetGroup(CacheGroup::AUCTION_REPORTS);
        DB::flushQueryLog();

        $productService->getList(searchValue: 'no-auction-matches-this-search-term', dataLimit: 10);

        $this->assertCount(1, $countQueries());

        DB::disableQueryLog();
    }

    #[Test]
    public function dashboard_statistics_are_cached_until_auction_reports_rotate(): void
    {
        $dashboardService = $this->app->make(DashboardService::class);

        $dashboardService->getCachedActionItems();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $dashboardService->getCachedActionItems();

        $this->assertCount(0, DB::getQueryLog());

        AppCache::forgetGroup(CacheGroup::AUCTION_REPORTS);
        DB::flushQueryLog();

        $dashboardService->getCachedActionItems();

        $this->assertNotEmpty(DB::getQueryLog());

        DB::disableQueryLog();
    }

    #[Test]
    public function vat_report_counts_are_cached_until_auction_reports_rotate(): void
    {
        $vatReportService = $this->app->make(VatReportService::class);

        $vatReportService->getCachedTransactionCount(ownerType: OwnerType::ADMIN);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $vatReportService->getCachedTransactionCount(ownerType: OwnerType::ADMIN);

        $this->assertCount(0, DB::getQueryLog());

        AppCache::forgetGroup(CacheGroup::AUCTION_REPORTS);
        DB::flushQueryLog();

        $vatReportService->getCachedTransactionCount(ownerType: OwnerType::ADMIN);

        $this->assertNotEmpty(DB::getQueryLog());

        DB::disableQueryLog();
    }

    #[Test]
    public function placing_a_bid_rotates_auction_reports_and_leaves_catalog_and_auction_alone(): void
    {
        Event::fake([AuctionNewBidPlacedEvent::class]);

        $auction = $this->seedAuction();
        $customerId = $this->actingAsApiCustomer();

        DB::table('auction_participants')->insert([
            'auction_product_id' => $auction->id,
            'user_id' => $customerId,
            'entry_fee_paid_status' => PaymentStatus::PAID,
            'entry_fee_paid_amount' => 0,
            'entry_fee_payment_status' => PaymentStatus::PAID,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $builds = [CacheGroup::CATEGORIES => 0, CacheGroup::AUCTION => 0, CacheGroup::AUCTION_REPORTS => 0];
        $readEveryProbe = function () use (&$builds): void {
            foreach (array_keys($builds) as $group) {
                AppCache::remember(group: $group, key: 'probes.bid-placement', build: function () use (&$builds, $group): int {
                    return ++$builds[$group];
                });
            }
        };

        $readEveryProbe();

        $result = $this->app->make(BidService::class)->place(
            auction: AuctionProduct::query()->findOrFail($auction->id),
            userId: $customerId,
            bidAmount: 150.0,
            isShopClosed: false,
        );

        $this->assertSame(BidService::OUTCOME_OK, $result['outcome']);

        $readEveryProbe();

        $this->assertSame(1, $builds[CacheGroup::CATEGORIES], 'A bid must not rotate the categories group.');
        $this->assertSame(1, $builds[CacheGroup::AUCTION], 'A bid only moves counter columns, which the auction group ignores.');
        $this->assertSame(2, $builds[CacheGroup::AUCTION_REPORTS], 'A bid must rotate the auction reports group.');
    }

    #[Test]
    public function admin_creating_an_auction_for_a_vendor_unlocks_vendor_access_without_a_seller_session(): void
    {
        $seller = $this->seedApiSeller();
        $productService = $this->app->make(ProductService::class);

        $this->assertFalse($productService->hasCachedVendorAuctionProducts((int) $seller['id']));

        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Cache Key Test Category '.$seller['id'],
            'slug' => 'cache-key-test-category-'.$seller['id'],
            'position' => 0,
            'business_module' => 'auction',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AuctionProduct::create([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $seller['id'],
            'name' => 'Vendor Auction '.$seller['id'],
            'slug' => 'vendor-auction-'.$seller['id'],
            'category_id' => $categoryId,
            'item_condition' => ItemCondition::GOOD,
            'product_type' => 'physical',
            'starting_price' => 100,
            'minimum_increment_amount' => 10,
            'maximum_decrement_amount' => 5,
            'shipping_fee' => 0,
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
            'status' => ProductStatus::ACTIVE,
            'is_canceled' => 0,
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => AuctionStatus::LIVE,
            'images' => json_encode(['vendor.webp']),
        ]);

        $this->assertTrue($productService->hasCachedVendorAuctionProducts((int) $seller['id']));
    }

    #[Test]
    public function reassigning_an_auction_to_another_vendor_inside_a_transaction_clears_both_flags(): void
    {
        $sellerA = $this->seedApiSeller();
        $sellerB = $this->seedApiSeller();
        $productService = $this->app->make(ProductService::class);

        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Cache Key Reassign Category '.$sellerA['id'],
            'slug' => 'cache-key-reassign-category-'.$sellerA['id'],
            'position' => 0,
            'business_module' => 'auction',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $auction = AuctionProduct::create([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $sellerA['id'],
            'name' => 'Reassigned Auction '.$sellerA['id'],
            'slug' => 'reassigned-auction-'.$sellerA['id'],
            'category_id' => $categoryId,
            'item_condition' => ItemCondition::GOOD,
            'product_type' => 'physical',
            'starting_price' => 100,
            'minimum_increment_amount' => 10,
            'maximum_decrement_amount' => 5,
            'shipping_fee' => 0,
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
            'status' => ProductStatus::ACTIVE,
            'is_canceled' => 0,
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => AuctionStatus::LIVE,
            'images' => json_encode(['vendor.webp']),
        ]);

        $this->assertTrue($productService->hasCachedVendorAuctionProducts((int) $sellerA['id']));
        $this->assertFalse($productService->hasCachedVendorAuctionProducts((int) $sellerB['id']));

        DB::transaction(function () use ($auction, $sellerB): void {
            $auction->update(['owner_id' => $sellerB['id']]);
        });

        $this->assertFalse($productService->hasCachedVendorAuctionProducts((int) $sellerA['id']), 'The previous owner must stop being flagged, even when the reassignment happened inside a transaction.');
        $this->assertTrue($productService->hasCachedVendorAuctionProducts((int) $sellerB['id']));
    }
}
