<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Events\ProductFacetsChangedEvent;
use App\Models\Product;
use App\Models\Review;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\CategoryService;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\TestCase;

#[Group('serial')]
class ShopFigureFacetCountTest extends TestCase
{
    use DatabaseTransactions;
    use ResolvesShopFigures;

    private int $categoryId;

    private int $sellerId;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi'] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->categoryId = DB::table('categories')->insertGetId([
            'name' => 'Shop figure category '.uniqid(),
            'slug' => 'shop-figure-category-'.uniqid(),
            'icon' => 'def.png',
            'parent_id' => 0,
            'position' => CategoryService::POSITION_CATEGORY,
            'priority' => 0,
            'home_status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->sellerId = DB::table('sellers')->insertGetId([
            'f_name' => 'Shop figure',
            'l_name' => 'Vendor',
            'email' => 'shop-figure-'.uniqid().'@example.test',
            'password' => 'secret',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        AppCache::forgetAll();

        parent::tearDown();
    }

    public function test_a_review_write_recounts_the_review_figures_of_its_category(): void
    {
        $product = $this->createProduct();

        $review = $this->createReview(product: $product, rating: 5);
        $this->createReview(product: $product, rating: 2);

        $this->assertSame(['review_count' => 2, 'rating_sum' => 7, 'positive_review_count' => 1], $this->categoryReviewFigures());

        $review->update(['rating' => 3]);
        $this->assertSame(['review_count' => 2, 'rating_sum' => 5, 'positive_review_count' => 0], $this->categoryReviewFigures());

        $review->update(['status' => 0]);
        $this->assertSame(['review_count' => 1, 'rating_sum' => 2, 'positive_review_count' => 0], $this->categoryReviewFigures());

        $review->update(['status' => 1]);
        $review->delete();
        $this->assertSame(['review_count' => 1, 'rating_sum' => 2, 'positive_review_count' => 0], $this->categoryReviewFigures());
        $this->assertSame(0, app(ProductCategoryFacetCountService::class)->rebuild());
    }

    public function test_a_review_moved_to_another_product_recounts_both_categories(): void
    {
        $product = $this->createProduct();
        $otherCategoryProduct = $this->createProduct(attributes: ['category_id' => $this->insertOtherCategory()]);
        $review = $this->createReview(product: $product, rating: 4);

        $review->update(['product_id' => $otherCategoryProduct->id]);

        $this->assertSame(['review_count' => 0, 'rating_sum' => 0, 'positive_review_count' => 0], $this->categoryReviewFigures());
        $this->assertSame(0, app(ProductCategoryFacetCountService::class)->rebuild());
    }

    public function test_a_review_edit_that_leaves_the_figures_alone_skips_the_recount(): void
    {
        $review = $this->createReview(product: $this->createProduct(), rating: 5);
        Event::fake([ProductFacetsChangedEvent::class]);

        $review->update(['comment' => 'Edited comment']);

        Event::assertNotDispatched(ProductFacetsChangedEvent::class);
    }

    public function test_shop_figures_match_a_live_count_for_the_in_house_shop_and_a_vendor_shop(): void
    {
        $vendorProduct = $this->createProduct(attributes: ['added_by' => 'seller', 'user_id' => $this->sellerId]);
        $this->createProduct(attributes: ['added_by' => 'seller', 'user_id' => $this->sellerId, 'status' => 0]);
        $this->createReview(product: $vendorProduct, rating: 5);
        $this->createReview(product: $vendorProduct, rating: 1);
        $this->createReview(product: $vendorProduct, rating: 4, status: 0);
        $inHouseProduct = $this->createProduct();
        $this->createReview(product: $inHouseProduct, rating: 4);

        $vendorShop = Shop::create([
            'seller_id' => $this->sellerId,
            'author_type' => 'vendor',
            'name' => 'Shop figure vendor '.$this->sellerId,
            'slug' => 'shop-figure-vendor-'.$this->sellerId,
            'address' => 'Shop figure street',
            'contact' => '01700000000',
        ]);

        foreach ([getInHouseShopConfig(), $vendorShop] as $shop) {
            $figures = app(ShopService::class)->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount());

            $this->assertSame($this->liveFigures(shop: $shop), array_diff_key($figures, ['orders_count' => true]));
        }

        $vendorFigures = app(ProductRetailService::class)->getActiveOwnerFigures(sellerId: $this->sellerId);
        $this->assertSame(['product_count' => 1, 'review_count' => 2, 'rating_sum' => 6, 'positive_review_count' => 1], $vendorFigures);
    }

    public function test_owner_figures_group_the_summary_rows_in_one_read_without_a_derived_table(): void
    {
        $this->createProduct(attributes: ['added_by' => 'seller', 'user_id' => $this->sellerId]);
        AppCache::forgetAll();
        RequestMemo::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(ProductRetailService::class)->getActiveOwnerFigures(sellerId: $this->sellerId);

        $ownerQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'owner_key'));
        DB::disableQueryLog();

        $this->assertCount(1, $ownerQueries);
        $this->assertStringContainsString('from `'.ProductCategoryFacetCountService::TABLE.'` as `products`', $ownerQueries->first());
        $this->assertStringNotContainsString('from (select', $ownerQueries->first());
    }

    public function test_owner_figures_fall_back_to_the_products_table_when_the_summary_is_empty(): void
    {
        $product = $this->createProduct(attributes: ['added_by' => 'seller', 'user_id' => $this->sellerId]);
        $this->createReview(product: $product, rating: 5);
        $fromSummary = app(ProductRetailService::class)->getActiveOwnerFigures(sellerId: $this->sellerId);

        DB::table(ProductCategoryFacetCountService::TABLE)->delete();
        AppCache::forgetAll();

        $this->assertSame($fromSummary, app(ProductRetailService::class)->getActiveOwnerFigures(sellerId: $this->sellerId));
        $this->assertSame(['product_count' => 1, 'review_count' => 1, 'rating_sum' => 5, 'positive_review_count' => 1], $fromSummary);
    }

    /** @return array<string, int|float|null> */
    private function liveFigures(Model $shop): array
    {
        $products = Product::query()
            ->active()
            ->businessModule(BusinessModule::RETAIL)
            ->when(
                $shop->author_type === ShopService::AUTHOR_TYPE_ADMIN,
                fn ($query) => $query->where('added_by', 'admin'),
                fn ($query) => $query->where('added_by', 'seller')->where('user_id', $shop->seller_id),
            );
        $reviews = DB::table('reviews')
            ->where('status', 1)
            ->whereIn('product_id', (clone $products)->select('id'))
            ->selectRaw('COUNT(*) AS rating_count, COALESCE(SUM(rating), 0) AS total_rating, COUNT(CASE WHEN rating >= 4 THEN 1 END) AS positive_count')
            ->first();
        $ratingCount = (int) $reviews->rating_count;
        $totalRating = (int) $reviews->total_rating;

        return [
            'products_count' => $products->count(),
            'rating_count' => $ratingCount,
            'total_rating' => $totalRating,
            'average_rating' => $ratingCount === 0 ? null : $totalRating / $ratingCount,
            'positive_percentage' => $ratingCount === 0 ? 0 : ((int) $reviews->positive_count * 100) / $ratingCount,
        ];
    }

    /** @return array<string, int> */
    private function categoryReviewFigures(): array
    {
        $row = DB::table(ProductCategoryFacetCountService::TABLE)
            ->where(['category_column' => 'category_id', 'category_id' => $this->categoryId])
            ->selectRaw('COALESCE(SUM(review_count), 0) AS review_count, COALESCE(SUM(rating_sum), 0) AS rating_sum, COALESCE(SUM(positive_review_count), 0) AS positive_review_count')
            ->first();

        return array_map(intval(...), (array) $row);
    }

    private function createReview(Product $product, int $rating, int $status = 1): Review
    {
        return Review::query()->forceCreate([
            'product_id' => $product->id,
            'customer_id' => 1,
            'comment' => 'Shop figure review',
            'rating' => $rating,
            'status' => $status,
        ]);
    }

    private function insertOtherCategory(): int
    {
        return DB::table('categories')->insertGetId([
            'name' => 'Shop figure other category '.uniqid(),
            'slug' => 'shop-figure-other-category-'.uniqid(),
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

    private function createProduct(array $attributes = []): Product
    {
        return Product::query()->forceCreate([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Shop figure product '.uniqid(),
            'slug' => 'shop-figure-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => $this->categoryId,
            'brand_id' => null,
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
            ...$attributes,
        ]);
    }
}
