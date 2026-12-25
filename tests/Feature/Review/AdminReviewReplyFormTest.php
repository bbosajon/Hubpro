<?php

namespace Tests\Feature\Review;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class AdminReviewReplyFormTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-review-reply-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const IN_HOUSE_SELLER_ID = 1;

    private const SELLER_REPLY = 'Shop answer only';

    private const ADMIN_REPLY = 'Marketplace answer only';

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_admin_reply_form_prefills_only_the_admins_own_reply(): void
    {
        $productId = $this->insertProduct(addedBy: 'admin', sellerId: self::IN_HOUSE_SELLER_ID);
        $reviewId = $this->insertReview(productId: $productId);
        $this->insertReply(reviewId: $reviewId, repliedBy: 'admin', repliedById: 1, text: self::ADMIN_REPLY, minutesAgo: 10);
        $this->insertReply(reviewId: $reviewId, repliedBy: 'seller', repliedById: $this->seller()->id, text: self::SELLER_REPLY, minutesAgo: 5);

        $html = (string) $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.reviews.list', ['business_module' => 'retail', 'product_id' => $productId]))
            ->assertOk()
            ->getContent();

        preg_match_all('/<textarea[^>]*name="reply_text"[^>]*>(.*?)<\/textarea>/s', $html, $matches);
        $this->assertSame([self::ADMIN_REPLY], array_values(array_filter(array_map('trim', $matches[1]))));

        preg_match('/data-replies="([^"]*)"/', $html, $trigger);
        $modalReplies = json_decode(html_entity_decode($trigger[1] ?? '[]'), true);
        $this->assertSame([self::ADMIN_REPLY, self::SELLER_REPLY], array_column($modalReplies, 'text'));
    }

    public function test_an_admin_reply_by_another_admin_edits_the_one_admin_reply_and_leaves_the_seller_reply(): void
    {
        $productId = $this->insertProduct(addedBy: 'admin', sellerId: self::IN_HOUSE_SELLER_ID);
        $reviewId = $this->insertReview(productId: $productId);
        $this->insertReply(reviewId: $reviewId, repliedBy: 'seller', repliedById: $this->seller()->id, text: self::SELLER_REPLY, minutesAgo: 10);
        $this->insertReply(reviewId: $reviewId, repliedBy: 'admin', repliedById: 999999, text: self::ADMIN_REPLY, minutesAgo: 5);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.reviews.add-review-reply', ['business_module' => 'retail']), ['review_id' => $reviewId, 'reply_text' => 'Edited marketplace answer'])
            ->assertRedirect();

        $this->assertSame(
            [['seller', self::SELLER_REPLY], ['admin', 'Edited marketplace answer']],
            DB::table('review_replies')->where('review_id', $reviewId)->orderBy('id')->get()->map(fn ($reply): array => [$reply->added_by, $reply->reply_text])->all(),
        );
    }

    private function insertReply(int $reviewId, string $repliedBy, int $repliedById, string $text, int $minutesAgo): void
    {
        DB::table('review_replies')->insert([
            'review_id' => $reviewId,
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
            'customer_id' => $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer')->id,
            'comment' => 'Admin reply form review',
            'rating' => 4,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(string $addedBy, int $sellerId): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Admin reply form '.uniqid(),
            'slug' => 'admin-reply-form-'.uniqid(),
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
        return $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved vendor');
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}
