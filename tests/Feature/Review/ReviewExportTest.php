<?php

namespace Tests\Feature\Review;

use App\Exports\CustomerReviewListExport;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class ReviewExportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const IN_HOUSE_SELLER_ID = 1;

    private const PAGE_SIZE = 2;

    private const REVIEW_COUNT = 5;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinBusinessSetting(type: 'pagination_limit', value: self::PAGE_SIZE);
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        Excel::fake();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_admin_export_holds_every_matching_review_not_only_the_first_page(): void
    {
        $productId = $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: 'admin');
        $this->insertReviews(productId: $productId);

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->get(route('admin.people.reviews.export', ['business_module' => 'retail', 'product_id' => $productId]))
            ->assertOk();

        Excel::assertDownloaded('Customer-Review-List.xlsx', fn (CustomerReviewListExport $export): bool => $this->exportedReviewCount(export: $export) === self::REVIEW_COUNT);
    }

    public function test_the_vendor_export_holds_every_review_of_its_products_not_only_the_first_page(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved vendor',
        );
        $productId = $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER);
        $this->insertReviews(productId: $productId);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.reviews.export', ['product_id' => $productId]))
            ->assertOk();

        Excel::assertDownloaded('Product-Review-List.xlsx', fn (CustomerReviewListExport $export): bool => $this->exportedReviewCount(export: $export) === self::REVIEW_COUNT);
    }

    private function exportedReviewCount(CustomerReviewListExport $export): int
    {
        return $export->view()->getData()['data']['reviews']->count();
    }

    private function insertReviews(int $productId): void
    {
        foreach (range(1, self::REVIEW_COUNT) as $position) {
            DB::table('reviews')->insert([
                'product_id' => $productId,
                'customer_id' => 0,
                'comment' => 'Review export '.$position,
                'rating' => 4,
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function insertProduct(int $sellerId, string $addedBy): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Review export '.uniqid(),
            'slug' => 'review-export-'.uniqid(),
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
