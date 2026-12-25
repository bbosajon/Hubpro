<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\CouponService;
use App\Services\New\ProductRetailService;
use App\Services\New\ReviewService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

use function Illuminate\Support\defer;

class ProductSectionCacheTest extends TestCase
{
    use DatabaseTransactions;

    private const SECTION_LIMIT = 3;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetAll();
    }

    public function test_cached_latest_section_shows_query_builder_stock_write_without_invalidation(): void
    {
        $product = $this->createProduct();
        $service = $this->productService();

        $first = $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT);
        $this->assertSame(10, (int) $this->findInSection($first, $product->id)->current_stock);

        $productsVersionBefore = $this->groupVersion(CacheGroup::PRODUCTS);

        DB::table('products')->where('id', $product->id)->update(['current_stock' => 0]);

        $second = $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT);

        $this->assertSame($productsVersionBefore, $this->groupVersion(CacheGroup::PRODUCTS));
        $this->assertSame(0, (int) $this->findInSection($second, $product->id)->current_stock);
    }

    public function test_cached_section_runs_only_the_hydration_queries_one_fewer_than_the_live_section(): void
    {
        $this->createProduct();
        $service = $this->productService();

        $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT);

        $liveQueries = $this->countQueries(fn () => $service->getSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT));
        $cachedQueries = $this->countQueries(fn () => $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT));

        $this->assertSame(12, $liveQueries);
        $this->assertSame(11, $cachedQueries);
    }

    public function test_inactive_product_drops_out_of_the_cached_section_after_product_save(): void
    {
        $this->createProducts(count: self::SECTION_LIMIT);
        $product = $this->createProduct();
        $service = $this->productService();

        $before = $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT);
        $this->assertNotNull($this->findInSection($before, $product->id));

        $product->update(['status' => 0]);

        $servedRightAfterWrite = $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT);

        $this->assertNull($this->findInSection($servedRightAfterWrite, $product->id), 'Hydration must drop an inactive product even from the last good ids.');

        defer()->invoke();

        $after = $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT);

        $this->assertNull($this->findInSection($after, $product->id));
        $this->assertSame($before->total() - 1, $after->total());
        $this->assertCount(self::SECTION_LIMIT, $after->items());
    }

    public function test_page_two_of_a_cached_section_builds_next_page_url_for_the_current_request(): void
    {
        $this->createProducts(count: self::SECTION_LIMIT * 2 + 1);
        $service = $this->productService();

        $this->useRequestUrl('http://localhost/api/v6/products/latest');
        $warmed = $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT, page: 2);

        $this->useRequestUrl('http://localhost/api/v6/products/new-path');
        $cached = $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT, page: 2);

        $this->assertSame('http://localhost/api/v6/products/latest?page=3', $warmed->nextPageUrl());
        $this->assertSame('http://localhost/api/v6/products/new-path?page=3', $cached->nextPageUrl());
        $this->assertSame(2, $cached->currentPage());
        $this->assertSame($warmed->total(), $cached->total());
        $this->assertSame(
            collect($warmed->items())->pluck('id')->all(),
            collect($cached->items())->pluck('id')->all(),
        );
    }

    public function test_just_for_you_samples_from_a_cached_candidate_pool(): void
    {
        $this->createProducts(count: self::SECTION_LIMIT);
        $service = $this->productService();

        $first = $service->getCachedSectionList(section: ProductRetailService::SECTION_JUST_FOR_YOU, dataLimit: self::SECTION_LIMIT);
        $queries = $this->countQueries(fn () => $service->getCachedSectionList(section: ProductRetailService::SECTION_JUST_FOR_YOU, dataLimit: self::SECTION_LIMIT));
        $live = $service->getSectionList(section: ProductRetailService::SECTION_JUST_FOR_YOU, dataLimit: self::SECTION_LIMIT);

        $this->assertSame($live->total(), $first->total());
        $this->assertCount(min(self::SECTION_LIMIT, $live->total()), $first->items());
        $this->assertSame(4, $queries);
    }

    public function test_seller_rating_breakdown_is_served_from_the_products_group_until_it_clears(): void
    {
        $reviewService = app(ReviewService::class);
        $productIds = Product::query()->where('added_by', 'admin')->limit(20)->pluck('id')->all();

        $first = $reviewService->getCachedSellerRatingBreakdown(sellerId: null, productIds: $productIds);
        $cachedQueries = $this->countQueries(fn () => $reviewService->getCachedSellerRatingBreakdown(sellerId: null, productIds: $productIds));

        $this->assertSame(0, $cachedQueries);
        $this->assertSame($reviewService->getRatingBreakdownForProducts(productIds: $productIds), $first);

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $rebuiltQueries = $this->countQueries(function () use ($reviewService, $productIds): void {
            $reviewService->getCachedSellerRatingBreakdown(sellerId: null, productIds: $productIds);
            defer()->invoke();
        });

        $this->assertSame(1, $rebuiltQueries);
    }

    public function test_seller_rating_breakdown_does_not_collide_across_different_product_id_sets(): void
    {
        $reviewService = app(ReviewService::class);
        $allIds = Product::query()->where('added_by', 'admin')->limit(20)->pluck('id')->all();
        $firstHalf = array_slice($allIds, 0, 10);
        $secondHalf = array_slice($allIds, 10, 10);

        $reviewService->getCachedSellerRatingBreakdown(sellerId: null, productIds: $firstHalf);

        $secondHalfBreakdown = $reviewService->getCachedSellerRatingBreakdown(sellerId: null, productIds: $secondHalf);

        $this->assertSame(
            $reviewService->getRatingBreakdownForProducts(productIds: $secondHalf),
            $secondHalfBreakdown,
            'Two different product id sets for the same seller must not share a cache entry.',
        );
    }

    public function test_seller_rating_breakdown_does_not_collide_across_different_product_id_subqueries(): void
    {
        $reviewService = app(ReviewService::class);
        $allIds = Product::query()->where('added_by', 'admin')->limit(20)->pluck('id')->all();
        $firstHalf = Product::query()->whereIn('id', array_slice($allIds, 0, 10))->select('id');
        $secondHalf = Product::query()->whereIn('id', array_slice($allIds, 10, 10))->select('id');

        $reviewService->getCachedSellerRatingBreakdown(sellerId: null, productIds: $firstHalf);

        $this->assertSame(
            $reviewService->getRatingBreakdownForProducts(productIds: array_slice($allIds, 10, 10)),
            $reviewService->getCachedSellerRatingBreakdown(sellerId: null, productIds: $secondHalf),
        );
    }

    public function test_section_ids_rebuild_when_products_catalog_or_shops_rotate(): void
    {
        $this->createProduct();
        $service = $this->productService();
        $readSection = fn () => $service->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::SECTION_LIMIT);

        $readSection();
        $warmQueries = $this->countQueries($readSection);

        foreach ([CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS] as $group) {
            AppCache::forgetGroup($group);

            $this->assertGreaterThan($warmQueries, $this->countQueries(function () use ($readSection): void {
                $readSection();
                defer()->invoke();
            }), "Rotating {$group} must rebuild the section ids.");
            $this->assertSame($warmQueries, $this->countQueries($readSection));
        }
    }

    public function test_price_bounds_and_discounted_candidates_are_built_once_until_their_groups_rotate(): void
    {
        $service = $this->productService();

        $service->getCachedPriceBounds();
        $this->assertSame(0, $this->countQueries(fn () => $service->getCachedPriceBounds()));

        $service->getCachedRandomDiscountedProduct();
        $warmCandidateQueries = $this->countQueries(fn () => $service->getCachedRandomDiscountedProduct());

        AppCache::forgetGroup(CacheGroup::PROMOTIONS);

        $this->assertSame(0, $this->countQueries(fn () => $service->getCachedPriceBounds()));
        $this->assertSame($warmCandidateQueries + 1, $this->countQueries(function () use ($service): void {
            $service->getCachedRandomDiscountedProduct();
            defer()->invoke();
        }));

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->assertSame(2, $this->countQueries(fn () => $service->getCachedPriceBounds()));
    }

    public function test_featured_deal_list_is_cached_per_locale_until_promotions_rotate(): void
    {
        $service = $this->productService();

        $service->getCachedFeaturedDealList(locale: 'en');
        $warmQueries = $this->countQueries(fn () => $service->getCachedFeaturedDealList(locale: 'en'));

        $this->assertSame(0, $warmQueries);
        $this->assertGreaterThan(0, $this->countQueries(fn () => $service->getCachedFeaturedDealList(locale: 'ar')));

        AppCache::forgetGroup(CacheGroup::PROMOTIONS);

        $this->assertGreaterThan(0, $this->countQueries(fn () => $service->getCachedFeaturedDealList(locale: 'en')));
    }

    public function test_panel_badge_counts_are_cached_per_seller_until_the_panel_group_rotates(): void
    {
        $service = $this->productService();

        $service->getCachedPanelBadgeCounts();
        $this->assertSame(0, $this->countQueries(fn () => $service->getCachedPanelBadgeCounts()));
        $this->assertGreaterThan(0, $this->countQueries(fn () => $service->getCachedPanelBadgeCounts(sellerId: 1)));

        AppCache::forgetGroup(CacheGroup::PANEL);

        $this->assertGreaterThan(0, $this->countQueries(fn () => $service->getCachedPanelBadgeCounts()));
    }

    public function test_coupon_random_pool_ids_are_cached_until_promotions_rotate(): void
    {
        $couponService = app(CouponService::class);
        $readPool = fn () => $couponService->getList(dataLimit: 'all', filters: [CouponService::FILTER_RUNNING => true], sortBy: CouponService::SORT_RANDOM);

        $readPool();
        $warmQueries = $this->countQueries($readPool);

        AppCache::forgetGroup(CacheGroup::PROMOTIONS);

        $this->assertSame($warmQueries + 1, $this->countQueries($readPool));
    }

    private function productService(): ProductRetailService
    {
        return app(ProductRetailService::class);
    }

    private function createProducts(int $count): void
    {
        foreach (range(1, $count) as $ignored) {
            $this->createProduct();
        }
    }

    private function createProduct(): Product
    {
        return Product::create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'shop_id' => 1,
            'name' => 'Section cache '.Str::random(8),
            'slug' => 'section-cache-'.Str::lower(Str::random(12)),
            'category_id' => 1,
            'unit' => 'pc',
            'product_type' => 'physical',
            'unit_price' => 10,
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
        ]);
    }

    private function findInSection(iterable $products, int $productId): ?Product
    {
        foreach ($products as $product) {
            if ((int) $product->id === $productId) {
                return $product;
            }
        }

        return null;
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $count = count(DB::getQueryLog());

        DB::disableQueryLog();

        return $count;
    }

    private function groupVersion(string $group): mixed
    {
        return Cache::get('6v:ver:'.$group);
    }

    private function useRequestUrl(string $url): void
    {
        $this->app->instance('request', Request::create($url));
    }
}
