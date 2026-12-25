<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Models\Review;
use App\Services\New\ProductRetailService;
use App\Services\New\WishlistService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class HydratedProductAggregateTest extends TestCase
{
    use DatabaseTransactions;

    private const DELIVERY_MAN_ID = 987653;

    private const FIRST_CUSTOMER_ID = 987001;

    private const SECOND_CUSTOMER_ID = 987002;

    private const SUMMARY_COUNT = 'review_summary_count';

    private const SUMMARY_RATING_SUM = 'review_summary_rating_sum';

    private const PANEL_SEGMENTS_SEEING_INACTIVE_REVIEWS = ['admin', 'vendor', 'seller'];

    private const COMPARED_ATTRIBUTES = ['reviews_avg_rating', 'reviews_count', 'order_details_count', 'wish_list_count', 'order_details_sum_qty'];

    private ProductRetailService $productService;

    private WishlistService $wishlistService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productService = app(ProductRetailService::class);
        $this->wishlistService = app(WishlistService::class);
    }

    public function test_hydrated_counts_equal_the_former_subqueries_for_every_fixture_product(): void
    {
        $productIds = $this->seedFixtureProducts();

        $former = $this->getFormerAggregates(productIds: $productIds);

        foreach ([true, false] as $withReviewRows) {
            $hydrated = $this->productService->hydrateProducts(ids: $productIds, relations: [], withReviewRows: $withReviewRows)->keyBy('id');

            $this->assertSame($productIds, $hydrated->keys()->all());

            foreach ($productIds as $productId) {
                foreach (self::COMPARED_ATTRIBUTES as $attribute) {
                    $this->assertSame(
                        $former[$productId]->getAttribute($attribute),
                        $hydrated[$productId]->getAttribute($attribute),
                        "{$attribute} of product {$productId}",
                    );
                }
            }
        }

        $summary = $this->productService->hydrateProducts(ids: $productIds, relations: [], withReviewRows: false)->keyBy('id');

        foreach ($productIds as $productId) {
            $this->assertSame($former[$productId]->getAttribute('former_summary_count'), $summary[$productId]->getAttribute(self::SUMMARY_COUNT), "summary count of product {$productId}");
            $this->assertSame($former[$productId]->getAttribute('former_summary_rating_sum'), $summary[$productId]->getAttribute(self::SUMMARY_RATING_SUM), "summary sum of product {$productId}");
        }

        [$reviewedId, $emptyId, $hiddenOnlyId] = $productIds;

        $this->assertSame([2, 8, 3, 2, 5, 2], $this->figuresOf(product: $summary[$reviewedId]));
        $this->assertSame([0, null, 0, 0, null, 0], $this->figuresOf(product: $summary[$emptyId]));
        $this->assertSame([0, null, 0, 0, null, 1], $this->figuresOf(product: $summary[$hiddenOnlyId]));
    }

    public function test_the_wishlist_count_follows_adds_and_removes_through_the_listener(): void
    {
        [$reviewedId, $emptyId] = $this->seedFixtureProducts();

        $this->assertSame(0, $this->hydratedWishlistCount(productId: $emptyId));

        $this->wishlistService->create(data: ['customer_id' => self::FIRST_CUSTOMER_ID, 'product_id' => $emptyId]);
        $this->wishlistService->create(data: ['customer_id' => self::FIRST_CUSTOMER_ID, 'product_id' => $emptyId]);

        $this->assertSame(1, $this->hydratedWishlistCount(productId: $emptyId));
        $this->assertSame($this->getFormerAggregates(productIds: [$emptyId])[$emptyId]->wish_list_count, $this->hydratedWishlistCount(productId: $emptyId));

        $this->assertTrue($this->wishlistService->toggleForCustomer(customerId: self::SECOND_CUSTOMER_ID, productId: $emptyId));
        $this->assertSame(2, $this->hydratedWishlistCount(productId: $emptyId));

        $this->assertFalse($this->wishlistService->toggleForCustomer(customerId: self::SECOND_CUSTOMER_ID, productId: $emptyId));
        $this->assertSame(1, $this->hydratedWishlistCount(productId: $emptyId));

        $wishlistId = (int) $this->wishlistService->findBy(params: ['customer_id' => self::FIRST_CUSTOMER_ID, 'product_id' => $emptyId])->id;
        $this->wishlistService->delete(id: $wishlistId);
        $this->assertSame(0, $this->hydratedWishlistCount(productId: $emptyId));

        $this->assertSame(2, $this->hydratedWishlistCount(productId: $reviewedId));
        $this->wishlistService->deleteBy(params: ['product_id' => $reviewedId]);
        $this->assertSame(0, $this->hydratedWishlistCount(productId: $reviewedId));
        $this->assertSame($this->getFormerAggregates(productIds: [$reviewedId])[$reviewedId]->wish_list_count, $this->hydratedWishlistCount(productId: $reviewedId));
    }

    public function test_the_review_summary_applies_the_status_condition_once(): void
    {
        $productIds = $this->seedFixtureProducts();

        $sql = Product::query()->withReviewSummary()->toSql();

        foreach ([self::SUMMARY_COUNT, self::SUMMARY_RATING_SUM] as $alias) {
            $this->assertSame(1, preg_match('/\(select (?:count\(\*\)|sum\(`reviews`\.`rating`\)) from `reviews` where ((?:(?!\) as `).)*)\) as `'.$alias.'`/', $sql, $matches), "{$alias} subquery");
            $this->assertSame(1, substr_count($matches[1], '`status` = ?'), "{$alias} status condition");
            $this->assertStringContainsString('`delivery_man_id` is null', $matches[1]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->productService->hydrateProducts(ids: $productIds, relations: []);

        $reviewRowQueries = array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $query): bool => str_starts_with($query, 'select * from `reviews` where `reviews`.`product_id` in'),
        ));

        DB::disableQueryLog();

        $this->assertCount(1, $reviewRowQueries);
        $this->assertSame(1, substr_count($reviewRowQueries[0], '`status` = ?'));
    }

    public function test_panels_still_count_inactive_reviews_and_other_paths_count_only_active_ones(): void
    {
        [$reviewedId] = $this->seedFixtureProducts();

        $expectations = [
            '/admin/products/list' => [3, 9],
            '/vendor/products/list' => [3, 9],
            '/seller/products' => [3, 9],
            '/' => [2, 8],
            '/vendor-panel/products' => [2, 8],
            '/api/v3/seller/products' => [2, 8],
            '/api/v6/customer/products' => [2, 8],
        ];

        foreach ($expectations as $path => [$count, $ratingSum]) {
            $this->app->instance('request', Request::create($path));

            $product = $this->productService->hydrateProducts(ids: [$reviewedId], relations: [], withReviewRows: false)->first();
            $former = $this->getFormerAggregates(productIds: [$reviewedId])[$reviewedId];

            $this->assertSame($count, $product->getAttribute(self::SUMMARY_COUNT), "summary count on {$path}");
            $this->assertSame($ratingSum, (int) $product->getAttribute(self::SUMMARY_RATING_SUM), "summary sum on {$path}");
            $this->assertSame($former->getAttribute('former_summary_count'), $product->getAttribute(self::SUMMARY_COUNT), "former summary count on {$path}");
            $this->assertSame($count, Product::query()->whereKey($reviewedId)->first()->reviews->count(), "displayed review rows on {$path}");
        }
    }

    private function seedFixtureProducts(): array
    {
        $reviewedId = $this->insertProduct(label: 'reviewed');
        $emptyId = $this->insertProduct(label: 'empty');
        $hiddenOnlyId = $this->insertProduct(label: 'hidden-only');

        $this->createReview(productId: $reviewedId, rating: 5);
        $this->createReview(productId: $reviewedId, rating: 3);
        $this->createReview(productId: $reviewedId, rating: 1, status: 0);
        $this->createReview(productId: $reviewedId, rating: 2, deliveryManId: self::DELIVERY_MAN_ID);
        $this->createReview(productId: $hiddenOnlyId, rating: 4, status: 0);

        $this->insertOrderLine(productId: $reviewedId, quantity: 2, deliveryStatus: 'delivered');
        $this->insertOrderLine(productId: $reviewedId, quantity: 3, deliveryStatus: 'pending');

        $this->wishlistService->create(data: ['customer_id' => self::FIRST_CUSTOMER_ID, 'product_id' => $reviewedId]);
        $this->wishlistService->create(data: ['customer_id' => self::SECOND_CUSTOMER_ID, 'product_id' => $reviewedId]);
        $this->wishlistService->create(data: ['customer_id' => self::FIRST_CUSTOMER_ID, 'product_id' => $hiddenOnlyId]);

        return [$reviewedId, $emptyId, $hiddenOnlyId];
    }

    private function getFormerAggregates(array $productIds): Collection
    {
        $formerSummary = fn (Builder $reviews): Builder => $reviews->whereNull('delivery_man_id')->when(
            ! in_array(request()->segment(1), self::PANEL_SEGMENTS_SEEING_INACTIVE_REVIEWS, true),
            fn (Builder $displayed): Builder => $displayed->active(),
        );

        return Product::query()
            ->withoutGlobalScope('translate')
            ->withAvg('reviews', 'rating')
            ->withCount(['reviews', 'orderDetails', 'wishList'])
            ->withSum('orderDetails', 'qty')
            ->withCount(['reviews as former_summary_count' => $formerSummary])
            ->withSum(['reviews as former_summary_rating_sum' => $formerSummary], 'rating')
            ->whereIn('products.id', $productIds)
            ->get()
            ->keyBy('id');
    }

    private function figuresOf(Product $product): array
    {
        return [
            $product->getAttribute(self::SUMMARY_COUNT),
            $product->getAttribute(self::SUMMARY_RATING_SUM) === null ? null : (int) $product->getAttribute(self::SUMMARY_RATING_SUM),
            $product->reviews_count,
            $product->order_details_count,
            $product->order_details_sum_qty === null ? null : (int) $product->order_details_sum_qty,
            $product->wish_list_count,
        ];
    }

    private function hydratedWishlistCount(int $productId): mixed
    {
        return $this->productService->hydrateProducts(ids: [$productId], relations: [])->first()->wish_list_count;
    }

    private function insertProduct(string $label): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Hydrated aggregate '.$label,
            'slug' => 'hydrated-aggregate-'.$label.'-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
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
            'comment' => 'Hydrated aggregate review',
            'rating' => $rating,
            'status' => $status,
        ]);
    }

    private function insertOrderLine(int $productId, int $quantity, string $deliveryStatus): void
    {
        DB::table('order_details')->insert([
            'product_id' => $productId,
            'seller_id' => 1,
            'qty' => $quantity,
            'price' => 10,
            'tax' => 0,
            'discount' => 0,
            'delivery_status' => $deliveryStatus,
            'payment_status' => 'unpaid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
