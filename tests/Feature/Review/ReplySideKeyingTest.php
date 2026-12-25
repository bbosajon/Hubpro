<?php

namespace Tests\Feature\Review;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReplySideKeyingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ADMIN_TEXT = 'Admin side text';

    private const SELLER_TEXT = 'Seller side text';

    private const NEW_TEXT = 'Edited by this side';

    private const OTHER_ADMIN_ID = 999999;

    private bool $validatesPassportKeyPermissions = false;

    private Seller $seller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->validatesPassportKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
        $this->withoutMiddleware([VerifyCsrfToken::class, ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $settings = app(BusinessSettingService::class);
        $settings->updateOrInsert(params: ['type' => 'vendor_review_reply_status'], data: ['value' => 1]);
        $settings->updateOrInsert(params: ['type' => 'wholesale_vendor_can_reply_review'], data: ['value' => 1]);
        forgetWebConfig();

        $this->seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved vendor',
        );
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatesPassportKeyPermissions;
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_wholesale_admin_web_reply_edits_only_the_admin_row(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'wholesale', addedBy: 'admin', sellerId: self::IN_HOUSE_SELLER_ID);

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->postJson(route('admin.wholesale.products.review.reply'), ['id' => $reviewId, 'reply_text' => self::NEW_TEXT])
            ->assertOk();

        $this->assertReplies(reviewId: $reviewId, admin: self::NEW_TEXT, seller: self::SELLER_TEXT);
    }

    public function test_the_wholesale_admin_web_reply_is_refused_for_a_vendor_product_review(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'wholesale', addedBy: ProductService::ADDED_BY_SELLER, sellerId: $this->seller->id);

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->postJson(route('admin.wholesale.products.review.reply'), ['id' => $reviewId, 'reply_text' => self::NEW_TEXT])
            ->assertNotFound();

        $this->assertReplies(reviewId: $reviewId, admin: self::ADMIN_TEXT, seller: self::SELLER_TEXT);
    }

    public function test_the_wholesale_vendor_web_reply_edits_only_the_seller_row(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'wholesale', addedBy: ProductService::ADDED_BY_SELLER, sellerId: $this->seller->id);

        $this->actingAs($this->seller, 'seller')
            ->postJson(route('vendor.wholesale.products.review.reply'), ['id' => $reviewId, 'reply_text' => self::NEW_TEXT])
            ->assertOk();

        $this->assertReplies(reviewId: $reviewId, admin: self::ADMIN_TEXT, seller: self::NEW_TEXT);
    }

    public function test_the_wholesale_vendor_api_reply_edits_only_the_seller_row(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'wholesale', addedBy: ProductService::ADDED_BY_SELLER, sellerId: $this->seller->id);

        $this->postJson('api/v6/wholesale/seller/reviews/'.$reviewId.'/reply', ['reply_text' => self::NEW_TEXT], [...$this->sellerHeaders($this->seller), 'lang' => 'en'])
            ->assertOk();

        $this->assertReplies(reviewId: $reviewId, admin: self::ADMIN_TEXT, seller: self::NEW_TEXT);
    }

    public function test_the_wholesale_vendor_api_reply_is_refused_while_vendor_replies_are_off(): void
    {
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'wholesale_vendor_can_reply_review'], data: ['value' => 0]);
        forgetWebConfig();
        $reviewId = $this->reviewWithBothReplies(businessModule: 'wholesale', addedBy: ProductService::ADDED_BY_SELLER, sellerId: $this->seller->id);

        $this->postJson('api/v6/wholesale/seller/reviews/'.$reviewId.'/reply', ['reply_text' => self::NEW_TEXT], [...$this->sellerHeaders($this->seller), 'lang' => 'en'])
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'forbidden_403');

        $this->assertReplies(reviewId: $reviewId, admin: self::ADMIN_TEXT, seller: self::SELLER_TEXT);
    }

    public function test_the_retail_vendor_api_reply_edits_only_the_seller_row(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'retail', addedBy: ProductService::ADDED_BY_SELLER, sellerId: $this->seller->id);

        $this->postJson('api/v6/seller/reviews/'.$reviewId.'/reply', ['reply_text' => self::NEW_TEXT], [...$this->sellerHeaders($this->seller), 'lang' => 'en'])
            ->assertOk();

        $this->assertReplies(reviewId: $reviewId, admin: self::ADMIN_TEXT, seller: self::NEW_TEXT);
    }

    public function test_the_retail_admin_reply_is_refused_for_a_vendor_product_review(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'retail', addedBy: ProductService::ADDED_BY_SELLER, sellerId: $this->seller->id);

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->post(route('admin.people.reviews.add-review-reply', ['business_module' => 'retail']), ['review_id' => $reviewId, 'reply_text' => self::NEW_TEXT])
            ->assertNotFound();

        $this->assertReplies(reviewId: $reviewId, admin: self::ADMIN_TEXT, seller: self::SELLER_TEXT);
    }

    public function test_the_retail_admin_reply_needs_a_review_and_text(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'retail', addedBy: 'admin', sellerId: self::IN_HOUSE_SELLER_ID);
        $admin = Admin::query()->findOrFail(1);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.people.reviews.add-review-reply', ['business_module' => 'retail']), ['review_id' => $reviewId])
            ->assertSessionHasErrors('reply_text');
        $this->actingAs($admin, 'admin')
            ->post(route('admin.people.reviews.add-review-reply', ['business_module' => 'retail']), ['reply_text' => self::NEW_TEXT])
            ->assertSessionHasErrors('review_id');

        $this->assertReplies(reviewId: $reviewId, admin: self::ADMIN_TEXT, seller: self::SELLER_TEXT);
    }

    public function test_the_vendor_api_reply_field_is_the_sellers_own_reply(): void
    {
        $reviewId = $this->reviewWithBothReplies(businessModule: 'retail', addedBy: ProductService::ADDED_BY_SELLER, sellerId: $this->seller->id, adminFirst: true);

        $review = collect($this->getJson('api/v6/seller/reviews', [...$this->sellerHeaders($this->seller), 'lang' => 'en'])->assertOk()->json('content.data'))
            ->firstWhere('id', $reviewId);

        $this->assertSame(self::SELLER_TEXT, $review['reply']['reply_text']);
        $this->assertSame(['admin', 'seller'], array_column($review['replies'], 'replied_by'));

        DB::table('review_replies')->where(['review_id' => $reviewId, 'added_by' => 'seller'])->delete();
        $review = collect($this->getJson('api/v6/seller/reviews', [...$this->sellerHeaders($this->seller), 'lang' => 'en'])->assertOk()->json('content.data'))
            ->firstWhere('id', $reviewId);
        $this->assertNull($review['reply']);
    }

    private function assertReplies(int $reviewId, string $admin, string $seller): void
    {
        $this->assertSame(
            [['admin', $admin], ['seller', $seller]],
            DB::table('review_replies')->where('review_id', $reviewId)->orderBy('added_by')->get()->map(fn ($reply): array => [$reply->added_by, $reply->reply_text])->all(),
        );
    }

    private function reviewWithBothReplies(string $businessModule, string $addedBy, int $sellerId, bool $adminFirst = false): int
    {
        $productId = DB::table('products')->insertGetId([
            'business_module' => $businessModule,
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Reply keying '.uniqid(),
            'slug' => 'reply-keying-'.uniqid(),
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
        $reviewId = DB::table('reviews')->insertGetId([
            'product_id' => $productId,
            'customer_id' => $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer')->id,
            'comment' => 'Reply keying review',
            'rating' => 4,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $adminRow = ['review_id' => $reviewId, 'added_by' => 'admin', 'added_by_id' => self::OTHER_ADMIN_ID, 'reply_text' => self::ADMIN_TEXT, 'created_at' => now(), 'updated_at' => now()];
        $sellerRow = ['review_id' => $reviewId, 'added_by' => 'seller', 'added_by_id' => $this->seller->id, 'reply_text' => self::SELLER_TEXT, 'created_at' => now(), 'updated_at' => now()];
        DB::table('review_replies')->insert($adminFirst ? [$adminRow, $sellerRow] : [$sellerRow, $adminRow]);

        return $reviewId;
    }
}
