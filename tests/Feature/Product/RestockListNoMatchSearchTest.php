<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class RestockListNoMatchSearchTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        config(['search.driver' => 'like']);
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_restock_list_shows_no_rows_for_a_search_no_product_matches(): void
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'a master admin');
        $productName = 'Restock search probe '.uniqid();
        $this->insertRestockRequest(productId: $this->insertProduct(name: $productName, addedBy: ProductService::ADDED_BY_ADMIN, userId: 1));

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en']);

        $this->assertListedTotal(routeName: 'admin.retail.products.request-restock-list', searchValue: $productName, expectedTotal: 1);
        $this->assertListedTotal(routeName: 'admin.retail.products.request-restock-list', searchValue: 'zzqq-no-product-'.uniqid(), expectedTotal: 0);
        $this->assertListedTotal(routeName: 'admin.retail.products.request-restock-list', searchValue: '%', expectedTotal: 0);
    }

    #[Test]
    public function the_vendor_restock_list_shows_no_rows_for_a_search_no_product_matches(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'an approved vendor');
        $productName = 'Restock search probe '.uniqid();
        $this->insertRestockRequest(productId: $this->insertProduct(name: $productName, addedBy: ProductService::ADDED_BY_SELLER, userId: (int) $seller->id));

        $this->actingAs($seller, 'seller')->withSession(['local' => 'en']);

        $this->assertListedTotal(routeName: 'vendor.retail.products.request-restock-list', searchValue: $productName, expectedTotal: 1);
        $this->assertListedTotal(routeName: 'vendor.retail.products.request-restock-list', searchValue: 'zzqq-no-product-'.uniqid(), expectedTotal: 0);
    }

    #[Test]
    public function the_vendor_api_restock_search_treats_like_wildcards_as_text(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'an approved vendor');
        $productId = $this->insertProduct(name: 'Restock wildcard probe '.uniqid(), addedBy: ProductService::ADDED_BY_SELLER, userId: (int) $seller->id);
        $service = app(ProductRetailService::class);

        $this->assertContains($productId, array_map(intval(...), $service->getSellerRestockSearchIds(sellerId: (int) $seller->id, searchValue: 'Restock wildcard probe')));
        $this->assertNotContains($productId, array_map(intval(...), $service->getSellerRestockSearchIds(sellerId: (int) $seller->id, searchValue: '%')));
        $this->assertNotContains($productId, array_map(intval(...), $service->getSellerRestockSearchIds(sellerId: (int) $seller->id, searchValue: '_')));
    }

    private function assertListedTotal(string $routeName, string $searchValue, int $expectedTotal): void
    {
        $this->get(route($routeName, ['searchValue' => $searchValue]))
            ->assertOk()
            ->assertViewHas('restockProducts', fn (LengthAwarePaginator $restockProducts): bool => $restockProducts->total() === $expectedTotal);
    }

    private function insertRestockRequest(int $productId): int
    {
        return DB::table('restock_products')->insertGetId([
            'product_id' => $productId,
            'business_module' => BusinessModule::RETAIL,
            'variant' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(string $name, string $addedBy, int $userId): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => $addedBy,
            'user_id' => $userId,
            'name' => $name,
            'slug' => 'restock-search-'.uniqid(),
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
