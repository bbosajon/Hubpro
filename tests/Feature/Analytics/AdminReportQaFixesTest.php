<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Http\Controllers\Admin\Analytics\BusinessOverviewController;
use App\Http\Controllers\Admin\Analytics\ModulePerformanceController;
use App\Http\Controllers\Admin\Analytics\OrderOverviewController;
use App\Http\Controllers\Admin\Analytics\ProductOverviewController;
use App\Models\Admin;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class AdminReportQaFixesTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const FIXTURE_PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        session(['local' => 'en']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_single_day_period_reads_as_one_date_and_a_longer_one_as_a_range(): void
    {
        $controller = app(OrderOverviewController::class);

        $this->assertSame('05 Nov 2026', $controller->periodLabel(start: Carbon::parse('2026-11-05 00:00:00'), end: Carbon::parse('2026-11-05 23:59:59')));
        $this->assertSame('01 Nov 2026 – 05 Nov 2026', $controller->periodLabel(start: Carbon::parse('2026-11-01'), end: Carbon::parse('2026-11-05')));
    }

    public function test_the_earnings_card_link_is_named_after_the_report_it_opens(): void
    {
        $kpis = array_column($this->panelViewData(controllerClass: BusinessOverviewController::class)['kpis'], null, 'key');

        $this->assertSame('Earnings overview', $kpis['earnings']['link_label']);
        $this->assertSame(route('admin.analytics.earnings-overview'), $kpis['earnings']['link_url']);
    }

    public function test_the_product_request_tile_opens_pending_vendor_products(): void
    {
        $attention = array_column($this->panelViewData(controllerClass: BusinessOverviewController::class, query: ['business_module' => BusinessModule::RETAIL])['attention'], 'url', 'label');

        $this->assertSame(route('admin.retail.products.list', ['type' => 'vendor', 'request_status' => 0]), $attention['Product request']);
    }

    public function test_module_specific_attention_tiles_have_no_link_for_all_modules(): void
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');

        $attention = array_column($this->panelViewData(controllerClass: BusinessOverviewController::class, query: ['business_module' => 'all'])['attention'], 'url', 'label');

        $this->assertNull($attention['Order pending']);
        $this->assertNull($attention['Product request']);
        $this->assertNull($attention['Refund request']);
        $this->assertSame(route('admin.people.vendors.withdraw-list'), $attention['Vendor payout']);
        $this->assertSame(route('admin.people.delivery-man.withdraw-list'), $attention['Deliveryman payout']);
    }

    public function test_attention_tiles_open_the_wholesale_lists_for_wholesale(): void
    {
        if (! Route::has('admin.wholesale.orders.list')) {
            $this->markTestSkipped('Wholesale module routes are not registered.');
        }

        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');

        $attention = array_column($this->panelViewData(controllerClass: BusinessOverviewController::class, query: ['business_module' => BusinessModule::WHOLESALE])['attention'], 'url', 'label');

        $this->assertSame(route('admin.wholesale.orders.list', ['status' => 'pending']), $attention['Order pending']);
        $this->assertSame(route('admin.wholesale.products.vendor-list', ['status' => 'new']), $attention['Product request']);
        $this->assertSame(route('admin.wholesale.refund-section.refund.list', ['status' => 'pending']), $attention['Refund request']);
    }

    public function test_sales_details_search_ignores_letter_case(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        DB::table('order_details')->where('seller_id', self::FIXTURE_SELLER_ID)->update(['product_details' => json_encode(['name' => 'Blue Shirt'])]);

        foreach (['shirt', 'Shirt', 'SHIRT'] as $searchValue) {
            $rows = app(OrderDetailAnalyticsService::class)->getSalesDetails(
                from: Carbon::parse(self::FIXTURE_PERIOD['from']),
                to: Carbon::parse(self::FIXTURE_PERIOD['to'])->endOfDay(),
                businessModule: null,
                searchValue: $searchValue,
                sortBy: null,
                direction: 'desc',
                sellerId: self::FIXTURE_SELLER_ID,
            );

            $this->assertGreaterThan(0, $rows->total(), $searchValue);
        }
    }

    public function test_the_total_orders_bar_is_empty_without_orders(): void
    {
        $data = $this->panelViewData(controllerClass: OrderOverviewController::class, query: ['period' => 'custom_date', 'from' => '2001-01-01', 'to' => '2001-01-02']);

        $this->assertSame(0.0, $data['statusTotal']['share']);
    }

    public function test_the_order_id_opens_the_details_page_of_its_own_module(): void
    {
        $this->seedVendorReportFixture(withLedger: false);

        foreach ([BusinessModule::RETAIL => 'admin.retail.orders.details', BusinessModule::WHOLESALE => 'admin.wholesale.orders.details'] as $module => $routeName) {
            if (! Route::has($routeName)) {
                continue;
            }

            $row = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::FIXTURE_PERIOD + ['business_module' => $module])['orderRows'][0];

            $this->assertSame(route($routeName, ['id' => $row['id']]), $row['url']);
        }
    }

    public function test_view_all_products_follows_the_selected_module_and_is_hidden_for_all_modules(): void
    {
        $this->assertNull($this->panelViewData(controllerClass: ProductOverviewController::class)['productListUrl']);
        $this->assertSame(route('admin.retail.products.list', ['type' => 'in-house']), $this->panelViewData(controllerClass: ProductOverviewController::class, query: ['business_module' => BusinessModule::RETAIL])['productListUrl']);

        if (Route::has('admin.wholesale.products.list')) {
            $this->assertSame(route('admin.wholesale.products.list'), $this->panelViewData(controllerClass: ProductOverviewController::class, query: ['business_module' => BusinessModule::WHOLESALE])['productListUrl']);
        }
    }

    public function test_view_all_vendor_products_follows_the_selected_module_and_is_hidden_for_all_modules(): void
    {
        $this->assertNull($this->panelViewData(controllerClass: ProductOverviewController::class, query: ['business_module' => 'all'])['vendorProductListUrl']);
        $this->assertSame(route('admin.retail.products.list', ['type' => 'vendor']), $this->panelViewData(controllerClass: ProductOverviewController::class, query: ['business_module' => BusinessModule::RETAIL])['vendorProductListUrl']);

        if (Route::has('admin.wholesale.products.list')) {
            $this->assertSame(route('admin.wholesale.products.list'), $this->panelViewData(controllerClass: ProductOverviewController::class, query: ['business_module' => BusinessModule::WHOLESALE])['vendorProductListUrl']);
        }
    }

    public function test_an_in_house_product_shows_the_in_house_shop_as_its_vendor(): void
    {
        $shopName = DB::table('shops')->where('author_type', 'admin')->value('name');
        $this->seedInHouseProduct(categoryId: null);

        $rows = array_column($this->panelViewData(controllerClass: ProductOverviewController::class, query: ['search' => 'QA in-house stock product'])['productRows'], null, 'name');

        $this->assertSame($shopName, $rows['QA in-house stock product']['store']);
    }

    public function test_admin_stock_search_finds_products_by_name_shop_and_category(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        DB::table('categories')->insert(['id' => 9907899, 'name' => 'QA stock search category', 'slug' => 'qa-stock-search-category', 'icon' => 'x.png', 'parent_id' => 0, 'position' => 0]);
        DB::table('products')->where('id', self::FIXTURE_PRODUCT_ID)->update(['category_id' => 9907899]);
        $service = app(ProductAnalyticsService::class);
        $found = fn (string $searchValue): array => array_map(fn ($product): int => $product->id, $service->getStockList(businessModule: null, searchValue: $searchValue)->items());

        $byShop = $found('Report shop '.self::FIXTURE_SELLER_ID);
        $this->assertContains(self::FIXTURE_PRODUCT_ID, $byShop);
        $this->assertNotContains(self::FIXTURE_OTHER_VENDOR_PRODUCT_ID, $byShop);
        $this->assertSame([self::FIXTURE_PRODUCT_ID], $found('QA stock search category'));
        $this->assertSame([], $found('No product shop or category has this text'));
    }

    public function test_admin_stock_search_finds_in_house_products_by_the_in_house_shop(): void
    {
        $this->seedInHouseProduct(categoryId: null);
        $shopName = DB::table('shops')->where('author_type', 'admin')->value('name');

        $found = array_map(fn ($product): int => $product->id, app(ProductAnalyticsService::class)->getStockList(businessModule: null, searchValue: $shopName, dataLimit: 100000)->items());

        $this->assertContains(9907899, $found);
    }

    public function test_vendor_stock_search_still_only_looks_at_product_names(): void
    {
        $this->seedVendorReportFixture(withLedger: false);

        $rows = app(ProductAnalyticsService::class)->getStockList(businessModule: null, searchValue: 'Report shop', sellerId: self::FIXTURE_SELLER_ID);

        $this->assertSame(0, $rows->total());
    }

    public function test_report_pages_render_with_the_changed_links_and_hint(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->applyHttpViewSettings();
        $admin = Admin::query()->where('admin_role_id', 1)->firstOrFail();

        $this->actingAs($admin, 'admin')->get(route('admin.analytics.product-overview'))
            ->assertOk()
            ->assertDontSee('View all products');
        $this->actingAs($admin, 'admin')->get(route('admin.analytics.product-overview', ['business_module' => BusinessModule::RETAIL]))
            ->assertOk()
            ->assertSee('View all products');
        $this->actingAs($admin, 'admin')->get(route('admin.analytics.order-overview', ['period' => 'custom_date', 'from' => '2001-01-01', 'to' => '2001-01-02']))
            ->assertOk();
        $this->actingAs($admin, 'admin')->get(route('admin.analytics.stock-health'))
            ->assertOk()
            ->assertSee('Search by product, shop or category');
    }

    public function test_the_marketplace_products_tile_links_only_when_one_module_is_selected(): void
    {
        $productsUrl = fn (array $query): ?string => $this->panelViewData(controllerClass: BusinessOverviewController::class, query: $query)['marketplace'][2]['url'];

        $this->assertNull($productsUrl([]));
        $this->assertSame(route('admin.retail.products.list', ['type' => 'in-house']), $productsUrl(['business_module' => BusinessModule::RETAIL]));

        if (Route::has('admin.wholesale.products.list')) {
            $this->assertSame(route('admin.wholesale.products.list'), $productsUrl(['business_module' => BusinessModule::WHOLESALE]));
        }
    }

    public function test_the_order_pending_tile_links_only_to_the_selected_modules_list(): void
    {
        $pendingUrl = fn (array $query): ?string => $this->panelViewData(controllerClass: OrderOverviewController::class, query: $query)['pendingOrdersUrl'];

        $this->assertNull($pendingUrl([]));
        $this->assertSame(route('admin.retail.orders.list', ['status' => 'pending']), $pendingUrl(['business_module' => BusinessModule::RETAIL]));

        if (Route::has('admin.wholesale.orders.list')) {
            $this->assertSame(route('admin.wholesale.orders.list', ['status' => 'pending']), $pendingUrl(['business_module' => BusinessModule::WHOLESALE]));
        }
    }

    public function test_order_details_search_finds_a_customer_by_full_name(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $customerId = DB::table('users')->insertGetId(['f_name' => 'Qatest', 'l_name' => 'Fullname', 'email' => 'qa-full-name@example.test', 'phone' => '01700990771', 'password' => 'x']);
        DB::table('orders')->where('seller_id', self::FIXTURE_SELLER_ID)->update(['customer_id' => $customerId]);

        $rows = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::FIXTURE_PERIOD + ['search' => 'Qatest Fullname'])['orders'];

        $this->assertGreaterThan(0, $rows->total());
    }

    public function test_product_details_names_link_to_the_product_and_the_shop(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedInHouseProduct(categoryId: null);
        $rows = array_column($this->panelViewData(controllerClass: ProductOverviewController::class, query: ['search' => 'QA in-house stock product'])['productRows'], null, 'name');
        $this->assertSame(route('admin.retail.products.view', ['addedBy' => 'in-house', 'id' => 9907899]), $rows['QA in-house stock product']['url']);
        $this->assertSame(route('admin.settings.business-settings.inhouse-shop'), $rows['QA in-house stock product']['store_url']);

        $productName = DB::table('products')->where('id', self::FIXTURE_PRODUCT_ID)->value('name');
        $rows = array_column($this->panelViewData(controllerClass: ProductOverviewController::class, query: ['search' => $productName])['productRows'], null, 'name');
        $this->assertSame(route('admin.retail.products.view', ['addedBy' => 'vendor', 'id' => self::FIXTURE_PRODUCT_ID]), $rows[$productName]['url']);
        $this->assertSame(route('admin.people.vendors.view', ['id' => self::FIXTURE_SELLER_ID]), $rows[$productName]['store_url']);
    }

    public function test_module_performance_orders_include_every_status_while_sales_do_not(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureOrder(self::FIXTURE_SELLER_ID, ['status' => 'canceled', 'amount' => 777, 'qty' => 1, 'module' => BusinessModule::RETAIL, 'date' => '2031-05-10 10:00:00']);
        $placed = (int) DB::table('orders')->where('business_module', BusinessModule::RETAIL)->whereBetween('created_at', ['2031-05-01 00:00:00', '2031-05-31 23:59:59'])->count();

        $retail = collect($this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::FIXTURE_PERIOD)['rows'])->firstWhere('key', BusinessModule::RETAIL);

        $this->assertSame(number_format($placed), $retail['orders']);
    }

    public function test_the_module_performance_orders_bar_shows_the_leading_module_share(): void
    {
        $this->seedVendorReportFixture(withLedger: false);

        $summary = $this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::FIXTURE_PERIOD)['summary'];
        preg_match('/\(([\d,]+) orders?\)/', (string) $summary['full_leader'], $leader);
        $total = (int) str_replace(',', '', $summary['full_orders']);
        $leading = (int) str_replace(',', '', $leader[1]);

        $this->assertGreaterThan(0, $total);
        $this->assertSame(round($leading / $total * 100, 1), $summary['orders_bar']);
    }

    public function test_business_and_order_pages_render_tiles_without_a_link_for_all_modules(): void
    {
        $this->applyHttpViewSettings();
        $admin = Admin::query()->where('admin_role_id', 1)->firstOrFail();

        $this->actingAs($admin, 'admin')->get(route('admin.analytics.business-overview'))->assertOk()->assertSee('Marketplace summary');
        $this->actingAs($admin, 'admin')->get(route('admin.analytics.order-overview'))->assertOk()->assertSee('Order pending');
    }

    public function test_admin_order_overview_keeps_failed_to_deliver_out_of_cancelled(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $period = [Carbon::parse('2031-05-01')->startOfDay(), Carbon::parse('2031-05-31')->endOfDay()];
        $countOf = fn (string $status): int => DB::table('orders')->whereBetween('created_at', $period)->where('order_status', $status)->count();

        $data = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::FIXTURE_PERIOD);

        $this->assertSame(['completed', 'in_progress', 'pending', 'cancelled', 'returned', 'failed'], array_keys($data['statusBuckets']));
        $this->assertSame($countOf('canceled'), $data['statusBuckets']['cancelled']['count']);
        $this->assertSame($countOf('failed'), $data['statusBuckets']['failed']['count']);
        $this->assertSame('Failed to deliver', $data['statusBuckets']['failed']['label']);
        $this->assertSame($countOf('canceled'), $data['kpis']['cancelled']['count']);
    }

    private function seedInHouseProduct(?int $categoryId): void
    {
        DB::table('products')->insert([
            'id' => 9907899,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'QA in-house stock product',
            'slug' => 'qa-in-house-stock-product-9907899',
            'product_type' => 'physical',
            'code' => 'CODE-9907899',
            'category_ids' => '[]',
            'category_id' => $categoryId,
            'unit' => 'pc',
            'unit_price' => 100,
            'current_stock' => 5,
            'thumbnail' => 'fixture.png',
            'business_module' => BusinessModule::RETAIL,
            'status' => 1,
            'request_status' => 1,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }
}
