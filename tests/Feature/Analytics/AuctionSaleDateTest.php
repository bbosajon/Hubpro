<?php

namespace Tests\Feature\Analytics;

use App\Http\Controllers\Admin\Analytics\ModulePerformanceController;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Services\New\DashboardService;
use Modules\Auction\app\Services\New\ProductAnalyticsService;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class AuctionSaleDateTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use VendorReportFixtureTrait;

    private const PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const BEFORE_PERIOD = '2031-04-10 10:00:00';

    private const IN_PERIOD = '2031-05-10 10:00:00';

    private const OWNER_ID = 990781;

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
        Carbon::setTestNow('2031-06-15 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_an_auction_created_earlier_counts_in_the_period_it_was_paid(): void
    {
        $auction = $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500);
        $this->payment(auctionId: $auction, paidAt: self::IN_PERIOD);

        $this->assertSoldFigures(from: '2031-05-01', to: '2031-05-31 23:59:59', sold: 1, sales: 500.0);
        $this->assertSoldFigures(from: '2031-04-01', to: '2031-04-30 23:59:59', sold: 0, sales: 0.0);
    }

    public function test_a_refund_due_payment_is_not_the_sale_date(): void
    {
        $auction = $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500, endTime: self::BEFORE_PERIOD);
        $this->payment(auctionId: $auction, paidAt: self::IN_PERIOD, paymentStatus: PaymentStatus::REFUND_DUE);

        $this->assertSoldFigures(from: '2031-05-01', to: '2031-05-31 23:59:59', sold: 0, sales: 0.0);
    }

    public function test_without_a_payment_the_sale_date_is_the_end_time_and_then_the_creation_date(): void
    {
        $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500, endTime: self::IN_PERIOD);
        $this->assertSoldFigures(from: '2031-05-01', to: '2031-05-31 23:59:59', sold: 1, sales: 500.0);

        Cache::flush();
        $this->soldAuction(createdAt: self::IN_PERIOD, bid: 200);
        $this->assertSoldFigures(from: '2031-05-01', to: '2031-05-31 23:59:59', sold: 2, sales: 700.0);
    }

    public function test_success_rate_stays_on_auctions_listed_in_the_period(): void
    {
        $auction = $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500, endTime: self::BEFORE_PERIOD);
        $this->payment(auctionId: $auction, paidAt: self::IN_PERIOD);
        $this->soldAuction(createdAt: self::IN_PERIOD, bid: 200, endTime: self::IN_PERIOD);

        $figures = app(DashboardService::class)->getCachedBusinessAnalytics(from: Carbon::parse('2031-05-01'), to: Carbon::parse('2031-05-31 23:59:59'), ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID);

        $this->assertSame(2, $figures['sold_auctions']);
        $this->assertSame(1, $figures['total_auctions']);
        $this->assertEquals(100.0, $figures['success_rate']);
    }

    public function test_the_sales_trend_and_status_counts_follow_the_sale_date(): void
    {
        $auction = $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500);
        $this->payment(auctionId: $auction, paidAt: self::IN_PERIOD);
        $service = app(DashboardService::class);
        $from = Carbon::parse('2031-05-01');
        $to = Carbon::parse('2031-05-31 23:59:59');

        $this->assertEquals(['2031-05-10' => 500.0], $service->getSalesTrendByInterval(from: $from, to: $to, interval: 'daily', ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID));
        $this->assertSame(1, array_sum($service->getOrderStatusCounts(from: $from, to: $to, ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID)));
        $this->assertSame(0, array_sum($service->getOrderStatusCounts(from: Carbon::parse('2031-04-01'), to: Carbon::parse('2031-04-30 23:59:59'), ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID)));
    }

    public function test_product_overview_figures_and_rows_follow_the_sale_date(): void
    {
        $auction = $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500);
        $this->payment(auctionId: $auction, paidAt: self::IN_PERIOD);
        $service = app(ProductAnalyticsService::class);
        $from = Carbon::parse('2031-05-01');
        $to = Carbon::parse('2031-05-31 23:59:59');

        $this->assertEqualsWithDelta(500.0, $service->getPerformanceSummary(from: $from, to: $to, limit: 5, sellerId: self::OWNER_ID)['totals']['sales'], 0.0001);

        $row = $service->getReportList(from: $from, to: $to, searchValue: null, sortBy: null, direction: 'desc', dataLimit: 10, sellerId: self::OWNER_ID)->items()[0];
        $this->assertSame(1, $row['orders']);
        $this->assertEqualsWithDelta(500.0, $row['sales'], 0.0001);

        $earlier = $service->getReportList(from: Carbon::parse('2031-04-01'), to: Carbon::parse('2031-04-30 23:59:59'), searchValue: null, sortBy: null, direction: 'desc', dataLimit: 10, sellerId: self::OWNER_ID)->items()[0];
        $this->assertSame(0, $earlier['orders']);
    }

    public function test_module_performance_counts_an_auction_sold_in_the_period(): void
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');
        $auction = $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500);
        $this->payment(auctionId: $auction, paidAt: self::IN_PERIOD);

        $row = collect($this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD)['rows'])->firstWhere('key', 'auction');

        $this->assertSame('1', $row['orders']);
    }

    public function test_module_performance_shows_active_vendors_and_products_for_auctions(): void
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');
        $auction = $this->soldAuction(createdAt: self::BEFORE_PERIOD, bid: 500);
        $this->payment(auctionId: $auction, paidAt: self::IN_PERIOD);
        $expectedProducts = app(ProductAnalyticsService::class)->getPortfolioCounts()['active'];
        Cache::flush();

        $row = collect($this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD)['rows'])->firstWhere('key', 'auction');

        $this->assertSame('1', $row['full_vendors']);
        $this->assertSame(number_format($expectedProducts), $row['full_products']);

        $inHouseRow = collect($this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD + ['scope' => 'admin'])['rows'])->firstWhere('key', 'auction');

        $this->assertSame('0', $inHouseRow['full_vendors']);
    }

    public function test_report_pages_read_vs_previous_period(): void
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');

        foreach (['admin.analytics.sales-overview', 'admin.analytics.module-performance', 'admin.analytics.user-overview'] as $routeName) {
            $this->withSession(['local' => 'en'])->get(route($routeName))
                ->assertOk()
                ->assertSee('Vs previous period')
                ->assertDontSee('Compared with the previous period');
        }
    }

    private function assertSoldFigures(string $from, string $to, int $sold, float $sales): void
    {
        $figures = app(DashboardService::class)->getCachedBusinessAnalytics(from: Carbon::parse($from), to: Carbon::parse($to), ownerType: OwnerType::SELLER, ownerId: self::OWNER_ID);

        $this->assertSame($sold, $figures['sold_auctions']);
        $this->assertEqualsWithDelta($sales, $figures['auction_sales'], 0.0001);
    }

    private function soldAuction(string $createdAt, float $bid, ?string $endTime = null): int
    {
        $auctionId = DB::table('auction_products')->insertGetId([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => self::OWNER_ID,
            'name' => 'Sale date auction',
            'slug' => 'sale-date-'.uniqid(),
            'category_id' => 1,
            'item_condition' => 'new',
            'product_type' => 'physical',
            'status' => 1,
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'admin_commission' => 0,
            'end_time' => $endTime,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
        $bidId = DB::table('auction_bids')->insertGetId(['auction_product_id' => $auctionId, 'user_id' => 1, 'bid_amount' => $bid, 'bid_time' => $createdAt, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
        DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => 1, 'winning_bid_id' => $bidId]);

        return $auctionId;
    }

    private function payment(int $auctionId, string $paidAt, string $paymentStatus = PaymentStatus::PAID): void
    {
        DB::table('auction_transactions')->insert([
            'transaction_id' => 'sale-date-'.uniqid(),
            'auction_product_id' => $auctionId,
            'user_id' => 1,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => 500,
            'currency_code' => 'USD',
            'payment_status' => $paymentStatus,
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);
    }
}
