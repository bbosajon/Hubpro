<?php

namespace Tests\Feature\Review;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductService;
use App\Services\New\ReviewReplyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorReviewReplyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'vendor_review_reply_status'], data: ['value' => 1]);
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_vendor_replies_to_a_review_of_its_own_product(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => $reviewId, 'reply_text' => 'Thanks for buying'])
            ->assertRedirect();

        $this->assertSame('Thanks for buying', $this->replyText(reviewId: $reviewId, sellerId: $seller->id));
    }

    public function test_a_vendor_cannot_reply_to_a_review_of_another_owners_product(): void
    {
        $seller = $this->seller();
        $foreignReviewId = $this->insertReview(productId: $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: 'admin'));

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => $foreignReviewId, 'reply_text' => 'Buy from my shop instead'])
            ->assertRedirect();

        $this->assertSame(0, DB::table('review_replies')->where('review_id', $foreignReviewId)->count());
    }

    public function test_a_reply_needs_text_and_a_valid_review(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => $reviewId])
            ->assertSessionHasErrors('reply_text');

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => 'abc', 'reply_text' => 'Hello'])
            ->assertSessionHasErrors('review_id');

        $this->assertSame(0, DB::table('review_replies')->where('review_id', $reviewId)->count());
    }

    private function replyText(int $reviewId, int $sellerId): ?string
    {
        return DB::table('review_replies')
            ->where(['review_id' => $reviewId, 'added_by' => ReviewReplyService::ADDED_BY_SELLER, 'added_by_id' => $sellerId])
            ->value('reply_text');
    }

    private function insertReview(int $productId): int
    {
        return DB::table('reviews')->insertGetId([
            'product_id' => $productId,
            'customer_id' => 0,
            'comment' => 'Vendor review reply',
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
            'name' => 'Vendor review reply '.uniqid(),
            'slug' => 'vendor-review-reply-'.uniqid(),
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
