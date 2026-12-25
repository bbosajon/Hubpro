<?php

namespace Tests\Feature\Deal;

use App\Enums\ClearanceDiscountType;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductRetail;
use App\Models\Seller;
use App\Models\StockClearanceSetup;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class ClearanceSaleFixesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;

    private const IN_HOUSE_SELLER_ID = 1;

    private bool $validatesPassportKeyPermissions = false;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Storage::fake('public');
        $this->validatesPassportKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatesPassportKeyPermissions;
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_admin_clearance_actions_leave_a_vendors_clearance_row_alone(): void
    {
        $this->adminSetupId();
        $seller = $this->seller();
        $productId = $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER);
        $rowId = $this->insertClearanceRow(productId: $productId, addedBy: 'vendor', userId: $seller->id, setupId: $this->vendorSetupId(seller: $seller), discountAmount: 2);
        $admin = Admin::query()->findOrFail(1);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.retail.deal.clearance-sale.update-discount'), ['product_id' => $productId, 'discount_type' => 'flat', 'discount_amount' => 1])
            ->assertJsonPath('status', 0);
        $this->actingAs($admin, 'admin')
            ->post(route('admin.retail.deal.clearance-sale.product-status-update'), ['product_id' => $productId, 'status' => 0])
            ->assertJsonPath('status', 0);
        $this->actingAs($admin, 'admin')
            ->delete(route('admin.retail.deal.clearance-sale.clearance-delete', ['product_id' => $productId]))
            ->assertRedirect();

        $row = DB::table('stock_clearance_products')->where('id', $rowId)->first();
        $this->assertNotNull($row);
        $this->assertEquals(2, (float) $row->discount_amount);
        $this->assertSame(1, (int) $row->is_active);
    }

    public function test_admin_clearance_actions_still_change_an_in_house_clearance_row(): void
    {
        $setupId = $this->adminSetupId();
        $productId = $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: 'admin');
        $rowId = $this->insertClearanceRow(productId: $productId, addedBy: 'admin', userId: null, setupId: $setupId, discountAmount: 2);
        $admin = Admin::query()->findOrFail(1);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.retail.deal.clearance-sale.update-discount'), ['product_id' => $productId, 'discount_type' => 'percentage', 'discount_amount' => 15])
            ->assertJsonPath('status', 1);
        $this->actingAs($admin, 'admin')
            ->post(route('admin.retail.deal.clearance-sale.product-status-update'), ['product_id' => $productId, 'status' => 0])
            ->assertJsonPath('status', 1);

        $row = DB::table('stock_clearance_products')->where('id', $rowId)->first();
        $this->assertEquals(15, (float) $row->discount_amount);
        $this->assertSame(0, (int) $row->is_active);

        $this->actingAs($admin, 'admin')
            ->delete(route('admin.retail.deal.clearance-sale.clearance-delete', ['product_id' => $productId]))
            ->assertRedirect();
        $this->assertFalse(DB::table('stock_clearance_products')->where('id', $rowId)->exists());
    }

    public function test_a_flat_discount_is_compared_with_variation_prices_in_the_same_currency(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'BDT');
        $service = app(StockClearanceProductService::class);
        $config = new StockClearanceSetup(['discount_type' => ClearanceDiscountType::PRODUCT_WISE]);
        $product = $this->productWithVariationPrices(prices: [20, 30]);

        $this->assertNull($service->validateDiscount(product: $product, config: $config, discountType: ClearanceDiscountType::FLAT, discountAmount: 840));
        $this->assertSame(
            StockClearanceProductService::REASON_ABOVE_VARIATION_PRICE,
            $service->validateDiscount(product: $product, config: $config, discountType: ClearanceDiscountType::FLAT, discountAmount: 2100),
        );
    }

    public function test_deleting_a_product_removes_its_clearance_row_from_admin_vendor_and_api(): void
    {
        $seller = $this->seller();
        $vendorSetupId = $this->vendorSetupId(seller: $seller);

        $adminProductId = $this->insertProduct(sellerId: self::IN_HOUSE_SELLER_ID, addedBy: 'admin');
        $this->insertClearanceRow(productId: $adminProductId, addedBy: 'admin', userId: null, setupId: $this->adminSetupId(), discountAmount: 1);
        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->delete(route('admin.retail.products.delete', ['id' => $adminProductId]))
            ->assertRedirect();

        $vendorProductId = $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER);
        $this->insertClearanceRow(productId: $vendorProductId, addedBy: 'vendor', userId: $seller->id, setupId: $vendorSetupId, discountAmount: 1);
        $this->actingAs($seller, 'seller')
            ->delete(route('vendor.retail.products.delete', ['id' => $vendorProductId]))
            ->assertRedirect();

        $apiProductId = $this->insertProduct(sellerId: $seller->id, addedBy: ProductService::ADDED_BY_SELLER);
        $this->insertClearanceRow(productId: $apiProductId, addedBy: 'vendor', userId: $seller->id, setupId: $vendorSetupId, discountAmount: 1);
        $this->deleteJson('api/v6/seller/products/'.$apiProductId, [], [...$this->sellerHeaders($seller), 'lang' => 'en'])->assertOk();

        foreach ([$adminProductId, $vendorProductId, $apiProductId] as $productId) {
            $this->assertNull(Product::query()->withoutGlobalScopes()->find($productId));
            $this->assertFalse(DB::table('stock_clearance_products')->where('product_id', $productId)->exists(), 'clearance row left for product '.$productId);
        }
    }

    public function test_the_priority_setup_saves_hide_temporarily_closed_shops(): void
    {
        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->post(route('admin.retail.deal.clearance-sale.priority-setup-config'), [
                'custom_sorting_status' => 1,
                'sort_by' => 'latest_created',
                'out_of_stock_product' => 'desc',
                'temporary_close_sorting' => 'hide',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $stored = json_decode((string) DB::table('business_settings')->where('type', 'stock_clearance_product_list_priority')->value('value'), true);
        $this->assertSame('hide', $stored['temporary_close_sorting']);
    }

    private function productWithVariationPrices(array $prices): Product
    {
        $product = new Product(['unit_price' => max($prices)]);
        $variations = array_map(static fn (float|int $price, int $index): array => ['type' => 'V'.$index, 'price' => $price, 'sku' => 'CLR-'.$index, 'qty' => 5], $prices, array_keys($prices));
        $product->setRelation('retailDetail', new ProductRetail(['variation' => json_encode($variations)]));

        return $product;
    }

    private function adminSetupId(): int
    {
        $existing = DB::table('stock_clearance_setups')->where('setup_by', 'admin')->value('id');
        if ($existing !== null) {
            DB::table('stock_clearance_setups')->where('id', $existing)->update(['discount_type' => ClearanceDiscountType::PRODUCT_WISE]);

            return (int) $existing;
        }

        return $this->insertSetup(setupBy: 'admin', userId: null, shopId: 0);
    }

    private function vendorSetupId(Seller $seller): int
    {
        $existing = DB::table('stock_clearance_setups')->where(['setup_by' => 'vendor', 'user_id' => $seller->id])->value('id');

        return $existing !== null
            ? (int) $existing
            : $this->insertSetup(setupBy: 'vendor', userId: $seller->id, shopId: (int) DB::table('shops')->where('seller_id', $seller->id)->value('id'));
    }

    private function insertSetup(string $setupBy, ?int $userId, int $shopId): int
    {
        return DB::table('stock_clearance_setups')->insertGetId([
            'setup_by' => $setupBy,
            'user_id' => $userId,
            'shop_id' => $shopId,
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
    }

    private function insertClearanceRow(int $productId, string $addedBy, ?int $userId, int $setupId, float $discountAmount): int
    {
        return DB::table('stock_clearance_products')->insertGetId([
            'added_by' => $addedBy,
            'user_id' => $userId,
            'shop_id' => 0,
            'setup_id' => $setupId,
            'product_id' => $productId,
            'is_active' => 1,
            'discount_type' => ClearanceDiscountType::FLAT,
            'discount_amount' => $discountAmount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(int $sellerId, string $addedBy): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => $addedBy,
            'user_id' => $sellerId,
            'name' => 'Clearance fix '.uniqid(),
            'slug' => 'clearance-fix-'.uniqid(),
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
