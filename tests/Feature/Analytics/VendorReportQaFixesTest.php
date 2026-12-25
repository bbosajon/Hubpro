<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Http\Controllers\Vendor\Analytics\ModulePerformanceController;
use App\Http\Controllers\Vendor\Analytics\OrderController;
use App\Http\Controllers\Vendor\Analytics\SalesController;
use App\Http\Controllers\Vendor\Analytics\StockHealthController;
use App\Http\Controllers\Vendor\Analytics\StoreOverviewController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class VendorReportQaFixesTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const FULL_MONEY = '/^-?\D*[\d,]+\.\d{2}\D*$/u';

    private const KPI_MONEY = '/^-?\D*(\d{1,3}(,\d{3})*\.\d{2}|\d{1,3}\.\d{2}[MB])\D*$/u';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        Cache::flush();
        session(['local' => 'en']);
        $this->actingAs($this->seedVendorReportFixture(withLedger: true), 'seller');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_card_money_shortens_from_a_thousand_with_two_decimals(): void
    {
        $presenter = app(StoreOverviewController::class);

        $this->assertSame($presenter->fullMoney(usdAmount: 999.5), $presenter->cardMoney(usdAmount: 999.5));
        $this->assertStringEndsWith('3.92K', $presenter->cardMoney(usdAmount: 3924.18 / usdToDefaultCurrency(amount: 1)));
        $this->assertStringEndsWith('1.25M', $presenter->cardMoney(usdAmount: 1_250_000 / usdToDefaultCurrency(amount: 1)));
    }

    public function test_kpi_money_stays_full_below_a_million_and_shortens_from_a_million(): void
    {
        $presenter = app(StoreOverviewController::class);
        $rate = usdToDefaultCurrency(amount: 1);

        $this->assertSame($presenter->fullMoney(usdAmount: 3924.18 / $rate), $presenter->kpiMoney(usdAmount: 3924.18 / $rate));
        $this->assertSame($presenter->fullMoney(usdAmount: 999_999 / $rate), $presenter->kpiMoney(usdAmount: 999_999 / $rate));
        $this->assertStringEndsWith('1.00M', $presenter->kpiMoney(usdAmount: 1_000_000 / $rate));
        $this->assertStringEndsWith('1.25M', $presenter->kpiMoney(usdAmount: 1_250_000 / $rate));
        $this->assertStringEndsWith('2.50B', $presenter->kpiMoney(usdAmount: 2_500_000_000 / $rate));
        $this->assertStringStartsWith('-', $presenter->kpiMoney(usdAmount: -1_250_000 / $rate));
    }

    public function test_store_overview_money_cards_use_the_card_form_with_the_full_amount_on_hover(): void
    {
        $presenter = app(StoreOverviewController::class);
        $kpis = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD)['kpis'], null, 'key');

        foreach (['sales', 'earnings', 'expenses', 'profit'] as $key) {
            $this->assertMatchesRegularExpression(self::KPI_MONEY, $kpis[$key]['value'], $key);
            $this->assertMatchesRegularExpression(self::FULL_MONEY, $kpis[$key]['full_value'], $key);
        }

        $this->assertMatchesRegularExpression(self::KPI_MONEY, $kpis['sales']['previous']);
        $this->assertSame($presenter->kpiMoney(usdAmount: 0), $presenter->fullMoney(usdAmount: 0));
    }

    public function test_sales_money_cards_use_the_card_form(): void
    {
        $kpis = array_column($this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD)['kpis'], null, 'label');

        $this->assertMatchesRegularExpression(self::KPI_MONEY, $kpis['Total sales']['value']);
        $this->assertMatchesRegularExpression(self::FULL_MONEY, $kpis['Total sales']['title']);
        $this->assertMatchesRegularExpression(self::KPI_MONEY, $kpis['Refunded amount']['value']);
    }

    public function test_the_commission_card_has_no_link(): void
    {
        $kpis = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD)['kpis'], null, 'key');

        $this->assertNull($kpis['expenses']['link_url']);
        $this->assertNotNull($kpis['earnings']['link_url']);
    }

    public function test_needs_attention_tiles_open_the_retail_working_lists_for_retail(): void
    {
        $urls = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL])['attention'], 'url', 'label');

        $this->assertSame(route('vendor.retail.orders.list', ['status' => 'pending']), $urls['Pending orders']);
        $this->assertSame(route('vendor.retail.products.list', ['type' => 'new-request']), $urls['Products in review']);
        $this->assertSame(route('vendor.retail.refund.index', ['pending']), $urls['Refund requests']);
        $this->assertSame(route('vendor.retail.products.stock-limit-list'), $urls['Low stock']);
        $this->assertSame(route('vendor.retail.products.stock-limit-list', ['sortOrderQty' => 'quantity_asc']), $urls['Out of stock']);
    }

    public function test_needs_attention_tiles_and_the_pending_strip_have_no_link_for_all_modules(): void
    {
        $query = self::PERIOD + ['business_module' => 'all'];
        $urls = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: $query)['attention'], 'url', 'label');

        $this->assertSame([null], array_values(array_unique($urls)));
        $this->assertNull($this->panelViewData(controllerClass: OrderController::class, query: $query)['pendingOrdersUrl']);
        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.orders', $query))->assertOk()->assertDontSee(route('vendor.retail.orders.list', ['status' => 'pending']), false);
    }

    public function test_the_coupon_table_has_no_action_column(): void
    {
        $response = $this->withSession(['local' => 'en'])->get(route('vendor.analytics.promotions', self::PERIOD))->assertOk();

        foreach ($response->viewData('couponRows') as $row) {
            $this->assertArrayNotHasKey('edit_url', $row);
        }
        $this->assertStringNotContainsString('>Action</th>', $response->getContent());
    }

    public function test_the_waiting_for_restock_card_shows_only_for_retail(): void
    {
        $this->assertTrue($this->panelViewData(controllerClass: StockHealthController::class, query: ['business_module' => BusinessModule::RETAIL])['hasRestockRequests']);

        foreach (['all', BusinessModule::WHOLESALE] as $module) {
            $this->assertFalse($this->panelViewData(controllerClass: StockHealthController::class, query: ['business_module' => $module])['hasRestockRequests']);
            $this->withSession(['local' => 'en'])->get(route('vendor.analytics.stock-health', ['business_module' => $module]))->assertOk()->assertDontSee('Customer restock requests');
        }
    }

    public function test_the_module_comparison_total_shows_the_average_order(): void
    {
        $total = $this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD)['comparison']['total'];

        $this->assertNotSame('—', $total['average']);
        $this->assertMatchesRegularExpression(self::FULL_MONEY, $total['average']);
    }

    public function test_needs_attention_tiles_and_the_pending_strip_open_the_wholesale_lists_for_wholesale(): void
    {
        $query = self::PERIOD + ['business_module' => BusinessModule::WHOLESALE];
        $urls = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: $query)['attention'], 'url', 'label');

        $this->assertSame(route('vendor.wholesale.orders.list', ['status' => 'pending']), $urls['Pending orders']);
        $this->assertSame(route('vendor.wholesale.refund.list', ['pending']), $urls['Refund requests']);
        $this->assertSame(route('vendor.wholesale.products.stock-limit-list'), $urls['Low stock']);
        $this->assertSame(route('vendor.wholesale.orders.list', ['status' => 'pending']), $this->panelViewData(controllerClass: OrderController::class, query: $query)['pendingOrdersUrl']);
    }

    public function test_order_status_shares_keep_one_decimal(): void
    {
        $buckets = $this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD)['orderStatus']['buckets'];

        foreach ($buckets as $bucket) {
            $this->assertMatchesRegularExpression('/^\d+\.\d% of /', $bucket['of_total']);
        }
    }

    public function test_top_products_and_sales_details_name_the_module_of_each_row(): void
    {
        $data = $this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);

        $this->assertNotSame([], $data['topProducts']);
        $this->assertSame(['Retail'], array_values(array_unique(array_column($data['topProducts'], 'module'))));
        $this->assertSame(['Retail'], array_values(array_unique(array_column($data['detailRows'], 'module'))));
    }

    public function test_every_vendor_report_page_and_export_still_renders(): void
    {
        foreach (['store-overview', 'sales', 'orders', 'earnings', 'products', 'promotions', 'module-performance', 'stock-health', 'withdrawals', 'tax'] as $page) {
            foreach ([self::PERIOD, self::PERIOD + ['business_module' => BusinessModule::WHOLESALE]] as $query) {
                $this->withSession(['local' => 'en'])->get(route('vendor.analytics.'.$page, $query))->assertOk();
            }
        }

        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.sales.export', self::PERIOD))->assertOk();
        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.store-overview.export', self::PERIOD))->assertOk();
    }
}
