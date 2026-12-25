<?php

namespace Tests\Feature\Analytics;

use App\Models\Admin;
use App\Models\Seller;
use App\Utils\AnalyticsMenu;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OldReportRemovalTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const REMOVED_ROUTES = [
        'admin.report.retail.admin-earning',
        'admin.report.retail.earning',
        'admin.report.retail.inhouse-product-sale',
        'admin.report.retail.vendor-report',
        'admin.report.retail.order',
        'admin.report.retail.all-product',
        'admin.report.retail.transaction.order-transaction-list',
        'admin.report.retail.transaction.pdf-order-wise-transaction',
        'admin.report.auction.inhouse-auction-sales',
        'admin.report.auction.vendor-auction-sales',
        'admin.report.auction.get-tax-report',
        'admin.report.auction.admin-tax-report-export',
        'admin.report.auction.vendor-wise-taxes',
        'admin.report.auction.vendor-tax',
        'admin.report.auction.customer-wise-taxes',
        'admin.report.auction.customer-tax',
        'vendor.report.retail.transaction.order-list',
        'vendor.report.retail.transaction.pdf-order-wise-transaction',
        'vendor.report.retail.all-product',
        'vendor.report.retail.order-report',
        'vendor.report.retail.get-vat-report',
        'admin.report.retail.vendor-earning',
        'admin.report.retail.transaction.wallet-bonus',
        'admin.report.customer-option-search',
        'admin.report.wholesale.inhouse-product-sale',
        'admin.report.wholesale.vendor-report',
        'admin.report.wholesale.transaction.order-transaction-list',
        'admin.report.wholesale.transaction.expense-transaction-list',
        'admin.report.wholesale.transaction.refund-transaction-list',
        'vendor.report.retail.transaction.expense-list',
        'vendor.report.retail.transaction.pdf-order-wise-expense-transaction',
        'admin.report.retail.transaction.expense-transaction-list',
        'admin.report.retail.transaction.refund-transaction-list',
        'vendor.report.retail.stock-product-report',
        'vendor.report.retail.product-stock-export',
        'vendor.export-history.index',
        'vendor.export-history.download',
        'vendor.export-history.retry',
        'vendor.report.wholesale.transaction.expense-list',
        'vendor.report.wholesale.stock-product-report',
        'vendor.report.wholesale.order-report',
        'vendor.report.wholesale.get-vat-report',
        'vendor.report.wholesale.get-vat-report-export',
        'admin.report.wholesale.admin-earning',
        'admin.report.wholesale.vendor-earning',
        'vendor.report.wholesale.transaction.order-list',
        'vendor.report.wholesale.all-product',
        'admin.report.wholesale.order',
        'admin.report.wholesale.all-product',
        'admin.report.retail.stock.product-stock',
        'admin.report.retail.stock.product-in-wishlist',
        'admin.report.wholesale.stock.product-stock',
        'admin.report.wholesale.get-tax-report',
        'admin.report.wholesale.get-tax-details',
        'admin.report.retail.get-tax-report',
        'admin.report.retail.vendor-wise-taxes',
        'admin.report.retail.vendor-tax',
        'admin.report.wholesale.vendor-wise-taxes',
        'admin.report.wholesale.stock.product-in-wishlist',
        'admin.report.wholesale.stock.wishlist-product-export',
        'admin.report.vendor-option-search',
        'vendor.analytics.export-history',
        'vendor.analytics.export-history.download',
        'vendor.analytics.export-history.retry',
        'admin.analytics.export-history',
        'admin.analytics.export-history.download',
        'admin.analytics.export-history.retry',
        'admin.report.auction.exports.index',
        'admin.report.auction.exports.download',
        'admin.report.auction.exports.legacy-redirect',
    ];

    private const KEPT_ROUTES = [
        'admin.report.shop-option-search',
        'admin.report.retail.get-tax-details',
        'admin.report.retail.get-tax-details-export',
        'admin.report.retail.admin-tax-report-export',
        'admin.report.retail.vendor-tax-export',
        'admin.report.retail.vendor-wise-tax-export',
        'admin.report.retail.transaction.unapplied-payments.index',
        'admin.report.retail.transaction.unapplied-payments.mark-refunded',
        'admin.report.retail.transaction.ledger-outbox.index',
        'vendor.report.retail.get-vat-report-export',
    ];

    private const KEPT_AUCTION_ROUTES = [
        'admin.report.auction.get-tax-details',
        'admin.report.auction.get-tax-details-export',
        'admin.report.auction.customer-wise-tax-export',
    ];

    private const LEDGER_TOOL_KEYS = ['unapplied-payments', 'ledger-outbox'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_removed_old_report_routes_are_gone(): void
    {
        foreach (self::REMOVED_ROUTES as $routeName) {
            $this->assertFalse(Route::has($routeName), $routeName);
        }
    }

    public function test_the_routes_other_pages_rely_on_are_kept(): void
    {
        foreach (self::KEPT_ROUTES as $routeName) {
            $this->assertTrue(Route::has($routeName), $routeName);
        }
    }

    public function test_the_auction_tax_routes_used_by_analytics_are_kept(): void
    {
        if (! Route::has('admin.report.auction.get-tax-details')) {
            $this->markTestSkipped('Auction addon routes are not registered.');
        }

        foreach (self::KEPT_AUCTION_ROUTES as $routeName) {
            $this->assertTrue(Route::has($routeName), $routeName);
        }
    }

    public function test_the_old_report_area_is_gone(): void
    {
        $this->assertArrayNotHasKey('report', config('business_modules.common'));
        $this->assertNull(config('business_modules.report_module_switch_pages'));
        $this->assertFalse(function_exists('reportMenuSections'));
        $this->assertFalse(function_exists('reportModuleRoute'));
        $this->assertFalse(view()->exists('layouts.admin.partials.v2.sidebar.areas._report'));
        $this->assertFalse(view()->exists('layouts.admin.partials.v2.rail.areas._report'));
        $this->assertFalse(view()->exists('layouts.vendor.partials.v2.sidebar.areas._report'));
        $this->assertFileDoesNotExist(base_path('Modules/TaxModule/Addon/vendor_tax_report_routes.php'));
        $this->assertFileDoesNotExist(base_path('Modules/TaxModule/Addon/tax_report_routes.php'));
    }

    public function test_the_ledger_tools_are_not_listed_in_the_analytics_menu(): void
    {
        $this->actingAs($this->admin(), 'admin');
        $this->app->instance('request', Request::create('/admin/analytics/financial'));

        $financeKeys = array_column(collect(AnalyticsMenu::sections())->firstWhere('key', AnalyticsMenu::SECTION_FINANCE)['items'], 'key');

        foreach (self::LEDGER_TOOL_KEYS as $key) {
            $this->assertNotContains($key, $financeKeys);
        }
    }

    public function test_the_ledger_tool_pages_light_the_analytics_area(): void
    {
        $this->app->instance('request', Request::create('/admin/report/retail/transaction/unapplied-payments'));

        $this->assertSame('analytics', businessModuleManager()->activeArea()->key);
    }

    public function test_the_tax_details_drill_down_lights_the_analytics_area(): void
    {
        $this->app->instance('request', Request::create('/admin/report/retail/get-tax-details'));

        $this->assertSame('analytics', businessModuleManager()->activeArea()->key);
    }

    public function test_export_history_is_no_longer_listed_in_the_vendor_analytics_menu(): void
    {
        $this->actingAs($this->seller(), 'seller');
        $this->app->instance('request', Request::create('/vendor/analytics/sales'));

        $sections = AnalyticsMenu::sections(panel: AnalyticsMenu::PANEL_VENDOR);
        $itemKeys = collect($sections)->pluck('items')->flatten(depth: 1)->pluck('key')->all();

        $this->assertNotContains('vendor-analytics-exports', config('business_modules.common.analytics.panels.vendor.sections'));
        $this->assertNotContains('vendor-analytics-exports', array_column($sections, 'key'));
        $this->assertNotSame([], $itemKeys);
        $this->assertNotContains('export-history', $itemKeys);
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function seller(): Seller
    {
        return $this->requireFixture(Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->first(), 'approved vendor');
    }
}
