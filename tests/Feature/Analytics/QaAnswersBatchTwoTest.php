<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Enums\PromotionType;
use App\Enums\LedgerEvent;
use App\Models\Admin;
use App\Models\Order;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderProductDailySummaryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class QaAnswersBatchTwoTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const DAY = '2031-07-15';

    private const PERIOD_QUERY = ['period' => AnalyticsPeriod::CUSTOM, 'from' => self::DAY, 'to' => self::DAY];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        Cache::flush();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        session(['local' => 'en']);
        app()->setLocale('en');
    }

    #[Test]
    public function a_vendor_total_sales_matches_the_sales_overview_for_every_module(): void
    {
        $auctionOn = addon_published_status(moduleName: 'Auction');

        if ($auctionOn) {
            $this->pinBusinessSettings(['auction_feature_status' => 1, 'active_auction_for_vendor' => 1]);
        }

        $sellerId = (int) DB::table('sellers')->insertGetId(['f_name' => 'Moduleqa', 'l_name' => 'Vendor', 'email' => 'qa-module-vendor@example.test', 'status' => 'approved', 'created_at' => self::DAY.' 08:00:00', 'updated_at' => self::DAY.' 08:00:00']);
        DB::table('shops')->insert(['seller_id' => $sellerId, 'name' => 'Moduleqa Store', 'slug' => 'moduleqa-store-'.uniqid(), 'contact' => '0170000000', 'address' => 'x', 'image' => 'def.png', 'created_at' => now(), 'updated_at' => now()]);
        $this->vendorOrder(sellerId: $sellerId, module: BusinessModule::RETAIL, amount: 120);
        $this->vendorOrder(sellerId: $sellerId, module: BusinessModule::WHOLESALE, amount: 300);

        if ($auctionOn) {
            $this->soldAuction(sellerId: $sellerId, bid: 75);
        }

        $this->refreshSummaries();

        $expected = [BusinessModule::RETAIL => '$120.00', BusinessModule::WHOLESALE => '$300.00'] + ($auctionOn ? [BusinessModule::AUCTION => '$75.00'] : []);
        $expected[AnalyticsPeriod::ALL_MODULES] = $auctionOn ? '$495.00' : '$420.00';

        foreach ($expected as $module => $amount) {
            $query = self::PERIOD_QUERY + ['business_module' => $module, 'search' => 'Moduleqa'];
            $vendorPage = $this->withSession(['local' => 'en'])->get(route('admin.analytics.vendor-report', $query))->assertOk();
            $salesPage = $this->withSession(['local' => 'en'])->get(route('admin.analytics.sales-overview', self::PERIOD_QUERY + ['business_module' => $module]))->assertOk();

            $this->assertSame($amount, collect($vendorPage->viewData('vendorRows'))->firstWhere('name', 'Moduleqa Vendor')['sales'], 'Vendor details, '.$module);
            $this->assertSame($amount, collect($vendorPage->viewData('topVendors'))->firstWhere('name', 'Moduleqa Vendor')['sales'], 'Top vendors, '.$module);
            $this->assertSame($amount, collect($salesPage->viewData('topStores'))->firstWhere('name', 'Moduleqa Store')['full_value'], 'Sales overview top stores, '.$module);
        }
    }

    #[Test]
    public function the_transaction_details_have_no_opening_balances_tab(): void
    {
        $tabs = $this->withSession(['local' => 'en'])->get(route('admin.analytics.transaction-overview', self::PERIOD_QUERY))->assertOk()->viewData('tabs');

        $this->assertNotContains(LedgerEvent::CATEGORY_OPENING, array_column($tabs, 'key'));
        $this->assertContains(LedgerEvent::CATEGORY_REFUNDS, array_column($tabs, 'key'));
    }

    #[Test]
    public function transaction_activity_for_today_reads_today_and_yesterday(): void
    {
        $today = $this->withSession(['local' => 'en'])->get(route('admin.analytics.transaction-overview', ['period' => AnalyticsPeriod::TODAY]))->assertOk();

        $today->assertDontSee('Current period')->assertDontSee('Previous period')->assertDontSee('Vs previous period');
        $today->assertSee('Vs yesterday')->assertSee('Yesterday:');
        $this->assertStringContainsString('against Yesterday', $today->viewData('activity')['volume_difference']);

        $week = $this->withSession(['local' => 'en'])->get(route('admin.analytics.transaction-overview', ['period' => AnalyticsPeriod::LAST_7_DAYS]))->assertOk();
        $week->assertSee('Previous period:')->assertSee('Vs previous period');
    }

    #[Test]
    public function deal_of_the_day_and_clearance_orders_show_in_their_sections(): void
    {
        $productId = (int) DB::table('products')->value('id');
        $dealOrder = $this->attributedOrder(productId: $productId, price: 80, attribution: ['deal_type' => DealExposureType::DEAL_OF_THE_DAY, 'deal_id' => 1, 'deal_title' => 'QA deal of the day']);
        $clearanceOrder = $this->attributedOrder(productId: $productId, price: 45, attribution: ['promotion_type' => PromotionType::CLEARANCE, 'promotion_id' => 1, 'promotion_discount_type' => 'percent']);
        $this->refreshSummaries();

        $page = $this->withSession(['local' => 'en'])->get(route('admin.analytics.promotional-deals', self::PERIOD_QUERY))->assertOk();

        $this->assertSame('1', $page->viewData('dealOfDay')['orders']);
        $this->assertSame('$80.00', $page->viewData('dealOfDay')['full_sales']);
        $this->assertSame(1, array_sum($page->viewData('dealOfDay')['chart']['bars'][0]['data'] ?? $page->viewData('dealOfDay')['chart']['series'][0]['data'] ?? [0]));
        $this->assertSame('1', $page->viewData('clearance')['orders']);
        $this->assertSame('$45.00', $page->viewData('clearance')['full_sales']);
        $this->assertCount(1, $page->viewData('clearance')['products']);
        $this->assertSame('100.0%', $page->viewData('clearance')['products'][0]['share']);
        $this->assertNotSame($dealOrder, $clearanceOrder);
    }

    private function attributedOrder(int $productId, float $price, array $attribution): int
    {
        $orderId = (int) DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => 1, 'seller_is' => 'admin', 'order_status' => 'delivered',
            'payment_status' => 'paid', 'order_type' => 'default_type', 'order_amount' => $price, 'business_module' => BusinessModule::RETAIL,
            'created_at' => self::DAY.' 10:00:00', 'updated_at' => self::DAY.' 10:00:00',
        ]);
        DB::table('order_details')->insert([
            'order_id' => $orderId, 'product_id' => $productId, 'seller_id' => 1, 'qty' => 1, 'price' => $price, 'tax' => 0, 'discount' => 0,
            'delivery_status' => 'delivered', 'payment_status' => 'paid', 'created_at' => self::DAY.' 10:00:00', 'updated_at' => self::DAY.' 10:00:00',
        ] + $attribution);

        return $orderId;
    }

    private function vendorOrder(int $sellerId, string $module, float $amount): void
    {
        $orderId = (int) DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => $sellerId, 'seller_is' => 'seller', 'order_status' => 'delivered',
            'payment_status' => 'paid', 'order_type' => 'default_type', 'order_amount' => $amount, 'business_module' => $module,
            'created_at' => self::DAY.' 10:00:00', 'updated_at' => self::DAY.' 10:00:00',
        ]);
        DB::table('order_details')->insert([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => $sellerId, 'qty' => 1, 'price' => $amount, 'tax' => 0, 'discount' => 0,
            'delivery_status' => 'delivered', 'payment_status' => 'paid', 'created_at' => self::DAY.' 10:00:00', 'updated_at' => self::DAY.' 10:00:00',
        ]);
    }

    private function soldAuction(int $sellerId, float $bid): void
    {
        $at = self::DAY.' 11:00:00';
        $buyerId = (int) DB::table('users')->insertGetId(['name' => 'QA Bidder', 'f_name' => 'QA', 'l_name' => 'Bidder', 'email' => 'qa-bidder-'.uniqid().'@example.test', 'phone' => '018'.random_int(10000000, 99999999), 'password' => 'x', 'created_at' => $at, 'updated_at' => $at]);
        $auctionId = DB::table('auction_products')->insertGetId([
            'owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId, 'name' => 'Module QA lot', 'slug' => 'module-qa-'.uniqid(), 'category_id' => 1,
            'item_condition' => 'new', 'product_type' => 'physical', 'status' => 1, 'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE, 'admin_commission' => 0, 'end_time' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $bidId = DB::table('auction_bids')->insertGetId(['auction_product_id' => $auctionId, 'user_id' => $buyerId, 'bid_amount' => $bid, 'bid_time' => $at, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => $buyerId, 'winning_bid_id' => $bidId]);
        DB::table('auction_transactions')->insert([
            'transaction_id' => 'module-qa-'.uniqid(), 'auction_product_id' => $auctionId, 'user_id' => $buyerId, 'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => $bid, 'currency_code' => 'USD', 'payment_status' => PaymentStatus::PAID, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function refreshSummaries(): void
    {
        app(OrderDailySummaryService::class)->refreshDays(days: [self::DAY]);
        app(OrderProductDailySummaryService::class)->refreshDays(days: [self::DAY]);
        CacheGroupObserver::forgetGroupsOf(model: Order::class);
        Cache::flush();
    }
}
