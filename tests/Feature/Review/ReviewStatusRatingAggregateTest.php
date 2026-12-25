<?php

namespace Tests\Feature\Review;

use App\Enums\BusinessModule;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Review;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use App\Services\New\ReviewService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class ReviewStatusRatingAggregateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const IN_HOUSE_SELLER_ID = 1;

    private const DELIVERY_MAN_ID = 987650;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    public function test_admin_hiding_and_approving_a_retail_review_refreshes_the_stored_rating(): void
    {
        $productId = $this->insertProduct(businessModule: BusinessModule::RETAIL, sellerId: $this->seller()->id);
        $reviewId = $this->seedReviews(productId: $productId);

        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);

        $this->adminRetailStatus(reviewId: $reviewId, status: 0)->assertOk();
        $this->assertStoredRating(productId: $productId, average: 2.0, count: 1);

        $this->adminRetailStatus(reviewId: $reviewId, status: 1)->assertOk();
        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    public function test_vendor_hiding_and_approving_a_retail_review_refreshes_the_stored_rating(): void
    {
        $seller = $this->seller();
        $productId = $this->insertProduct(businessModule: BusinessModule::RETAIL, sellerId: $seller->id);
        $reviewId = $this->seedReviews(productId: $productId);

        $this->vendorRetailStatus(seller: $seller, reviewId: $reviewId, status: 0)->assertOk();
        $this->assertStoredRating(productId: $productId, average: 2.0, count: 1);
        $this->assertSame(0, (int) DB::table('reviews')->where('id', $reviewId)->value('status'));

        $this->vendorRetailStatus(seller: $seller, reviewId: $reviewId, status: 1)->assertOk();
        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    public function test_vendor_cannot_change_the_status_of_another_vendors_review(): void
    {
        $productId = $this->insertProduct(businessModule: BusinessModule::RETAIL, sellerId: self::IN_HOUSE_SELLER_ID, addedBy: ProductService::ADDED_BY_ADMIN);
        $reviewId = $this->seedReviews(productId: $productId);

        $this->vendorRetailStatus(seller: $this->seller(), reviewId: $reviewId, status: 0)->assertNotFound();

        $this->assertSame(1, (int) DB::table('reviews')->where('id', $reviewId)->value('status'));
        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    public function test_admin_hiding_and_approving_a_wholesale_review_refreshes_the_stored_rating(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        $productId = $this->insertProduct(businessModule: BusinessModule::WHOLESALE, sellerId: $this->seller()->id);
        $reviewId = $this->seedReviews(productId: $productId);

        $this->wholesaleStatus(route: 'admin.wholesale.products.review.status', guard: 'admin', user: $this->admin(), reviewId: $reviewId, status: 0)
            ->assertOk()
            ->assertJsonPath('success', 1);
        $this->assertStoredRating(productId: $productId, average: 2.0, count: 1);

        $this->wholesaleStatus(route: 'admin.wholesale.products.review.status', guard: 'admin', user: $this->admin(), reviewId: $reviewId, status: 1)
            ->assertOk()
            ->assertJsonPath('success', 1);
        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    public function test_vendor_hiding_and_approving_a_wholesale_review_refreshes_the_stored_rating(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        $seller = $this->seller();
        $productId = $this->insertProduct(businessModule: BusinessModule::WHOLESALE, sellerId: $seller->id);
        $reviewId = $this->seedReviews(productId: $productId);

        $this->wholesaleStatus(route: 'vendor.wholesale.products.review.status', guard: 'seller', user: $seller, reviewId: $reviewId, status: 0)
            ->assertOk()
            ->assertJsonPath('success', 1);
        $this->assertStoredRating(productId: $productId, average: 2.0, count: 1);

        $this->wholesaleStatus(route: 'vendor.wholesale.products.review.status', guard: 'seller', user: $seller, reviewId: $reviewId, status: 1)
            ->assertOk()
            ->assertJsonPath('success', 1);
        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    public function test_approving_a_hidden_review_through_the_service_counts_it_and_delivery_man_reviews_stay_excluded(): void
    {
        $productId = $this->insertProduct(businessModule: BusinessModule::RETAIL, sellerId: $this->seller()->id);
        $hiddenReviewId = $this->insertReview(productId: $productId, rating: 1, status: 0);
        $this->insertReview(productId: $productId, rating: 5);
        $deliveryManReviewId = $this->insertReview(productId: $productId, rating: 1, deliveryManId: self::DELIVERY_MAN_ID, status: 0);
        app(ProductRetailService::class)->refreshRatingAggregates(productIds: [$productId]);

        $this->assertStoredRating(productId: $productId, average: 5.0, count: 1);

        $service = app(ReviewService::class);

        $this->assertTrue($service->updateStatus(id: $hiddenReviewId, status: true));
        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);

        $this->assertTrue($service->updateStatus(id: $deliveryManReviewId, status: true));
        $this->assertStoredRating(productId: $productId, average: 3.0, count: 2);
    }

    private function adminRetailStatus(int $reviewId, int $status): TestResponse
    {
        return $this->actingAs($this->admin(), 'admin')
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson(route('admin.people.reviews.status', ['business_module' => BusinessModule::RETAIL]), ['id' => $reviewId, 'status' => $status]);
    }

    private function vendorRetailStatus(Seller $seller, int $reviewId, int $status): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.reviews.update-status', ['id' => $reviewId]), ['status' => $status]);
    }

    private function wholesaleStatus(string $route, string $guard, Admin|Seller $user, int $reviewId, int $status): TestResponse
    {
        return $this->actingAs($user, $guard)->postJson(route($route), ['id' => $reviewId, 'status' => $status]);
    }

    private function seedReviews(int $productId): int
    {
        $this->createReview(productId: $productId, rating: 2);
        $this->createReview(productId: $productId, rating: 1, deliveryManId: self::DELIVERY_MAN_ID);

        return $this->createReview(productId: $productId, rating: 4)->id;
    }

    private function createReview(int $productId, int $rating, ?int $deliveryManId = null): Review
    {
        return Review::query()->create([
            'product_id' => $productId,
            'customer_id' => 0,
            'delivery_man_id' => $deliveryManId,
            'comment' => 'Status aggregate review',
            'rating' => $rating,
            'status' => 1,
        ]);
    }

    private function insertReview(int $productId, int $rating, ?int $deliveryManId = null, int $status = 1): int
    {
        return DB::table('reviews')->insertGetId([
            'product_id' => $productId,
            'customer_id' => 0,
            'delivery_man_id' => $deliveryManId,
            'comment' => 'Status aggregate review',
            'rating' => $rating,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(string $businessModule, int $sellerId, string $addedBy = ProductService::ADDED_BY_SELLER): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => $businessModule,
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Review status aggregate '.uniqid(),
            'slug' => 'review-status-aggregate-'.uniqid(),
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
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertStoredRating(int $productId, float $average, int $count): void
    {
        $stored = DB::table('products')->where('id', $productId)->first(['rating_avg', 'rating_count']);

        $this->assertSame($average, round((float) $stored->rating_avg, 2), "rating_avg of product {$productId}");
        $this->assertSame($count, (int) $stored->rating_count, "rating_count of product {$productId}");
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }

    private function seller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved vendor',
        );
    }
}
