<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Http\Controllers\Web\v6\HomeController;
use App\Models\Product;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\TestCase;

#[Group('serial')]
class HomeSectionScaleTest extends TestCase
{
    use DatabaseTransactions;
    use ResolvesShopFigures;

    private const RANDOM_SAMPLE_QUERY_MARKER = '@laravel_row';

    private const LAST_ID_QUERY_MARKER = 'order by `products`.`id` desc limit 1';

    private const PIVOT_QUERY_MARKER = '`products`.`id` < ?';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_review_summary_cards_show_the_rating_and_count_of_the_loaded_review_rows(): void
    {
        $categoryId = $this->insertCategory();
        $ratedId = $this->insertProduct(categoryId: $categoryId);
        $unratedId = $this->insertProduct(categoryId: $categoryId);
        $this->insertReviews(productId: $ratedId, ratings: [5, 4, 4, 3, 5, 1, 5, 2, 4]);
        $this->insertReviews(productId: $ratedId, ratings: [1, 1], attributes: ['status' => 0]);
        $this->insertReviews(productId: $ratedId, ratings: [1], attributes: ['delivery_man_id' => 1]);

        $service = app(ProductRetailService::class);
        $withRows = $service->hydrateProducts(ids: [$ratedId, $unratedId], relations: [])->keyBy('id');
        $summarised = $this->countQueries(
            fn () => $service->hydrateProducts(ids: [$ratedId, $unratedId], relations: [], withReviewRows: false),
            marker: 'from `reviews` where `reviews`.`product_id` in',
        );

        $this->assertSame(0, $summarised['count'], 'A summarised card must not load review rows.');

        foreach ($summarised['result']->keyBy('id') as $id => $product) {
            $this->assertFalse($product->relationLoaded('reviews'));
            $this->assertSame($withRows[$id]->overall_rating, $product->overall_rating);
            $this->assertSame($withRows[$id]->total_reviews, $product->total_reviews);
        }

        $this->assertSame(['3.67', 9], $summarised['result']->firstWhere('id', $ratedId)->overall_rating);
        $this->assertSame([0, 0], $summarised['result']->firstWhere('id', $unratedId)->overall_rating);
    }

    public function test_home_priority_sections_use_the_review_summary_and_keep_the_same_products(): void
    {
        $service = app(ProductRetailService::class);
        $read = fn (bool $withReviewRows) => $service->getCachedPrioritySectionList(
            section: ProductRetailService::SECTION_TOP_RATED,
            dataLimit: HomeController::RATED_LIMIT,
            relations: ['seller.shop'],
            withReviewRows: $withReviewRows,
        );

        $withRows = $read(true);
        $summarised = $read(false);

        $this->assertSame($withRows->pluck('id')->all(), $summarised->pluck('id')->all());
        $this->assertSame(
            $withRows->map(fn (Model $product): array => [$product->overall_rating, $product->total_reviews])->all(),
            $summarised->map(fn (Model $product): array => [$product->overall_rating, $product->total_reviews])->all(),
        );
    }

    public function test_a_warm_top_vendor_rail_draws_its_product_samples_from_the_cached_pool(): void
    {
        $shopService = app(ShopService::class);
        $read = fn () => $shopService->getCachedTopVendorRail(
            limit: HomeController::TOP_VENDOR_LIMIT,
            productSample: HomeController::VENDOR_PRODUCT_SAMPLE,
            sellerOrderCounts: $this->sellerOrderCounts(),
        );

        $read();
        $warm = $this->countQueries($read, marker: self::RANDOM_SAMPLE_QUERY_MARKER);

        $this->assertSame(0, $warm['count'], 'A warm rail must not sort every vendor product at random.');
        $this->requireFixture($warm['result']->isNotEmpty(), 'no ranked vendor shop in the test database');

        foreach ($warm['result'] as $shop) {
            $this->assertLessThanOrEqual(HomeController::VENDOR_PRODUCT_SAMPLE, $shop->products->count());
            $this->assertSame($shop->products->pluck('id')->unique()->count(), $shop->products->count());

            foreach ($shop->products as $product) {
                $this->assertInstanceOf(Product::class, $product);
                $this->assertSame((int) $shop->seller_id, (int) $product->user_id);
                $this->assertSame('seller', $product->added_by);
                $this->assertSame(BusinessModule::RETAIL, $product->business_module);
                $this->assertSame(1, (int) $product->status);
            }
        }
    }

    public function test_random_active_ids_read_the_id_bounds_once_until_a_product_is_written(): void
    {
        $service = app(ProductRetailService::class);

        $service->getRandomActiveIds(limit: 3);
        $warm = $this->countQueries(fn () => $service->getRandomActiveIds(limit: 3), marker: self::LAST_ID_QUERY_MARKER);

        $this->assertSame(0, $warm['count']);
        $this->requireFixture($warm['result'] !== [], 'no active retail product in the test database');

        $this->insertProduct(categoryId: $this->insertCategory());
        CacheGroupObserver::forgetGroupsOf(model: Product::class);

        $rebuilt = $this->countQueries(fn () => $service->getRandomActiveIds(limit: 3), marker: self::LAST_ID_QUERY_MARKER);

        $this->assertSame(1, $rebuilt['count'], 'The first draw after a product write must read the bounds again.');
    }

    /** @return array{count: int, result: mixed} */
    private function countQueries(Closure $read, string $marker): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $read();
        $count = collect(DB::getQueryLog())->filter(fn (array $entry): bool => str_contains($entry['query'], $marker) && ! str_contains($entry['query'], self::PIVOT_QUERY_MARKER))->count();
        DB::disableQueryLog();

        return ['count' => $count, 'result' => $result];
    }

    private function requireFixture(bool $isPresent, string $missing): void
    {
        if (! $isPresent) {
            $this->markTestSkipped('Fixture missing: '.$missing);
        }
    }

    private function insertReviews(int $productId, array $ratings, array $attributes = []): void
    {
        foreach ($ratings as $rating) {
            DB::table('reviews')->insert([
                'product_id' => $productId,
                'customer_id' => 1,
                'rating' => $rating,
                'status' => 1,
                'is_saved' => 0,
                'created_at' => now(),
                'updated_at' => now(),
                ...$attributes,
            ]);
        }
    }

    private function insertCategory(): int
    {
        return DB::table('categories')->insertGetId([
            'name' => 'Home scale category '.uniqid(),
            'slug' => 'home-scale-category-'.uniqid(),
            'icon' => 'def.png',
            'parent_id' => 0,
            'position' => CategoryService::POSITION_CATEGORY,
            'priority' => 0,
            'home_status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(int $categoryId): int
    {
        $id = DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Home scale product '.uniqid(),
            'slug' => 'home-scale-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([['id' => (string) $categoryId, 'position' => 1]]),
            'category_id' => $categoryId,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_retail')->insert(['product_id' => $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
