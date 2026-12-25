<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Enums\LedgerTag;
use App\Http\Controllers\Vendor\Analytics\EarningsController;
use App\Http\Controllers\Vendor\Analytics\ExpenseController;
use App\Http\Controllers\Vendor\Analytics\OrderController;
use App\Http\Controllers\Vendor\Analytics\ProductController;
use App\Http\Controllers\Vendor\Analytics\SalesController;
use App\Http\Controllers\Vendor\Analytics\StockHealthController;
use App\Http\Controllers\Vendor\Analytics\StoreOverviewController;
use App\Http\Controllers\Vendor\Analytics\TaxController;
use App\Http\Controllers\Vendor\Analytics\WithdrawalController;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Http\Requests\Vendor\Analytics\ExpenseListRequest;
use App\Models\Seller;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\Vendor\VendorReportFigureBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\ItemCondition;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorReportApiTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const LANDING_URL = 'api/v6/seller/reports';

    private const OVERVIEW_URL = 'api/v6/seller/reports/overview';

    private const SALES_ORDERS_URL = 'api/v6/seller/reports/sales-orders';

    private const EARNINGS_URL = 'api/v6/seller/reports/earnings';

    private const WITHDRAWALS_URL = 'api/v6/seller/reports/withdrawals';

    private const STOCK_HEALTH_URL = 'api/v6/seller/reports/stock-health';

    private const TAX_URL = 'api/v6/seller/reports/tax';

    private const TAXED_ORDERS_URL = 'api/v6/seller/reports/tax/orders';

    private const EXPENSES_URL = 'api/v6/seller/reports/expenses';

    private const EXPENSE_LIST_URL = 'api/v6/seller/reports/expenses/list';

    private const RETAIL_QUANTITY_URL = 'api/v6/seller/products/%d/quantity';

    private const WHOLESALE_QUANTITY_URL = 'api/v6/wholesale/seller/products/%d/quantity';

    private const RETAIL_STOCK_SAVE_URL = 'api/v6/seller/reports/stock-health/%d';

    private const WHOLESALE_STOCK_SAVE_URL = 'api/v6/wholesale/seller/reports/stock-health/%d';

    private const PANEL_SIGNS = ['+' => '+', '-' => '−'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function reportScenarios(): array
    {
        return [
            'ledger, all modules' => [true, []],
            'ledger, retail' => [true, ['business_module' => BusinessModule::RETAIL]],
            'ledger, wholesale' => [true, ['business_module' => BusinessModule::WHOLESALE]],
            'ledger, this month by week' => [true, ['period' => 'this_month', 'interval' => 'weekly']],
            'ledger, custom range' => [true, ['period' => 'custom_date', 'from' => '2031-04-01', 'to' => '2031-05-31']],
            'legacy, all modules' => [false, []],
            'legacy, wholesale' => [false, ['business_module' => BusinessModule::WHOLESALE]],
        ];
    }

    #[DataProvider('reportScenarios')]
    public function test_overview_matches_the_panel_store_overview(bool $withLedger, array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: $withLedger);

        $response = $this->sellerGet(seller: $seller, url: self::OVERVIEW_URL, query: $query)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');
        $data = $response->json('content.data');
        $panel = $this->panelData(seller: $seller, controller: StoreOverviewController::class, query: $query);

        foreach ($panel['kpis'] as $index => $panelKpi) {
            $this->assertSame($panelKpi['label'], $data['kpis'][$index]['label']);
            $this->assertSame($panelKpi['value'], $this->panelFormat(kpi: $data['kpis'][$index]));
            $this->assertSame($panelKpi['growth'], $data['kpis'][$index]['growth']);
        }

        $this->assertCount(count($panel['kpis']), $data['kpis']);
        $this->assertSame(array_column($panel['attention'], 'count'), array_column($data['attention'], 'count'));
        $this->assertSame(array_column($panel['attention'], 'label'), array_column($data['attention'], 'label'));
        $this->assertSame($panel['trend']['chart']['labels'], $data['trend']['labels']);

        foreach (['sales', 'orders', 'earnings'] as $tab) {
            $isMoney = $data['trend'][$tab]['is_money'];
            $this->assertEquals($panel['trend']['chart']['series'][$tab]['current'], $this->chartValues(values: $data['trend'][$tab]['current'], isMoney: $isMoney));
            $this->assertEquals($panel['trend']['chart']['series'][$tab]['previous'], $this->chartValues(values: $data['trend'][$tab]['previous'], isMoney: $isMoney));
            $this->assertSame($panel['trend']['headline'][$tab]['value'], $isMoney ? $this->presenter()->compactMoney(usdAmount: $data['trend'][$tab]['total']) : number_format($data['trend'][$tab]['total']));
            $this->assertSame($panel['trend']['headline'][$tab]['growth'], $data['trend'][$tab]['growth']);
        }

        foreach ($panel['topProducts'] as $index => $panelProduct) {
            $this->assertSame($panelProduct['name'], $data['top_products'][$index]['name']);
            $this->assertSame($panelProduct['category'], $data['top_products'][$index]['category']);
            $this->assertSame($panelProduct['sales'], $this->presenter()->compactMoney(usdAmount: $data['top_products'][$index]['sales']));
            $this->assertSame($panelProduct['quantity'], number_format($data['top_products'][$index]['quantity']));
        }
    }

    #[DataProvider('reportScenarios')]
    public function test_sales_orders_matches_the_panel_sales_and_order_overview(bool $withLedger, array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: $withLedger);

        $response = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL, query: $query)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');
        $data = $response->json('content.data');
        $sales = $this->panelData(seller: $seller, controller: SalesController::class, query: $query);
        $orders = $this->panelData(seller: $seller, controller: OrderController::class, query: $query);
        $kpis = array_column($data['kpis'], null, 'key');

        foreach (['total_sales' => 0, 'refunded_amount' => 1, 'average_order_value' => 2, 'units_sold' => 3] as $key => $panelIndex) {
            $this->assertSame($sales['kpis'][$panelIndex]['label'], $kpis[$key]['label']);
            $this->assertSame($sales['kpis'][$panelIndex]['value'], $this->panelFormat(kpi: $kpis[$key]));
            $this->assertSame($sales['kpis'][$panelIndex]['growth'], $kpis[$key]['growth']);
        }

        $this->assertSame($sales['kpis'][0]['note'], translate('Prev. period :amount', ['amount' => $this->presenter()->kpiMoney(usdAmount: $kpis['total_sales']['previous'])]));
        $this->assertSame($sales['kpis'][1]['note'], $kpis['refunded_amount']['note']);
        $this->assertSame($sales['kpis'][2]['note'], $kpis['average_order_value']['note']);
        $this->assertSame($sales['kpis'][3]['note'], $kpis['units_sold']['note']);

        $this->assertSame($orders['kpis']['total']['value'], number_format($kpis['total_orders']['value']));
        $this->assertSame($orders['kpis']['total']['growth'], $kpis['total_orders']['growth']);
        $this->assertSame($orders['kpis']['total']['note'], $kpis['total_orders']['note']);
        $this->assertSame($sales['trend']['labels'], $data['trend']['labels']);
        $this->assertEquals($sales['trend']['series']['sales']['current'], $this->chartValues(values: $data['trend']['current'], isMoney: true));
        $this->assertEquals($sales['trend']['series']['sales']['previous'], $this->chartValues(values: $data['trend']['previous'], isMoney: true));

        foreach (array_values($orders['statusBuckets']) as $index => $panelBucket) {
            $this->assertSame($panelBucket['key'], $data['order_status']['buckets'][$index]['key']);
            $this->assertSame($panelBucket['label'], $data['order_status']['buckets'][$index]['label']);
            $this->assertSame($panelBucket['count'], $data['order_status']['buckets'][$index]['count']);
            $this->assertEquals($panelBucket['share'], $data['order_status']['buckets'][$index]['share']);
        }

        $this->assertArrayNotHasKey('rates', $sales);
    }

    public function test_the_auction_sales_orders_report_shows_auction_trend_statuses_and_rates(): void
    {
        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $seller = $this->seedVendorReportFixture(withLedger: false);
        AppCache::forgetGroup(CacheGroup::AUCTION_REPORTS);
        $createdAt = Carbon::now()->subDays(2);
        $previousCreatedAt = Carbon::now()->subDays(40);

        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::PURCHASE_COMPLETE, createdAt: $createdAt, overrides: ['delivery_status' => DeliveryStatus::DELIVERED], winningBid: 300);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::PURCHASE_COMPLETE, createdAt: $createdAt, overrides: ['delivery_status' => null], winningBid: 150);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::PURCHASE_COMPLETE, createdAt: $createdAt, overrides: ['delivery_status' => DeliveryStatus::ON_THE_WAY], winningBid: 50);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::READY_TO_CLAIM, createdAt: $createdAt, winningBid: 900);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::UNSOLD, createdAt: $createdAt);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::UNSOLD, createdAt: $createdAt);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::CANCELED, createdAt: $createdAt, overrides: ['is_canceled' => 1]);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::LIVE, createdAt: $createdAt, overrides: ['end_time' => Carbon::now()->addDay()]);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::UNSOLD, createdAt: $previousCreatedAt);
        $this->seedSellerAuction(sellerId: self::FIXTURE_OTHER_SELLER_ID, status: AuctionStatus::UNSOLD, createdAt: $createdAt);

        $data = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL, query: ['period' => 'last_30_days', 'business_module' => BusinessModule::AUCTION])
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');

        $this->assertEquals(500, array_sum($data['trend']['current']));
        $this->assertEquals(500, $data['trend']['total']);
        $this->assertEquals(array_column($data['kpis'], 'value', 'key')['total_sales'], $data['trend']['total']);
        $this->assertEquals($this->panelData(seller: $seller, controller: SalesController::class, query: ['period' => 'last_30_days', 'business_module' => BusinessModule::AUCTION])['trend']['series']['sales']['current'], $this->chartValues(values: $data['trend']['current'], isMoney: true));

        $panelOrders = $this->panelData(seller: $seller, controller: OrderController::class, query: ['period' => 'last_30_days', 'business_module' => BusinessModule::AUCTION]);

        $this->assertSame(['ready_to_claim', 'ready_to_delivery', 'unsold', 'delivered'], array_column($data['order_status']['buckets'], 'key'));
        $this->assertSame(['Ready to claim', 'Ready to delivery', 'Unsold', 'Delivered'], array_column($data['order_status']['buckets'], 'label'));
        $this->assertSame([1, 2, 2, 1], array_column($data['order_status']['buckets'], 'count'));
        $this->assertSame(array_column($panelOrders['statusBuckets'], 'label'), array_column($data['order_status']['buckets'], 'label'));
        $this->assertSame(array_column($panelOrders['statusBuckets'], 'count'), array_column($data['order_status']['buckets'], 'count'));
        $this->assertSame(6, $data['order_status']['total']);
        $this->assertSame(6, array_column($data['kpis'], 'value', 'key')['total_orders']);

        $this->assertSame(['unsold'], array_column($data['rates'], 'key'));
        $this->assertSame(['Auction unsold rate'], array_column($data['rates'], 'label'));
        $this->assertSame([2], array_column($data['rates'], 'orders'));
        $this->assertEquals([33.3], array_column($data['rates'], 'rate'));
        $this->assertSame($panelOrders['auctionRates'][0]['value'], number_format($data['rates'][0]['rate'], 1).'%');
    }

    public function test_the_auction_overview_needs_attention_and_top_products_hold_only_auctions_as_on_the_panel(): void
    {
        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $seller = $this->seedVendorReportFixture(withLedger: false);
        AppCache::forgetGroup(CacheGroup::AUCTION_REPORTS);
        $createdAt = Carbon::now()->subDays(2);
        $query = ['period' => 'last_30_days', 'business_module' => BusinessModule::AUCTION];
        $soldAuctionId = $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::PURCHASE_COMPLETE, createdAt: $createdAt, overrides: ['delivery_status' => DeliveryStatus::DELIVERED], winningBid: 300);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::PURCHASE_COMPLETE, createdAt: $createdAt, overrides: ['delivery_status' => null], winningBid: 450);
        $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::UPCOMING, createdAt: $createdAt, overrides: ['approval_status' => ApprovalStatus::PENDING, 'end_time' => Carbon::now()->addDays(3)]);

        $data = $this->sellerGet(seller: $seller, url: self::OVERVIEW_URL, query: $query)->assertOk()->json('content.data');
        $panel = $this->panelData(seller: $seller, controller: StoreOverviewController::class, query: $query);

        $this->assertSame(['products_in_review'], array_column($data['attention'], 'key'));
        $this->assertSame(1, $data['attention'][0]['count']);
        $this->assertSame(array_column($panel['attention'], 'label'), array_column($data['attention'], 'label'));
        $this->assertSame(array_column($panel['attention'], 'count'), array_column($data['attention'], 'count'));

        $this->assertSame([450.0, 300.0], array_map('floatval', array_column($data['top_products'], 'sales')));
        $this->assertSame([BusinessModule::AUCTION, BusinessModule::AUCTION], array_column($data['top_products'], 'business_module'));
        $this->assertSame([null, null], array_column($data['top_products'], 'thumbnail_url'));
        $this->assertSame($soldAuctionId, $data['top_products'][1]['id']);
        $this->assertSame(array_column($panel['topProducts'], 'name'), array_column($data['top_products'], 'name'));
    }

    public function test_the_retail_overview_keeps_all_five_attention_items_and_only_retail_products(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $data = $this->sellerGet(seller: $seller, url: self::OVERVIEW_URL, query: ['business_module' => BusinessModule::RETAIL])->json('content.data');

        $this->assertSame(['pending_orders', 'products_in_review', 'refund_requests', 'low_stock', 'out_of_stock'], array_column($data['attention'], 'key'));
        $this->assertNotContains(BusinessModule::AUCTION, array_column($data['top_products'], 'business_module'));
    }

    public function test_the_sales_trend_lines_up_each_slot_with_its_previous_period_slot_as_on_the_panel(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $trend = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL)->json('content.data.trend');
        $panel = $this->panelData(seller: $seller, controller: SalesController::class, query: []);

        $this->assertCount(count($trend['labels']), $trend['previous_labels']);
        $this->assertSame($panel['trend']['currentLabel'], $trend['current_label']);
    }

    public function test_the_retail_sales_orders_report_keeps_its_order_statuses_and_rates(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $data = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL, query: ['business_module' => BusinessModule::RETAIL])->json('content.data');

        $this->assertSame(['refund', 'cancellation'], array_column($data['rates'], 'key'));
        $this->assertSame('Order cancellation rate', $data['rates'][1]['label']);
        $this->assertNotContains('unsold', array_column($data['order_status']['buckets'], 'key'));
        $this->assertContains('in_progress', array_column($data['order_status']['buckets'], 'key'));
    }

    public function test_sales_orders_counts_every_order_and_the_overview_counts_paid_orders(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $salesOrders = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL)->json('content.data');
        $overview = $this->sellerGet(seller: $seller, url: self::OVERVIEW_URL)->json('content.data');

        $this->assertSame(9, $salesOrders['order_status']['total']);
        $this->assertSame('9 orders', $salesOrders['order_status']['total_label']);
        $this->assertSame(9, array_column($salesOrders['kpis'], null, 'key')['total_orders']['value']);
        $this->assertSame(6, array_column($overview['kpis'], null, 'key')['orders']['value']);
        $this->assertSame('Across 6 paid orders', array_column($salesOrders['kpis'], null, 'key')['average_order_value']['note']);
    }

    public function test_rates_send_their_figures_and_a_lower_rate_is_good(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $rates = array_column($this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL)->json('content.data.rates'), null, 'key');

        $this->assertSame(11.1, $rates['cancellation']['rate']);
        $this->assertSame('1 of 9 orders', $rates['cancellation']['note']);
        $this->assertSame('down', $rates['cancellation']['growth']['direction']);
        $this->assertSame('good', $rates['cancellation']['growth']['tone']);
    }

    public function test_the_trend_peak_is_the_highest_bucket_and_is_null_without_sales(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $trend = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL)->json('content.data.trend');
        $emptyTrend = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL, query: ['period' => 'custom_date', 'from' => '2030-01-01', 'to' => '2030-01-05'])->json('content.data.trend');

        $this->assertSame('25 May', $trend['peak']['label']);
        $this->assertSame(array_search(max($trend['current']), $trend['current'], true), $trend['peak']['index']);
        $this->assertNull($emptyTrend['peak']);
    }

    public function test_money_is_sent_as_plain_stored_numbers_without_a_currency(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $overview = $this->sellerGet(seller: $seller, url: self::OVERVIEW_URL)->json('content.data');
        $salesOrders = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL)->json('content.data');
        $overviewKpis = array_column($overview['kpis'], null, 'key');
        $salesOrdersKpis = array_column($salesOrders['kpis'], null, 'key');

        $this->assertEquals(855.0, $overviewKpis['earnings']['value']);
        $this->assertTrue($overviewKpis['earnings']['is_money']);
        $this->assertSame(6, $overviewKpis['orders']['value']);
        $this->assertFalse($overviewKpis['orders']['is_money']);
        $this->assertEquals(8250.0, $overviewKpis['withdrawable_balance']['value']);
        $this->assertEquals(250.0, $salesOrdersKpis['total_sales']['previous']);
        $this->assertEquals(800.0, $salesOrders['trend']['peak']['value']);
        $this->assertDoesNotMatchRegularExpression('/[$€£৳]/u', json_encode([$overview, $salesOrders], JSON_UNESCAPED_UNICODE));
    }

    public function test_a_vendor_sees_only_their_own_orders(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $data = $this->sellerGet(seller: $otherSeller, url: self::SALES_ORDERS_URL)->json('content.data');

        $this->assertSame(1, $data['order_status']['total']);
        $this->assertEquals(7777.0, array_column($data['kpis'], null, 'key')['total_sales']['value']);
    }

    public function test_a_query_cannot_choose_another_vendor(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $data = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL, query: ['seller_id' => self::FIXTURE_OTHER_SELLER_ID])->json('content.data');

        $this->assertSame(9, $data['order_status']['total']);
    }

    public function test_both_reports_need_a_vendor_token(): void
    {
        foreach ([self::OVERVIEW_URL, self::SALES_ORDERS_URL] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_invalid_filters_answer_the_validation_envelope(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        foreach ([self::OVERVIEW_URL, self::SALES_ORDERS_URL] as $url) {
            foreach ([['period' => 'yesterday'], ['business_module' => 'unknown'], ['period' => 'custom_date']] as $query) {
                $this->sellerGet(seller: $seller, url: $url, query: $query)
                    ->assertUnprocessable()
                    ->assertJsonPath('identical_code', 'unprocessable_entity_422')
                    ->assertJsonPath('content', null);
            }
        }
    }

    #[DataProvider('reportScenarios')]
    public function test_earnings_matches_the_panel_my_earnings(bool $withLedger, array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: $withLedger);

        $data = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL, query: $query)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');
        $panel = $this->panelData(seller: $seller, controller: EarningsController::class, query: $query);
        $kpis = array_column($data['kpis'], null, 'key');

        foreach (['earnings' => 0, 'order_sales' => 1, 'commission' => 2] as $key => $panelIndex) {
            $panelCard = $panel['summary'][$panelIndex];
            $this->assertSame($panelCard['label'], $kpis[$key]['label']);
            $this->assertSame($panelCard['value'], $this->presenter()->kpiMoney(usdAmount: $kpis[$key]['value']));
            $this->assertSame($panelCard['previous'], $this->presenter()->kpiMoney(usdAmount: $kpis[$key]['previous']));
            $this->assertSame($panelCard['growth'], $kpis[$key]['growth']);
            $this->assertSame($panelCard['note'], $key === 'commission'
                ? 'Paid to admin '.$this->presenter()->fullMoney(usdAmount: $kpis[$key]['split']['paid']).' · Owed to admin '.$this->presenter()->fullMoney(usdAmount: $kpis[$key]['split']['owed'])
                : $kpis[$key]['note']);
            $this->assertTrue($kpis[$key]['is_money']);
        }

        foreach ($panel['calculation']['rows'] as $index => $panelRow) {
            $this->assertCalculationRowMatchesThePanel(row: $data['calculation']['rows'][$index], panelRow: $panelRow);
        }

        foreach (['before_tax', 'tax', 'total'] as $key) {
            $this->assertCalculationRowMatchesThePanel(row: $data['calculation'][$key], panelRow: $panel['calculation'][$key]);
        }

        $this->assertSame($panel['calculation']['is_netted'], $data['calculation']['is_netted']);
        $this->assertSame($panel['calculation']['keep_rate'], number_format($data['calculation']['keep_rate'], 1));
        $this->assertSame(['settled', 'on_hold'], array_column($data['settlement']['items'], 'key'));

        foreach ($panel['settlement']['items'] as $index => $panelItem) {
            $item = $data['settlement']['items'][$index];
            $this->assertSame($panelItem['label'], $item['label']);
            $this->assertSame($panelItem['value'], $this->presenter()->compactMoney(usdAmount: $item['amount']));
            $this->assertSame($panelItem['count'], $item['orders']);
            $this->assertEquals($panelItem['share'], $item['share']);
        }
    }

    #[DataProvider('reportScenarios')]
    public function test_earnings_withdrawal_cards_match_the_panel_my_withdrawals(bool $withLedger, array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: $withLedger);

        $data = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL, query: $query)->assertOk()->json('content.data');
        $panelQuery = array_diff_key($query, ['business_module' => true]);
        $panel = $this->panelData(seller: $seller, controller: WithdrawalController::class, query: $panelQuery);
        $panelCards = array_column($panel['cards'], null, 'key');
        $kpis = array_column($data['kpis'], null, 'key');

        $this->assertSame($panelCards['balance']['full_value'], $this->presenter()->fullMoney(usdAmount: $data['withdrawable_balance']));
        $this->assertArrayNotHasKey('balance', $kpis);

        foreach (['pending', 'withdrawn', 'denied'] as $key) {
            $this->assertSame($panelCards[$key]['label'], $kpis[$key]['label']);
            $this->assertSame($panelCards[$key]['full_value'], $this->presenter()->fullMoney(usdAmount: $kpis[$key]['value']));
            $this->assertSame($panelCards[$key]['badge'], $kpis[$key]['badge']);
            $this->assertSame($panelCards[$key]['note'], $kpis[$key]['note']);
            $this->assertNull($kpis[$key]['growth']);
        }

        $this->assertSame(array_slice(array_column($panel['requestRows'], 'id'), 0, 5), array_column($data['recent_withdrawals'], 'display_id'));
    }

    public function test_earnings_calculation_sends_every_row_with_a_separate_sign(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->seedFixtureLedgerLines(date: self::FIXTURE_LATER_DATE, module: BusinessModule::RETAIL, lines: [[LedgerTag::SHIPPING, 0, 30], [LedgerTag::TAX, 0, 15], [LedgerTag::REFUND, 40, 0]]);

        $data = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data');
        $panel = $this->panelData(seller: $seller, controller: EarningsController::class, query: []);
        $rows = array_column($data['calculation']['rows'], null, 'key');

        $this->assertSame(['item_sales', 'discounts', 'commission', 'shipping', 'refunds'], array_keys($rows));
        $this->assertSame(['+', 1000.0], [$rows['item_sales']['sign'], (float) $rows['item_sales']['amount']]);
        $this->assertSame(['-', 20.0], [$rows['discounts']['sign'], (float) $rows['discounts']['amount']]);
        $this->assertSame(['-', 125.0], [$rows['commission']['sign'], (float) $rows['commission']['amount']]);
        $this->assertSame(['+', 30.0], [$rows['shipping']['sign'], (float) $rows['shipping']['amount']]);
        $this->assertSame(['-', 40.0], [$rows['refunds']['sign'], (float) $rows['refunds']['amount']]);
        $this->assertNull($data['calculation']['before_tax']['sign']);
        $this->assertEquals(845.0, $data['calculation']['before_tax']['amount']);
        $this->assertSame('+', $data['calculation']['tax']['sign']);
        $this->assertEquals(15.0, $data['calculation']['tax']['amount']);
        $this->assertEquals(860.0, $data['calculation']['total']['amount']);
        $this->assertFalse($data['calculation']['is_netted']);

        foreach (array_values($rows) as $index => $row) {
            $this->assertCalculationRowMatchesThePanel(row: $row, panelRow: $panel['calculation']['rows'][$index]);
        }
    }

    public function test_negative_earnings_send_a_positive_amount_and_a_minus_sign(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->seedFixtureLedgerLines(date: self::FIXTURE_LATER_DATE, module: BusinessModule::RETAIL, lines: [[LedgerTag::REFUND, 2000, 0]]);

        $calculation = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data.calculation');
        $panel = $this->panelData(seller: $seller, controller: EarningsController::class, query: [])['calculation'];

        $this->assertSame('-', $calculation['total']['sign']);
        $this->assertEquals(1145.0, $calculation['total']['amount']);
        $this->assertSame('-', $calculation['before_tax']['sign']);
        $this->assertStringStartsWith('−', $panel['total']['value']);
        $this->assertCalculationRowMatchesThePanel(row: $calculation['total'], panelRow: $panel['total']);
        $this->assertCalculationRowMatchesThePanel(row: $calculation['before_tax'], panelRow: $panel['before_tax']);
    }

    public function test_a_refund_reversal_reads_as_an_addition_and_the_rows_add_up_to_the_total(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->seedFixtureLedgerLines(date: self::FIXTURE_LATER_DATE, module: BusinessModule::RETAIL, lines: [[LedgerTag::REFUND, 0, 40], [LedgerTag::TAX, 0, 10]]);

        $calculation = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data.calculation');
        $panel = $this->panelData(seller: $seller, controller: EarningsController::class, query: [])['calculation'];
        $refunds = array_column($calculation['rows'], null, 'key')['refunds'];
        $signed = fn (array $row): float => ($row['sign'] === '-' ? -1 : 1) * $row['amount'];
        $rowsTotal = array_sum(array_map($signed, $calculation['rows']));

        $this->assertSame('+', $refunds['sign']);
        $this->assertEquals(40.0, $refunds['amount']);
        $this->assertSame('+$40.00', $panel['rows'][4]['value']);
        $this->assertSame('good', $panel['rows'][4]['tone']);
        $this->assertEquals($signed($calculation['before_tax']), $rowsTotal);
        $this->assertEquals($signed($calculation['total']), $rowsTotal + $signed($calculation['tax']));
    }

    public function test_legacy_earnings_are_flagged_as_netted(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $calculation = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data.calculation');

        $this->assertTrue($calculation['is_netted']);
        $this->assertEquals(425.0, $calculation['total']['amount']);
    }

    public function test_the_module_filter_leaves_the_balance_and_withdrawal_figures_alone(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $all = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data');
        $wholesale = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL, query: ['business_module' => BusinessModule::WHOLESALE])->json('content.data');
        $withdrawalKpis = fn (array $data): array => array_values(array_filter($data['kpis'], fn (array $kpi): bool => in_array($kpi['key'], ['pending', 'withdrawn', 'denied'], true)));

        $this->assertNotEquals($all['calculation']['total']['amount'], $wholesale['calculation']['total']['amount']);
        $this->assertSame($all['withdrawable_balance'], $wholesale['withdrawable_balance']);
        $this->assertSame($withdrawalKpis($all), $withdrawalKpis($wholesale));
        $this->assertSame($all['recent_withdrawals'], $wholesale['recent_withdrawals']);
    }

    public function test_pending_and_withdrawn_are_all_time_and_denied_follows_the_period(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $kpis = array_column($this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data.kpis'), null, 'key');

        $this->assertEquals(170.0, $kpis['pending']['value']);
        $this->assertSame('2 requests', $kpis['pending']['badge']);
        $this->assertEquals(1200.0, $kpis['withdrawn']['value']);
        $this->assertSame('1 request', $kpis['withdrawn']['badge']);
        $this->assertEquals(50.0, $kpis['denied']['value']);
        $this->assertSame('1 request', $kpis['denied']['badge']);
    }

    public function test_recent_withdrawals_hold_at_most_five_rows_of_the_period(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        foreach (range(1, 4) as $step) {
            DB::table('withdraw_requests')->insert(['seller_id' => $seller->id, 'amount' => $step, 'approved' => 0, 'created_at' => self::FIXTURE_CURRENT_DATE, 'updated_at' => self::FIXTURE_CURRENT_DATE]);
        }

        $recent = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data.recent_withdrawals');

        $this->assertCount(5, $recent);
        $this->assertNotContains(self::FIXTURE_OLD_PENDING_WITHDRAWAL_ID, array_column($recent, 'id'));
    }

    public static function withdrawalScenarios(): array
    {
        return [
            'default period' => [[]],
            'this month' => [['period' => 'this_month']],
            'custom range' => [['period' => 'custom_date', 'from' => '2031-04-01', 'to' => '2031-05-31']],
            'empty range' => [['period' => 'custom_date', 'from' => '2030-01-01', 'to' => '2030-01-05']],
            'search by number' => [['search' => (string) self::FIXTURE_APPROVED_WITHDRAWAL_ID]],
            'search with the prefix' => [['search' => 'WR-'.self::FIXTURE_APPROVED_WITHDRAWAL_ID]],
            'search with no match' => [['search' => 'abc']],
        ];
    }

    #[DataProvider('withdrawalScenarios')]
    public function test_withdrawals_match_the_panel_requests_table(array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $response = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: $query)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');
        $requests = $response->json('content.data.requests');
        $panel = $this->panelData(seller: $seller, controller: WithdrawalController::class, query: $query);

        $this->assertCount(count($panel['requestRows']), $requests);
        $this->assertSame($panel['requests']->total(), $response->json('content.pagination.total'));

        foreach ($panel['requestRows'] as $index => $panelRow) {
            $row = $requests[$index];
            $this->assertSame($panelRow['id'], $row['display_id']);
            $this->assertSame($panelRow['requested_on'], $row['requested_on']);
            $this->assertSame($panelRow['method'], $row['method'] ?? '—');
            $this->assertSame($panelRow['amount'], $this->presenter()->fullMoney(usdAmount: $row['amount']));
            $this->assertSame($panelRow['updated_on'], $row['updated_on'] ?? '—');
            $this->assertSame($panelRow['note'], $row['note'] ?? '—');
            $this->assertSame($panelRow['status'][1], $row['status_label']);
        }
    }

    public static function requestNumberSearches(): array
    {
        return [
            'digits' => [(string) self::FIXTURE_APPROVED_WITHDRAWAL_ID, 1],
            'as displayed' => ['WR-'.self::FIXTURE_APPROVED_WITHDRAWAL_ID, 1],
            'lower case' => ['wr-'.self::FIXTURE_APPROVED_WITHDRAWAL_ID, 1],
            'with a hash' => ['#WR-'.self::FIXTURE_APPROVED_WITHDRAWAL_ID, 1],
            'with spaces' => [' WR-'.self::FIXTURE_APPROVED_WITHDRAWAL_ID.' ', 1],
            'part of the number' => ['7812', 1],
            'a part every own request shares' => ['99078', 3],
            'text' => ['abc', 0],
            'only the prefix' => ['WR-', 0],
        ];
    }

    #[DataProvider('requestNumberSearches')]
    public function test_a_withdrawal_is_found_by_its_request_number_as_displayed(string $search, int $expected): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $api = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: ['search' => $search])->assertOk()->json('content.data.requests');
        $panel = $this->panelData(seller: $seller, controller: WithdrawalController::class, query: ['search' => trim($search)]);

        $this->assertCount($expected, $api);
        $this->assertCount($expected, $panel['requestRows']);
    }

    public function test_one_of_a_count_reads_in_the_singular_on_the_panel_and_the_api(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $salesOrders = $this->sellerGet(seller: $otherSeller, url: self::SALES_ORDERS_URL)->json('content.data');
        $earnings = array_column($this->sellerGet(seller: $otherSeller, url: self::EARNINGS_URL)->json('content.data.kpis'), null, 'key');
        $panelSales = $this->panelData(seller: $otherSeller, controller: SalesController::class, query: []);
        $panelCards = array_column($this->panelData(seller: $otherSeller, controller: WithdrawalController::class, query: [])['cards'], null, 'key');

        $this->assertSame('1 order', $salesOrders['order_status']['total_label']);
        $this->assertSame('Across 1 paid order', array_column($salesOrders['kpis'], null, 'key')['average_order_value']['note']);
        $this->assertSame('0 of 1 order', array_column($salesOrders['rates'], null, 'key')['refund']['note']);
        $this->assertSame('1 request', $earnings['pending']['badge']);
        $this->assertSame('0 requests', $earnings['denied']['badge']);
        $this->assertSame('Across 1 paid order', $panelSales['kpis'][2]['note']);
        $this->assertSame('1 request', $panelCards['pending']['badge']);
        $this->assertSame('0 requests', $panelCards['denied']['badge']);
    }

    public function test_a_withdrawal_row_holds_what_the_details_sheet_shows(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $rows = array_column($this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL)->json('content.data.requests'), null, 'id');
        $pending = $rows[self::FIXTURE_PENDING_WITHDRAWAL_ID];
        $approved = $rows[self::FIXTURE_APPROVED_WITHDRAWAL_ID];
        $denied = $rows[self::FIXTURE_DENIED_WITHDRAWAL_ID];

        $this->assertSame('WR-'.self::FIXTURE_PENDING_WITHDRAWAL_ID, $pending['display_id']);
        $this->assertSame('May 2031', $pending['month']);
        $this->assertSame('pending', $pending['status']);
        $this->assertSame(Carbon::parse(self::FIXTURE_LATER_DATE)->toIso8601String(), $pending['requested_at']);
        $this->assertNull($pending['updated_on']);
        $this->assertNull($pending['note']);
        $this->assertSame(['method_name' => 'Fixture bank transfer', 'account_number' => '1234564821'], $pending['withdrawal_method_fields']);
        $this->assertSame('Fixture bank transfer', $pending['method']);
        $this->assertSame('approved', $approved['status']);
        $this->assertSame('25 May 2031', $approved['updated_on']);
        $this->assertSame('denied', $denied['status']);
        $this->assertSame('Denied', $denied['status_label']);
        $this->assertSame('Account name does not match', $denied['note']);
        $this->assertNull($denied['method']);
    }

    public function test_a_withdrawal_row_decodes_method_fields_stored_by_the_withdraw_forms(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $fields = ['method_name' => 'Fixture bank transfer', 'account_number' => '1234564821'];
        DB::table('withdraw_requests')->where('id', self::FIXTURE_PENDING_WITHDRAWAL_ID)->update(['withdrawal_method_fields' => json_encode(json_encode($fields))]);

        $rows = array_column($this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL)->json('content.data.requests'), null, 'id');

        $this->assertSame($fields, $rows[self::FIXTURE_PENDING_WITHDRAWAL_ID]['withdrawal_method_fields']);
    }

    public function test_withdrawal_status_counts_ignore_the_status_tab_and_search(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $expectedCounts = ['all' => 3, 'pending' => 1, 'approved' => 1, 'denied' => 1];

        foreach ([[], ['status' => 'denied'], ['search' => (string) self::FIXTURE_APPROVED_WITHDRAWAL_ID]] as $query) {
            $this->assertSame($expectedCounts, $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: $query)->json('content.data.status_counts'));
        }

        $wider = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: ['period' => 'custom_date', 'from' => '2031-04-01', 'to' => '2031-05-31'])->json('content.data.status_counts');

        $this->assertSame(['all' => 5, 'pending' => 2, 'approved' => 1, 'denied' => 2], $wider);
    }

    public function test_the_status_filter_lists_only_that_status_and_the_counts_add_up(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $query = ['period' => 'custom_date', 'from' => '2031-04-01', 'to' => '2031-05-31'];

        foreach (['pending' => 2, 'approved' => 1, 'denied' => 2] as $status => $expected) {
            $response = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: $query + ['status' => $status]);

            $this->assertSame($expected, $response->json('content.pagination.total'));
            $this->assertSame([$status], array_values(array_unique(array_column($response->json('content.data.requests'), 'status'))));
            $this->assertSame($expected, $response->json('content.data.status_counts.'.$status));
            $this->assertSame($status, $response->json('content.params.status'));
        }
    }

    public function test_withdrawals_paginate_with_limit_and_offset(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $response = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: ['limit' => 2, 'offset' => 2]);

        $this->assertCount(1, $response->json('content.data.requests'));
        $this->assertSame(2, $response->json('content.pagination.current_page'));
        $this->assertSame(2, $response->json('content.pagination.last_page'));
        $this->assertSame(2, $response->json('content.pagination.per_page'));
        $this->assertSame(3, $response->json('content.pagination.total'));
        $this->assertSame(2, $response->json('content.params.limit'));
        $this->assertSame(2, $response->json('content.params.offset'));
    }

    public function test_a_bad_limit_falls_back_and_never_breaks_the_list(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        foreach ([['limit' => 0], ['limit' => 'abc'], ['limit' => -5], ['offset' => 0]] as $query) {
            $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: $query)
                ->assertOk()
                ->assertJsonPath('content.pagination.per_page', 10)
                ->assertJsonPath('content.pagination.current_page', 1);
        }

        $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: ['limit' => 5000])->assertOk()->assertJsonPath('content.pagination.per_page', 100);
    }

    public function test_a_vendor_sees_only_their_own_withdrawals_and_never_a_delivery_mans(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $data = $this->sellerGet(seller: $otherSeller, url: self::WITHDRAWALS_URL)->json('content.data');
        $earnings = $this->sellerGet(seller: $otherSeller, url: self::EARNINGS_URL)->json('content.data');
        $earningKpis = array_column($earnings['kpis'], null, 'key');

        $this->assertSame([self::FIXTURE_OTHER_VENDOR_WITHDRAWAL_ID], array_column($data['requests'], 'id'));
        $this->assertSame(1, $data['status_counts']['all']);
        $this->assertSame([self::FIXTURE_OTHER_VENDOR_WITHDRAWAL_ID], array_column($earnings['recent_withdrawals'], 'id'));
        $this->assertEquals(999.0, $earningKpis['pending']['value']);
        $this->assertEquals(0.0, $earnings['withdrawable_balance']);
    }

    public function test_a_query_cannot_choose_another_vendors_withdrawals_or_find_them_by_number(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $chosen = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: ['seller_id' => self::FIXTURE_OTHER_SELLER_ID])->json('content.data');
        $found = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: ['search' => (string) self::FIXTURE_OTHER_VENDOR_WITHDRAWAL_ID])->json('content.data');
        $deliveryMan = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL, query: ['search' => (string) self::FIXTURE_DELIVERY_MAN_WITHDRAWAL_ID])->json('content.data');

        $this->assertNotContains(self::FIXTURE_OTHER_VENDOR_WITHDRAWAL_ID, array_column($chosen['requests'], 'id'));
        $this->assertSame([], $found['requests']);
        $this->assertSame([], $deliveryMan['requests']);
    }

    public function test_earnings_and_withdrawals_need_a_vendor_token(): void
    {
        foreach ([self::EARNINGS_URL, self::WITHDRAWALS_URL] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_earnings_and_withdrawals_answer_the_validation_envelope(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $invalid = [
            self::EARNINGS_URL => [['period' => 'yesterday'], ['business_module' => 'unknown'], ['period' => 'custom_date']],
            self::WITHDRAWALS_URL => [['period' => 'yesterday'], ['period' => 'custom_date'], ['status' => 'settled'], ['search' => str_repeat('1', 101)]],
        ];

        foreach ($invalid as $url => $queries) {
            foreach ($queries as $query) {
                $this->sellerGet(seller: $seller, url: $url, query: $query)
                    ->assertUnprocessable()
                    ->assertJsonPath('identical_code', 'unprocessable_entity_422')
                    ->assertJsonPath('content', null);
            }
        }
    }

    public function test_earnings_and_withdrawals_send_plain_numbers_without_a_currency_or_a_sign_in_the_text(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);

        $earnings = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data');
        $withdrawals = $this->sellerGet(seller: $seller, url: self::WITHDRAWALS_URL)->json('content.data');
        $kpis = array_column($earnings['kpis'], null, 'key');
        $encoded = json_encode([$earnings, $withdrawals], JSON_UNESCAPED_UNICODE);

        $this->assertDoesNotMatchRegularExpression('/[$€£৳−]/u', $encoded);
        $this->assertIsNumeric($earnings['withdrawable_balance']);
        $this->assertEquals(8250.0, $earnings['withdrawable_balance']);
        $this->assertEquals(855.0, $kpis['earnings']['value']);
        $this->assertIsNotString($kpis['earnings']['value']);
        $this->assertIsNotString($earnings['calculation']['total']['amount']);
        $this->assertIsNotString($withdrawals['requests'][0]['amount']);

        foreach ($earnings['calculation']['rows'] as $row) {
            $this->assertIsNotString($row['amount']);
            $this->assertGreaterThanOrEqual(0, $row['amount']);
            $this->assertContains($row['sign'], ['+', '-']);
        }
    }

    public static function stockModules(): array
    {
        return [
            'all modules' => [[]],
            'all modules by name' => [['business_module' => 'all']],
            'retail' => [['business_module' => BusinessModule::RETAIL]],
            'wholesale' => [['business_module' => BusinessModule::WHOLESALE]],
            'search' => [['search' => 'variations']],
        ];
    }

    private function wholesaleStockLimit(Seller $seller): int
    {
        return (int) $seller->wholesale_stock_limit > 0 ? (int) $seller->wholesale_stock_limit : max((int) getWebConfig(name: 'wholesale_stock_limit'), 0);
    }

    #[DataProvider('stockModules')]
    public function test_stock_health_matches_the_panel_stock_health(array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $response = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: $query)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');
        $data = $response->json('content.data');
        $panel = $this->panelData(seller: $seller, controller: StockHealthController::class, query: $query);

        $this->assertSame($panel['snapshot']['low'], number_format($data['summary']['low_stock']));
        $this->assertSame($panel['snapshot']['out'], number_format($data['summary']['out_of_stock']));
        $this->assertSame($panel['snapshot']['low_note'], $data['summary']['low_stock_note']);
        $this->assertSame(($query['business_module'] ?? null) === BusinessModule::WHOLESALE ? $this->wholesaleStockLimit(seller: $seller) : 10, $data['summary']['low_stock_limit']);
        $this->assertCount(count($panel['productRows']), $data['products']);
        $this->assertSame($panel['products']->total(), $response->json('content.pagination.total'));

        foreach ($panel['productRows'] as $index => $panelRow) {
            $row = $data['products'][$index];
            $this->assertSame($panelRow['name'], $row['name']);
            $this->assertSame($panelRow['category'], $row['category'] ?? '—');
            $this->assertSame($panelRow['variants_out'], $row['variants_out'] ?? '—');
            $this->assertSame($panelRow['units'], number_format($row['units']));
            $this->assertSame($panelRow['restock_requests'], number_format($row['restock_requests']));
            $this->assertSame($panelRow['band'], $row['band']);
            $this->assertSame($panelRow['band_label'], $row['band_label']);
        }
    }

    public function test_the_stock_counts_match_the_overview_attention_counts(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $summary = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data.summary');
        $attention = array_column($this->sellerGet(seller: $seller, url: self::OVERVIEW_URL)->json('content.data.attention'), 'count', 'key');

        $this->assertSame(3, $summary['low_stock']);
        $this->assertSame(2, $summary['out_of_stock']);
        $this->assertSame($attention['low_stock'], $summary['low_stock']);
        $this->assertSame($attention['out_of_stock'], $summary['out_of_stock']);
    }

    public function test_the_band_filter_lists_only_that_band_and_leaves_the_counts_alone(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        foreach (['low' => 3, 'out' => 2] as $band => $expected) {
            $response = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: ['band' => $band]);

            $this->assertSame($expected, $response->json('content.pagination.total'));
            $this->assertSame([$band], array_values(array_unique(array_column($response->json('content.data.products'), 'band'))));
            $this->assertSame(['low_stock' => 3, 'out_of_stock' => 2], array_intersect_key($response->json('content.data.summary'), ['low_stock' => true, 'out_of_stock' => true]));
            $this->assertSame($band, $response->json('content.params.band'));
        }
    }

    public function test_the_out_of_stock_list_follows_the_panel_attention_order(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedStockRestockRequests(productId: self::FIXTURE_OUT_OF_STOCK_PRODUCT_ID, customerIds: [1]);
        $this->seedStockRestockRequests(productId: self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID, customerIds: [1, 2, 3]);

        $rows = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: ['band' => 'out'])->json('content.data.products');
        $panel = $this->panelData(seller: $seller, controller: StockHealthController::class, query: []);
        $panelOut = array_values(array_filter($panel['attention'], fn (array $card): bool => $card['band'] === 'out'));

        $this->assertSame(array_column($panelOut, 'name'), array_column($rows, 'name'));
        $this->assertSame([self::FIXTURE_OUT_OF_STOCK_PRODUCT_ID => 1, self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID => 3], array_intersect_key(array_column($rows, 'restock_requests', 'id'), [self::FIXTURE_OUT_OF_STOCK_PRODUCT_ID => true, self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID => true]));
    }

    public function test_the_out_of_stock_list_pages_lowest_stock_first(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        DB::table('products')->where('id', self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID)->update(['current_stock' => -2]);

        $query = ['band' => 'out', 'limit' => 1];
        $first = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: $query + ['offset' => 1]);
        $second = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: $query + ['offset' => 2]);

        $this->assertSame(2, $first->json('content.pagination.total'));
        $this->assertSame(self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID, $first->json('content.data.products.0.id'));
        $this->assertSame(self::FIXTURE_OUT_OF_STOCK_PRODUCT_ID, $second->json('content.data.products.0.id'));
    }

    public function test_the_low_stock_list_follows_the_panel_stock_details_order(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $rows = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: ['band' => 'low'])->json('content.data.products');
        $panelRows = $this->panelData(seller: $seller, controller: StockHealthController::class, query: [])['productRows'];

        $this->assertSame(array_column(array_values(array_filter($panelRows, fn (array $row): bool => $row['band'] === 'low')), 'name'), array_column($rows, 'name'));
    }

    public function test_a_stock_row_holds_what_the_update_sheet_needs_for_each_module(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $rows = array_column($this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data.products'), null, 'id');
        $retail = $rows[self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID];
        $wholesale = $rows[self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID];
        $plain = $rows[self::FIXTURE_LOW_STOCK_PRODUCT_ID];

        $this->assertSame(BusinessModule::RETAIL, $retail['business_module']);
        $this->assertSame('CODE-'.self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID, $retail['code']);
        $this->assertSame(6, $retail['units']);
        $this->assertSame('6 left', $retail['units_label']);
        $this->assertTrue($retail['has_variations']);
        $this->assertSame('2 variations', $retail['variations_count_label']);
        $this->assertEquals([['type' => 'M-Black', 'price' => 25, 'sku' => 'RV-M', 'qty' => 2], ['type' => 'L-Black', 'price' => 27.5, 'sku' => 'RV-L', 'qty' => 4]], $retail['variations']);
        $this->assertArrayHasKey('thumbnail_url', $retail);

        $this->assertSame(BusinessModule::WHOLESALE, $wholesale['business_module']);
        $this->assertSame('1 of 3', $wholesale['variants_out']);
        $this->assertSame('3 variations', $wholesale['variations_count_label']);
        $this->assertSame(['W-Red', 'W-Blue', 'W-Green'], array_column($wholesale['variations'], 'type'));
        $this->assertSame([5, 3, 0], array_column($wholesale['variations'], 'qty'));

        $this->assertFalse($plain['has_variations']);
        $this->assertNull($plain['variations_count_label']);
        $this->assertSame([], $plain['variations']);
        $this->assertNull($plain['variants_out']);
        $this->assertSame(2, $plain['restock_requests']);
    }

    public function test_a_retail_product_with_variations_shows_its_variants_out(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        DB::table('products_retail')->where('product_id', self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID)->update(['variation' => json_encode([
            ['type' => 'M-Black', 'price' => 25, 'sku' => 'RV-M', 'qty' => 0],
            ['type' => 'L-Black', 'price' => 27.5, 'sku' => 'RV-L', 'qty' => 6],
        ])]);

        $row = array_column($this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data.products'), null, 'id')[self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID];
        $panelRow = array_column($this->panelData(seller: $seller, controller: StockHealthController::class, query: [])['productRows'], null, 'name')[$row['name']];

        $this->assertSame('1 of 2', $row['variants_out']);
        $this->assertSame('1 of 2', $panelRow['variants_out']);
    }

    public function test_the_panel_stock_details_link_each_product_to_its_own_module_page(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $names = DB::table('products')->whereIn('id', [self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID, self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID])->pluck('name', 'id');

        $panelRows = array_column($this->panelData(seller: $seller, controller: StockHealthController::class, query: [])['productRows'], null, 'name');

        $this->assertSame(route('vendor.retail.products.view', ['id' => self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID]), $panelRows[$names[self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID]]['url']);
        $this->assertSame(route('vendor.wholesale.products.view.overview', ['id' => self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID]), $panelRows[$names[self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID]]['url']);
    }

    public function test_one_variation_reads_in_the_singular(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        DB::table('products_retail')->where('product_id', self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID)->update(['variation' => json_encode([['type' => 'M', 'price' => 1, 'sku' => 'S', 'qty' => 6]])]);

        $rows = array_column($this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data.products'), null, 'id');

        $this->assertSame('1 variation', $rows[self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID]['variations_count_label']);
    }

    public function test_stock_health_lists_only_physical_products_and_ignores_the_date_range(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $default = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data');
        $dated = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: ['period' => 'custom_date', 'from' => '2030-01-01', 'to' => '2030-01-05'])->json('content.data');

        $this->assertNotContains(self::FIXTURE_DIGITAL_PRODUCT_ID, array_column($default['products'], 'id'));
        $this->assertSame($default, $dated);
    }

    public function test_stock_health_queries_do_not_grow_with_the_page(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        foreach (range(1, 10) as $step) {
            $retailId = self::FIXTURE_OTHER_VENDOR_PRODUCT_ID + ($step * 2);
            $wholesaleId = $retailId + 1;
            $this->seedFixtureProduct(id: $retailId, name: 'Report extra retail '.$step, currentStock: 200 + $step);
            DB::table('products_retail')->insert(['product_id' => $retailId, 'variation' => json_encode([['type' => 'A', 'price' => 1, 'sku' => 'A', 'qty' => 200 + $step]])]);
            $this->seedFixtureProduct(id: $wholesaleId, name: 'Report extra wholesale '.$step, currentStock: 200 + $step, module: BusinessModule::WHOLESALE);
            DB::table('product_stocks')->insert(['product_id' => $wholesaleId, 'variant' => 'A', 'sku' => 'A', 'price' => 0, 'qty' => 200 + $step]);
        }

        $headers = $this->sellerHeaders(seller: $seller) + ['lang' => 'en'];
        $countQueries = function (int $limit) use ($headers): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withHeaders($headers)->getJson(self::STOCK_HEALTH_URL.'?limit='.$limit)->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $countQueries(16);
        $countQueries(16);

        $this->assertSame($countQueries(16), $countQueries(26));
    }

    public function test_stock_health_paginates_and_a_vendor_sees_only_their_own_products(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $page = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: ['limit' => 2, 'offset' => 2]);
        $other = $this->sellerGet(seller: $otherSeller, url: self::STOCK_HEALTH_URL)->json('content.data');
        $chosen = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: ['seller_id' => self::FIXTURE_OTHER_SELLER_ID])->json('content.data');

        $this->assertCount(2, $page->json('content.data.products'));
        $this->assertSame(2, $page->json('content.pagination.current_page'));
        $this->assertSame(6, $page->json('content.pagination.total'));
        $this->assertSame([self::FIXTURE_OTHER_VENDOR_PRODUCT_ID], array_column($other['products'], 'id'));
        $this->assertNotContains(self::FIXTURE_OTHER_VENDOR_PRODUCT_ID, array_column($chosen['products'], 'id'));
    }

    public function test_stock_health_needs_a_vendor_token_and_valid_filters(): void
    {
        $this->getJson(self::STOCK_HEALTH_URL)->assertUnauthorized();
        $seller = $this->seedVendorReportFixture(withLedger: false);

        foreach ([['business_module' => BusinessModule::AUCTION], ['business_module' => 'unknown'], ['band' => 'healthy'], ['search' => str_repeat('a', 101)]] as $query) {
            $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL, query: $query)
                ->assertUnprocessable()
                ->assertJsonPath('identical_code', 'unprocessable_entity_422')
                ->assertJsonPath('content', null);
        }
    }

    public function test_stock_health_sends_no_currency(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $data = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data');
        $rows = array_column($data['products'], null, 'id');

        $this->assertDoesNotMatchRegularExpression('/[$€£৳−]/u', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertIsNotString($rows[self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID]['variations'][0]['price']);
    }

    public function test_saving_retail_variations_keeps_price_and_sku_and_adds_up_the_total(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $response = $this->sellerPut(seller: $seller, url: sprintf(self::RETAIL_STOCK_SAVE_URL, self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID), body: ['variation' => [['type' => 'M-Black', 'qty' => 7]]])
            ->assertOk()
            ->assertJsonPath('identical_code', 'product_quantity_updated_200');
        $row = array_column($this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data.products'), null, 'id')[self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID];

        $this->assertSame(['id' => self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID, 'business_module' => BusinessModule::RETAIL, 'current_stock' => 11], $response->json('content.data'));
        $this->assertSame(11, (int) DB::table('products')->where('id', self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID)->value('current_stock'));
        $this->assertEquals([['type' => 'M-Black', 'price' => 25, 'sku' => 'RV-M', 'qty' => 7], ['type' => 'L-Black', 'price' => 27.5, 'sku' => 'RV-L', 'qty' => 4]], $row['variations']);
        $this->assertSame('low', $row['band']);
    }

    public function test_saving_wholesale_variations_adds_up_the_total(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $response = $this->sellerPut(seller: $seller, url: sprintf(self::WHOLESALE_STOCK_SAVE_URL, self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID), body: ['variation' => [['type' => 'W-Red', 'qty' => 6], ['type' => 'W-Green', 'qty' => 2]]])
            ->assertOk()
            ->assertJsonPath('identical_code', 'product_quantity_updated_200');

        $this->assertSame(['id' => self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID, 'business_module' => BusinessModule::WHOLESALE, 'current_stock' => 11], $response->json('content.data'));
        $this->assertSame([6, 3, 2], DB::table('product_stocks')->where('product_id', self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID)->orderBy('id')->pluck('qty')->map(fn ($qty): int => (int) $qty)->all());
    }

    public function test_saving_a_product_without_variations_takes_current_stock(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $this->sellerPut(seller: $seller, url: sprintf(self::RETAIL_STOCK_SAVE_URL, self::FIXTURE_LOW_STOCK_PRODUCT_ID), body: ['current_stock' => 33])->assertOk()->assertJsonPath('content.data.current_stock', 33);
        $this->sellerPut(seller: $seller, url: sprintf(self::WHOLESALE_STOCK_SAVE_URL, self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID), body: ['current_stock' => 44])->assertOk()->assertJsonPath('content.data.current_stock', 44);

        $this->assertSame(33, (int) DB::table('products')->where('id', self::FIXTURE_LOW_STOCK_PRODUCT_ID)->value('current_stock'));
        $this->assertSame(44, (int) DB::table('products')->where('id', self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID)->value('current_stock'));
    }

    public static function rejectedStockSaves(): array
    {
        $retail = self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID;
        $retailSimple = self::FIXTURE_LOW_STOCK_PRODUCT_ID;
        $wholesale = self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID;
        $wholesaleSimple = self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID;

        return [
            'retail with variations, stock only' => [self::RETAIL_STOCK_SAVE_URL, $retail, ['current_stock' => 9], 'stock_variations_required_422'],
            'retail, unknown variation' => [self::RETAIL_STOCK_SAVE_URL, $retail, ['variation' => [['type' => 'Nope', 'qty' => 1]]], 'stock_variation_unknown_422'],
            'retail simple, variation only' => [self::RETAIL_STOCK_SAVE_URL, $retailSimple, ['variation' => [['type' => 'x', 'qty' => 500]]], 'stock_has_no_variations_422'],
            'retail simple, nothing' => [self::RETAIL_STOCK_SAVE_URL, $retailSimple, [], 'stock_quantity_required_422'],
            'retail, negative' => [self::RETAIL_STOCK_SAVE_URL, $retailSimple, ['current_stock' => -1], 'unprocessable_entity_422'],
            'wholesale with variations, stock only' => [self::WHOLESALE_STOCK_SAVE_URL, $wholesale, ['current_stock' => 9], 'stock_variations_required_422'],
            'wholesale, unknown variation' => [self::WHOLESALE_STOCK_SAVE_URL, $wholesale, ['variation' => [['type' => 'Nope', 'qty' => 1]]], 'stock_variation_unknown_422'],
            'wholesale simple, variation only' => [self::WHOLESALE_STOCK_SAVE_URL, $wholesaleSimple, ['variation' => [['type' => 'x', 'qty' => 500]]], 'stock_has_no_variations_422'],
            'wholesale simple, nothing' => [self::WHOLESALE_STOCK_SAVE_URL, $wholesaleSimple, [], 'stock_quantity_required_422'],
            'wholesale, negative' => [self::WHOLESALE_STOCK_SAVE_URL, $wholesale, ['variation' => [['type' => 'W-Red', 'qty' => -1]]], 'unprocessable_entity_422'],
        ];
    }

    #[DataProvider('rejectedStockSaves')]
    public function test_a_rejected_stock_save_answers_422_and_changes_nothing(string $url, int $productId, array $body, string $identicalCode): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $stockBefore = DB::table('products')->where('id', $productId)->value('current_stock');
        $variationBefore = DB::table('products_retail')->where('product_id', $productId)->value('variation');

        $this->sellerPut(seller: $seller, url: sprintf($url, $productId), body: $body)
            ->assertUnprocessable()
            ->assertJsonPath('identical_code', $identicalCode);

        $this->assertEquals($stockBefore, DB::table('products')->where('id', $productId)->value('current_stock'));
        $this->assertSame($variationBefore, DB::table('products_retail')->where('product_id', $productId)->value('variation'));
    }

    public function test_a_stock_save_stays_inside_the_vendor_and_the_module(): void
    {
        $this->putJson(sprintf(self::RETAIL_STOCK_SAVE_URL, self::FIXTURE_LOW_STOCK_PRODUCT_ID), ['current_stock' => 5])->assertUnauthorized();
        $this->putJson(sprintf(self::WHOLESALE_STOCK_SAVE_URL, self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID), ['current_stock' => 5])->assertUnauthorized();

        $seller = $this->seedVendorReportFixture(withLedger: false);
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $this->sellerPut(seller: $otherSeller, url: sprintf(self::RETAIL_STOCK_SAVE_URL, self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID), body: ['variation' => [['type' => 'M-Black', 'qty' => 99]]])->assertNotFound();
        $this->sellerPut(seller: $otherSeller, url: sprintf(self::WHOLESALE_STOCK_SAVE_URL, self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID), body: ['variation' => [['type' => 'W-Red', 'qty' => 99]]])->assertNotFound();
        $this->sellerPut(seller: $seller, url: sprintf(self::RETAIL_STOCK_SAVE_URL, self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID), body: ['current_stock' => 5])->assertNotFound();
        $this->sellerPut(seller: $seller, url: sprintf(self::WHOLESALE_STOCK_SAVE_URL, self::FIXTURE_LOW_STOCK_PRODUCT_ID), body: ['current_stock' => 5])->assertNotFound();

        $this->assertSame(6, (int) DB::table('products')->where('id', self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID)->value('current_stock'));
        $this->assertSame(8, (int) DB::table('products')->where('id', self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID)->value('current_stock'));
    }

    public function test_a_malformed_stored_variation_does_not_break_stock_health(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        foreach (['""', 'false', '0', '[1]', ''] as $stored) {
            DB::table('products_retail')->where('product_id', self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID)->update(['variation' => $stored]);

            $row = array_column($this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->assertOk()->json('content.data.products'), null, 'id')[self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID];

            $this->assertSame([], $row['variations']);
        }
    }

    public function test_the_existing_quantity_endpoints_still_require_current_stock(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $this->sellerPut(seller: $seller, url: sprintf(self::RETAIL_QUANTITY_URL, self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID), body: ['variation' => [['type' => 'M-Black', 'price' => 25, 'sku' => 'RV-M', 'qty' => 7]]])->assertUnprocessable();
        $this->sellerPut(seller: $seller, url: sprintf(self::WHOLESALE_QUANTITY_URL, self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID), body: ['variation' => [['type' => 'W-Red', 'qty' => 6]]])->assertUnprocessable();
        $this->sellerPut(seller: $seller, url: sprintf(self::RETAIL_QUANTITY_URL, self::FIXTURE_LOW_STOCK_PRODUCT_ID), body: ['current_stock' => 33])->assertOk();
        $this->sellerPut(seller: $seller, url: sprintf(self::WHOLESALE_QUANTITY_URL, self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID), body: ['current_stock' => 44])->assertOk();
    }

    #[DataProvider('reportScenarios')]
    public function test_tax_matches_the_panel_tax_report(bool $withLedger, array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: $withLedger);
        $this->seedFixtureTaxData();

        $data = $this->sellerGet(seller: $seller, url: self::TAX_URL, query: $query)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');
        $panel = $this->panelData(seller: $seller, controller: TaxController::class, query: $query);

        $this->assertCount(4, $data['kpis']);

        foreach ($panel['summary'] as $index => $panelCard) {
            $kpi = $data['kpis'][$index];
            $this->assertSame($panelCard['label'], $kpi['label']);
            $this->assertSame($panelCard['value'], $kpi['is_money'] ? $this->presenter()->kpiMoney(usdAmount: $kpi['value']) : number_format($kpi['value']));
            $this->assertSame($panelCard['growth'], $kpi['growth']);
            $this->assertSame($panelCard['note'], $kpi['note']);
        }

        $this->assertSame($panel['taxType']['total'], $this->presenter()->compactMoney(usdAmount: $data['tax_types']['total']));

        foreach ($panel['taxType']['rows'] as $index => $panelRow) {
            $this->assertSame($panelRow['label'], $data['tax_types']['rows'][$index]['label']);
            $this->assertSame($panelRow['value'], $this->presenter()->compactMoney(usdAmount: $data['tax_types']['rows'][$index]['amount']));
            $this->assertEquals($panelRow['share'], $data['tax_types']['rows'][$index]['share']);
        }

        $this->assertSame($panel['categoryTax']['total'], $this->presenter()->compactMoney(usdAmount: $data['categories']['total']));
        $this->assertCount(count($panel['categoryTax']['rows']), $data['categories']['rows']);

        foreach ($panel['categoryTax']['rows'] as $index => $panelRow) {
            $row = $data['categories']['rows'][$index];
            $this->assertSame($index + 1, $row['rank']);
            $this->assertSame($panelRow['name'], $row['name']);
            $this->assertSame($panelRow['rate'], $row['rate']);
            $this->assertSame($panelRow['value'], $this->presenter()->compactMoney(usdAmount: $row['amount']));
            $this->assertEquals($panelRow['share'], $row['share']);
            $this->assertSame($panelRow['growth'], $row['growth']);
        }

        $this->assertSame($panel['returns']['tax'], $this->presenter()->compactMoney(usdAmount: $data['returns']['tax_reversed']));
        $this->assertSame($panel['returns']['products'], number_format($data['returns']['refunded_products']));
        $this->assertSame($panel['returns']['growth'], $data['returns']['growth']);
        $this->assertSame($panel['returns']['module'], $data['returns']['module']);
        $this->assertSame(array_slice(array_column($panel['orderRows'], 'id'), 0, 5), array_column($data['recent_orders'], 'order_id'));
    }

    public static function taxedOrderScenarios(): array
    {
        return [
            'default period' => [[]],
            'retail' => [['business_module' => BusinessModule::RETAIL]],
            'wholesale' => [['business_module' => BusinessModule::WHOLESALE]],
            'custom range' => [['period' => 'custom_date', 'from' => '2031-04-01', 'to' => '2031-05-31']],
            'empty range' => [['period' => 'custom_date', 'from' => '2030-01-01', 'to' => '2030-01-05']],
            'search part of the number' => [['search' => '7102']],
            'search with no match' => [['search' => 'nothing']],
        ];
    }

    public function test_the_tax_type_and_category_splits_add_up_to_the_tax_collected(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $auctionId = $this->seedSellerAuction(sellerId: $seller->id, status: AuctionStatus::PURCHASE_COMPLETE, createdAt: Carbon::now()->subDay(), overrides: ['total_tax_amount' => 4.68], winningBid: 120);
        DB::table('auction_transactions')->insert([
            'transaction_id' => 'tax-split-'.$auctionId,
            'auction_product_id' => $auctionId,
            'user_id' => 1,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => 124.68,
            'payment_status' => PaymentStatus::PAID,
            'transaction_ref' => 'tax-split-ref-'.$auctionId,
            'created_at' => Carbon::now()->subDay(),
            'updated_at' => Carbon::now()->subDay(),
        ]);
        AppCache::forgetGroup(CacheGroup::AUCTION_REPORTS);
        $this->seedFixtureOrderTaxRow(orderId: self::FIXTURE_TAX_ADDED_ORDER_ID, amount: 2, taxOn: 'tax_on_delivery_charge');

        $data = $this->sellerGet(seller: $seller, url: self::TAX_URL, query: [])->assertOk()->json('content.data');
        $collected = collect($data['kpis'])->firstWhere('key', 'tax_collected')['value'];
        $auctionCategory = collect($data['categories']['rows'])->firstWhere('name', 'Auction claim tax');
        $this->assertNotNull($auctionCategory);
        $this->assertEqualsWithDelta(4.68, $auctionCategory['amount'], 0.001);
        $this->assertEqualsWithDelta(4.68, collect($data['tax_types']['rows'])->firstWhere('label', 'Auction claim tax')['amount'] ?? 0, 0.001);
        $otherCategory = collect($data['categories']['rows'])->firstWhere('name', 'Other tax');
        $otherType = collect($data['tax_types']['rows'])->firstWhere('label', 'Other tax');

        $this->assertNotNull($otherCategory);
        $this->assertNotNull($otherType);
        $this->assertEqualsWithDelta($otherCategory['amount'], $otherType['amount'], 0.001);
        $this->assertEqualsWithDelta($collected, $data['categories']['total'], 0.001);
        $this->assertEqualsWithDelta($collected, $data['tax_types']['total'], 0.001);
        $this->assertEqualsWithDelta($collected, array_sum(array_column($data['tax_types']['rows'], 'amount')), 0.001);

        $panel = $this->panelData(seller: $seller, controller: TaxController::class, query: []);
        $this->assertSame($this->presenter()->compactMoney(usdAmount: $collected), $panel['setupTypeTax']['total']);
        $this->assertContains('Auction claim tax', array_column($panel['setupTypeTax']['rows'], 'label'));
        $this->assertContains('Other tax', array_column($panel['setupTypeTax']['rows'], 'label'));
    }

    public function test_tax_category_rows_keep_the_category_id_out_of_the_api(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $rows = $this->sellerGet(seller: $seller, url: self::TAX_URL, query: [])->assertOk()->json('content.data.categories.rows');

        $this->assertNotEmpty($rows);
        $this->assertArrayNotHasKey('category_id', $rows[0]);
    }

    #[DataProvider('taxedOrderScenarios')]
    public function test_taxed_orders_match_the_panel_taxed_orders_table(array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $response = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL, query: $query)->assertOk()->assertJsonPath('identical_code', 'data_fetched_200');
        $rows = $response->json('content.data.orders');
        $panel = $this->panelData(seller: $seller, controller: TaxController::class, query: $query);

        $this->assertCount(count($panel['orderRows']), $rows);
        $this->assertSame($panel['orders']->total(), $response->json('content.pagination.total'));

        foreach ($panel['orderRows'] as $index => $panelRow) {
            $row = $rows[$index];
            $this->assertSame($panelRow['id'], $row['order_id']);
            $this->assertSame($panelRow['date'], $row['date']);
            $this->assertSame($panelRow['module'], $row['business_module']);
            $this->assertSame($panelRow['module_label'], $row['module_label']);
            $this->assertSame($panelRow['order_amount'], $this->presenter()->fullMoney(usdAmount: $row['order_amount']));
            $this->assertSame($panelRow['taxable_amount'], $this->presenter()->fullMoney(usdAmount: $row['taxable_amount']));
            $this->assertSame($panelRow['tax'], $this->presenter()->fullMoney(usdAmount: $row['tax']));
            $this->assertSame($panelRow['type_label'], $row['tax_type_label']);
        }
    }

    public function test_the_tax_type_filter_keeps_mixed_orders_under_all_and_counts_stay_put(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $expectedCounts = ['all' => 3, 'added_at_checkout' => 1, 'included_in_price' => 1];
        $orderIds = fn (array $query): array => array_column($this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL, query: $query)->json('content.data.orders'), 'order_id');

        $this->assertEqualsCanonicalizing([self::FIXTURE_TAX_ADDED_ORDER_ID, self::FIXTURE_TAX_INCLUDED_ORDER_ID, self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID], $orderIds([]));
        $this->assertSame([self::FIXTURE_TAX_ADDED_ORDER_ID], $orderIds(['tax_type' => 'added_at_checkout']));
        $this->assertSame([self::FIXTURE_TAX_INCLUDED_ORDER_ID], $orderIds(['tax_type' => 'included_in_price']));

        foreach ([[], ['tax_type' => 'included_in_price'], ['search' => '7102']] as $query) {
            $this->assertSame($expectedCounts, $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL, query: $query)->json('content.data.type_counts'));
        }

        $rows = array_column($this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL)->json('content.data.orders'), null, 'order_id');
        $this->assertSame('mixed', $rows[self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID]['tax_type']);
        $this->assertSame('Mixed', $rows[self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID]['tax_type_label']);
        $this->assertSame('May 2031', $rows[self::FIXTURE_TAX_ADDED_ORDER_ID]['month']);
        $this->assertSame(Carbon::parse(self::FIXTURE_CURRENT_DATE)->toIso8601String(), $rows[self::FIXTURE_TAX_ADDED_ORDER_ID]['settled_at']);
    }

    public function test_taxed_orders_paginate_and_a_bad_limit_never_breaks_the_list(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $page = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL, query: ['limit' => 2, 'offset' => 2]);

        $this->assertCount(1, $page->json('content.data.orders'));
        $this->assertSame(2, $page->json('content.pagination.current_page'));
        $this->assertSame(2, $page->json('content.pagination.last_page'));
        $this->assertSame(3, $page->json('content.pagination.total'));
        $this->assertSame(2, $page->json('content.params.offset'));

        foreach ([['limit' => 0], ['limit' => 'abc'], ['offset' => -1]] as $query) {
            $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL, query: $query)->assertOk()->assertJsonPath('content.pagination.per_page', 10);
        }
    }

    public function test_order_tax_details_add_up_to_the_row_for_each_module(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $details = fn (int $orderId): array => $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL.'/'.$orderId)->assertOk()->assertJsonPath('identical_code', 'data_fetched_200')->json('content.data');

        $retail = $details(self::FIXTURE_TAX_ADDED_ORDER_ID);
        $this->assertSame(BusinessModule::RETAIL, $retail['business_module']);
        $this->assertSame([['name' => 'Report fashion', 'rate' => '8%', 'sign' => null, 'amount' => 5]], $retail['breakdown']);
        $this->assertEquals(['label' => 'Total tax', 'amount' => 5], $retail['breakdown_total']);

        $wholesale = $details(self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID);
        $this->assertSame(BusinessModule::WHOLESALE, $wholesale['business_module']);
        $this->assertSame('mixed', $wholesale['tax_type']);
        $this->assertSame(['Report fashion', 'Report gadgets'], array_column($wholesale['breakdown'], 'name'));
        $this->assertSame(['8%, 10%', '8%, 10%'], array_column($wholesale['breakdown'], 'rate'));
        $this->assertEquals(20, array_sum(array_column($wholesale['breakdown'], 'amount')));
        $this->assertEquals(20, $wholesale['breakdown_total']['amount']);

        $listRow = array_column($this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL)->json('content.data.orders'), null, 'order_id')[self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID];
        $this->assertSame($listRow, array_intersect_key($wholesale, $listRow));
    }

    public function test_tax_the_items_do_not_explain_comes_as_an_other_tax_line(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $this->seedFixtureOrderTaxRow(orderId: self::FIXTURE_TAX_INCLUDED_ORDER_ID, amount: 2, taxOn: 'tax_on_delivery_charge');
        $more = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL.'/'.self::FIXTURE_TAX_INCLUDED_ORDER_ID)->assertOk()->json('content.data');
        DB::table('order_taxes')->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->update(['tax_amount' => 3]);
        $less = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL.'/'.self::FIXTURE_TAX_ADDED_ORDER_ID)->assertOk()->json('content.data');

        $this->assertEquals(['name' => 'Other tax', 'rate' => null, 'sign' => null, 'amount' => 2], $more['breakdown'][1]);
        $this->assertEquals(7, $more['breakdown_total']['amount']);
        $this->assertEquals(['name' => 'Other tax', 'rate' => null, 'sign' => '-', 'amount' => 2], $less['breakdown'][1]);
        $this->assertEquals(3, $less['breakdown_total']['amount']);
    }

    public function test_order_tax_details_do_not_depend_on_the_period(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL.'/'.self::FIXTURE_TAX_PREVIOUS_ORDER_ID)
            ->assertOk()
            ->assertJsonPath('content.data.order_id', self::FIXTURE_TAX_PREVIOUS_ORDER_ID)
            ->assertJsonPath('content.data.date', '20 Apr 2031');
    }

    public function test_order_tax_details_answer_404_for_anything_but_the_vendors_own_taxed_delivered_order(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        foreach ([self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID, self::FIXTURE_UNTAXED_ORDER_ID, self::FIXTURE_FIRST_ORDER_ID + 3, 1] as $orderId) {
            $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL.'/'.$orderId)
                ->assertNotFound()
                ->assertJsonPath('identical_code', 'order_not_found_404');
        }

        $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL.'/abc')->assertNotFound();
    }

    public function test_a_vendor_sees_only_their_own_tax(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $other = $this->sellerGet(seller: $otherSeller, url: self::TAX_URL)->json('content.data');
        $otherOrders = $this->sellerGet(seller: $otherSeller, url: self::TAXED_ORDERS_URL)->json('content.data.orders');
        $chosen = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL, query: ['seller_id' => self::FIXTURE_OTHER_SELLER_ID])->json('content.data.orders');
        $found = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL, query: ['search' => (string) self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID])->json('content.data.orders');

        $this->assertEquals(9, array_column($other['kpis'], null, 'key')['tax_collected']['value']);
        $this->assertSame([self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID], array_column($otherOrders, 'order_id'));
        $this->assertSame([self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID], array_column($other['recent_orders'], 'order_id'));
        $this->assertNotContains(self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID, array_column($chosen, 'order_id'));
        $this->assertSame([], $found);
    }

    public function test_the_tax_endpoints_need_a_vendor_token_and_valid_filters(): void
    {
        foreach ([self::TAX_URL, self::TAXED_ORDERS_URL, self::TAXED_ORDERS_URL.'/1'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        $seller = $this->seedVendorReportFixture(withLedger: false);
        $invalid = [
            self::TAX_URL => [['period' => 'yesterday'], ['business_module' => 'unknown'], ['period' => 'custom_date']],
            self::TAXED_ORDERS_URL => [['period' => 'yesterday'], ['tax_type' => 'mixed'], ['tax_type' => 'unknown'], ['search' => str_repeat('1', 101)]],
        ];

        foreach ($invalid as $url => $queries) {
            foreach ($queries as $query) {
                $this->sellerGet(seller: $seller, url: $url, query: $query)
                    ->assertUnprocessable()
                    ->assertJsonPath('identical_code', 'unprocessable_entity_422')
                    ->assertJsonPath('content', null);
            }
        }
    }

    public function test_the_tax_endpoints_send_plain_numbers_without_a_currency(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $tax = $this->sellerGet(seller: $seller, url: self::TAX_URL)->json('content.data');
        $orders = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL)->json('content.data');
        $details = $this->sellerGet(seller: $seller, url: self::TAXED_ORDERS_URL.'/'.self::FIXTURE_TAX_INCLUDED_ORDER_ID)->json('content.data');
        $kpis = array_column($tax['kpis'], null, 'key');

        $this->assertDoesNotMatchRegularExpression('/[$€£৳]/u', json_encode([$tax, $orders, $details], JSON_UNESCAPED_UNICODE));
        $this->assertEquals(30.0, $kpis['tax_collected']['value']);
        $this->assertTrue($kpis['tax_collected']['is_money']);
        $this->assertSame(3, $kpis['orders_with_tax']['value']);
        $this->assertFalse($kpis['orders_with_tax']['is_money']);
        $this->assertEquals(100.0, $kpis['non_taxed_sales']['value']);
        $this->assertIsNotString($details['tax']);
        $this->assertIsNotString($details['breakdown'][0]['amount']);
    }

    #[DataProvider('reportScenarios')]
    public function test_expenses_match_the_panel_expense_report(bool $withLedger, array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: $withLedger);
        $this->seedFixtureExpenseData();

        $data = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL, query: $query)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');
        $panel = $this->panelData(seller: $seller, controller: ExpenseController::class, query: $query, requestClass: ExpenseListRequest::class);
        $panelTotal = array_column($panel['summary'], null, 'label')['Total expense'];
        $categoryAmounts = array_values(array_filter(array_column($data['categories'], 'amount'), fn (float|int $amount): bool => $amount > 0));
        rsort($categoryAmounts);

        $this->assertSame('Discount you funded', $data['total']['label']);
        $this->assertSame($panelTotal['full_value'], $this->presenter()->fullMoney(usdAmount: $data['total']['value']));
        $this->assertSame($panelTotal['growth'], $data['total']['growth']);
        $this->assertSame(array_column($panel['calculation']['rows'], 'full_value'), array_map(fn (float|int $amount): string => $this->presenter()->fullMoney(usdAmount: $amount), $categoryAmounts));
        $this->assertSame(array_column($panel['topCoupons'], 'label'), array_column($data['top_coupons'], 'code'));
    }

    #[DataProvider('reportScenarios')]
    public function test_expense_rows_add_up_to_the_panel_total(bool $withLedger, array $query): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: $withLedger);
        $this->seedFixtureExpenseData();

        $total = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL, query: $query)->json('content.data.total.value');
        $rows = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: $query + ['limit' => 100])->assertOk()->json('content.data.expenses');

        $this->assertEqualsWithDelta($total, array_sum(array_column($rows, 'amount')), 0.0001);
    }

    public function test_expense_figures_follow_the_panels_funding_rules(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();

        $data = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL)->json('content.data');
        $categories = array_column($data['categories'], null, 'key');
        $list = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL)->json('content.data');
        $rows = array_column($list['expenses'], null, 'order_id');

        $this->assertEquals(26.0, $data['total']['value']);
        $this->assertEquals(4.0, $data['total']['free_delivery']);
        $this->assertSame(['coupon', 'extra', 'free_delivery'], array_keys($categories));
        $this->assertEquals([12.0, 10.0, 4.0], array_column($data['categories'], 'amount'));
        $this->assertSame([1, 1, 1], array_column($data['categories'], 'orders'));
        $this->assertSame(46.2, $categories['coupon']['share']);
        $this->assertSame(['all' => 3, 'coupon' => 1, 'extra' => 1, 'free_delivery' => 1], $list['type_counts']);

        $this->assertArrayNotHasKey(self::FIXTURE_FIRST_ORDER_ID + 4, $rows);
        $this->assertArrayNotHasKey(self::FIXTURE_FIRST_ORDER_ID + 5, $rows);
        $this->assertArrayNotHasKey(self::FIXTURE_FIRST_ORDER_ID + 6, $rows);
        $this->assertArrayNotHasKey(self::FIXTURE_FIRST_ORDER_ID + 1, $rows);
    }

    public function test_an_expense_row_names_its_largest_type_and_its_own_coupon(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();

        $rows = array_column($this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL)->json('content.data.expenses'), null, 'order_id');
        $coupon = $rows[self::FIXTURE_FIRST_ORDER_ID];

        $this->assertEquals(12.0, $coupon['amount']);
        $this->assertSame('coupon', $coupon['primary_type']);
        $this->assertSame('Coupons you carried', $coupon['primary_label']);
        $this->assertSame('URBAN10', $coupon['coupon_code']);
        $this->assertSame(['coupon'], $coupon['types']);
        $this->assertSame(BusinessModule::RETAIL, $coupon['business_module']);
        $this->assertSame('May 2031', $coupon['month']);
        $this->assertSame(Carbon::parse(self::FIXTURE_CURRENT_DATE)->toIso8601String(), $coupon['ordered_at']);
        $this->assertSame(BusinessModule::WHOLESALE, $rows[self::FIXTURE_FIRST_ORDER_ID + 2]['business_module']);
        $this->assertNull($rows[self::FIXTURE_FIRST_ORDER_ID + 2]['coupon_code']);
    }

    public function test_the_expense_type_filter_lists_orders_with_that_type_and_counts_stay_put(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();
        $expected = ['coupon' => [self::FIXTURE_FIRST_ORDER_ID], 'extra' => [self::FIXTURE_FIRST_ORDER_ID + 2], 'free_delivery' => [self::FIXTURE_FIRST_ORDER_ID + 3]];
        $all = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL)->json('content.data.type_counts');

        foreach ($expected as $type => $orderIds) {
            $response = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: ['type' => $type]);

            $this->assertEqualsCanonicalizing($orderIds, array_column($response->json('content.data.expenses'), 'order_id'));
            $this->assertSame($all, $response->json('content.data.type_counts'));
            $this->assertSame($type, $response->json('content.params.type'));
        }
    }

    public function test_the_expense_list_searches_paginates_and_keeps_the_latest_first(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();

        $all = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL)->json('content.data.expenses');
        $page = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: ['limit' => 2, 'offset' => 2]);
        $found = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: ['search' => (string) (self::FIXTURE_FIRST_ORDER_ID + 2)])->json('content.data.expenses');
        $dates = array_column($all, 'ordered_at');
        $sorted = $dates;
        rsort($sorted);

        $this->assertSame($sorted, $dates);
        $this->assertCount(1, $page->json('content.data.expenses'));
        $this->assertSame(3, $page->json('content.pagination.total'));
        $this->assertSame(2, $page->json('content.pagination.last_page'));
        $this->assertSame([self::FIXTURE_FIRST_ORDER_ID + 2], array_column($found, 'order_id'));

        foreach ([['limit' => 0], ['limit' => 'abc'], ['offset' => -1]] as $query) {
            $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: $query)->assertOk()->assertJsonPath('content.pagination.per_page', 10);
        }
    }

    public function test_expense_details_add_up_and_do_not_depend_on_the_period(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();

        $details = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL.'/'.self::FIXTURE_FIRST_ORDER_ID)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');
        $previous = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL.'/'.(self::FIXTURE_FIRST_ORDER_ID + 9))->assertOk()->json('content.data');
        $listRow = array_column($this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL)->json('content.data.expenses'), null, 'order_id')[self::FIXTURE_FIRST_ORDER_ID];

        $this->assertEquals(200, $details['order_amount']);
        $this->assertSame(['coupon', 'extra', 'free_delivery'], array_column($details['breakdown'], 'key'));
        $this->assertSame(['Coupons you carried', 'Extra discounts', 'Free delivery you covered'], array_column($details['breakdown'], 'label'));
        $this->assertEquals([12, 0, 0], array_column($details['breakdown'], 'amount'));
        $this->assertEquals(['label' => 'Total expense', 'amount' => 12], $details['total']);
        $this->assertSame($listRow, array_intersect_key($details, $listRow));
        $this->assertEquals(9, $previous['total']['amount']);
    }

    public function test_expense_details_answer_404_for_anything_but_the_vendors_own_funded_order(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();

        foreach ([self::FIXTURE_FIRST_ORDER_ID + 11, self::FIXTURE_FIRST_ORDER_ID + 4, self::FIXTURE_FIRST_ORDER_ID + 6, self::FIXTURE_FIRST_ORDER_ID + 1, 1] as $orderId) {
            $this->sellerGet(seller: $seller, url: self::EXPENSES_URL.'/'.$orderId)
                ->assertNotFound()
                ->assertJsonPath('identical_code', 'order_not_found_404');
        }

        $this->sellerGet(seller: $seller, url: self::EXPENSES_URL.'/abc')->assertNotFound();
    }

    public function test_a_vendor_sees_only_their_own_expenses(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $other = $this->sellerGet(seller: $otherSeller, url: self::EXPENSES_URL)->json('content.data');
        $otherRows = $this->sellerGet(seller: $otherSeller, url: self::EXPENSE_LIST_URL)->json('content.data.expenses');
        $mine = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL)->json('content.data');
        $chosen = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: ['seller_id' => self::FIXTURE_OTHER_SELLER_ID])->json('content.data.expenses');
        $found = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: ['search' => (string) (self::FIXTURE_FIRST_ORDER_ID + 11)])->json('content.data.expenses');

        $this->assertEquals(50.0, $other['total']['value']);
        $this->assertSame([self::FIXTURE_FIRST_ORDER_ID + 11], array_column($otherRows, 'order_id'));
        $this->assertSame(['OTHER50'], array_column($other['top_coupons'], 'code'));
        $this->assertNotContains('OTHER50', array_column($mine['top_coupons'], 'code'));
        $this->assertNotContains(self::FIXTURE_FIRST_ORDER_ID + 11, array_column($chosen, 'order_id'));
        $this->assertSame([], $found);
    }

    public function test_the_expense_endpoints_need_a_vendor_token_and_valid_filters(): void
    {
        foreach ([self::EXPENSES_URL, self::EXPENSE_LIST_URL, self::EXPENSES_URL.'/1'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        $seller = $this->seedVendorReportFixture(withLedger: false);
        $invalid = [
            self::EXPENSES_URL => [['period' => 'yesterday'], ['business_module' => 'unknown'], ['period' => 'custom_date']],
            self::EXPENSE_LIST_URL => [['period' => 'yesterday'], ['type' => 'order_delivered'], ['type' => 'unknown'], ['search' => str_repeat('1', 101)]],
        ];

        foreach ($invalid as $url => $queries) {
            foreach ($queries as $query) {
                $this->sellerGet(seller: $seller, url: $url, query: $query)
                    ->assertUnprocessable()
                    ->assertJsonPath('identical_code', 'unprocessable_entity_422')
                    ->assertJsonPath('content', null);
            }
        }
    }

    public function test_the_expense_endpoints_send_positive_plain_numbers_without_a_currency_or_a_sign(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();

        $report = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL)->json('content.data');
        $list = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL)->json('content.data');
        $details = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL.'/'.self::FIXTURE_FIRST_ORDER_ID)->json('content.data');

        $this->assertDoesNotMatchRegularExpression('/[$€£৳−]/u', json_encode([$report, $list, $details], JSON_UNESCAPED_UNICODE));
        $this->assertIsNotString($report['total']['value']);
        $this->assertIsNotString($report['total']['share_of_sales']);
        $this->assertGreaterThan(0, $report['total']['value']);

        foreach ($list['expenses'] as $row) {
            $this->assertIsNotString($row['amount']);
            $this->assertGreaterThan(0, $row['amount']);
        }
    }

    public function test_a_period_with_no_expenses_answers_empty(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();
        $empty = ['period' => 'custom_date', 'from' => '2030-01-01', 'to' => '2030-01-05'];

        $report = $this->sellerGet(seller: $seller, url: self::EXPENSES_URL, query: $empty)->assertOk()->json('content.data');
        $list = $this->sellerGet(seller: $seller, url: self::EXPENSE_LIST_URL, query: $empty)->assertOk()->json('content.data');

        $this->assertEquals(0, $report['total']['value']);
        $this->assertSame([], $report['recent']);
        $this->assertSame([], $report['top_coupons']);
        $this->assertSame([0, 0, 0], array_column($report['categories'], 'orders'));
        $this->assertSame([], $list['expenses']);
        $this->assertSame(0, $list['type_counts']['all']);
    }

    public function test_the_landing_badge_counts_low_and_out_of_stock_products_across_modules(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $data = $this->sellerGet(seller: $seller, url: self::LANDING_URL)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');
        $summary = $this->sellerGet(seller: $seller, url: self::STOCK_HEALTH_URL)->json('content.data.summary');
        $attention = array_column($this->sellerGet(seller: $seller, url: self::OVERVIEW_URL)->json('content.data.attention'), 'count', 'key');

        $this->assertSame(5, $data['stock_attention_count']);
        $this->assertSame($summary['low_stock'] + $summary['out_of_stock'], $data['stock_attention_count']);
        $this->assertSame($attention['low_stock'] + $attention['out_of_stock'], $data['stock_attention_count']);
    }

    public function test_the_landing_badge_is_the_vendors_own(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $this->assertSame(1, $this->sellerGet(seller: $otherSeller, url: self::LANDING_URL)->json('content.data.stock_attention_count'));
    }

    public static function vendorAuctionSettings(): array
    {
        return ['vendor auctions on' => [1], 'vendor auctions off' => [0]];
    }

    #[DataProvider('vendorAuctionSettings')]
    public function test_the_landing_modules_match_the_vendor_panel_not_the_admin_panel(int $isVendorAuctionOn): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        DB::table('business_settings')->updateOrInsert(['type' => 'auction_feature_status'], ['value' => json_encode(1)]);
        DB::table('business_settings')->updateOrInsert(['type' => 'active_auction_for_vendor'], ['value' => json_encode($isVendorAuctionOn)]);
        forgetWebConfig();

        $modules = $this->sellerGet(seller: $seller, url: self::LANDING_URL)->assertOk()->json('content.data.modules');
        app()->forgetInstance(BusinessModuleManager::class);
        app()->instance('request', Request::create('/vendor/analytics/fixture'));
        $panelModules = $this->panelData(seller: $seller, controller: StoreOverviewController::class, query: [])['filters']['modules'];

        $this->assertSame($panelModules, array_column($modules, 'label', 'key'));
        $this->assertSame('all', $modules[0]['key']);
        $this->assertSame('retail', $modules[1]['key']);

        if ($isVendorAuctionOn === 0) {
            $this->assertNotContains(BusinessModule::AUCTION, array_column($modules, 'key'));
        }
    }

    public function test_the_landing_needs_a_vendor_token(): void
    {
        $this->getJson(self::LANDING_URL)->assertUnauthorized();
    }

    public function test_a_page_query_does_not_shift_recent_withdrawals(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $firstPage = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL)->json('content.data.recent_withdrawals');
        $secondPage = $this->sellerGet(seller: $seller, url: self::EARNINGS_URL, query: ['page' => 2])->assertOk()->json('content.data.recent_withdrawals');

        $this->assertCount(3, $firstPage);
        $this->assertSame($firstPage, $secondPage);
    }

    public function test_a_singular_label_renders_translated(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $otherSeller = Seller::query()->findOrFail(self::FIXTURE_OTHER_SELLER_ID);

        $note = $this->withHeaders($this->sellerHeaders(seller: $otherSeller) + ['lang' => 'bn'])->getJson(self::TAX_URL)->assertOk()->json('content.data.kpis.0.note');

        $this->assertSame('ট্যাক্স সহ 1টি অর্ডারে', $note);
    }

    private function sellerPut(Seller $seller, string $url, array $body)
    {
        return $this->withHeaders($this->sellerHeaders(seller: $seller) + ['lang' => 'en'])->putJson($url, $body);
    }

    private function assertCalculationRowMatchesThePanel(array $row, array $panelRow): void
    {
        $this->assertSame($panelRow['label'], $row['label']);
        $this->assertSame($panelRow['value'], (self::PANEL_SIGNS[$row['sign']] ?? '').$this->presenter()->compactMoney(usdAmount: $row['amount']));
        $this->assertEquals($panelRow['share'], $row['share']);
    }

    public function test_the_earnings_trend_leaves_out_the_opening_balance(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $trend = fn (): float => array_sum(app(VendorReportFigureBuilder::class)->earningTrend(sellerId: $seller->id, from: Carbon::now()->subDays(29)->startOfDay(), to: Carbon::now()->endOfDay(), interval: 'daily', module: null));
        $before = $trend();

        $this->seedFixtureLedgerLines(date: Carbon::now()->subDays(3)->toDateTimeString(), module: BusinessModule::RETAIL, lines: [[LedgerTag::OPENING, 0, 3407.33]]);

        $this->assertEqualsWithDelta($before, $trend(), 0.001);
    }

    public function test_the_product_type_split_is_empty_when_nothing_is_recorded(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $query = ['period' => 'custom_date', 'from' => '2001-01-01', 'to' => '2001-01-31'];

        $this->assertSame([], $this->panelData(seller: $seller, controller: EarningsController::class, query: $query)['byProductType']);
        $this->assertNotSame([], $this->panelData(seller: $seller, controller: EarningsController::class, query: [])['byProductType']);
    }

    public function test_the_tax_collected_guide_lists_every_module_even_at_zero(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $guide = $this->panelData(seller: $seller, controller: TaxController::class, query: ['period' => 'custom_date', 'from' => '2001-01-01', 'to' => '2001-01-31'])['guide'];
        $labels = array_column(collect($guide['breakdowns'])->firstWhere('title', 'How tax collected is made up')['lines'], 'label');

        $this->assertContains('Retail', $labels);
        $this->assertContains('Wholesale', $labels);
    }

    public function test_an_invalid_range_after_an_export_returns_to_the_report_page(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $invalidRange = ['period' => 'custom_date', 'from' => '2026-11-08', 'to' => '2026-11-01'];

        foreach (['vendor.analytics.withdrawals', 'vendor.analytics.sales'] as $routeName) {
            $this->actingAs($seller, 'seller')
                ->from(route($routeName.'.export', ['period' => 'last_7_days']))
                ->get(route($routeName, $invalidRange))
                ->assertRedirect(route($routeName, ['period' => 'last_7_days']));
        }

        $this->actingAs($seller, 'seller')
            ->from(route('vendor.analytics.tax-report.pdf', ['date_range_type' => 'this_fiscal_year']))
            ->get(route('vendor.analytics.tax-report', ['date_range_type' => 'custom', 'from' => '2026-11-08', 'to' => '2026-11-01']))
            ->assertRedirect(route('vendor.analytics.tax-report', ['date_range_type' => 'this_fiscal_year']));
    }

    public function test_the_top_category_card_shows_no_sales_when_the_period_has_none(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $cards = collect($this->panelData(seller: $seller, controller: ProductController::class, query: ['period' => 'custom_date', 'from' => '2001-01-01', 'to' => '2001-01-31'])['categories']['cards'])->keyBy('label');

        $this->assertSame('—', $cards['Top category']['value']);
        $this->assertSame('No sales in this period', $cards['Top category']['note']);
    }

    public function test_failed_to_deliver_has_its_own_group_and_canceled_matches_the_cancellation_rate(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $data = $this->sellerGet(seller: $seller, url: self::SALES_ORDERS_URL)->assertOk()->json('content.data');
        $buckets = array_column($data['order_status']['buckets'], null, 'key');
        $panel = $this->panelData(seller: $seller, controller: OrderController::class, query: []);

        $this->assertSame(['completed', 'in_progress', 'pending', 'cancelled', 'returned', 'failed'], array_keys($buckets));
        $this->assertSame(1, $buckets['cancelled']['count']);
        $this->assertSame(1, $buckets['failed']['count']);
        $this->assertSame('Failed to deliver', $buckets['failed']['label']);
        $this->assertSame($data['order_status']['total'], array_sum(array_column($buckets, 'count')));
        $this->assertEquals(array_column($data['rates'], 'rate', 'key')['cancellation'], $buckets['cancelled']['share']);
        $this->assertSame(1, $panel['kpis']['canceled']['count']);
        $this->assertSame(array_keys($buckets), array_keys($panel['statusBuckets']));
    }

    private function panelFormat(array $kpi): string
    {
        return match (true) {
            ! $kpi['is_money'] => number_format($kpi['value']),
            $kpi['key'] === 'average_order_value' => $this->presenter()->kpiMoney(usdAmount: $kpi['value']),
            default => $this->presenter()->kpiMoney(usdAmount: $kpi['value']),
        };
    }

    private function chartValues(array $values, bool $isMoney): array
    {
        return array_map(fn (float|int|null $value): float|int|null => $value === null || ! $isMoney ? $value : $this->presenter()->chartMoney(usdAmount: $value), $values);
    }

    private function presenter(): VendorReportFigureBuilder
    {
        return app(VendorReportFigureBuilder::class);
    }

    private function sellerGet(Seller $seller, string $url, array $query = [])
    {
        return $this->withHeaders($this->sellerHeaders(seller: $seller) + ['lang' => 'en'])->getJson($url.($query === [] ? '' : '?'.http_build_query($query)));
    }

    private function panelData(Seller $seller, string $controller, array $query, string $requestClass = FilterRequest::class): array
    {
        $this->actingAs($seller, 'seller');
        session(['local' => 'en']);

        return $this->panelViewData(controllerClass: $controller, query: $query, requestClass: $requestClass);
    }

    private function seedSellerAuction(int $sellerId, string $status, Carbon $createdAt, array $overrides = [], ?float $winningBid = null): int
    {
        $sequence = DB::table('auction_products')->max('id') + 1;
        $auctionId = DB::table('auction_products')->insertGetId($overrides + [
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $sellerId,
            'name' => "Report Auction {$sequence}",
            'slug' => "report-auction-{$sequence}",
            'category_id' => 1,
            'item_condition' => ItemCondition::GOOD,
            'starting_price' => 100,
            'minimum_increment_amount' => 10,
            'start_time' => $createdAt,
            'end_time' => $createdAt->copy()->addDay(),
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        if ($winningBid !== null) {
            $bidId = DB::table('auction_bids')->insertGetId(['auction_product_id' => $auctionId, 'user_id' => 1, 'bid_amount' => $winningBid, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
            DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => 1, 'winning_bid_id' => $bidId]);
        }

        return $auctionId;
    }

    private function seedStockRestockRequests(int $productId, array $customerIds): void
    {
        $restockId = DB::table('restock_products')->insertGetId(['product_id' => $productId, 'variant' => '', 'created_at' => self::FIXTURE_CURRENT_DATE, 'updated_at' => self::FIXTURE_CURRENT_DATE]);

        foreach ($customerIds as $customerId) {
            DB::table('restock_product_customers')->insert(['restock_product_id' => $restockId, 'customer_id' => $customerId]);
        }
    }
}
