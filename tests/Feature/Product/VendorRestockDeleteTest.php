<?php

namespace Tests\Feature\Product;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Seller;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorRestockDeleteTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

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

    public function test_a_vendor_deletes_a_restock_request_for_its_own_product_with_its_customers(): void
    {
        $seller = $this->seller();
        $restockId = $this->insertRestockRequest(productId: $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER));

        $this->actingAs($seller, 'seller')
            ->delete(route('vendor.retail.products.restock-delete', ['id' => $restockId]))
            ->assertRedirect();

        $this->assertFalse(DB::table('restock_products')->where('id', $restockId)->exists());
        $this->assertFalse(DB::table('restock_product_customers')->where('restock_product_id', $restockId)->exists());
    }

    public function test_a_vendor_cannot_delete_a_restock_request_for_another_owners_product(): void
    {
        $seller = $this->seller();
        $foreignRestockId = $this->insertRestockRequest(productId: $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: 'admin'));

        $this->actingAs($seller, 'seller')
            ->delete(route('vendor.retail.products.restock-delete', ['id' => $foreignRestockId]))
            ->assertRedirect();

        $this->assertTrue(DB::table('restock_products')->where('id', $foreignRestockId)->exists());
        $this->assertTrue(DB::table('restock_product_customers')->where('restock_product_id', $foreignRestockId)->exists());
    }

    private function insertRestockRequest(int $productId): int
    {
        $restockId = DB::table('restock_products')->insertGetId([
            'product_id' => $productId,
            'variant' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('restock_product_customers')->insert([
            'restock_product_id' => $restockId,
            'customer_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $restockId;
    }

    private function insertProduct(int $sellerId, string $addedBy): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Vendor restock delete '.uniqid(),
            'slug' => 'vendor-restock-delete-'.uniqid(),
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
