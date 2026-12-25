<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\ClearanceDiscountType;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class ClearanceDiscountLabelTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_admin_product_view_names_a_running_clearance_discount_as_the_clearance_sale_discount(): void
    {
        $product = $this->inHouseProductWithPercentDiscount();
        $this->runFlatClearanceSale(product: $product, setupBy: 'admin', userId: null);

        $content = $this->adminProductView(product: $product);

        $this->assertMatchesRegularExpression('/<span class="key">Clearance sale discount<\/span>\s*<span>:<\/span>/', $content);
    }

    public function test_the_admin_product_view_keeps_the_discount_label_without_a_clearance_sale(): void
    {
        $product = $this->inHouseProductWithPercentDiscount();
        DB::table('stock_clearance_products')->where('product_id', $product->id)->delete();

        $content = $this->adminProductView(product: $product);

        $this->assertMatchesRegularExpression('/<span class="key">Discount<\/span>\s*<span>:<\/span>\s*5%/', $content);
        $this->assertStringNotContainsString('Clearance sale discount', $content);
    }

    public function test_the_admin_gallery_details_name_a_running_clearance_discount_as_the_clearance_sale_discount(): void
    {
        $product = $this->inHouseProductWithPercentDiscount();
        $this->runFlatClearanceSale(product: $product, setupBy: 'admin', userId: null);

        $content = $this->actingAs($this->masterAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.retail.products.product-gallery-details', ['id' => $product->id]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<td class="py-1 text-nowrap min-w-120">Clearance sale discount<\/td>/', $content);
    }

    public function test_the_vendor_gallery_details_name_a_running_clearance_discount_as_the_clearance_sale_discount(): void
    {
        $product = $this->vendorProductWithPercentDiscount();
        $this->runFlatClearanceSale(product: $product, setupBy: 'vendor', userId: (int) $product->user_id);
        $seller = $this->requireFixture(Seller::query()->find($product->user_id), 'the product owner');

        $content = $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.retail.products.product-gallery-details', ['id' => $product->id]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<td class="py-1 text-nowrap min-w-120">Clearance sale discount<\/td>/', $content);
    }

    private function adminProductView(Product $product): string
    {
        return $this->actingAs($this->masterAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.retail.products.view', ['addedBy' => 'in-house', 'id' => $product->id]))
            ->assertOk()
            ->getContent();
    }

    private function masterAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'a master admin');
    }

    private function inHouseProductWithPercentDiscount(): Product
    {
        $product = $this->requireFixture(
            $this->approvedRetailProducts()
                ->where('added_by', ProductService::ADDED_BY_ADMIN)
                ->first(),
            'an approved in-house retail product with a category',
        );

        return $this->withPercentDiscount(product: $product);
    }

    private function vendorProductWithPercentDiscount(): Product
    {
        $product = $this->requireFixture(
            $this->approvedRetailProducts()
                ->where('added_by', ProductService::ADDED_BY_SELLER)
                ->whereIn('user_id', Seller::query()->where('status', 'approved')->select('id'))
                ->first(),
            'an approved vendor retail product with a category',
        );

        return $this->withPercentDiscount(product: $product);
    }

    private function approvedRetailProducts()
    {
        return Product::query()
            ->businessModule(BusinessModule::RETAIL)
            ->where('status', 1)
            ->where('request_status', ProductService::REQUEST_STATUS_APPROVED)
            ->where('unit_price', '>', 10)
            ->whereHas('category')
            ->whereHas('retailDetail')
            ->orderBy('id');
    }

    private function withPercentDiscount(Product $product): Product
    {
        $product->update(['discount' => 5, 'discount_type' => 'percent']);

        return $product->refresh();
    }

    private function runFlatClearanceSale(Product $product, string $setupBy, ?int $userId): void
    {
        DB::table('stock_clearance_products')->where('product_id', $product->id)->delete();

        $setupId = DB::table('stock_clearance_setups')->insertGetId([
            'setup_by' => $setupBy,
            'user_id' => $userId,
            'shop_id' => $userId === null ? 0 : (int) DB::table('shops')->where('seller_id', $userId)->value('id'),
            'is_active' => 1,
            'discount_type' => ClearanceDiscountType::PRODUCT_WISE,
            'discount_amount' => 0,
            'offer_active_time' => 'always',
            'show_in_homepage' => 0,
            'show_in_homepage_once' => 0,
            'show_in_shop' => 1,
            'duration_start_date' => now()->subDay(),
            'duration_end_date' => now()->addDays(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('stock_clearance_products')->insert([
            'added_by' => $setupBy,
            'user_id' => $userId,
            'shop_id' => 0,
            'setup_id' => $setupId,
            'product_id' => $product->id,
            'is_active' => 1,
            'discount_type' => ClearanceDiscountType::FLAT,
            'discount_amount' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
