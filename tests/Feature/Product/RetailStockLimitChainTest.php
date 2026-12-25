<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductRetail;
use App\Models\Seller;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class RetailStockLimitChainTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const SYSTEM_STOCK_LIMIT = 10;

    private const VENDOR_STOCK_LIMIT = 50;

    private const CURRENT_STOCK = 30;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinStockLimit(stockLimit: self::SYSTEM_STOCK_LIMIT);
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_zero_stock_limit_lists_products_at_or_below_zero_stock(): void
    {
        $this->pinStockLimit(stockLimit: 0);
        $product = $this->pinInHouseProduct(currentStock: -2, variations: []);

        $this->assertTrue($this->isInStockLimitList(product: $product, stockLimit: 0));

        $this->pinInHouseProduct(currentStock: 0, variations: []);
        $this->assertTrue($this->isInStockLimitList(product: $product, stockLimit: 0));

        $this->pinInHouseProduct(currentStock: 1, variations: []);
        $this->assertFalse($this->isInStockLimitList(product: $product, stockLimit: 0));

        $this->pinInHouseProduct(currentStock: 5, variations: [['type' => 'Red', 'qty' => 0], ['type' => 'Blue', 'qty' => 5]]);
        $this->assertTrue($this->isInStockLimitList(product: $product, stockLimit: 0));
    }

    public function test_one_variation_at_the_limit_lists_the_product_while_the_total_is_healthy(): void
    {
        $product = $this->pinInHouseProduct(currentStock: self::CURRENT_STOCK, variations: [['type' => 'Red', 'qty' => self::SYSTEM_STOCK_LIMIT], ['type' => 'Blue', 'qty' => self::CURRENT_STOCK - self::SYSTEM_STOCK_LIMIT]]);

        $this->assertSame(self::SYSTEM_STOCK_LIMIT, (int) $product->retailDetail->lowest_variation_stock);
        $this->assertTrue($this->isInStockLimitList(product: $product, stockLimit: self::SYSTEM_STOCK_LIMIT));

        $this->pinBusinessSetting(type: 'pagination_limit', value: 1000);
        Cache::flush();
        $listPage = $this->actingAsAdmin()->get(route('admin.retail.products.stock-limit-list'))->assertOk();
        $this->assertContains($product->id, $listPage->viewData('products')->pluck('id')->all());

        $this->pinInHouseProduct(currentStock: self::CURRENT_STOCK, variations: [['type' => 'Red', 'qty' => 15], ['type' => 'Blue', 'qty' => 15]]);
        $this->assertFalse($this->isInStockLimitList(product: $product, stockLimit: self::SYSTEM_STOCK_LIMIT));
    }

    public function test_the_lowest_variation_stock_follows_an_order_deduction_and_a_stock_edit(): void
    {
        $product = $this->pinInHouseProduct(currentStock: 22, variations: [['type' => 'Red', 'qty' => 11], ['type' => 'Blue', 'qty' => 11]]);
        $productService = app(ProductRetailService::class);

        $this->assertTrue($productService->deductStockForOrderItem(product: $product->toArray(), variant: 'Red', quantity: 1));
        $this->assertSame(10, $this->lowestVariationStock(product: $product));
        $this->assertTrue($this->isInStockLimitList(product: $product, stockLimit: self::SYSTEM_STOCK_LIMIT));

        $productService->updateStockAndVariation(id: $product->id, currentStock: 40, variation: [['type' => 'Red', 'qty' => 20], ['type' => 'Blue', 'qty' => 20]]);
        $this->assertSame(20, $this->lowestVariationStock(product: $product));
        $this->assertFalse($this->isInStockLimitList(product: $product, stockLimit: self::SYSTEM_STOCK_LIMIT));

        $productService->updateStockAndVariation(id: $product->id, currentStock: 40, variation: []);
        $this->assertNull(ProductRetail::query()->where('product_id', $product->id)->value('lowest_variation_stock'));
    }

    public function test_admin_and_vendor_use_the_vendor_stock_limit_for_a_vendor_product(): void
    {
        [$product, $seller] = $this->pinVendorProduct(vendorStockLimit: self::VENDOR_STOCK_LIMIT);

        $vendorPage = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route('vendor.retail.products.stock-limit-list'))->assertOk();
        $vendorCount = $this->actingAs($seller, 'seller')->getJson(route('vendor.retail.products.stock-limit-status'))->assertOk()->json('product_count');
        $adminIds = app(ProductRetailService::class)->getStockLimitList(stockLimit: self::SYSTEM_STOCK_LIMIT, dataLimit: 'all', filters: ['added_by' => ProductRetailService::ADDED_BY_SELLER, 'seller_id' => $seller->id, 'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL])->pluck('id')->all();

        $this->assertContains($product->id, $vendorPage->viewData('products')->pluck('id')->all());
        $this->assertContains($product->id, $adminIds);
        $this->assertGreaterThanOrEqual(1, $vendorCount);
        $this->assertGreaterThanOrEqual(1, $this->actingAsAdmin()->getJson(route('admin.retail.products.stock-limit-status', ['type' => 'vendor']))->assertOk()->json('product_count'));

        Seller::query()->whereKey($seller->id)->update(['stock_limit' => 0]);

        $this->assertNotContains($product->id, app(ProductRetailService::class)->getStockLimitList(stockLimit: self::SYSTEM_STOCK_LIMIT, dataLimit: 'all', filters: ['added_by' => ProductRetailService::ADDED_BY_SELLER, 'seller_id' => $seller->id])->pluck('id')->all());
    }

    public function test_stock_health_counts_a_low_variation_and_keeps_its_other_figures(): void
    {
        $product = $this->pinInHouseProduct(currentStock: self::CURRENT_STOCK, variations: [['type' => 'Red', 'qty' => 15], ['type' => 'Blue', 'qty' => 15]]);
        $analytics = app(ProductAnalyticsService::class);
        $before = $analytics->getStockHealthSummary(stockLimit: self::SYSTEM_STOCK_LIMIT, businessModule: BusinessModule::RETAIL, addedBy: ProductAnalyticsService::ADDED_BY_ADMIN);

        $this->pinInHouseProduct(currentStock: self::CURRENT_STOCK, variations: [['type' => 'Red', 'qty' => 2], ['type' => 'Blue', 'qty' => 28]]);
        $after = $analytics->getStockHealthSummary(stockLimit: self::SYSTEM_STOCK_LIMIT, businessModule: BusinessModule::RETAIL, addedBy: ProductAnalyticsService::ADDED_BY_ADMIN);

        $this->assertSame($before[ProductAnalyticsService::STOCK_BAND_LOW] + 1, $after[ProductAnalyticsService::STOCK_BAND_LOW]);
        $this->assertSame($before[ProductAnalyticsService::STOCK_BAND_HEALTHY] - 1, $after[ProductAnalyticsService::STOCK_BAND_HEALTHY]);
        $this->assertSame([$before['products'], $before['units'], $before[ProductAnalyticsService::STOCK_BAND_OUT]], [$after['products'], $after['units'], $after[ProductAnalyticsService::STOCK_BAND_OUT]]);

        $row = collect($analytics->getStockList(businessModule: BusinessModule::RETAIL, searchValue: null, dataLimit: 1000, addedBy: ProductAnalyticsService::ADDED_BY_ADMIN, stockLimit: self::SYSTEM_STOCK_LIMIT)->items())->firstWhere('id', $product->id);

        $this->assertSame(ProductAnalyticsService::STOCK_BAND_LOW, $analytics->stockBand(product: $row));
    }

    private function isInStockLimitList(Product $product, int $stockLimit): bool
    {
        return in_array($product->id, app(ProductRetailService::class)->getStockLimitList(stockLimit: $stockLimit, dataLimit: 'all', filters: ['added_by' => $product->added_by])->pluck('id')->all(), true);
    }

    private function lowestVariationStock(Product $product): ?int
    {
        $value = ProductRetail::query()->where('product_id', $product->id)->value('lowest_variation_stock');

        return $value === null ? null : (int) $value;
    }

    private function pinStockLimit(int $stockLimit): void
    {
        $this->pinBusinessSetting(type: 'stock_limit', value: $stockLimit);
        Cache::flush();
        RequestMemo::flush();
    }

    private function pinInHouseProduct(int $currentStock, array $variations): Product
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where('added_by', ProductRetailService::ADDED_BY_ADMIN)
                ->where('product_type', ProductRetailService::PRODUCT_TYPE_PHYSICAL)
                ->whereHas('retailDetail')
                ->orderBy('id')
                ->first(),
            'in-house retail physical product',
        );

        return $this->pinStock(product: $product, currentStock: $currentStock, variations: $variations);
    }

    /** @return array{0: Product, 1: Seller} */
    private function pinVendorProduct(int $vendorStockLimit): array
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where('added_by', ProductRetailService::ADDED_BY_SELLER)
                ->where('product_type', ProductRetailService::PRODUCT_TYPE_PHYSICAL)
                ->whereHas('retailDetail')
                ->whereHas('seller')
                ->orderBy('id')
                ->first(),
            'vendor retail physical product',
        );
        $seller = $this->requireFixture(Seller::query()->find($product->user_id), 'product vendor');

        Product::query()->whereKey($product->id)->update(['request_status' => 1]);
        Seller::query()->whereKey($seller->id)->update(['stock_limit' => $vendorStockLimit]);

        return [$this->pinStock(product: $product, currentStock: self::CURRENT_STOCK, variations: []), $seller->refresh()];
    }

    private function pinStock(Product $product, int $currentStock, array $variations): Product
    {
        Product::query()->whereKey($product->id)->update(['current_stock' => $currentStock]);
        ProductRetail::query()->where('product_id', $product->id)->first()->update([
            'variation' => json_encode(array_map(fn (array $variation): array => [...$variation, 'price' => 10, 'sku' => 'STOCK-'.$variation['type']], $variations)),
        ]);

        return $product->refresh()->load('retailDetail');
    }

    private function actingAsAdmin(): static
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'master admin');

        return $this->actingAs($admin, 'admin')->withSession(['local' => 'en']);
    }
}
