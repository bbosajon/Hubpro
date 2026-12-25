<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorReviewScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->setReplyStatus(value: 1);
        $this->withoutMiddleware([VerifyCsrfToken::class, ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    private function setReplyStatus(int $value): void
    {
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'vendor_review_reply_status'], data: ['value' => $value]);
    }

    public function test_a_vendor_replies_to_its_own_review(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => $reviewId, 'reply_text' => 'Thank you'])
            ->assertRedirect();

        $this->assertSame(
            ['Thank you'],
            DB::table('review_replies')->where('review_id', $reviewId)->pluck('reply_text')->all(),
        );
    }

    public function test_a_vendor_cannot_reply_to_another_vendors_review(): void
    {
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: ProductService::ADDED_BY_ADMIN));

        $this->actingAs($this->seller(), 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => $reviewId, 'reply_text' => 'Injected'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('review_replies')->where('review_id', $reviewId)->count());
    }

    public function test_a_reply_without_a_review_id_is_refused_by_validation(): void
    {
        $this->actingAs($this->seller(), 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['reply_text' => 'Orphan'])
            ->assertSessionHasErrors('review_id');
    }

    public function test_a_vendor_cannot_reply_while_the_reply_setting_is_off(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));
        $this->setReplyStatus(value: 0);

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => $reviewId, 'reply_text' => 'Not allowed'])
            ->assertForbidden();

        $this->assertSame(0, DB::table('review_replies')->where('review_id', $reviewId)->count());
    }

    public function test_the_api_refuses_a_reply_while_the_reply_setting_is_off(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));
        $this->setReplyStatus(value: 0);

        $this->postJson('api/v6/seller/reviews/'.$reviewId.'/reply', ['reply_text' => 'Not allowed'], $this->sellerHeaders($seller))
            ->assertForbidden();

        $this->assertSame(0, DB::table('review_replies')->where('review_id', $reviewId)->count());
    }

    public function test_the_api_accepts_a_reply_while_the_reply_setting_is_on(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->postJson('api/v6/seller/reviews/'.$reviewId.'/reply', ['reply_text' => 'Thanks'], $this->sellerHeaders($seller))
            ->assertOk();

        $this->assertSame(1, DB::table('review_replies')->where('review_id', $reviewId)->count());
    }

    public function test_a_vendor_cannot_toggle_another_vendors_review_status(): void
    {
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: ProductService::ADDED_BY_ADMIN));

        $this->actingAs($this->seller(), 'seller')
            ->postJson(route('vendor.reviews.update-status', ['id' => $reviewId]), ['status' => 0])
            ->assertNotFound();

        $this->assertSame(1, (int) DB::table('reviews')->where('id', $reviewId)->value('status'));
    }

    public function test_the_old_get_status_url_changes_nothing(): void
    {
        $seller = $this->seller();
        $reviewId = $this->insertReview(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->get('/vendor/reviews/update-status/'.$reviewId.'/0')
            ->assertNotFound();

        $this->assertSame(1, (int) DB::table('reviews')->where('id', $reviewId)->value('status'));
    }

    public function test_the_review_customer_filter_lists_only_buyers_of_that_vendor(): void
    {
        $seller = $this->seller();
        $buyer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $stranger = $this->requireFixture(
            User::query()->where('id', '>', 0)->where('id', '!=', $buyer->id)
                ->whereNotIn('id', DB::table('orders')->where(['seller_is' => 'seller', 'seller_id' => $seller->id])->select('customer_id'))
                ->orderBy('id')->first(),
            'customer without orders from the vendor',
        );
        DB::table('orders')->insert([
            'customer_id' => $buyer->id, 'is_guest' => 0, 'seller_id' => $seller->id, 'seller_is' => 'seller',
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => 10, 'discount_amount' => 0, 'extra_discount' => 0, 'is_shipping_free' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($seller, 'seller')->get(route('vendor.reviews.index'))->assertOk();

        $customerIds = collect($response->viewData('customers'))->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->assertContains((int) $buyer->id, $customerIds);
        $this->assertNotContains((int) $stranger->id, $customerIds);
    }

    private function insertReview(int $productId): int
    {
        return DB::table('reviews')->insertGetId([
            'product_id' => $productId,
            'customer_id' => 0,
            'comment' => 'Vendor review scope',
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
            'name' => 'Vendor review scope '.uniqid(),
            'slug' => 'vendor-review-scope-'.uniqid(),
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
