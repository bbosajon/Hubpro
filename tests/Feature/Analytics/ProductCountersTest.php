<?php

namespace Tests\Feature\Analytics;

use App\Enums\CacheGroup;
use App\Models\Product;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\ProductPortfolioCountService;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use App\Services\New\WishlistService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductCountersTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_saving_and_removing_a_wishlist_keeps_the_product_wishlist_count(): void
    {
        $product = $this->requireFixture(Product::query()->orderBy('id')->first(), 'product');
        $customers = User::query()->where('id', '>', 0)->orderBy('id')->limit(2)->pluck('id')->all();
        $this->assertCount(2, $customers);
        DB::table('wishlists')->where('product_id', $product->id)->delete();
        DB::table('products')->where('id', $product->id)->update(['wishlist_count' => 0]);
        $wishlistService = app(WishlistService::class);

        $wishlistService->create(data: ['customer_id' => $customers[0], 'product_id' => $product->id]);
        $wishlistService->create(data: ['customer_id' => $customers[1], 'product_id' => $product->id]);
        $wishlistService->create(data: ['customer_id' => $customers[1], 'product_id' => $product->id]);
        $this->assertSame(2, $this->wishlistCount($product->id));

        $this->assertFalse($wishlistService->toggleForCustomer(customerId: $customers[0], productId: $product->id));
        $this->assertSame(1, $this->wishlistCount($product->id));

        $wishlistService->deleteBy(params: ['customer_id' => $customers[1]]);
        $this->assertSame(0, $this->wishlistCount($product->id));
    }

    public function test_the_most_wishlisted_products_come_from_the_stored_counts(): void
    {
        $productIds = Product::query()->orderBy('id')->limit(3)->pluck('id')->all();
        $this->assertCount(3, $productIds);
        DB::table('products')->update(['wishlist_count' => 0]);
        DB::table('products')->where('id', $productIds[0])->update(['wishlist_count' => 4]);
        DB::table('products')->where('id', $productIds[1])->update(['wishlist_count' => 9]);
        DB::table('products')->where('id', $productIds[2])->update(['wishlist_count' => 1]);

        $this->assertSame(
            [$productIds[1] => 9, $productIds[0] => 4, $productIds[2] => 1],
            app(ProductAnalyticsService::class)->getMostWishlisted(limit: 7),
        );
    }

    public function test_reconcile_corrects_a_drifted_wishlist_count(): void
    {
        $product = $this->requireFixture(Product::query()->orderBy('id')->first(), 'product');
        $saved = DB::table('wishlists')->where('product_id', $product->id)->count();
        DB::table('products')->where('id', $product->id)->update(['wishlist_count' => $saved + 7]);

        app(ProductRetailService::class)->refreshWishlistAggregates(productIds: [$product->id]);

        $this->assertSame($saved, $this->wishlistCount($product->id));
    }

    public function test_portfolio_counts_equal_the_live_product_counts_for_every_scope(): void
    {
        $service = app(ProductPortfolioCountService::class);
        $service->rebuild();
        $sellerId = (int) DB::table('products')->where('added_by', ProductService::ADDED_BY_SELLER)->value('user_id');

        foreach ([[null, null], ['retail', null], ['wholesale', null], [null, $sellerId], ['retail', $sellerId]] as [$module, $seller]) {
            $this->assertSame($this->livePortfolio(module: $module, sellerId: $seller), $service->getCounts(businessModule: $module, sellerId: $seller), json_encode([$module, $seller]));
        }
    }

    public function test_portfolio_counts_are_built_on_first_read_when_empty(): void
    {
        DB::table('product_portfolio_counts')->delete();

        $this->assertSame($this->livePortfolio(module: null, sellerId: null), app(ProductPortfolioCountService::class)->getCounts());
        $this->assertGreaterThan(0, DB::table('product_portfolio_counts')->count());
    }

    public function test_portfolio_counts_rebuild_only_when_old_because_product_writes_keep_them_current(): void
    {
        $service = app(ProductPortfolioCountService::class);
        $service->rebuild();

        $this->assertFalse($service->refreshIfDue());

        AppCache::forgetGroup(CacheGroup::REPORTS);
        $this->assertFalse($service->refreshIfDue(), 'A report refresh must not force a full rebuild of the counts.');

        $this->travel(ProductPortfolioCountService::MAX_AGE_SECONDS + 1)->seconds();
        $this->assertTrue($service->refreshIfDue());
        $this->assertFalse($service->refreshIfDue());
    }

    private function wishlistCount(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('wishlist_count');
    }

    private function livePortfolio(?string $module, ?int $sellerId): array
    {
        $row = DB::table('products')
            ->when($module !== null, fn ($query) => $query->where('business_module', $module))
            ->when($sellerId !== null, fn ($query) => $query->where('added_by', ProductService::ADDED_BY_SELLER)->where('user_id', $sellerId))
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(added_by = 'admin') AS inhouse")
            ->selectRaw("SUM(added_by = 'seller') AS vendor")
            ->selectRaw('SUM(request_status = 0) AS pending')
            ->selectRaw('SUM(status = 1 AND request_status = 1) AS active')
            ->selectRaw('SUM(status = 0 AND request_status = 1) AS inactive')
            ->selectRaw('SUM(request_status = 2) AS denied')
            ->selectRaw("SUM(product_type = 'physical') AS physical")
            ->selectRaw("SUM(product_type <> 'physical') AS digital")
            ->selectRaw("SUM(status = 1 AND request_status = 1 AND product_type = 'physical' AND current_stock <= 0) AS out_of_stock")
            ->first();

        return array_map(fn (mixed $value): int => (int) $value, (array) $row);
    }
}
