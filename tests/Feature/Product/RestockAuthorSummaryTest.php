<?php

namespace Tests\Feature\Product;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Seller;
use App\Services\New\ProductService;
use App\Services\New\RestockProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RestockAuthorSummaryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const LATEST_UPDATE = '2037-01-02 10:00:00';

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

    public function test_the_summary_counts_in_sql_what_the_full_list_would_count(): void
    {
        $sellerId = (int) DB::table('products')->max('user_id') + random_int(100000, 900000);
        $firstProductId = $this->insertProduct(sellerId: $sellerId, addedBy: ProductService::ADDED_BY_SELLER);
        $secondProductId = $this->insertProduct(sellerId: $sellerId, addedBy: ProductService::ADDED_BY_SELLER);
        $foreignProductId = $this->insertProduct(sellerId: $sellerId + 1, addedBy: ProductService::ADDED_BY_SELLER);
        $this->insertRestockRequest(productId: $firstProductId, variant: 'Red', customerIds: [1, 2], updatedAt: '2037-01-01 10:00:00');
        $this->insertRestockRequest(productId: $firstProductId, variant: 'Blue', customerIds: [3], updatedAt: '2037-01-01 11:00:00');
        $latestId = $this->insertRestockRequest(productId: $secondProductId, variant: null, customerIds: [1, 2, 3, 4], updatedAt: self::LATEST_UPDATE);
        $this->insertRestockRequest(productId: $foreignProductId, variant: null, customerIds: [5, 6, 7], updatedAt: '2037-02-01 10:00:00');

        $service = app(RestockProductService::class);
        $fullList = $service->getList(
            dataLimit: 'all',
            withCount: ['restockProductCustomers'],
            filters: [RestockProductService::FILTER_ADDED_BY => ProductService::ADDED_BY_SELLER, RestockProductService::FILTER_SELLER_ID => $sellerId],
            sortBy: RestockProductService::SORT_RECENTLY_UPDATED,
        );

        DB::enableQueryLog();
        $summary = $service->getAuthorRestockSummary(addedBy: ProductService::ADDED_BY_SELLER, sellerId: $sellerId);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame($fullList->groupBy('product_id')->count(), $summary['product_count']);
        $this->assertSame((int) $fullList->sum('restock_product_customers_count'), $summary['customer_count']);
        $this->assertSame(2, $summary['product_count']);
        $this->assertSame(7, $summary['customer_count']);
        $this->assertSame($latestId, $summary['latest']->id);
        $this->assertSame(4, (int) $summary['latest']->restock_product_customers_count);
        $this->assertSame($secondProductId, $summary['latest']->product->id);
        $this->assertTrue($summary['latest']->product->relationLoaded('translations'));
        $this->assertFalse($summary['latest']->product->relationLoaded('reviews'));
        $this->assertTrue($queries->filter(fn (string $sql): bool => str_contains($sql, 'from `reviews`'))->isEmpty());
    }

    public function test_an_author_without_restock_requests_gets_an_empty_summary(): void
    {
        $sellerId = (int) DB::table('products')->max('user_id') + random_int(100000, 900000);

        $summary = app(RestockProductService::class)->getAuthorRestockSummary(addedBy: ProductService::ADDED_BY_SELLER, sellerId: $sellerId);

        $this->assertSame(['product_count' => 0, 'customer_count' => 0, 'latest' => null], $summary);
    }

    public function test_the_vendor_restock_list_shows_each_requests_customer_count_without_loading_filter_lists(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved vendor',
        );
        $restockId = $this->insertRestockRequest(
            productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER),
            variant: null,
            customerIds: [1, 2, 3],
            updatedAt: self::LATEST_UPDATE,
        );
        $expectedTotal = app(RestockProductService::class)->getList(
            dataLimit: 'all',
            filters: [RestockProductService::FILTER_ADDED_BY => ProductService::ADDED_BY_SELLER, RestockProductService::FILTER_SELLER_ID => $seller->id],
        )->count();

        $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.retail.products.request-restock-list'))
            ->assertOk()
            ->assertViewHas('totalRestockProducts', $expectedTotal)
            ->assertViewHas('restockProducts', fn ($rows): bool => (int) $rows->firstWhere('id', $restockId)?->restock_product_customers_count === 3
                && ! $rows->firstWhere('id', $restockId)->relationLoaded('restockProductCustomers'))
            ->assertViewMissing('brands')
            ->assertViewMissing('categories');
    }

    private function insertRestockRequest(int $productId, ?string $variant, array $customerIds, string $updatedAt): int
    {
        $restockId = DB::table('restock_products')->insertGetId([
            'product_id' => $productId,
            'variant' => $variant,
            'created_at' => now(),
            'updated_at' => Carbon::parse($updatedAt),
        ]);

        DB::table('restock_product_customers')->insert(array_map(fn (int $customerId): array => [
            'restock_product_id' => $restockId,
            'customer_id' => $customerId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $customerIds));

        return $restockId;
    }

    private function insertProduct(int $sellerId, string $addedBy): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Restock summary '.uniqid(),
            'slug' => 'restock-summary-'.uniqid(),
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
            'current_stock' => 0,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
