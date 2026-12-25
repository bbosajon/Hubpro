<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\DealExposureType;
use App\Enums\PromotionType;
use App\Http\Controllers\Admin\Analytics\PromotionalDealsController;
use App\Http\Controllers\Admin\Analytics\TaxOverviewController;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Models\DeliverymanWallet;
use App\Services\New\Analytics\DeliverymanWalletAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\OrderService;
use App\Services\New\RestockProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class FailRowsRemaining16NovTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PERIOD_QUERY = ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-06-10', 'to' => '2031-06-10'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        session(['local' => 'en']);
        app()->setLocale('en');
    }

    #[Test]
    public function the_deliveryman_report_has_no_delivery_time_or_on_time_figures(): void
    {
        $this->signInAdmin();

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.deliveryman-report', self::PERIOD_QUERY))->assertOk();

        $response->assertDontSee('Average delivery time')
            ->assertDontSee('On-time delivery rate')
            ->assertDontSee('On-time rate')
            ->assertDontSee('Average time');
        $this->assertSame(['Total deliverymen', 'Total deliveries'], array_column($response->viewData('overview'), 'label'));
        $this->assertSame(['Average deliveries per day', 'Failed or returned'], array_column($response->viewData('performance'), 'label'));
        $this->assertSame(['Completion rate'], array_column($response->viewData('kpiChart')['bars'], 'name'));
        $this->assertSame([], array_intersect(['Average delivery time', 'On-time delivery rate'], array_column($response->viewData('guide')['rows'], 'figure')));
    }

    #[Test]
    public function the_tax_overview_has_no_generate_button_and_hides_tax_by_module_for_one_module(): void
    {
        $this->signInAdmin();

        $allModules = $this->withSession(['local' => 'en'])->get(route('admin.analytics.tax-overview', self::PERIOD_QUERY))->assertOk();
        $allModules->assertViewMissing('actionLink');
        $this->assertNotNull($allModules->viewData('moduleTax'));

        $retail = $this->withSession(['local' => 'en'])->get(route('admin.analytics.tax-overview', self::PERIOD_QUERY + ['business_module' => 'retail']))->assertOk();
        $this->assertNull($retail->viewData('moduleTax'));
        $retail->assertDontSee('Where tax is generated across the marketplace');
        $this->assertNotContains('Tax by module', array_column($retail->viewData('guide')['rows'], 'figure'));
        $this->assertNotContains('How total tax splits by module', array_column($retail->viewData('guide')['breakdowns'], 'title'));
    }

    #[Test]
    public function the_in_house_store_performance_counts_each_order_once_and_shows_item_sales(): void
    {
        $this->signInAdmin();
        $from = now()->subDays(29)->startOfDay();
        $to = now()->endOfDay();

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.product-overview', ['period' => AnalyticsPeriod::LAST_30_DAYS, 'business_module' => 'retail']))->assertOk();
        $cards = $response->viewData('inhouse')['cards'];
        $expectedOrders = app(OrderDailySummaryAnalyticsService::class)->countOrdersWithSoldLines(from: $from, to: $to, businessModule: 'retail', sellerIs: OrderService::SELLER_IS_ADMIN);

        $this->assertSame(['In-house orders', 'In-house item sales', 'In-house margin'], array_column($cards, 'label'));
        $this->assertSame(number_format($expectedOrders), $cards[0]['value']);
        $this->assertSame('Before tax and shipping', $cards[1]['note']);
    }

    #[Test]
    public function the_vendor_report_sales_comparison_is_a_current_against_previous_trend(): void
    {
        $this->signInAdmin();

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.vendor-report', self::PERIOD_QUERY))->assertOk();
        $chart = $response->viewData('salesComparison');

        $this->assertSame('area', $chart['type']);
        $this->assertSame(['current', 'previous'], array_keys($chart['series']['sales']));
        $response->assertDontSee('data-chart-compare="vendor-sales-chart"', false)
            ->assertDontSee('data-chart-legend-previous="vendor-sales-chart"', false);
    }

    #[Test]
    public function the_vendor_restock_list_shows_how_many_customers_are_waiting(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $product = $this->requireFixture(Product::query()->where('added_by', 'seller')->where('user_id', $seller->id)->orderBy('id')->first(), 'vendor product');
        $filters = [RestockProductService::FILTER_ADDED_BY => 'seller', RestockProductService::FILTER_SELLER_ID => $seller->id];
        $service = app(RestockProductService::class);
        $before = $service->countWaitingCustomers(filters: $filters);

        $restockId = (int) DB::table('restock_products')->insertGetId(['product_id' => $product->id, 'business_module' => 'retail', 'variant' => null, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('restock_product_customers')->insert(array_map(fn (int $customerId): array => ['restock_product_id' => $restockId, 'customer_id' => $customerId, 'variant' => null, 'created_at' => now(), 'updated_at' => now()], [9370001, 9370002, 9370003]));

        $this->assertSame($before + 3, $service->countWaitingCustomers(filters: $filters));

        $this->actingAs($seller, 'seller');
        $this->withSession(['local' => 'en'])->get(route('vendor.retail.products.request-restock-list'))
            ->assertOk()
            ->assertSee(number_format($before + 3).' customers waiting');
    }

    #[Test]
    public function the_deliveryman_report_shows_the_withdrawable_balance_in_the_payout_panel_the_list_and_the_guide(): void
    {
        $this->signInAdmin();
        $deliveryManId = (int) DB::table('delivery_men')->insertGetId(['f_name' => 'Quillon', 'l_name' => 'Marrowby', 'phone' => '0170099147', 'password' => 'x', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('deliveryman_wallets')->insert(['delivery_man_id' => $deliveryManId, 'current_balance' => 100, 'cash_in_hand' => 30, 'pending_withdraw' => 20, 'total_withdraw' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.deliveryman-report', self::PERIOD_QUERY + ['search' => 'Quillon Marrowby']))->assertOk();
        $rows = $response->viewData('deliveryManRows');

        $this->assertCount(1, $rows);
        $this->assertSame(setCurrencySymbol(amount: usdToDefaultCurrency(amount: 50), currencyCode: getCurrencyCode()), $rows[0]['withdrawable_balance']);
        $this->assertSame(setCurrencySymbol(amount: usdToDefaultCurrency(amount: app(DeliverymanWalletAnalyticsService::class)->getTotalWithdrawableBalance()), currencyCode: getCurrencyCode()), $response->viewData('strip')['withdrawable_balance']);
        $this->assertContains('Withdrawable balance', array_column($response->viewData('guide')['rows'], 'figure'));
        $response->assertSee('Withdrawable balance');
    }

    #[Test]
    public function a_deliveryman_holding_more_cash_than_the_wallet_balance_has_nothing_to_withdraw(): void
    {
        $service = app(DeliverymanWalletAnalyticsService::class);

        $this->assertSame(50.0, $service->getWithdrawableBalanceOf(wallet: new DeliverymanWallet(['current_balance' => 100, 'cash_in_hand' => 30, 'pending_withdraw' => 20])));
        $this->assertSame(0.0, $service->getWithdrawableBalanceOf(wallet: new DeliverymanWallet(['current_balance' => 10, 'cash_in_hand' => 30, 'pending_withdraw' => 0])));
        $this->assertSame(0.0, $service->getWithdrawableBalanceOf(wallet: null));
    }

    #[Test]
    public function the_deal_details_table_lists_no_campaigns_and_only_deals_of_the_day_that_sold_or_are_on(): void
    {
        $figures = static fn (float $sales, string $type, string $title): array => ['orders' => $sales > 0 ? 2 : 0, 'customers' => $sales > 0 ? 1 : 0, 'units' => $sales > 0 ? 3 : 0, 'discount' => $sales > 0 ? 5.0 : 0.0, 'sales' => $sales, 'type' => $type, 'title' => $title];
        $promotion = static fn (int $id, string $title, string $status): array => ['id' => $id, 'type' => DealExposureType::DEAL_OF_THE_DAY, 'title' => $title, 'product_ids' => [1], 'status' => $status, 'is_in_house' => true];
        $controller = app(PromotionalDealsController::class);

        $rows = (new ReflectionMethod($controller, 'dealRows'))->invoke($controller, [
            $promotion(1, 'Idle daily deal', 'inactive'),
            $promotion(2, 'Sold daily deal', 'inactive'),
            $promotion(3, 'Live daily deal', 'active'),
        ], [
            DealExposureType::DEAL_OF_THE_DAY.':2' => $figures(40.0, DealExposureType::DEAL_OF_THE_DAY, 'Sold daily deal'),
            PromotionType::CAMPAIGN.':9' => $figures(70.0, PromotionType::CAMPAIGN, 'Summer campaign'),
        ], null);

        $this->assertSame(['Sold daily deal', 'Live daily deal'], array_column($rows, 'title'));
        $this->assertSame(['1 product', '2', '3', '1'], [$rows[0]['products'], $rows[0]['orders'], $rows[0]['units'], $rows[0]['customers']]);
        $this->assertSame('8.00', $rows[0]['sales_per_discount']);
    }

    #[Test]
    public function the_deal_details_table_shows_every_figure_and_the_deal_of_the_day_chart_has_its_own_interval_buttons(): void
    {
        $this->signInAdmin();
        DB::table('deal_of_the_days')->update(['status' => 0]);
        DB::table('deal_of_the_days')->insert(['title' => 'QA live daily deal 256', 'product_id' => 1, 'discount' => 5, 'discount_type' => 'flat', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.promotional-deals', ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-05-01', 'to' => '2031-06-10']))->assertOk();

        $this->assertSame(2, substr_count($response->getContent(), 'role="group" aria-label="Interval"'));
        $response->assertSeeInOrder(['QA live daily deal 256', '1 product', 'Active'])
            ->assertSeeInOrder(['<th>Products</th>', '<th class="text-end">Orders</th>', '<th class="text-end">Units</th>', '<th class="text-end">Customers</th>', '<th class="text-end">Discount</th>', '<th class="text-end">Sales</th>', '<th class="text-end">Sales per discount dollar</th>'], false);
    }

    #[Test]
    public function the_tax_cards_name_the_compared_dates_and_read_no_data_last_period_instead_of_new(): void
    {
        $this->signInAdmin();

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.tax-overview', ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-11-04', 'to' => '2031-11-08']))->assertOk();

        $response->assertSee('Vs 30 Oct 2031 – 03 Nov 2031')->assertDontSee('Vs previous period');
        $this->assertSame(['No data last period'], array_values(array_unique(array_column(array_column($response->viewData('summary'), 'growth'), 'text'))));
        $this->assertContains('Comparison with the previous period', array_column($response->viewData('guide')['rows'], 'figure'));
    }

    #[Test]
    public function the_tax_growth_badge_keeps_the_percentage_when_the_previous_period_had_tax(): void
    {
        $controller = app(TaxOverviewController::class);
        $method = new ReflectionMethod($controller, 'taxGrowthBadge');

        $this->assertSame(['text' => 'No data last period', 'direction' => 'flat', 'tone' => 'neutral'], $method->invoke($controller, 40.0, 0.0));
        $this->assertSame(['text' => 'No data last period', 'direction' => 'flat', 'tone' => 'neutral'], $method->invoke($controller, 0.0, 0.0));
        $this->assertSame(['text' => '25.0%', 'direction' => 'up', 'tone' => 'good'], $method->invoke($controller, 50.0, 40.0));
    }

    private function signInAdmin(): void
    {
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
    }
}
