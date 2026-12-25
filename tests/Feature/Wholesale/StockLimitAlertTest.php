<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\BusinessSettingService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class StockLimitAlertTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;

    private const STOCK_LIMIT = 10;

    private const STATUS_SPAN = 'id="get-stock-limit-status"';

    private const MULTIPLE_PRODUCTS_MESSAGE = 'data-message-for-multiple-products=":count products have low stock"';

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinBusinessSetting(type: BusinessSettingService::STOCK_LIMIT_KEY, value: self::STOCK_LIMIT);
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_wholesale_alert_counts_and_opens_the_wholesale_limited_stock_list(): void
    {
        $this->lowerStockOf(product: $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN));

        $listPage = $this->actingAsAdmin()->get(route('admin.wholesale.products.stock-limit-list'))->assertOk();

        $listPage->assertSee('data-action="'.route('admin.wholesale.products.stock-limit-status').'"', false)
            ->assertSee('data-stock-limit-page="'.route('admin.wholesale.products.stock-limit-list').'"', false)
            ->assertSee('data-module="'.BusinessModule::WHOLESALE.'" data-module-label="Wholesale"', false)
            ->assertSee(self::MULTIPLE_PRODUCTS_MESSAGE, false)
            ->assertDontSee(route('admin.retail.products.stock-limit-status', ['type' => 'in_house']), false)
            ->assertDontSee(route('admin.retail.products.stock-limit-list'), false);

        $this->actingAsAdmin()->getJson(route('admin.wholesale.products.stock-limit-status'))
            ->assertOk()
            ->assertJsonPath('product_count', $listPage->viewData('products')->total());
    }

    #[Test]
    public function the_admin_retail_pages_keep_the_retail_alert(): void
    {
        $this->actingAsAdmin()->get(route('admin.retail.products.stock-limit-list'))
            ->assertOk()
            ->assertSee('data-action="'.route('admin.retail.products.stock-limit-status', ['type' => 'in_house']).'"', false)
            ->assertSee('data-stock-limit-page="'.route('admin.retail.products.stock-limit-list').'"', false)
            ->assertSee('data-module="'.BusinessModule::RETAIL.'" data-module-label="Retail"', false)
            ->assertSee(self::MULTIPLE_PRODUCTS_MESSAGE, false)
            ->assertDontSee(route('admin.wholesale.products.stock-limit-status'), false)
            ->assertDontSee(route('admin.wholesale.products.stock-limit-list'), false);
    }

    #[Test]
    public function the_admin_wholesale_dashboard_names_the_wholesale_alert(): void
    {
        $this->actingAsAdmin()->get(route('admin.wholesale.dashboard.index'))
            ->assertOk()
            ->assertSee('data-module="'.BusinessModule::WHOLESALE.'" data-module-label="Wholesale"', false)
            ->assertSee('data-stock-limit-page="'.route('admin.wholesale.products.stock-limit-list').'"', false);
    }

    #[Test]
    public function an_admin_without_wholesale_catalog_gets_no_alert_on_wholesale_pages(): void
    {
        $employee = $this->employeeHolding(permissions: ['wholesale.dashboard', 'retail.catalog']);

        $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.wholesale.dashboard.index'))
            ->assertOk()
            ->assertDontSee(self::STATUS_SPAN, false)
            ->assertDontSee(route('admin.retail.products.stock-limit-list'), false);
    }

    #[Test]
    public function the_admin_auction_pages_show_no_stock_alert(): void
    {
        $this->enableAuctionAddon();

        $this->actingAsAdmin()->get(route('admin.auction.dashboard.index'))
            ->assertOk()
            ->assertDontSee(self::STATUS_SPAN, false)
            ->assertDontSee('id="get-product-stock-view"', false)
            ->assertDontSee(route('admin.retail.products.stock-limit-list'), false);
    }

    #[Test]
    public function the_vendor_auction_pages_show_no_stock_alert(): void
    {
        $this->enableAuctionAddon();
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved vendor');

        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.auction.dashboard.index'))
            ->assertOk()
            ->assertDontSee(self::STATUS_SPAN, false)
            ->assertDontSee(route('vendor.retail.products.stock-limit-list'), false);
    }

    #[Test]
    public function the_vendor_retail_pages_keep_the_retail_alert(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved vendor');

        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.retail.products.stock-limit-list'))
            ->assertOk()
            ->assertSee('data-action="'.route('vendor.retail.products.stock-limit-status').'"', false)
            ->assertSee('data-stock-limit-page="'.route('vendor.retail.products.stock-limit-list').'"', false)
            ->assertSee('data-module="'.BusinessModule::RETAIL.'" data-module-label="Retail"', false)
            ->assertSee(self::MULTIPLE_PRODUCTS_MESSAGE, false)
            ->assertDontSee(route('vendor.wholesale.products.stock-limit-list'), false);
    }

    #[Test]
    public function the_vendor_wholesale_alert_counts_and_opens_the_wholesale_limited_stock_list(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER);
        $seller = $this->requireFixture(Seller::query()->find($product->user_id), 'product vendor');
        $this->lowerStockOf(product: $product);

        $listPage = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.wholesale.products.stock-limit-list'))
            ->assertOk();

        $listPage->assertSee('data-action="'.route('vendor.wholesale.products.stock-limit-status').'"', false)
            ->assertSee('data-stock-limit-page="'.route('vendor.wholesale.products.stock-limit-list').'"', false)
            ->assertSee('data-module="'.BusinessModule::WHOLESALE.'" data-module-label="Wholesale"', false)
            ->assertSee(self::MULTIPLE_PRODUCTS_MESSAGE, false)
            ->assertDontSee(route('vendor.retail.products.stock-limit-status'), false)
            ->assertDontSee(route('vendor.retail.products.stock-limit-list'), false);

        $this->actingAs($seller, 'seller')->getJson(route('vendor.wholesale.products.stock-limit-status'))
            ->assertOk()
            ->assertJsonPath('product_count', $listPage->viewData('products')->total());
    }

    #[Test]
    public function the_admin_dashboard_gmv_card_opens_the_wholesale_sales_overview(): void
    {
        $this->actingAsAdmin()->get(route('admin.wholesale.dashboard.index'))
            ->assertOk()
            ->assertViewHas('analyticsCards', fn (array $cards): bool => $cards[1]['url'] === route('admin.analytics.sales-overview', ['business_module' => BusinessModule::WHOLESALE]));
    }

    private function lowerStockOf(Product $product): void
    {
        Product::query()->whereKey($product->id)->update(['current_stock' => 0]);
    }

    private function actingAsAdmin(): static
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'master admin');

        return $this->actingAs($admin, 'admin')->withSession(['local' => 'en']);
    }

    private function enableAuctionAddon(): void
    {
        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $this->pinBusinessSettings(settings: ['auction_feature_status' => 1, 'wallet_status' => 1]);
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Stock limit alert probe role',
            'module_access' => json_encode($permissions),
            'status' => 1,
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'Stock limit alert probe employee',
            'email' => 'stock-limit-alert-probe-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('stock-limit-alert-probe'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function wholesaleProduct(string $addedBy): Product
    {
        return $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::WHOLESALE)
                ->where('added_by', $addedBy)
                ->whereHas('wholesaleDetail')
                ->orderBy('id')
                ->first(),
            'wholesale product added by '.$addedBy,
        );
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
