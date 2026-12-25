<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Models\Review;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class InactiveReviewIndexTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxinactivereview';

    private const REVIEW_TYPE = 'reviews';

    private const INACTIVE_STATUS = 0;

    private const ACTIVE_STATUS = 1;

    private const SUPER_ADMIN_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);
    }

    public function test_an_inactive_review_survives_a_rebuild_of_the_review_index(): void
    {
        $product = $this->createProduct();
        $inactiveReviewId = $this->createReview(product: $product, status: self::INACTIVE_STATUS);
        $activeReviewId = $this->createReview(product: $product, status: self::ACTIVE_STATUS);
        DB::table('advanced_search_records')
            ->where('record_type', self::REVIEW_TYPE)
            ->whereIn('record_id', [$inactiveReviewId, $activeReviewId])
            ->update(['updated_at' => now()->subDay()]);

        $this->artisan('advanced-search:rebuild', ['type' => self::REVIEW_TYPE])->assertSuccessful();

        $this->assertNotNull($this->reviewRecord(reviewId: $inactiveReviewId));
        $this->assertNotNull($this->reviewRecord(reviewId: $activeReviewId));
    }

    public function test_renaming_a_product_rewrites_its_inactive_reviews_too(): void
    {
        $product = $this->createProduct();
        $inactiveReviewId = $this->createReview(product: $product, status: self::INACTIVE_STATUS);

        $product->update(['name' => self::PROBE.' renamed']);

        $this->assertSame(Str::lower(self::PROBE.' renamed'), $this->reviewRecord(reviewId: $inactiveReviewId)?->title);
    }

    private function createProduct(): Product
    {
        return Product::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            'user_id' => self::SUPER_ADMIN_ID,
            'shop_id' => 0,
            'name' => self::PROBE.' product',
            'slug' => Str::slug(self::PROBE).'-'.uniqid(),
            'code' => Str::upper(Str::random(10)),
            'category_id' => (int) DB::table('categories')->where('position', 0)->where('business_module', BusinessModule::RETAIL)->value('id'),
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'details' => self::PROBE,
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'attributes' => json_encode([]),
            'images' => json_encode([]),
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => 'flat',
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
        ]);
    }

    private function createReview(Product $product, int $status): int
    {
        $customerId = (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer');
        $reviewId = DB::table('reviews')->insertGetId([
            'product_id' => $product->id,
            'customer_id' => $customerId,
            'comment' => self::PROBE.' review',
            'rating' => 4,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: Review::class, id: $reviewId);

        return $reviewId;
    }

    private function reviewRecord(int $reviewId): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', self::REVIEW_TYPE)->where('record_id', $reviewId)->first();
    }
}
