<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorStockHealthBuilder;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\BusinessSettingService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Utils\ProductListView;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class StockLimitChainTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;

    private const SYSTEM_STOCK_LIMIT = 10;

    private const VENDOR_STOCK_LIMIT = 50;

    private const CURRENT_STOCK = 30;

    private const API_STOCK_OUT = 'api/v6/wholesale/seller/products/stock-out?limit=500';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinStockLimit(stockLimit: self::SYSTEM_STOCK_LIMIT);
        $this->pinBusinessSetting(type: 'pagination_limit', value: 500);
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_admin_and_vendor_screens_give_a_vendor_product_the_vendor_level(): void
    {
        [$product, $seller] = $this->pinVendorProduct(vendorStockLimit: self::VENDOR_STOCK_LIMIT, reorderLevel: null, variationStocks: []);

        $this->assertSame(self::VENDOR_STOCK_LIMIT, $this->vendorListThreshold(seller: $seller, product: $product));
        $this->assertSame(ProductListView::STOCK_LOW, $this->adminVendorListAlert(seller: $seller, product: $product));
        $this->assertSame(ProductListView::STOCK_LOW, $this->adminVendorTabAlert(seller: $seller, product: $product));
        $this->assertSame(self::VENDOR_STOCK_LIMIT, $this->systemThreshold(product: $product));
    }

    public function test_the_product_level_wins_over_the_vendor_and_the_global_limit(): void
    {
        $this->pinStockLimit(stockLimit: self::VENDOR_STOCK_LIMIT);
        [$product, $seller] = $this->pinVendorProduct(vendorStockLimit: self::VENDOR_STOCK_LIMIT, reorderLevel: 20, variationStocks: []);

        $this->assertNull($this->vendorListThreshold(seller: $seller, product: $product));
        $this->assertNull($this->adminVendorListAlert(seller: $seller, product: $product));
        $this->assertSame(20, $this->systemThreshold(product: $product));
    }

    public function test_a_blank_or_zero_product_level_falls_back_to_the_vendor_then_the_global_limit(): void
    {
        foreach ([null, 0] as $reorderLevel) {
            [$product, $seller] = $this->pinVendorProduct(vendorStockLimit: self::VENDOR_STOCK_LIMIT, reorderLevel: $reorderLevel, variationStocks: []);

            $this->assertSame(self::VENDOR_STOCK_LIMIT, $this->systemThreshold(product: $product));
            $this->assertSame(self::VENDOR_STOCK_LIMIT, $this->vendorListThreshold(seller: $seller, product: $product));

            Seller::query()->whereKey($seller->id)->update(['wholesale_stock_limit' => 0]);

            $this->assertSame(self::SYSTEM_STOCK_LIMIT, $this->systemThreshold(product: $product));
            $this->assertNull($this->vendorListThreshold(seller: $seller, product: $product));
        }
    }

    public function test_one_variation_at_the_limit_flags_the_product_while_the_total_is_healthy(): void
    {
        [$product, $seller] = $this->pinVendorProduct(vendorStockLimit: 0, reorderLevel: null, variationStocks: [self::SYSTEM_STOCK_LIMIT, self::CURRENT_STOCK - self::SYSTEM_STOCK_LIMIT]);
        $counts = app(ProductWholesaleService::class)->getStockStatusCounts(stockLimit: self::SYSTEM_STOCK_LIMIT, filters: ['added_by' => ProductWholesaleService::ADDED_BY_SELLER, 'seller_id' => $seller->id]);

        $this->assertSame(self::SYSTEM_STOCK_LIMIT, $this->vendorListThreshold(seller: $seller, product: $product));
        $this->assertSame(ProductListView::STOCK_LOW, $this->adminVendorListAlert(seller: $seller, product: $product));
        $this->assertContains($product->id, array_column($this->getJson(self::API_STOCK_OUT, $this->sellerHeaders($seller))->assertOk()->json('content.data'), 'id'));
        $this->assertGreaterThanOrEqual(1, $counts['low_stock']);

        DB::table('product_stocks')->where('product_id', $product->id)->update(['qty' => self::CURRENT_STOCK / 2]);

        $this->assertNull($this->vendorListThreshold(seller: $seller, product: $product));
        $this->assertNull($this->adminVendorListAlert(seller: $seller, product: $product));
        $this->assertSame($counts['low_stock'] - 1, app(ProductWholesaleService::class)->getStockStatusCounts(stockLimit: self::SYSTEM_STOCK_LIMIT, filters: ['added_by' => ProductWholesaleService::ADDED_BY_SELLER, 'seller_id' => $seller->id])['low_stock']);
    }

    public function test_a_zero_limit_lists_products_at_or_below_zero_stock(): void
    {
        $this->pinStockLimit(stockLimit: 0);
        [$product, $seller] = $this->pinVendorProduct(vendorStockLimit: 0, reorderLevel: null, variationStocks: [0, self::CURRENT_STOCK]);

        $this->assertSame(0, $this->vendorListThreshold(seller: $seller, product: $product));

        DB::table('product_stocks')->where('product_id', $product->id)->update(['qty' => self::CURRENT_STOCK]);

        $this->assertNull($this->vendorListThreshold(seller: $seller, product: $product));

        DB::table('product_stocks')->where('product_id', $product->id)->delete();
        Product::query()->whereKey($product->id)->update(['current_stock' => -1]);

        $this->assertSame(0, $this->vendorListThreshold(seller: $seller, product: $product));
        $this->assertSame(ProductListView::STOCK_OUT, $this->adminVendorListAlert(seller: $seller, product: $product));
    }

    public function test_stock_health_follows_the_wholesale_chain_and_keeps_its_other_figures(): void
    {
        [$product, $seller] = $this->pinVendorProduct(vendorStockLimit: 0, reorderLevel: null, variationStocks: []);
        $builder = app(VendorStockHealthBuilder::class);
        $before = [
            'wholesale' => $builder->stockHealthSummary(sellerId: $seller->id, module: BusinessModule::WHOLESALE),
            'all' => $builder->stockHealthSummary(sellerId: $seller->id, module: null),
        ];

        DB::table('products_wholesale')->where('product_id', $product->id)->update(['reorder_level' => self::CURRENT_STOCK + 10]);

        foreach (['wholesale' => BusinessModule::WHOLESALE, 'all' => null] as $key => $module) {
            $after = $builder->stockHealthSummary(sellerId: $seller->id, module: $module);

            $this->assertSame($before[$key][ProductAnalyticsService::STOCK_BAND_LOW] + 1, $after[ProductAnalyticsService::STOCK_BAND_LOW]);
            $this->assertSame([$before[$key]['products'], $before[$key]['units'], $before[$key][ProductAnalyticsService::STOCK_BAND_OUT]], [$after['products'], $after['units'], $after[ProductAnalyticsService::STOCK_BAND_OUT]]);
        }

        $row = collect($builder->getStockList(sellerId: $seller->id, module: BusinessModule::WHOLESALE, searchValue: null, dataLimit: 500)->items())->firstWhere('id', $product->id);

        $this->assertSame(ProductAnalyticsService::STOCK_BAND_LOW, app(ProductAnalyticsService::class)->stockBand(product: $row));
    }

    private function pinStockLimit(int $stockLimit): void
    {
        $this->pinBusinessSettings(settings: [
            BusinessSettingService::STOCK_LIMIT_KEY => $stockLimit,
            'stock_limit' => $stockLimit,
        ]);
        Cache::flush();
        RequestMemo::flush();
    }

    private function systemThreshold(Product $product): int
    {
        return app(ProductWholesaleService::class)->getStockLevels(productIds: [$product->id], stockLimit: app(BusinessSettingService::class)->getStockLimit())[$product->id]['threshold'];
    }

    private function vendorListThreshold(Seller $seller, Product $product): ?int
    {
        $listPage = $this->actingAs($seller->refresh(), 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.wholesale.products.stock-limit-list'))
            ->assertOk();

        $isListed = in_array($product->id, $listPage->viewData('products')->pluck('id')->all(), true);

        $this->actingAs($seller, 'seller')->getJson(route('vendor.wholesale.products.stock-limit-status'))
            ->assertOk()
            ->assertJsonPath('product_count', $listPage->viewData('products')->total());

        return $isListed ? $listPage->viewData('productMeta')[$product->id]['threshold'] : null;
    }

    private function adminVendorListAlert(Seller $seller, Product $product): ?string
    {
        $listPage = $this->actingAsAdmin()
            ->get(route('admin.wholesale.products.vendor-list', ['status' => ProductWholesaleService::REQUEST_STATE_APPROVED, 'filter_vendor_id' => $seller->id]))
            ->assertOk();

        return $listPage->viewData('productMeta')[$product->id]['stockAlert'];
    }

    private function adminVendorTabAlert(Seller $seller, Product $product): ?string
    {
        $tabPage = $this->actingAsAdmin()
            ->get(route('admin.people.vendors.view.wholesale', ['id' => $seller->id, 'tab' => 'product']))
            ->assertOk();

        return $tabPage->viewData('productMeta')[$product->id]['stockAlert'];
    }

    private function actingAsAdmin(): static
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'master admin');

        return $this->actingAs($admin, 'admin')->withSession(['local' => 'en']);
    }

    /** @return array{0: Product, 1: Seller} */
    private function pinVendorProduct(int $vendorStockLimit, ?int $reorderLevel, array $variationStocks): array
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::WHOLESALE)
                ->where('added_by', ProductWholesaleService::ADDED_BY_SELLER)
                ->where('product_type', 'physical')
                ->whereHas('wholesaleDetail')
                ->whereHas('seller')
                ->orderBy('id')
                ->first(),
            'vendor wholesale physical product',
        );
        $seller = $this->requireFixture(Seller::query()->find($product->user_id), 'product vendor');

        Product::query()->whereKey($product->id)->update(['current_stock' => self::CURRENT_STOCK, 'request_status' => 1, 'status' => 1]);
        DB::table('products_wholesale')->where('product_id', $product->id)->update(['reorder_level' => $reorderLevel]);
        DB::table('product_stocks')->where('product_id', $product->id)->delete();
        DB::table('product_stocks')->insert(array_map(fn (int $index, int $quantity): array => [
            'product_id' => $product->id,
            'variant' => 'Variant'.$index,
            'sku' => 'STOCK-CHAIN-'.$index,
            'price' => 10,
            'qty' => $quantity,
        ], array_keys($variationStocks), $variationStocks));
        Seller::query()->whereKey($seller->id)->update(['wholesale_stock_limit' => $vendorStockLimit]);

        return [$product->refresh(), $seller->refresh()];
    }
}
