<?php

namespace Tests\Feature\Review;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Seller;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorReviewStatusRouteTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_status_route_accepts_only_post_inside_the_web_middleware(): void
    {
        $route = Route::getRoutes()->getByName('vendor.reviews.update-status');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains('seller', $route->gatherMiddleware());
    }

    public function test_a_vendor_hides_and_shows_its_own_review_by_post(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.reviews.update-status', ['id' => $reviewId]), ['status' => 0])
            ->assertOk()
            ->assertJsonPath('status', 1);
        $this->assertSame(0, $this->reviewStatus($reviewId));

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.reviews.update-status', ['id' => $reviewId]), ['status' => 1])
            ->assertOk();
        $this->assertSame(1, $this->reviewStatus($reviewId));
    }

    public function test_a_get_request_changes_nothing(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->get('/vendor/reviews/update-status/'.$reviewId.'/0')
            ->assertNotFound();
        $this->actingAs($seller, 'seller')
            ->get(route('vendor.reviews.update-status', ['id' => $reviewId]))
            ->assertStatus(405);

        $this->assertSame(1, $this->reviewStatus($reviewId));
    }

    public function test_another_vendors_review_is_not_found_and_left_alone(): void
    {
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: ProductService::ADDED_BY_ADMIN));

        $this->actingAs($this->seller(), 'seller')
            ->postJson(route('vendor.reviews.update-status', ['id' => $reviewId]), ['status' => 0])
            ->assertNotFound();

        $this->assertSame(1, $this->reviewStatus($reviewId));
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.reviews.update-status', ['id' => $reviewId]), ['status' => 7])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.error_code', 'status');

        $this->assertSame(1, $this->reviewStatus($reviewId));
    }

    public function test_the_v6_status_endpoint_shares_the_request_and_ownership_rule(): void
    {
        $seller = $this->seller();
        $seller->forceFill(['auth_token' => Str::random(50)])->save();
        $ownReviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));
        $foreignReviewId = $this->insertReview(productId: $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: ProductService::ADDED_BY_ADMIN));

        $this->putJson('api/v6/seller/reviews/'.$ownReviewId.'/status', ['status' => 0], $this->sellerHeaders($seller))
            ->assertOk()
            ->assertJsonPath('identical_code', 'seller_review_status_updated_200');
        $this->assertSame(0, $this->reviewStatus($ownReviewId));

        $this->putJson('api/v6/seller/reviews/'.$foreignReviewId.'/status', ['status' => 0], $this->sellerHeaders($seller))
            ->assertNotFound()
            ->assertJsonPath('identical_code', 'seller_review_not_found_404');
        $this->assertSame(1, $this->reviewStatus($foreignReviewId));
    }

    private function reviewStatus(int $reviewId): int
    {
        return (int) DB::table('reviews')->where('id', $reviewId)->value('status');
    }

    private function insertReview(int $productId): int
    {
        return DB::table('reviews')->insertGetId([
            'product_id' => $productId,
            'customer_id' => 0,
            'comment' => 'Vendor review status route',
            'rating' => 4,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(int $sellerId, string $addedBy): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Vendor review status '.uniqid(),
            'slug' => 'vendor-review-status-'.uniqid(),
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

    private function seller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved vendor',
        );
    }
}
