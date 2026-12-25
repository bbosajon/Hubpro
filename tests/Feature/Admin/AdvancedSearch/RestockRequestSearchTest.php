<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\RestockProduct;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class RestockRequestSearchTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxrestockprobe';

    private const RESTOCK_TYPE = 'restock_requests';

    private const VARIANT = 'Red-XL';

    private const CUSTOMER_FIRST_NAME = 'Zqxrestockcustomer';

    private const SUPER_ADMIN_ID = 1;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENGLISH_LOCALE = 'en';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);
    }

    public function test_an_admin_finds_in_house_restock_requests_only_as_the_admin_list_shows_them(): void
    {
        [$vendor] = $this->approvedSellers(count: 1);
        $inHouse = $this->createRestockRequest(product: $this->createProduct(addedBy: ProductRetailService::ADDED_BY_ADMIN, userId: self::SUPER_ADMIN_ID, label: 'house'));
        $this->createRestockRequest(product: $this->createProduct(addedBy: ProductRetailService::ADDED_BY_SELLER, userId: $vendor->id, label: 'vendor'));

        $items = $this->items(response: $this->adminSearch());

        $this->assertCount(1, $items);
        $this->assertSame($this->relativeRoute(name: 'admin.retail.products.request-restock-list', parameters: ['searchValue' => Str::lower(self::PROBE)]), $items[0]['uri']);
        $this->assertSame(self::PROBE.' house '.self::VARIANT, $items[0]['page_title']);
        $this->assertNull($this->restockRecord(restockProduct: $inHouse)?->seller_id);
    }

    public function test_a_vendor_finds_its_own_restock_requests_and_never_another_vendors_or_in_house_ones(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $own = $this->createRestockRequest(product: $this->createProduct(addedBy: ProductRetailService::ADDED_BY_SELLER, userId: $owner->id, label: 'own'));
        $this->createRestockRequest(product: $this->createProduct(addedBy: ProductRetailService::ADDED_BY_SELLER, userId: $otherVendor->id, label: 'foreign'));
        $this->createRestockRequest(product: $this->createProduct(addedBy: ProductRetailService::ADDED_BY_ADMIN, userId: self::SUPER_ADMIN_ID, label: 'house'));

        $items = $this->items(response: $this->vendorSearch(seller: $owner));

        $this->assertSame([self::PROBE.' own '.self::VARIANT], array_column($items, 'page_title'));
        $this->assertSame($this->relativeRoute(name: 'vendor.retail.products.request-restock-list', parameters: ['searchValue' => Str::lower(self::PROBE)]), $items[0]['uri']);
        $this->assertSame($owner->id, (int) $this->restockRecord(restockProduct: $own)?->seller_id);
    }

    public function test_the_requesting_customers_are_never_indexed_and_a_product_rename_rewrites_the_request(): void
    {
        $product = $this->createProduct(addedBy: ProductRetailService::ADDED_BY_ADMIN, userId: self::SUPER_ADMIN_ID, label: 'house');
        $restockProduct = $this->createRestockRequest(product: $product, withCustomer: true);

        $this->assertStringNotContainsString(Str::lower(self::CUSTOMER_FIRST_NAME), (string) $this->restockRecord(restockProduct: $restockProduct)?->search_text);

        $product->update(['name' => self::PROBE.' renamed']);

        $this->assertSame(Str::lower(self::PROBE.' renamed '.self::VARIANT), $this->restockRecord(restockProduct: $restockProduct)?->title);
    }

    private function createProduct(string $addedBy, int $userId, string $label): Product
    {
        return Product::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => $addedBy,
            'user_id' => $userId,
            'shop_id' => 0,
            'name' => self::PROBE.' '.$label,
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
            'current_stock' => 0,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
        ]);
    }

    private function createRestockRequest(Product $product, bool $withCustomer = false): RestockProduct
    {
        $id = DB::table('restock_products')->insertGetId([
            'product_id' => $product->id,
            'business_module' => BusinessModule::RETAIL,
            'variant' => self::VARIANT,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($withCustomer) {
            $customerId = DB::table('users')->insertGetId([
                'f_name' => self::CUSTOMER_FIRST_NAME,
                'l_name' => 'Probe',
                'phone' => '018'.random_int(10000000, 99999999),
                'email' => 'zqxrestock-'.uniqid().'@example.test',
                'password' => bcrypt(Str::random(16)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('restock_product_customers')->insert(['restock_product_id' => $id, 'customer_id' => $customerId, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->indexAdvancedSearchRecord(modelClass: RestockProduct::class, id: $id);

        return RestockProduct::query()->findOrFail($id);
    }

    private function restockRecord(RestockProduct $restockProduct): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', self::RESTOCK_TYPE)->where('record_id', $restockProduct->id)->first();
    }

    private function adminSearch(): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('admin.v2.advanced-search', ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL, 'type' => self::RESTOCK_TYPE]))
            ->assertOk();
    }

    private function vendorSearch(Seller $seller): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('vendor.advanced-search', ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL, 'type' => self::RESTOCK_TYPE]))
            ->assertOk();
    }

    private function items(TestResponse $response): array
    {
        return collect($response->json('result'))->flatten(depth: 1)->where('type', self::RESTOCK_TYPE)->values()->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function approvedSellers(int $count): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->limit($count)
            ->get()
            ->all();

        if (count($sellers) < $count) {
            $this->markTestSkipped('Test database has fewer than '.$count.' approved sellers with a vendor shop.');
        }

        return $sellers;
    }
}
