<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Review;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class StoredRatingAggregateTest extends TestCase
{
    use DatabaseTransactions;

    private const DELIVERY_MAN_ID = 987654;

    private int $brandId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['product.sort_source' => 'denormalized']);

        $this->brandId = DB::table('brands')->insertGetId([
            'name' => 'Stored rating brand '.uniqid(),
            'image' => 'def.png',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_a_delivery_man_review_does_not_change_the_stored_product_rating(): void
    {
        $productId = $this->insertProduct('delivery-man');

        $this->createReview(productId: $productId, rating: 4);
        $this->createReview(productId: $productId, rating: 2);

        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);

        $deliveryManReview = $this->createReview(productId: $productId, rating: 1, deliveryManId: self::DELIVERY_MAN_ID);

        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);

        $deliveryManReview->update(['rating' => 5]);
        $deliveryManReview->delete();

        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    public function test_an_inactive_review_does_not_count_and_activating_it_does(): void
    {
        $productId = $this->insertProduct('inactive');

        $this->createReview(productId: $productId, rating: 5);
        $hiddenReview = $this->createReview(productId: $productId, rating: 1, status: 0);

        $this->assertStoredRating(productId: $productId, average: 5.0, count: 1);

        $hiddenReview->update(['status' => 1]);

        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    public function test_moving_a_review_to_another_product_refreshes_both_products(): void
    {
        $fromProductId = $this->insertProduct('move-from');
        $toProductId = $this->insertProduct('move-to');

        $review = $this->createReview(productId: $fromProductId, rating: 4);

        $review->update(['product_id' => $toProductId]);

        $this->assertStoredRating(productId: $fromProductId, average: 0.0, count: 0);
        $this->assertStoredRating(productId: $toProductId, average: 4.0, count: 1);

        $review->delete();

        $this->assertStoredRating(productId: $toProductId, average: 0.0, count: 0);
    }

    public function test_backfill_and_reconcile_store_exactly_the_storefront_rating(): void
    {
        $productIds = $this->seedMixedReviewProducts();

        foreach (['products:backfill-aggregates', 'products:reconcile-aggregates'] as $command) {
            DB::table('products')->whereIn('id', $productIds)->update(['rating_avg' => 9.99, 'rating_count' => 999]);

            $this->artisan($command, $command === 'products:backfill-aggregates' ? ['--fresh' => true] : [])->assertSuccessful();

            foreach ($productIds as $productId) {
                $storefront = $this->storefrontRating($productId);

                $this->assertStoredRating(productId: $productId, average: $storefront['average'], count: $storefront['count']);
            }
        }
    }

    public function test_stored_ratings_give_the_same_storefront_counts_and_filters_as_the_computed_rule(): void
    {
        $this->seedMixedReviewProducts();

        $filters = ['brand_ids' => [$this->brandId]];
        $service = app(ProductRetailService::class);

        config(['product.sort_source' => 'computed']);
        $computedCounts = $service->getStorefrontRatingCounts(filters: $filters);
        $computedFloors = $this->listedIds($service, [...$filters, ProductRetailService::FILTER_RATING => [4, 5]]);
        $computedBand = $this->listedIds($service, [...$filters, ProductRetailService::FILTER_RATING_BAND => 4]);

        config(['product.sort_source' => 'denormalized']);
        $storedCounts = $service->getStorefrontRatingCounts(filters: $filters);

        $this->assertSame(['rating_1' => 1, 'rating_2' => 0, 'rating_3' => 0, 'rating_4' => 2, 'rating_5' => 1], $computedCounts);
        $this->assertSame($computedCounts, $storedCounts);
        $this->assertSame($computedFloors, $this->listedIds($service, [...$filters, ProductRetailService::FILTER_RATING => [4, 5]]));
        $this->assertSame($computedBand, $this->listedIds($service, [...$filters, ProductRetailService::FILTER_RATING_BAND => 4]));
        $this->assertCount(3, $computedFloors);
        $this->assertCount(2, $computedBand);
    }

    public function test_shop_rating_facets_follow_the_storefront_rule_under_both_sources(): void
    {
        $productIds = $this->seedMixedReviewProducts();
        $service = app(ProductRetailService::class);
        $expected = ['rating_1' => 1, 'rating_2' => 0, 'rating_3' => 0, 'rating_4' => 2, 'rating_5' => 1];

        foreach (['computed', 'denormalized'] as $source) {
            config(['product.sort_source' => $source]);

            $facets = $service->getShopFacets(sellerId: null, addedBy: ProductRetailService::ADDED_BY_ADMIN, clearanceProductIds: $productIds);

            $this->assertSame($expected, $facets['rating_counts'], "{$source} shop rating facets");
        }
    }

    public function test_unfiltered_rating_counts_are_cached_and_a_new_review_invalidates_them(): void
    {
        $productId = $this->seedMixedReviewProducts()[0];
        $filters = ['brand_ids' => [$this->brandId]];
        $service = app(ProductRetailService::class);

        $first = $service->getStorefrontRatingCounts(filters: $filters);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertSame($first, $service->getStorefrontRatingCounts(filters: $filters));
        $this->assertSame([], array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql): bool => str_contains($sql, 'rating_average'),
        ));

        DB::disableQueryLog();

        $this->createReview(productId: $productId, rating: 1);
        $this->createReview(productId: $productId, rating: 1);
        $this->createReview(productId: $productId, rating: 1);

        $this->assertNotSame($first, $service->getStorefrontRatingCounts(filters: $filters), 'The first read after a review must show it.');
    }

    private function seedMixedReviewProducts(): array
    {
        $fixtures = [
            'five' => [['rating' => 5], ['rating' => 1, 'delivery_man_id' => self::DELIVERY_MAN_ID]],
            'nearly-five' => [...array_fill(0, 249, ['rating' => 5]), ['rating' => 4]],
            'four' => [['rating' => 4], ['rating' => 5], ['rating' => 3], ['rating' => 1, 'status' => 0]],
            'low' => [['rating' => 1], ['rating' => 5, 'delivery_man_id' => self::DELIVERY_MAN_ID]],
            'delivery-only' => [['rating' => 5, 'delivery_man_id' => self::DELIVERY_MAN_ID]],
            'none' => [],
        ];

        $productIds = [];

        foreach ($fixtures as $label => $reviews) {
            $productId = $this->insertProduct($label);
            $productIds[] = $productId;

            foreach ($reviews as $review) {
                $this->createReview(
                    productId: $productId,
                    rating: $review['rating'],
                    deliveryManId: $review['delivery_man_id'] ?? null,
                    status: $review['status'] ?? 1,
                );
            }
        }

        return $productIds;
    }

    private function listedIds(ProductRetailService $service, array $filters): array
    {
        return $service->getStorefrontList(filters: $filters, sortBy: ProductRetailService::SORT_NAME_A_TO_Z, dataLimit: 50)
            ->getCollection()
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function insertProduct(string $label): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Stored rating '.$label,
            'slug' => 'stored-rating-'.$label.'-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'brand_id' => $this->brandId,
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
    }

    private function createReview(int $productId, int $rating, ?int $deliveryManId = null, int $status = 1): Review
    {
        return Review::query()->create([
            'product_id' => $productId,
            'customer_id' => 0,
            'delivery_man_id' => $deliveryManId,
            'comment' => 'Stored rating review',
            'rating' => $rating,
            'status' => $status,
        ]);
    }

    private function storefrontRating(int $productId): array
    {
        $row = DB::table('reviews')
            ->where('product_id', $productId)
            ->whereNull('delivery_man_id')
            ->where('status', 1)
            ->selectRaw('AVG(rating) as average, COUNT(*) as total')
            ->first();

        return ['average' => floor((float) $row->average * 100) / 100, 'count' => (int) $row->total];
    }

    private function assertStoredRating(int $productId, float $average, int $count): void
    {
        $stored = DB::table('products')->where('id', $productId)->first(['rating_avg', 'rating_count']);

        $this->assertSame($average, round((float) $stored->rating_avg, 2), "rating_avg of product {$productId}");
        $this->assertSame($count, (int) $stored->rating_count, "rating_count of product {$productId}");
    }
}
