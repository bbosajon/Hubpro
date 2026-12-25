<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\DealType;
use App\Http\Controllers\Admin\Analytics\TaxOverviewController;
use App\Models\Admin;
use App\Services\New\Analytics\FlashDealAnalyticsService;
use App\Services\New\Analytics\StockClearanceSetupAnalyticsService;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class FailRowsPartATest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DAY = '2001-07-10 10:00:00';

    private const DAY_RANGE = ['period' => 'custom_date', 'from' => '2001-07-10', 'to' => '2001-07-10'];

    #[Test]
    public function export_links_never_carry_the_list_page(): void
    {
        $this->signInAdmin();

        foreach (['product-overview', 'stock-health', 'sales-overview', 'order-overview', 'customer-report', 'coupon-performance', 'promotional-deals'] as $report) {
            $exportUrl = $this->get(route('admin.analytics.'.$report, ['page' => 3]))->assertOk()->viewData('exportUrl');

            $this->assertStringNotContainsString('page=', $exportUrl, $report);
        }
    }

    #[Test]
    public function an_inline_export_reads_from_the_first_page_whatever_the_address_says(): void
    {
        $this->signInAdmin();
        Paginator::currentPageResolver(fn (): int => 7);

        $this->get(route('admin.analytics.stock-health.export', ['page' => 7]))->assertOk();

        $this->assertSame(1, Paginator::resolveCurrentPage());
    }

    #[Test]
    public function the_deliveryman_link_carries_no_module_or_dates(): void
    {
        $this->signInAdmin();

        $groups = $this->get(route('admin.analytics.user-overview', ['business_module' => BusinessModule::RETAIL, 'period' => AnalyticsPeriod::THIS_MONTH]))->assertOk()->viewData('groups');

        $this->assertSame(route('admin.analytics.deliveryman-report'), $groups['delivery_men']['link'][1]);
    }

    #[Test]
    public function product_performance_rows_use_the_aligned_grid(): void
    {
        $html = view('admin-views.analytics.products._performance', [
            'performance' => [
                'tabs' => ['sales' => 'Sales', 'orders' => 'Orders'],
                'lists' => ['sales' => [['name' => 'Fail rows product', 'category' => 'Shoes', 'share' => 100, 'value' => '$10.00', 'full_value' => '$10.00', 'inhouse' => true, 'owner_label' => 'In-house']], 'orders' => []],
            ],
            'productListUrl' => null,
        ])->render();

        $this->assertStringContainsString('bo-product-bar bo-product-bar--owner', $html);
    }

    #[Test]
    public function a_flash_deal_or_clearance_sale_starting_later_counts_as_scheduled(): void
    {
        $now = Carbon::parse('2001-07-10 12:00:00');
        $deals = app(FlashDealAnalyticsService::class);
        $clearances = app(StockClearanceSetupAnalyticsService::class);
        $dealsBefore = $deals->countScheduled(at: $now, dealType: DealType::FLASH);
        $clearancesBefore = $clearances->countScheduled(at: $now, isAdmin: true);
        $vendorClearancesBefore = $clearances->countScheduled(at: $now, isAdmin: false);

        DB::table('flash_deals')->insert([
            ['title' => 'Later deal', 'start_date' => '2001-07-20', 'end_date' => '2001-07-30', 'status' => 1, 'featured' => 0, 'deal_type' => DealType::FLASH],
            ['title' => 'Running deal', 'start_date' => '2001-07-01', 'end_date' => '2001-07-10', 'status' => 1, 'featured' => 0, 'deal_type' => DealType::FLASH],
            ['title' => 'Switched off later deal', 'start_date' => '2001-07-20', 'end_date' => '2001-07-30', 'status' => 0, 'featured' => 0, 'deal_type' => DealType::FLASH],
        ]);
        DB::table('stock_clearance_setups')->insert(['setup_by' => 'admin', 'is_active' => 1, 'duration_start_date' => '2001-07-15 00:00:00', 'duration_end_date' => '2001-07-25 23:59:59']);

        $this->assertSame($dealsBefore + 1, $deals->countScheduled(at: $now, dealType: DealType::FLASH));
        $this->assertSame($clearancesBefore + 1, $clearances->countScheduled(at: $now, isAdmin: true));
        $this->assertSame($vendorClearancesBefore, $clearances->countScheduled(at: $now, isAdmin: false));
    }

    #[Test]
    public function only_total_campaigns_prints_its_previous_value_on_marketing(): void
    {
        $this->signInAdmin();

        $kpis = $this->get(route('admin.analytics.marketing-overview'))->assertOk()->viewData('kpis');
        $withPrevious = array_values(array_column(array_filter($kpis, fn (array $card): bool => isset($card['previous'])), 'label'));

        $this->assertContains($withPrevious, [[], ['Total campaigns']]);
    }

    #[Test]
    public function coupon_orders_prints_its_previous_value_and_bars_show_the_share_of_coupon_orders(): void
    {
        Cache::flush();
        $this->signInAdmin();

        foreach (['FRZ', 'FRZ', 'FRA', 'FRB'] as $code) {
            $this->couponOrder(couponCode: $code);
        }

        $response = $this->get(route('admin.analytics.coupon-performance', self::DAY_RANGE + ['business_module' => BusinessModule::RETAIL]))->assertOk();
        $distribution = $response->viewData('distribution');
        $kpis = $response->viewData('kpis');

        $this->assertSame(['Coupon orders'], array_values(array_column(array_filter($kpis, fn (array $card): bool => isset($card['previous'])), 'label')));
        $this->assertSame('FRZ', $distribution[0]['code']);
        $this->assertEqualsWithDelta(50.0, $distribution[0]['bar'], 0.05);
        $this->assertEqualsWithDelta(25.0, $distribution[1]['bar'], 0.05);
        $this->assertCount(3, $distribution);
    }

    #[Test]
    public function order_distribution_adds_an_other_coupons_row_so_the_bars_cover_every_coupon_order(): void
    {
        Cache::flush();
        $this->signInAdmin();

        foreach (['FRZ', 'FRZ', 'FRA', 'FRB', 'FRC', 'FRD', 'FRE', 'FRF'] as $code) {
            $this->couponOrder(couponCode: $code);
        }

        $distribution = $this->get(route('admin.analytics.coupon-performance', self::DAY_RANGE + ['business_module' => BusinessModule::RETAIL]))->assertOk()->viewData('distribution');
        $other = end($distribution);

        $this->assertCount(6, $distribution);
        $this->assertSame(translate('Other coupons'), $other['code']);
        $this->assertSame('2', $other['orders']);
        $this->assertEqualsWithDelta(25.0, $other['share'], 0.05);
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($distribution, 'share')), 0.05);
    }

    #[Test]
    public function tax_overview_without_auction_shows_no_customer_tax(): void
    {
        $this->signInAdmin();

        $response = $this->get(route('admin.analytics.tax-overview', ['business_module' => BusinessModule::RETAIL]))->assertOk();
        $summary = $response->viewData('summary');

        $this->assertNotContains('customer', array_column($summary, 'key'));
        $this->assertSame('Admin and vendor tax', $summary[0]['note']);
        $response->assertDontSee('Customer tax applies to auction only');
    }

    #[Test]
    public function vendor_tax_analysis_leaves_out_the_in_house_store(): void
    {
        $method = new ReflectionMethod(TaxOverviewController::class, 'vendorStores');

        $this->assertSame([12 => 4.0], $method->invoke(app(TaxOverviewController::class), ['admin' => 9.0, 12 => 4.0]));

        $this->signInAdmin();
        $vendorAnalysis = $this->get(route('admin.analytics.tax-overview', ['scope' => AnalyticsPeriod::SCOPE_ADMIN]))->assertOk()->viewData('vendorAnalysis');

        $this->assertSame([], $vendorAnalysis['rows']);
    }

    #[Test]
    public function the_tax_report_carries_the_end_date_message(): void
    {
        $this->signInAdmin();

        $this->get(route('admin.analytics.tax-report'))
            ->assertOk()
            ->assertSee('data-tax-date-error', false)
            ->assertSee('The end date must be on or after the start date');
    }

    private function couponOrder(string $couponCode): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => 1,
            'seller_is' => OrderService::SELLER_IS_ADMIN,
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => BusinessModule::RETAIL,
            'order_amount' => 90,
            'coupon_code' => $couponCode,
            'discount_amount' => 10,
            'admin_commission' => 0,
            'created_at' => self::DAY,
            'updated_at' => self::DAY,
        ]);
        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => 9320021,
            'seller_id' => 1,
            'product_details' => json_encode(['id' => 9320021, 'name' => 'Fail rows product', 'purchase_price' => 0]),
            'qty' => 1,
            'price' => 100,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => 'paid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 0,
            'refund_request' => 0,
            'created_at' => self::DAY,
            'updated_at' => self::DAY,
        ]);
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }
}
