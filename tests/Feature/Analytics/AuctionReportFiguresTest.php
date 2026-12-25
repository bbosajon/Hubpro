<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Http\Controllers\Admin\Analytics\BusinessOverviewController;
use App\Http\Controllers\Admin\Analytics\OrderOverviewController;
use App\Http\Controllers\Admin\Analytics\ProductOverviewController;
use App\Http\Controllers\Admin\Analytics\SalesOverviewController;
use App\Http\Controllers\Admin\Analytics\UserOverviewController;
use App\Http\Controllers\Vendor\Analytics\OrderController;
use App\Http\Controllers\Vendor\Analytics\ProductController;
use App\Http\Controllers\Vendor\Analytics\SalesController;
use App\Http\Controllers\Vendor\Analytics\StoreOverviewController;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\OrderAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\TransactionType;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class AuctionReportFiguresTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use VendorReportFixtureTrait;

    private const PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const AUCTION_PERIOD = self::PERIOD + ['business_module' => BusinessModule::AUCTION];

    private const IN_PERIOD = '2031-05-10 10:00:00';

    private const OWNER_ID = 990771;

    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $this->applyHttpViewSettings();
        Cache::flush();
        session(['local' => 'en']);
        $this->pinBusinessSettings(['auction_feature_status' => 1, 'active_auction_for_vendor' => 1]);
        Seller::query()->whereKey(self::OWNER_ID)->delete();
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');
        $this->actingAs($seller, 'seller');
        $this->seedAuctions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function seedAuctions(): void
    {
        $this->auction(name: 'ARF delivered', status: AuctionStatus::DELIVERED, bid: 500, deliveryStatus: AuctionStatus::DELIVERED);
        $this->auction(name: 'ARF ready', status: AuctionStatus::READY_TO_DELIVERY, bid: 300);
        $this->auction(name: 'ARF claim', status: AuctionStatus::READY_TO_CLAIM);
        $this->auction(name: 'ARF unsold', status: AuctionStatus::UNSOLD);
        $this->auction(name: 'ARF canceled', status: AuctionStatus::CANCELED, isCanceled: true);
    }

    private function auction(string $name, string $status, ?float $bid = null, ?string $deliveryStatus = null, bool $isCanceled = false): int
    {
        $this->sequence++;
        $auctionId = DB::table('auction_products')->insertGetId([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => self::OWNER_ID,
            'name' => $name,
            'slug' => 'arf-'.$this->sequence.'-'.uniqid(),
            'category_id' => 1,
            'item_condition' => 'new',
            'product_type' => 'physical',
            'status' => 1,
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => $status,
            'delivery_status' => $deliveryStatus,
            'is_canceled' => $isCanceled,
            'admin_commission' => 0,
            'created_at' => self::IN_PERIOD,
            'updated_at' => self::IN_PERIOD,
        ]);

        if ($bid !== null) {
            $bidId = DB::table('auction_bids')->insertGetId(['auction_product_id' => $auctionId, 'user_id' => 1, 'bid_amount' => $bid, 'bid_time' => self::IN_PERIOD, 'created_at' => self::IN_PERIOD, 'updated_at' => self::IN_PERIOD]);
            DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => 1, 'winning_bid_id' => $bidId]);
            DB::table('auction_transactions')->insert(['transaction_id' => 'arf-'.uniqid(), 'auction_product_id' => $auctionId, 'user_id' => 1, 'type' => TransactionType::AUCTION_PAYMENT, 'amount' => $bid, 'currency_code' => 'USD', 'payment_method' => 'cash_on_delivery', 'payment_status' => 'paid', 'created_at' => self::IN_PERIOD, 'updated_at' => self::IN_PERIOD]);
        }

        return $auctionId;
    }

    private function sumSeries(array $trend, string $tab): float
    {
        return (float) array_sum($trend['series'][$tab]['current']);
    }

    public function test_admin_order_overview_shows_auction_statuses_and_rates_with_the_auction_filter(): void
    {
        $data = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::AUCTION_PERIOD);
        $buckets = array_column($data['statusBuckets'], 'count', 'key');

        $this->assertGreaterThanOrEqual(1, $buckets['delivered']);
        $this->assertGreaterThanOrEqual(1, $buckets['ready_to_delivery']);
        $this->assertGreaterThanOrEqual(1, $buckets['ready_to_claim']);
        $this->assertGreaterThanOrEqual(1, $buckets['unsold']);
        $this->assertGreaterThanOrEqual(1, $buckets['canceled']);
        $this->assertSame(['Auction cancellation rate', 'Auction unsold rate'], array_column($data['auctionRates'], 'label'));
        $this->assertSame($buckets['delivered'] + $buckets['ready_to_delivery'], $data['kpis']['completed']['count']);
    }

    public function test_admin_order_details_list_sold_auctions_with_the_auction_filter(): void
    {
        $data = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::AUCTION_PERIOD);
        $rows = collect($data['orderRows'])->keyBy('amount');

        $this->assertSame(2, $data['orders']->total());
        $this->assertEqualsCanonicalizing(['$500.00', '$300.00'], $rows->keys()->all());
        $this->assertSame('Delivered', $rows['$500.00']['status_label']);
        $this->assertSame('Ready to delivery', $rows['$300.00']['status_label']);
        $this->assertSame([BusinessModule::AUCTION], array_values(array_unique(array_column($data['orderRows'], 'module'))));
    }

    public function test_admin_order_overview_adds_sold_auctions_to_completed_average_and_trend_for_all_modules(): void
    {
        $retail = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);
        $wholesale = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::WHOLESALE]);
        $auction = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::AUCTION_PERIOD);
        $all = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::PERIOD);

        $this->assertSame($retail['kpis']['completed']['count'] + $wholesale['kpis']['completed']['count'] + $auction['kpis']['completed']['count'], $all['kpis']['completed']['count']);
        $this->assertSame(
            $this->sumSeries(trend: $retail['trend'], tab: 'orders') + $this->sumSeries(trend: $wholesale['trend'], tab: 'orders') + $this->sumSeries(trend: $auction['trend'], tab: 'orders'),
            $this->sumSeries(trend: $all['trend'], tab: 'orders'),
        );
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($all['statusBuckets'], 'share')), 0.5);
        $this->assertSame('$400.00', $auction['kpis']['average']['value']);
    }

    public function test_admin_sales_overview_lists_sold_auctions_with_the_auction_filter(): void
    {
        $data = $this->panelViewData(controllerClass: SalesOverviewController::class, query: self::AUCTION_PERIOD);
        $kpis = array_column($data['kpis'], 'value', 'label');

        $this->assertSame('2', $kpis['Total qty sold']);
        $this->assertSame(['Auction cancellation rate', 'Auction unsold rate'], array_column($data['rates'], 'label'));
        $this->assertEqualsCanonicalizing(['ARF delivered', 'ARF ready'], array_column($data['detailRows'], 'product'));
        $this->assertEqualsCanonicalizing(['ARF delivered', 'ARF ready'], array_column($data['topProducts'], 'name'));
        $this->assertNotSame([], $data['topStores']);
        $this->assertNotSame([], $data['categories']);
        $this->assertNotSame([], $data['brands']);
        $this->assertEquals($this->chartMoneyTotal(amount: 800), $this->sumSeries(trend: $data['trend'], tab: 'sales'));
    }

    public function test_admin_sales_details_keeps_orders_only_for_all_modules_while_quantity_counts_auctions(): void
    {
        $withOrders = $this->panelViewData(controllerClass: SalesOverviewController::class, query: self::PERIOD);
        $orderOnlyQuantity = (int) str_replace(',', '', array_column($this->panelViewData(controllerClass: SalesOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL])['kpis'], 'value', 'label')['Total qty sold'])
            + (int) str_replace(',', '', array_column($this->panelViewData(controllerClass: SalesOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::WHOLESALE])['kpis'], 'value', 'label')['Total qty sold']);

        $this->assertSame($orderOnlyQuantity + 2, (int) str_replace(',', '', array_column($withOrders['kpis'], 'value', 'label')['Total qty sold']));
        $this->assertNotContains('ARF delivered', array_column($withOrders['detailRows'], 'product'));
    }

    public function test_retail_and_wholesale_filters_leave_auctions_out(): void
    {
        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $module) {
            $data = $this->panelViewData(controllerClass: SalesOverviewController::class, query: self::PERIOD + ['business_module' => $module]);

            $this->assertNotContains('ARF delivered', array_column($data['detailRows'], 'product'));
            $this->assertSame(['Order refund rate', 'Order cancellation rate'], array_column($data['rates'], 'label'));
        }
    }

    public function test_business_overview_chart_includes_sold_auctions(): void
    {
        $auction = $this->panelViewData(controllerClass: BusinessOverviewController::class, query: self::AUCTION_PERIOD);

        $this->assertEquals($this->chartMoneyTotal(amount: 800), $this->sumSeries(trend: $auction['trend'], tab: 'sales'));
        $this->assertEquals(2.0, $this->sumSeries(trend: $auction['trend'], tab: 'orders'));
    }

    public function test_product_interest_combines_wishlists_and_saved_auctions_for_all_modules_only(): void
    {
        $auctionId = (int) DB::table('auction_products')->where('name', 'ARF delivered')->value('id');
        foreach (range(1, 200) as $userId) {
            DB::table('auction_saved_products')->insert(['auction_product_id' => $auctionId, 'user_id' => $userId, 'created_at' => self::IN_PERIOD, 'updated_at' => self::IN_PERIOD]);
        }

        $all = $this->panelViewData(controllerClass: ProductOverviewController::class, query: self::PERIOD);
        $retail = $this->panelViewData(controllerClass: ProductOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);
        $vendor = $this->panelViewData(controllerClass: ProductController::class, query: self::PERIOD);

        $this->assertTrue($all['isCombinedInterest']);
        $this->assertContains('ARF delivered', array_column($all['wishlist']['top'], 'name'));
        $this->assertGreaterThanOrEqual(2, (int) str_replace(',', '', $all['wishlist']['total']));
        $this->assertFalse($retail['isCombinedInterest']);
        $this->assertNotContains('ARF delivered', array_column($retail['wishlist']['top'], 'name'));
        $this->assertTrue($vendor['isCombinedInterest']);
        $this->assertContains('ARF delivered', array_column($vendor['wishlist']['top'], 'name'));
    }

    public function test_a_customer_who_only_placed_a_bid_counts_as_active(): void
    {
        $customerId = DB::table('users')->insertGetId(['f_name' => 'Bid', 'l_name' => 'Only', 'email' => 'arf-bidder@example.test', 'phone' => '01700990773', 'password' => 'x']);
        $service = app(OrderAnalyticsService::class);
        $from = Carbon::parse('2031-05-01');
        $to = Carbon::parse('2031-05-31 23:59:59');
        $auctionBefore = $service->countActiveParticipants(from: $from, to: $to, businessModule: BusinessModule::AUCTION)['customers'];
        $allBefore = $service->countActiveParticipants(from: $from, to: $to)['customers'];
        $retailBefore = $service->countActiveParticipants(from: $from, to: $to, businessModule: BusinessModule::RETAIL)['customers'];

        DB::table('auction_bids')->insert(['auction_product_id' => (int) DB::table('auction_products')->where('name', 'ARF claim')->value('id'), 'user_id' => $customerId, 'bid_amount' => 5, 'bid_time' => self::IN_PERIOD]);
        AppCache::forgetGroup(CacheGroup::AUCTION_REPORTS);

        $this->assertSame($auctionBefore + 1, $service->countActiveParticipants(from: $from, to: $to, businessModule: BusinessModule::AUCTION)['customers']);
        $this->assertSame($allBefore + 1, $service->countActiveParticipants(from: $from, to: $to)['customers']);
        $this->assertSame($retailBefore, $service->countActiveParticipants(from: $from, to: $to, businessModule: BusinessModule::RETAIL)['customers']);
    }

    public function test_the_auction_filter_hides_deliverymen_on_user_overview(): void
    {
        $auction = $this->panelViewData(controllerClass: UserOverviewController::class, query: self::AUCTION_PERIOD);
        $all = $this->panelViewData(controllerClass: UserOverviewController::class, query: self::PERIOD);

        $this->assertArrayNotHasKey('delivery_men', $auction['groups']);
        $this->assertArrayHasKey('delivery_men', $all['groups']);
    }

    public function test_vendor_order_overview_follows_the_same_rules_for_its_own_auctions(): void
    {
        $auction = $this->panelViewData(controllerClass: OrderController::class, query: self::AUCTION_PERIOD);
        $retail = $this->panelViewData(controllerClass: OrderController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);
        $wholesale = $this->panelViewData(controllerClass: OrderController::class, query: self::PERIOD + ['business_module' => BusinessModule::WHOLESALE]);
        $all = $this->panelViewData(controllerClass: OrderController::class, query: self::PERIOD);

        $this->assertTrue($auction['isAuctionReport']);
        $this->assertSame('2', $auction['kpis']['total']['value']);
        $this->assertSame(['ready_to_claim', 'ready_to_delivery', 'unsold', 'delivered'], array_column($auction['statusBuckets'], 'key'));
        $this->assertArrayNotHasKey('canceled', $auction['kpis']);
        $this->assertSame(['Auction unsold rate'], array_column($auction['auctionRates'], 'label'));
        $this->assertEquals(2.0, $this->sumSeries(trend: $auction['trend'], tab: 'orders'));
        $this->assertSame($retail['kpis']['delivered']['count'] + $wholesale['kpis']['delivered']['count'] + 2, $all['kpis']['delivered']['count']);
        $this->assertSame(
            (int) str_replace(',', '', $retail['kpis']['total']['value']) + (int) str_replace(',', '', $wholesale['kpis']['total']['value']) + (int) $auction['kpis']['total']['value'],
            (int) str_replace(',', '', $all['kpis']['total']['value']),
        );
    }

    public function test_vendor_order_details_list_its_own_sold_auctions_with_the_auction_filter(): void
    {
        $data = $this->panelViewData(controllerClass: OrderController::class, query: self::AUCTION_PERIOD);
        $rows = collect($data['orderRows'])->keyBy('amount');

        $this->assertSame(2, $data['orders']->total());
        $this->assertSame('Delivered', $rows['$500.00']['status_label']);
        $this->assertSame('Ready to delivery', $rows['$300.00']['status_label']);
        $this->assertSame('—', $rows['$300.00']['delivered_by']);
    }

    public function test_vendor_sales_overview_lists_its_own_sold_auctions(): void
    {
        $data = $this->panelViewData(controllerClass: SalesController::class, query: self::AUCTION_PERIOD);
        $kpis = array_column($data['kpis'], 'value', 'label');

        $this->assertSame('2', $kpis['Units sold']);
        $this->assertArrayNotHasKey('rates', $data);
        $this->assertCount(2, $data['detailRows']);
        $this->assertSame('$500.00', collect($data['detailRows'])->firstWhere('status', 'delivered')['amount']);
        $this->assertNotSame([], $data['categories']);
    }

    public function test_vendor_store_trend_adds_sold_auctions_so_it_matches_the_cards(): void
    {
        $data = $this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD);
        $kpis = array_column($data['kpis'], null, 'key');

        $this->assertSame($kpis['orders']['value'], number_format($this->sumSeries(trend: $data['trend']['chart'], tab: 'orders')));
    }

    public function test_vendor_top_products_mix_in_sold_auctions_for_all_modules_only(): void
    {
        $all = $this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD);
        $retail = $this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);
        $overview = $this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD);

        $this->assertContains('ARF delivered', array_column($all['topProducts'], 'name'));
        $this->assertSame('Auction', collect($all['topProducts'])->firstWhere('name', 'ARF delivered')['module']);
        $this->assertContains('ARF delivered', array_column($overview['topProducts'], 'name'));
        $this->assertNotContains('ARF delivered', array_column($retail['topProducts'], 'name'));
    }

    public function test_vendor_sales_details_list_sold_auctions_with_orders_for_all_modules(): void
    {
        $all = $this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD);
        $retail = $this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);
        $wholesale = $this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD + ['business_module' => BusinessModule::WHOLESALE]);

        $this->assertSame($retail['details']->total() + $wholesale['details']->total() + 2, $all['details']->total());

        $everyRow = $this->panelViewData(controllerClass: SalesController::class, query: self::PERIOD + ['sort' => 'amount', 'direction' => 'desc'])['detailRows'];
        $this->assertContains('Auction', array_column($everyRow, 'module'));

        $seller = Seller::query()->findOrFail(self::OWNER_ID);
        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route('vendor.analytics.sales.export', self::PERIOD))->assertOk();
        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route('vendor.analytics.sales', self::PERIOD + ['page' => 2]))->assertOk();
    }

    public function test_vendor_products_in_review_counts_pending_auctions(): void
    {
        $before = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD)['attention'], 'count', 'label')['Products in review'];
        $auctionId = $this->auction(name: 'ARF pending', status: AuctionStatus::UPCOMING);
        DB::table('auction_products')->where('id', $auctionId)->update(['approval_status' => ApprovalStatus::PENDING]);
        Cache::flush();

        $all = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD)['attention'], null, 'label');
        $auction = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: self::AUCTION_PERIOD)['attention'], null, 'label');
        $retail = array_column($this->panelViewData(controllerClass: StoreOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL])['attention'], 'count', 'label');

        $this->assertSame($before + 1, $all['Products in review']['count']);
        $this->assertSame(1, $auction['Products in review']['count']);
        $this->assertSame(route('vendor.auction.products.list', ['status' => 'request', 'request_status' => 'pending']), $auction['Products in review']['url']);
        $this->assertSame($before, $retail['Products in review']);
    }

    public function test_the_vendor_app_counts_sold_auctions_for_all_modules(): void
    {
        $seller = Seller::query()->findOrFail(self::OWNER_ID);
        $retail = $this->withHeaders($this->sellerHeaders(seller: $seller) + ['lang' => 'en'])->getJson('api/v6/seller/reports/sales-orders?'.http_build_query(self::PERIOD + ['business_module' => BusinessModule::RETAIL]))->assertOk()->json('content.data');
        $all = $this->withHeaders($this->sellerHeaders(seller: $seller) + ['lang' => 'en'])->getJson('api/v6/seller/reports/sales-orders?'.http_build_query(self::PERIOD))->assertOk()->json('content.data');

        $this->assertGreaterThan($retail['order_status']['total'] ?? 0, $all['order_status']['total'] ?? 0);
    }

    public function test_every_changed_report_page_renders(): void
    {
        $admin = Admin::query()->where('admin_role_id', 1)->firstOrFail();

        foreach (['admin.analytics.order-overview', 'admin.analytics.sales-overview', 'admin.analytics.business-overview', 'admin.analytics.product-overview', 'admin.analytics.user-overview'] as $routeName) {
            foreach ([self::PERIOD, self::AUCTION_PERIOD] as $query) {
                $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get(route($routeName, $query))->assertOk();
            }
        }

        $seller = Seller::query()->findOrFail(self::OWNER_ID);

        foreach (['vendor.analytics.orders', 'vendor.analytics.sales', 'vendor.analytics.products'] as $routeName) {
            foreach ([self::PERIOD, self::AUCTION_PERIOD] as $query) {
                $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route($routeName, $query))->assertOk();
            }
        }

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get(route('admin.analytics.sales-overview.export', self::AUCTION_PERIOD))->assertOk();
        $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route('vendor.analytics.sales.export', self::AUCTION_PERIOD))->assertOk();
    }

    private function chartMoneyTotal(float $amount): float
    {
        return app(SalesOverviewController::class)->chartMoney(usdAmount: $amount);
    }
}
