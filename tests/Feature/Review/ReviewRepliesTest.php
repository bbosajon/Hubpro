<?php

namespace Tests\Feature\Review;

use App\Builder\Resources\ItemDetailResource;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\DeliveryMan;
use App\Models\Review;
use App\Models\ReviewReply;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductService;
use App\Services\New\ReviewModalDataBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReviewRepliesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const SELLER_REPLY = 'Thanks from the shop';

    private const ADMIN_REPLY = 'Thanks from the marketplace';

    private bool $validatesPassportKeyPermissions = false;

    private Seller $seller;

    private User $customer;

    private int $productId;

    private string $productSlug;

    private int $reviewId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->validatesPassportKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->withSession(['local' => 'en']);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'vendor_review_reply_status'], data: ['value' => 1]);

        $this->seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved vendor',
        );
        $this->customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $this->productSlug = 'review-replies-'.uniqid();
        $this->productId = $this->insertProduct(sellerId: $this->seller->id, slug: $this->productSlug);
        $this->reviewId = $this->insertReview(productId: $this->productId);
        $this->insertReply(repliedBy: 'seller', repliedById: $this->seller->id, text: self::SELLER_REPLY, minutesAgo: 10);
        $this->insertReply(repliedBy: 'admin', repliedById: 1, text: self::ADMIN_REPLY, minutesAgo: 5);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatesPassportKeyPermissions;
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_replies_come_oldest_first_and_reply_stays_the_first_one(): void
    {
        $review = Review::query()->withoutGlobalScopes()->with(['replies', 'reply'])->findOrFail($this->reviewId);

        $this->assertSame([self::SELLER_REPLY, self::ADMIN_REPLY], $review->replies->pluck('reply_text')->all());
        $this->assertSame(self::SELLER_REPLY, $review->reply->reply_text);
        $this->assertSame(self::ADMIN_REPLY, $review->findReplyBy(repliedBy: ReviewReply::REPLIED_BY_ADMIN)?->reply_text);
        $this->assertSame(self::SELLER_REPLY, $review->findReplyBy(repliedBy: ReviewReply::REPLIED_BY_SELLER, repliedById: $this->seller->id)?->reply_text);
        $this->assertNull($review->findReplyBy(repliedBy: ReviewReply::REPLIED_BY_SELLER, repliedById: $this->seller->id + 1000));
    }

    public function test_the_customer_api_returns_both_replies_and_keeps_the_old_reply_field(): void
    {
        $response = $this->getJson('api/v6/products/'.$this->productSlug.'/reviews', ['lang' => 'en'])->assertOk();

        $review = collect($response->json('content.data'))->firstWhere('id', $this->reviewId);
        $this->assertNotNull($review);
        $this->assertSame(self::SELLER_REPLY, $review['reply']['reply_text']);
        $this->assertSame('seller', $review['reply']['added_by']);
        $this->assertArrayHasKey('review_id', $review['reply']);
        $this->assertSame(['id', 'reply_text', 'replied_by', 'created_at'], array_keys($review['replies'][0]));
        $this->assertSame(
            [[self::SELLER_REPLY, 'seller'], [self::ADMIN_REPLY, 'admin']],
            array_map(static fn (array $reply): array => [$reply['reply_text'], $reply['replied_by']], $review['replies']),
        );
    }

    public function test_the_vendor_api_returns_both_replies(): void
    {
        $response = $this->getJson('api/v6/seller/reviews?product_id='.$this->productId, [...$this->sellerHeaders($this->seller), 'lang' => 'en'])->assertOk();

        $review = collect($response->json('content.data'))->firstWhere('id', $this->reviewId);
        $this->assertNotNull($review);
        $this->assertSame(['seller', 'admin'], array_column($review['replies'], 'replied_by'));
        $this->assertSame(self::SELLER_REPLY, $review['reply']['reply_text']);
    }

    public static function storefrontPartials(): array
    {
        return [
            'default product reviews' => ['resources/themes/default/web-views/partials/_product-reviews.blade.php', 'productReviews'],
            'theme_aster product reviews' => ['resources/themes/theme_aster/theme-views/layouts/partials/_product-reviews.blade.php', 'productReviews'],
            'wholesale default product reviews' => ['Modules/Wholesale/resources/views/themes/default/products/partials/product-details/review-items.blade.php', 'reviews'],
            'wholesale theme_aster product reviews' => ['Modules/Wholesale/resources/views/themes/theme_aster/products/partials/product-details/review-items.blade.php', 'reviews'],
        ];
    }

    #[DataProvider('storefrontPartials')]
    public function test_each_storefront_theme_shows_both_replies_with_their_labels_oldest_first(string $partial, string $variable): void
    {
        $this->app['view']->addLocation(base_path('resources/themes/default'));
        $this->app['view']->addLocation(base_path('resources/themes/theme_aster'));
        app()->setLocale('en');

        $html = view()->file(base_path($partial), [$variable => $this->reviewsWithReplies()])->render();

        $sellerAt = strpos($html, self::SELLER_REPLY);
        $adminAt = strpos($html, self::ADMIN_REPLY);
        $this->assertNotFalse($sellerAt);
        $this->assertNotFalse($adminAt);
        $this->assertLessThan($adminAt, $sellerAt);
        $this->assertStringContainsString('Reply from seller', $html);
        $this->assertStringContainsString('Reply from admin', $html);
    }

    public function test_every_storefront_view_that_shows_a_review_reply_lists_all_replies(): void
    {
        $views = [
            'resources/themes/default/web-views/users-profile/account-details/reviews.blade.php' => "@include('web-views.partials._review-replies'",
            'resources/themes/theme_aster/theme-views/product/details.blade.php' => "@include('theme-views.partials._review-replies'",
            'resources/themes/theme_aster/theme-views/users-profile/account-order-details/_reviews.blade.php' => "@include('theme-views.partials._review-replies'",
            'Modules/Wholesale/resources/views/themes/default/orders/order-reviews.blade.php' => "['replies'] as \$reviewReply",
            'Modules/Wholesale/resources/views/themes/default/orders/partials/details/_review-details-modal.blade.php' => "['replies'] as \$reviewReply",
            'Modules/Wholesale/resources/views/themes/theme_aster/orders/order-reviews.blade.php' => "['replies'] as \$reviewReply",
            'Modules/Wholesale/resources/views/themes/theme_aster/orders/partials/details/_review-details-modal.blade.php' => "['replies'] as \$reviewReply",
        ];

        foreach ($views as $view => $replyList) {
            $source = (string) file_get_contents(base_path($view));
            $this->assertStringContainsString($replyList, $source, $view);
            $this->assertDoesNotMatchRegularExpression('/->reply\b(?!_)|\[\'reply\'\]/', $source, $view.' still reads a single reply');
        }
    }

    public function test_the_builder_storefront_review_row_lists_both_replies_with_labels(): void
    {
        app()->setLocale('en');
        $row = ItemDetailResource::reviewRow($this->reviewsWithReplies()->first());

        $this->assertTrue($row['hasReply']);
        $this->assertSame(self::SELLER_REPLY, $row['reply']);
        $this->assertSame(
            [['seller', 'Reply from seller', self::SELLER_REPLY], ['admin', 'Reply from admin', self::ADMIN_REPLY]],
            array_map(static fn (array $reply): array => [$reply['repliedBy'], $reply['label'], $reply['text']], $row['replies']),
        );
    }

    public function test_the_vendor_reply_form_prefills_only_the_vendors_own_reply(): void
    {
        $html = (string) $this->actingAs($this->seller, 'seller')
            ->get(route('vendor.reviews.index', ['product_id' => $this->productId]))
            ->assertOk()
            ->getContent();

        $this->assertSame([self::SELLER_REPLY], $this->replyTextareas(html: $html));
    }

    public function test_the_vendor_product_page_and_review_list_load_replies_in_one_query(): void
    {
        foreach (range(1, 3) as $position) {
            $reviewId = $this->insertReview(productId: $this->productId);
            DB::table('review_replies')->insert(['review_id' => $reviewId, 'added_by' => 'seller', 'added_by_id' => $this->seller->id, 'reply_text' => 'Extra reply '.$position, 'created_at' => now(), 'updated_at' => now()]);
        }
        $replyQueries = 0;
        DB::listen(function ($query) use (&$replyQueries): void {
            $replyQueries += str_contains($query->sql, 'from `review_replies`') ? 1 : 0;
        });
        Model::automaticallyEagerLoadRelationships(false);
        $this->beforeApplicationDestroyed(fn () => Model::automaticallyEagerLoadRelationships());

        $this->actingAs($this->seller, 'seller')->get(route('vendor.retail.products.view', ['id' => $this->productId]))->assertOk()->assertSee('Extra reply 3', false);
        $this->assertSame(1, $replyQueries, 'vendor product page');

        $replyQueries = 0;
        $this->actingAs($this->seller, 'seller')->get(route('vendor.reviews.index', ['product_id' => $this->productId]))->assertOk();
        $this->assertSame(1, $replyQueries, 'vendor review list');
    }

    public function test_a_vendor_reply_edits_only_its_own_row_and_leaves_the_admin_reply(): void
    {
        $this->actingAs($this->seller, 'seller')
            ->post(route('vendor.reviews.add-review-reply'), ['review_id' => $this->reviewId, 'reply_text' => 'Updated shop reply'])
            ->assertRedirect();

        $this->assertSame(
            ['admin' => self::ADMIN_REPLY, 'seller' => 'Updated shop reply'],
            DB::table('review_replies')->where('review_id', $this->reviewId)->orderBy('added_by')->pluck('reply_text', 'added_by')->all(),
        );
    }

    public function test_the_admin_review_modal_data_lists_every_reply_with_its_label(): void
    {
        app()->setLocale('en');
        $modalData = app(ReviewModalDataBuilder::class)->build(reviews: $this->reviewsWithReplies()->load('product.seller.shop'))[$this->reviewId];

        $replies = json_decode($modalData['replies'], true);
        $this->assertSame(
            [['Reply from seller', self::SELLER_REPLY], ['Reply from admin', self::ADMIN_REPLY]],
            array_map(static fn (array $reply): array => [$reply['label'], $reply['text']], $replies),
        );
        $this->assertSame(getInHouseShopConfig(key: 'name'), $replies[1]['name']);
        $this->assertArrayNotHasKey('reply', $modalData);
    }

    public function test_both_admin_review_modals_render_a_reply_list_from_the_trigger(): void
    {
        $modals = [
            'resources/views/admin-views/reviews/_review-modal.blade.php',
            'Modules/Wholesale/resources/views/admin-views/reviews/_review-modal.blade.php',
        ];
        $triggers = [
            'resources/views/admin-views/reviews/_review-view-trigger.blade.php',
            'Modules/Wholesale/resources/views/admin-views/reviews/_review-view-trigger.blade.php',
        ];
        $scripts = [
            'public/assets/back-end/js/admin/review-modal.js',
            'Modules/Wholesale/module-assets/js/admin/review-modal.js',
            'public/Modules/Wholesale/module-assets/js/admin/review-modal.js',
        ];

        foreach ($modals as $modal) {
            $source = (string) file_get_contents(base_path($modal));
            $this->assertStringContainsString('data-review-section="replies"', $source, $modal);
            $this->assertStringContainsString('data-review-field="reply-template"', $source, $modal);
            $this->assertStringContainsString('data-reply-field="label"', $source, $modal);
        }
        foreach ($triggers as $trigger) {
            $source = (string) file_get_contents(base_path($trigger));
            $this->assertStringContainsString("data-replies=\"{{ \$modalData['replies'] }}\"", $source, $trigger);
            $this->assertStringNotContainsString('data-reply-text', $source, $trigger);
        }
        foreach ($scripts as $script) {
            $source = (string) file_get_contents(base_path($script));
            $this->assertStringContainsString('parseList(data.replies)', $source, $script);
            $this->assertStringNotContainsString('data.replyText', $source, $script);
        }
    }

    public function test_the_delivery_man_api_returns_reply_and_replies_from_one_eager_load(): void
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Reply',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'reply-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
            'auth_token' => Str::random(50),
        ])->save();
        $repliedReviewId = DB::table('reviews')->insertGetId(['product_id' => null, 'customer_id' => $this->customer->id, 'delivery_man_id' => $deliveryMan->id, 'comment' => 'Fast rider', 'rating' => 5, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('reviews')->insert(['product_id' => null, 'customer_id' => $this->customer->id, 'delivery_man_id' => $deliveryMan->id, 'comment' => 'No reply yet', 'rating' => 4, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('review_replies')->insert([
            ['review_id' => $repliedReviewId, 'added_by' => 'seller', 'added_by_id' => $this->seller->id, 'reply_text' => self::SELLER_REPLY, 'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)],
            ['review_id' => $repliedReviewId, 'added_by' => 'admin', 'added_by_id' => 1, 'reply_text' => self::ADMIN_REPLY, 'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5)],
        ]);
        $replyQueries = 0;
        DB::listen(function ($query) use (&$replyQueries): void {
            $replyQueries += str_contains($query->sql, 'from `review_replies`') ? 1 : 0;
        });

        $response = $this->getJson('api/v6/delivery-man/reviews', [...$this->deliveryManHeaders($deliveryMan), 'lang' => 'en'])->assertOk();

        $reviews = collect($response->json('content.data'))->keyBy('id');
        $this->assertCount(2, $reviews);
        $replied = $reviews[$repliedReviewId];
        $this->assertSame(self::SELLER_REPLY, $replied['reply']['reply_text']);
        $this->assertSame('seller', $replied['reply']['added_by']);
        $this->assertSame(
            [[self::SELLER_REPLY, 'seller'], [self::ADMIN_REPLY, 'admin']],
            array_map(static fn (array $reply): array => [$reply['reply_text'], $reply['replied_by']], $replied['replies']),
        );
        $unreplied = $reviews->first(fn (array $review): bool => $review['id'] !== $repliedReviewId);
        $this->assertNull($unreplied['reply']);
        $this->assertSame([], $unreplied['replies']);
        $this->assertSame(1, $replyQueries);
    }

    private function replyTextareas(string $html): array
    {
        preg_match_all('/<textarea[^>]*name="reply_text"[^>]*>(.*?)<\/textarea>/s', $html, $matches);

        return array_values(array_filter(array_map('trim', $matches[1])));
    }

    private function reviewsWithReplies(): Collection
    {
        return Review::query()->withoutGlobalScopes()->with(['replies', 'customer', 'user'])->whereKey($this->reviewId)->get();
    }

    private function insertReply(string $repliedBy, int $repliedById, string $text, int $minutesAgo): void
    {
        DB::table('review_replies')->insert([
            'review_id' => $this->reviewId,
            'added_by' => $repliedBy,
            'added_by_id' => $repliedById,
            'reply_text' => $text,
            'created_at' => now()->subMinutes($minutesAgo),
            'updated_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    private function insertReview(int $productId): int
    {
        return DB::table('reviews')->insertGetId([
            'product_id' => $productId,
            'customer_id' => $this->customer->id,
            'comment' => 'Review with two replies',
            'rating' => 5,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(int $sellerId, string $slug): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => ProductService::ADDED_BY_SELLER,
            'user_id' => $sellerId,
            'name' => 'Review replies '.$slug,
            'slug' => $slug,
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
}
