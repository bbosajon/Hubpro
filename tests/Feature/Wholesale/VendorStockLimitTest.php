<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\BusinessSettingService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class VendorStockLimitTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;

    private const SYSTEM_STOCK_LIMIT = 10;

    private const VENDOR_STOCK_LIMIT = 50;

    private const CURRENT_STOCK = 30;

    private const API_BASE = 'api/v6/wholesale/seller/products';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinBusinessSettings(settings: [
            BusinessSettingService::STOCK_LIMIT_KEY => self::SYSTEM_STOCK_LIMIT,
            'stock_limit' => self::SYSTEM_STOCK_LIMIT,
        ]);
        Cache::flush();
        RequestMemo::flush();
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_vendor_wholesale_re_order_level_wins_over_the_wholesale_stock_limit(): void
    {
        $businessSettingService = $this->app->make(BusinessSettingService::class);

        $this->assertSame(self::VENDOR_STOCK_LIMIT, $businessSettingService->getVendorStockLimit(vendorStockLimit: self::VENDOR_STOCK_LIMIT));
        $this->assertSame(self::SYSTEM_STOCK_LIMIT, $businessSettingService->getVendorStockLimit(vendorStockLimit: 0));
    }

    #[Test]
    public function the_vendor_limited_stock_list_uses_the_vendor_wholesale_re_order_level(): void
    {
        [$product, $seller] = $this->pinVendorStock(vendorStockLimit: self::VENDOR_STOCK_LIMIT, reorderLevel: null);

        $listPage = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.wholesale.products.stock-limit-list'))
            ->assertOk();

        $this->assertContains($product->id, $listPage->viewData('products')->pluck('id')->all());
        $this->assertSame(self::VENDOR_STOCK_LIMIT, $listPage->viewData('productMeta')[$product->id]['threshold']);
        $this->assertSame('low-stock', $listPage->viewData('productMeta')[$product->id]['stockAlert']);

        $this->actingAs($seller, 'seller')->getJson(route('vendor.wholesale.products.stock-limit-status'))
            ->assertOk()
            ->assertJsonPath('product_count', $listPage->viewData('products')->total());
    }

    #[Test]
    public function without_a_vendor_level_the_vendor_list_falls_back_to_the_wholesale_stock_limit(): void
    {
        [$product, $seller] = $this->pinVendorStock(vendorStockLimit: 0, reorderLevel: null);

        $listPage = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.wholesale.products.stock-limit-list'))
            ->assertOk();

        $this->assertNotContains($product->id, $listPage->viewData('products')->pluck('id')->all());
    }

    #[Test]
    public function the_product_re_order_level_wins_over_the_vendor_level(): void
    {
        [$product, $seller] = $this->pinVendorStock(vendorStockLimit: self::VENDOR_STOCK_LIMIT, reorderLevel: 20);

        $listPage = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.wholesale.products.stock-limit-list'))
            ->assertOk();

        $this->assertNotContains($product->id, $listPage->viewData('products')->pluck('id')->all());
    }

    #[Test]
    public function the_vendor_saves_the_wholesale_re_order_level_on_the_shop_settings(): void
    {
        [, $seller] = $this->pinVendorStock(vendorStockLimit: 0, reorderLevel: null);
        $retailStockLimit = (int) $seller->stock_limit;

        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->post(route('vendor.shop.update-other-settings'), ['wholesale_stock_limit' => 75])
            ->assertSessionHasNoErrors();

        $seller->refresh();
        $this->assertSame(75, (int) $seller->wholesale_stock_limit);
        $this->assertSame($retailStockLimit, (int) $seller->stock_limit);

        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.shop.other-setup'))
            ->assertOk()
            ->assertSee('Wholesale Re-order Level')
            ->assertSee('name="wholesale_stock_limit"', false)
            ->assertSee('value="75"', false);

        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->post(route('vendor.shop.update-other-settings'), ['wholesale_stock_limit' => -1])
            ->assertSessionHasErrors('wholesale_stock_limit');

        $this->assertSame(75, (int) $seller->refresh()->wholesale_stock_limit);
    }

    #[Test]
    public function the_vendor_app_updates_the_level_and_reads_the_stock_limit_status(): void
    {
        [$product, $seller] = $this->pinVendorStock(vendorStockLimit: 0, reorderLevel: null);

        $this->putJson('api/v6/seller/shop', ['wholesale_stock_limit' => self::VENDOR_STOCK_LIMIT], $this->sellerHeaders($seller))
            ->assertOk();

        $this->assertSame(self::VENDOR_STOCK_LIMIT, (int) $seller->refresh()->wholesale_stock_limit);

        $stockOut = $this->getJson(self::API_BASE.'/stock-out?limit=100', $this->sellerHeaders($seller))
            ->assertOk()
            ->assertJsonPath('content.stock_limit', self::VENDOR_STOCK_LIMIT);

        $this->getJson(self::API_BASE.'/stock-limit-status', $this->sellerHeaders($seller))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data.product_count', $stockOut->json('content.pagination.total'));

        $this->assertContains($product->id, array_column($stockOut->json('content.data'), 'id'));
    }

    /** @return array{0: Product, 1: Seller} */
    private function pinVendorStock(int $vendorStockLimit, ?int $reorderLevel): array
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

        Product::query()->whereKey($product->id)->update(['current_stock' => self::CURRENT_STOCK]);
        DB::table('products_wholesale')->where('product_id', $product->id)->update(['reorder_level' => $reorderLevel]);
        DB::table('product_stocks')->where('product_id', $product->id)->update(['qty' => self::CURRENT_STOCK]);
        Seller::query()->whereKey($seller->id)->update(['wholesale_stock_limit' => $vendorStockLimit]);

        return [$product->refresh(), $seller->refresh()];
    }
}
