<?php

namespace Tests\Feature\Analytics;

use App\Http\Controllers\Admin\Analytics\BusinessOverviewController;
use App\Http\Controllers\Admin\Analytics\DisbursementOverviewController;
use App\Http\Controllers\Admin\Analytics\StockHealthController as AdminStockHealthController;
use App\Http\Controllers\Vendor\Analytics\EarningsController;
use App\Http\Controllers\Vendor\Analytics\PromotionController;
use App\Http\Controllers\Vendor\Analytics\StockHealthController;
use App\Models\Admin;
use App\Services\New\Analytics\DeliverymanWalletAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorEarningsReportBuilder;
use App\Services\New\Analytics\Vendor\VendorReportFigureBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class ReportFeedbackRulesTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const ORDER_DATE = '2031-05-10 12:00:00';

    private const PERIOD_QUERY = ['period' => 'custom_date', 'from' => '2031-05-10', 'to' => '2031-05-10'];

    private const VENDOR_PERIOD_QUERY = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        session(['local' => 'en']);
    }

    public function test_business_overview_total_orders_and_the_orders_trend_leave_out_canceled_failed_and_returned_orders(): void
    {
        $this->order();
        $this->order(attributes: ['order_status' => 'canceled']);
        $this->order(attributes: ['order_status' => 'failed']);
        $this->order(attributes: ['order_status' => 'returned']);
        $expectedSales = app(OrderDailySummaryAnalyticsService::class)->getSalesSummary(from: Carbon::parse(self::ORDER_DATE)->startOfDay(), to: Carbon::parse(self::ORDER_DATE)->endOfDay());

        $data = $this->panelViewData(controllerClass: BusinessOverviewController::class, query: self::PERIOD_QUERY);

        $this->assertSame(1, $expectedSales['total_orders']);
        $this->assertSame(1, $data['figures']['sales']['current']['total_orders']);
        $this->assertSame($expectedSales['total_sales'], $data['figures']['sales']['current']['total_sales']);
        $this->assertSame(1, array_sum($data['trend']['series']['orders']['current']));
    }

    public function test_available_campaigns_count_only_campaigns_inside_their_dates(): void
    {
        Carbon::setTestNow(self::ORDER_DATE);
        $this->campaign(start: '2031-05-01 00:00:00', end: '2031-05-20 00:00:00');
        $this->campaign(start: '2031-06-01 00:00:00', end: '2031-06-20 00:00:00');
        $this->campaign(start: '2031-04-01 00:00:00', end: '2031-04-20 00:00:00');

        $data = $this->panelViewData(controllerClass: BusinessOverviewController::class, query: self::PERIOD_QUERY);
        $campaignCard = array_column($data['marketing'], null, 'tone')['campaign'] ?? null;

        if ($campaignCard === null) {
            $this->markTestSkipped('The Wholesale module is not active.');
        }

        $this->assertSame(['Available', '1'], $campaignCard['stats'][0]);
    }

    public function test_total_payout_volume_has_no_bar_and_each_recipient_has_a_balance_card(): void
    {
        $data = $this->panelViewData(controllerClass: DisbursementOverviewController::class, query: self::PERIOD_QUERY);

        $this->assertArrayNotHasKey('bar', $data['summary'][2]);
        $this->assertArrayHasKey('bar', $data['summary'][0]);
        $this->assertSame(['Vendor', 'Deliveryman'], array_column($data['strip'], 'title'));
    }

    public function test_deliveryman_withdrawable_balance_never_goes_below_zero_per_wallet(): void
    {
        $service = app(DeliverymanWalletAnalyticsService::class);
        $before = $service->getTotalWithdrawableBalance();

        $this->deliveryManWallet(phone: '017990001', balance: 100, cashInHand: 20, pendingWithdraw: 10);
        $this->deliveryManWallet(phone: '017990002', balance: 10, cashInHand: 50, pendingWithdraw: 0);

        $this->assertEqualsWithDelta($before + 70, $service->getTotalWithdrawableBalance(), 0.001);
    }

    public function test_vendor_attention_cards_follow_admin_and_restock_counts_stay_in_the_stock_details(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->restockRequests(productId: self::FIXTURE_OUT_OF_STOCK_PRODUCT_ID, customerIds: [1]);
        $this->restockRequests(productId: self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID, customerIds: [1, 2, 3]);
        $this->actingAs($seller, 'seller');

        $cards = array_column($this->panelViewData(controllerClass: StockHealthController::class)['attention'], null, 'name');
        $rows = array_column($this->panelViewData(controllerClass: StockHealthController::class, query: ['search' => 'Report'])['productRows'], null, 'name');

        $this->assertSame(['name', 'category', 'units', 'band'], array_keys($cards['Report out of stock']));
        $this->assertSame('out', $cards['Report wholesale out']['band']);
        $this->assertSame('3', $rows['Report wholesale out']['restock_requests']);
        $this->assertSame('1', $rows['Report out of stock']['restock_requests']);
    }

    public function test_admin_stock_details_link_each_product_to_its_own_module_page(): void
    {
        $this->seedVendorReportFixture(withLedger: false);

        $rows = array_column($this->panelViewData(controllerClass: AdminStockHealthController::class, query: ['search' => 'Report wholesale variations'])['productRows'], null, 'name');

        $this->assertSame(route('admin.wholesale.products.view.overview', ['id' => self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID]), $rows['Report wholesale variations']['url']);
        $this->assertStringContainsString('/admin/retail/products/view/vendor/'.self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID, array_column($this->panelViewData(controllerClass: AdminStockHealthController::class, query: ['search' => 'Report retail variations'])['productRows'], null, 'name')['Report retail variations']['url']);
    }

    public function test_admin_stock_details_name_the_in_house_shop_for_in_house_products(): void
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');
        $inHouseShop = $this->requireFixture(DB::table('shops')->where('author_type', 'admin')->value('name'), 'in-house shop');
        $rows = $this->panelViewData(controllerClass: AdminStockHealthController::class, query: ['scope' => 'admin'])['productRows'];
        $this->requireFixture($rows === [] ? null : $rows, 'in-house product');

        foreach ($rows as $row) {
            $this->assertTrue($row['is_in_house']);
            $this->assertSame($inHouseShop, $row['vendor']);
        }
    }

    public function test_third_party_deliveries_are_split_by_who_owns_the_shipping(): void
    {
        $sellerId = self::FIXTURE_SELLER_ID;
        $thirdParty = ['seller_id' => $sellerId, 'delivery_type' => OrderAnalyticsService::DELIVERY_TYPE_THIRD_PARTY];
        $this->order(attributes: $thirdParty + ['shipping_responsibility' => 'inhouse_shipping']);
        $this->order(attributes: $thirdParty + ['shipping_responsibility' => 'sellerwise_shipping']);
        $this->order(attributes: $thirdParty + ['shipping_responsibility' => 'sellerwise_shipping']);

        $couriers = app(OrderAnalyticsService::class)->getDeliveredOrderCountsByCourier(from: Carbon::parse(self::ORDER_DATE)->startOfDay(), to: Carbon::parse(self::ORDER_DATE)->endOfDay(), sellerId: $sellerId);

        $this->assertSame(1, $couriers[OrderAnalyticsService::COURIER_THIRD_PARTY]);
        $this->assertSame(2, $couriers[OrderAnalyticsService::COURIER_VENDOR_THIRD_PARTY]);
        $this->assertSame([], $couriers['delivery_men']);
    }

    public function test_my_earnings_reads_as_on_hold_and_shows_what_you_keep_of_order_sales_before_tax(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->actingAs($seller, 'seller');

        $data = $this->panelViewData(controllerClass: EarningsController::class, query: self::VENDOR_PERIOD_QUERY);
        $figures = fn (float $goods): array => ['earnings' => 9860.0, 'source' => VendorReportFigureBuilder::SOURCE_LEDGER, 'components' => ['goods' => $goods, 'discounts' => 400.0, 'commission' => 1240.0, 'shipping' => 300.0, 'refunds' => 900.0, 'tax' => 700.0]];

        $this->assertSame('On hold', $data['settlement']['items'][1]['label']);
        $this->assertSame('On hold', $data['settlement']['items'][1]['legend']);
        $this->assertSame('Total earnings', $data['summary'][0]['label']);
        $this->assertSame($data['summary'][0]['value'], $data['calculation']['earnings']);
        $this->assertMatchesRegularExpression('/^-?\d+\.\d$/', $data['calculation']['keep_rate']);
        $this->assertSame(76.3, app(VendorEarningsReportBuilder::class)->calculation(figures: $figures(11400.0), orderSales: 12000.0)['keep_rate']);
        $this->assertSame(0.0, app(VendorEarningsReportBuilder::class)->calculation(figures: $figures(11400.0), orderSales: 0.0)['keep_rate']);
    }

    public function test_on_hold_counts_orders_not_transaction_rows(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $transaction = (array) DB::table('order_transactions')->where('order_id', self::FIXTURE_FIRST_ORDER_ID + 1)->first();
        unset($transaction['id']);

        foreach (['hold-a' => 60, 'hold-b' => 40] as $reference => $amount) {
            DB::table('order_transactions')->insert([...$transaction, 'order_id' => self::FIXTURE_FIRST_ORDER_ID + 2, 'status' => 'hold', 'seller_amount' => $amount, 'transaction_id' => $reference]);
        }

        $this->actingAs($seller, 'seller');
        $onHold = $this->panelViewData(controllerClass: EarningsController::class, query: self::VENDOR_PERIOD_QUERY)['settlement']['items'][1];

        $this->assertSame('On hold', $onHold['label']);
        $this->assertSame(1, $onHold['count']);
        $this->assertSame('$100.00', $onHold['value']);
    }

    public function test_discount_you_funded_names_what_it_covers_and_keeps_the_free_delivery_amount(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->actingAs($seller, 'seller');

        $card = array_column($this->panelViewData(controllerClass: PromotionController::class, query: self::VENDOR_PERIOD_QUERY)['kpis'], null, 'label')['Discount you funded'];

        $this->assertSame('Coupons, product discounts and free shipping', $card['detail']);
        $this->assertStringContainsString('of free delivery you covered', $card['note']);
    }

    public function test_my_earnings_calculation_shows_my_earnings_and_what_you_keep_inside_the_card(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $page = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route('vendor.analytics.earnings', self::VENDOR_PERIOD_QUERY))->assertOk()->getContent();
        $calculation = substr($page, strpos($page, 'How your earnings add up'), strpos($page, 'Earnings by module') - strpos($page, 'How your earnings add up'));

        $this->assertStringContainsString('You keep', $calculation);
        $this->assertStringContainsString('Of every $1 of order sales, before tax', $calculation);
        $this->assertStringNotContainsString('col-lg-4', $calculation);
        $this->assertStringContainsString('bo-vendor-earnings__you-earning', $calculation);
        $this->assertStringContainsString('<div class="bo-panel mb-4">', $calculation);
    }

    public function test_changed_vendor_screens_render_the_new_labels(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $session = ['local' => 'en'];

        $this->actingAs($seller, 'seller')->withSession($session)->get(route('vendor.analytics.tax', self::VENDOR_PERIOD_QUERY))->assertOk()->assertSee('Tax on refund')->assertSee('Refunded products')->assertDontSee('Tax on returns');
        $this->actingAs($seller, 'seller')->withSession($session)->get(route('vendor.analytics.earnings', self::VENDOR_PERIOD_QUERY))->assertOk()->assertSee('You keep')->assertDontSee('You will earn')->assertDontSee('Processing (on hold)');
        $this->actingAs($seller, 'seller')->withSession($session)->get(route('vendor.analytics.stock-health'))->assertOk()->assertSee('Stock condition of your products');
        $this->actingAs($seller, 'seller')->withSession($session)->get(route('vendor.analytics.promotions', self::VENDOR_PERIOD_QUERY))->assertOk()->assertSee('Coupons, product discounts and free shipping');
        $this->actingAs($seller, 'seller')->withSession($session)->get(route('vendor.analytics.orders', self::VENDOR_PERIOD_QUERY))->assertOk();
    }

    public function test_changed_admin_screens_render_the_new_labels(): void
    {
        $admin = Admin::query()->find(1);
        $this->requireFixture($admin, 'admin');
        $this->applyHttpViewSettings();
        $session = ['local' => 'en'];

        $this->actingAs($admin, 'admin')->withSession($session)->get(route('admin.analytics.transaction-overview', self::PERIOD_QUERY))->assertOk()->assertSee('Number of payments recorded in this period')->assertSee('Total amount of money across those payments');
        $this->actingAs($admin, 'admin')->withSession($session)->get(route('admin.analytics.disbursement-overview', self::PERIOD_QUERY))->assertOk()->assertSee('Withdrawable balance')->assertDontSee('Deliveryman cash in hand');
        $this->actingAs($admin, 'admin')->withSession($session)->get(route('admin.analytics.vendor-disbursement', self::PERIOD_QUERY))->assertOk()->assertDontSee('bo-disb-balances--2');
        $this->actingAs($admin, 'admin')->withSession($session)->get(route('admin.analytics.business-overview', self::PERIOD_QUERY))->assertOk();
    }

    private function order(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => 990002, 'seller_is' => 'seller',
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => 100, 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function campaign(string $start, string $end): void
    {
        DB::table('campaigns')->insert(['title' => 'Report campaign', 'start_date' => $start, 'end_date' => $end, 'status' => 1, 'created_at' => $start, 'updated_at' => $start]);
    }

    private function deliveryManWallet(string $phone, float $balance, float $cashInHand, float $pendingWithdraw): void
    {
        $deliveryManId = DB::table('delivery_men')->insertGetId(['phone' => $phone, 'password' => 'x']);

        DB::table('deliveryman_wallets')->insert(['delivery_man_id' => $deliveryManId, 'current_balance' => $balance, 'cash_in_hand' => $cashInHand, 'pending_withdraw' => $pendingWithdraw]);
    }

    private function restockRequests(int $productId, array $customerIds): void
    {
        $restockId = DB::table('restock_products')->insertGetId(['product_id' => $productId, 'variant' => '', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE]);

        foreach ($customerIds as $customerId) {
            DB::table('restock_product_customers')->insert(['restock_product_id' => $restockId, 'customer_id' => $customerId]);
        }
    }
}
