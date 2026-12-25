<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Http\Controllers\Admin\Analytics\BusinessOverviewController;
use App\Http\Controllers\Admin\Analytics\CustomerReportController;
use App\Http\Controllers\Admin\Analytics\ModulePerformanceController;
use App\Http\Controllers\Admin\Analytics\OrderOverviewController;
use App\Http\Controllers\Admin\Analytics\TaxOverviewController;
use App\Http\Controllers\Admin\Analytics\TransactionOverviewController;
use App\Models\Admin;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use ReflectionClassConstant;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class AdminAnalyticsRoundTwoFixesTest extends TestCase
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

    private const CUSTOMER_OWNER_ID = 1;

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
        $this->seedVendorReportFixture(withLedger: false);
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');
        $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID, bid: 500);
        $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID, bid: 300);
        $this->soldAuction(ownerType: OwnerType::ADMIN, ownerId: 0, bid: 200);
        $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: self::CUSTOMER_OWNER_ID, bid: 100);
        $this->canceledAuction();
    }

    private function soldAuction(string $ownerType, int $ownerId, float $bid): void
    {
        $auctionId = $this->insertAuction(ownerType: $ownerType, ownerId: $ownerId, status: AuctionStatus::DELIVERED, deliveryStatus: AuctionStatus::DELIVERED, isCanceled: false);
        $bidId = DB::table('auction_bids')->insertGetId(['auction_product_id' => $auctionId, 'user_id' => 1, 'bid_amount' => $bid, 'bid_time' => self::IN_PERIOD, 'created_at' => self::IN_PERIOD, 'updated_at' => self::IN_PERIOD]);
        DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => 1, 'winning_bid_id' => $bidId]);
    }

    private function canceledAuction(): void
    {
        $this->insertAuction(ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID, status: AuctionStatus::CANCELED, deliveryStatus: null, isCanceled: true);
    }

    private function insertAuction(string $ownerType, int $ownerId, string $status, ?string $deliveryStatus, bool $isCanceled): int
    {
        $this->sequence++;

        return DB::table('auction_products')->insertGetId([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'name' => 'AARF '.$this->sequence,
            'slug' => 'aarf-'.$this->sequence.'-'.uniqid(),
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
    }

    private function adminPage(string $routeName, array $query): string
    {
        return $this->withSession(['local' => 'en'])->get(route($routeName, $query))->assertOk()->getContent();
    }

    public function test_the_business_trend_offers_no_revenue_tab(): void
    {
        $trend = $this->panelViewData(controllerClass: BusinessOverviewController::class, query: self::PERIOD)['trend'];

        $this->assertSame(['sales', 'orders', 'profit'], array_keys($trend['tabs']));
        $this->assertSame(['sales', 'orders', 'profit'], array_keys($trend['chart']['series']));
        $this->assertArrayNotHasKey('revenue', $trend['chart']['money']);
    }

    public function test_the_active_modules_card_shows_only_for_all_modules(): void
    {
        $this->assertTrue($this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD)['summary']['is_active_shown']);
        $this->assertFalse($this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL])['summary']['is_active_shown']);

        $this->assertStringContainsString('bo-module-summary__modules', $this->adminPage(routeName: 'admin.analytics.module-performance', query: self::PERIOD));
        $single = $this->adminPage(routeName: 'admin.analytics.module-performance', query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);
        $this->assertStringNotContainsString('bo-module-summary__modules', $single);
        $this->assertStringContainsString('bo-kpis--2-joined', $single);
    }

    public function test_cancelled_orders_leave_auctions_out_and_hide_for_the_auction_filter(): void
    {
        $retail = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);
        $wholesale = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::PERIOD + ['business_module' => BusinessModule::WHOLESALE]);
        $all = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::PERIOD);
        $auction = $this->panelViewData(controllerClass: OrderOverviewController::class, query: self::AUCTION_PERIOD);

        $this->assertSame($retail['kpis']['cancelled']['count'] + $wholesale['kpis']['cancelled']['count'], $all['kpis']['cancelled']['count']);
        $this->assertNull($auction['kpis']['cancelled']);

        $html = $this->adminPage(routeName: 'admin.analytics.order-overview', query: self::AUCTION_PERIOD);
        $this->assertStringNotContainsString('bo-kpi bo-kpi--tint-bad', $html);
        $this->assertStringContainsString('bo-kpis--without-cancelled', $html);
        $this->withSession(['local' => 'en'])->get(route('admin.analytics.order-overview.overview-export', self::AUCTION_PERIOD))->assertOk();
    }

    public function test_top_performing_stores_count_sold_auctions_of_every_owner(): void
    {
        $auction = collect($this->panelViewData(controllerClass: OrderOverviewController::class, query: self::AUCTION_PERIOD)['topStores'])->keyBy('label');

        $this->assertSame(4, $auction->sum('count'));
        $this->assertSame(1, $auction['Customer']['count']);
        $this->assertSame([2, 1, 1], $auction->pluck('count')->values()->all());
        $this->assertNotContains('Unknown store', $auction->keys()->all());

        $vendorStore = $auction->sortByDesc('count')->keys()->first();
        $all = collect($this->panelViewData(controllerClass: OrderOverviewController::class, query: self::PERIOD)['topStores'])->keyBy('label');

        $this->assertGreaterThanOrEqual(2, $all[$vendorStore]['count'] ?? 0);
    }

    public function test_trend_charts_carry_no_previous_period_controls(): void
    {
        foreach (['admin.analytics.order-overview', 'admin.analytics.sales-overview', 'admin.analytics.user-overview', 'admin.analytics.customer-report', 'admin.analytics.business-overview'] as $routeName) {
            $html = $this->adminPage(routeName: $routeName, query: self::PERIOD);
            $this->assertStringNotContainsString('data-chart-compare', $html, $routeName);
            $this->assertStringNotContainsString('bo-legend--previous', $html, $routeName);
        }
    }

    public function test_discount_details_columns_follow_the_agreed_order(): void
    {
        $html = $this->adminPage(routeName: 'admin.analytics.discount-performance', query: ['period' => 'custom_date', 'from' => '2001-01-01', 'to' => '2031-12-31']);
        $headers = ['Product', 'Discount type', 'Sales', 'Orders', 'Per unit discount', 'Discount value'];
        $table = substr($html, strpos($html, translate('Discount details')));

        if (! str_contains($table, '<table')) {
            $this->markTestSkipped('No discounted products were sold in the fixture period.');
        }

        $positions = array_map(fn (string $header): int|false => strpos($table, '>'.$header.'</th>'), $headers);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    public function test_auction_tax_reaches_the_tax_trend_and_vendor_tax_analysis(): void
    {
        $auctionId = $this->insertAuction(ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID, status: AuctionStatus::DELIVERED, deliveryStatus: AuctionStatus::DELIVERED, isCanceled: false);
        DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => 1, 'total_tax_amount' => 7]);
        DB::table('auction_transactions')->insert(['transaction_id' => 'aarf-tax-'.uniqid(), 'auction_product_id' => $auctionId, 'user_id' => 1, 'type' => TransactionType::AUCTION_PAYMENT, 'amount' => 100, 'currency_code' => 'USD', 'payment_method' => 'cash_on_delivery', 'payment_status' => PaymentStatus::PAID, 'created_at' => self::IN_PERIOD, 'updated_at' => self::IN_PERIOD]);
        Cache::flush();

        $data = $this->panelViewData(controllerClass: TaxOverviewController::class, query: self::AUCTION_PERIOD + ['interval' => 'daily']);
        $trendVendorTax = array_sum($data['trend']['series']['vendor']['current']);
        $vendorCard = collect($data['summary'])->firstWhere('label', 'Vendor tax');

        $this->assertGreaterThanOrEqual(7.0, $trendVendorTax);
        $this->assertEqualsWithDelta((float) $vendorCard['value'], $trendVendorTax, 0.01);
        $this->assertNotSame([], $data['vendorAnalysis']['rows']);
    }

    public function test_the_deliverymen_share_reads_delivery_incentive(): void
    {
        $earnings = $this->panelViewData(controllerClass: TransactionOverviewController::class, query: self::PERIOD)['earnings'];
        $labels = array_column($earnings, 'label', 'earner');

        $this->assertSame('Delivery incentive', $labels['Delivery men']);
        $this->assertSame('Delivery charge', $labels['Admin']);
        $this->assertSame('Delivery charge', $labels['Vendors']);
    }

    public function test_tax_by_module_is_one_full_width_panel_without_module_cards(): void
    {
        $html = $this->adminPage(routeName: 'admin.analytics.tax-overview', query: self::PERIOD);

        $this->assertStringNotContainsString('bo-tax-module-card', $html);
        $this->assertStringContainsString('bo-tax-bars--module', $html);
    }

    public function test_top_customers_list_up_to_ten(): void
    {
        $this->assertSame(10, (new ReflectionClassConstant(CustomerReportController::class, 'TOP_CUSTOMER_LIMIT'))->getValue());
        $this->assertLessThanOrEqual(10, count($this->panelViewData(controllerClass: CustomerReportController::class, query: self::PERIOD)['topCustomers']));
    }
}
