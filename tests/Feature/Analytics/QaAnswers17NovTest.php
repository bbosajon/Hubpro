<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Http\Controllers\Admin\Analytics\OrderOverviewController;
use App\Http\Controllers\Admin\Analytics\PromotionalDealsController;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Models\User;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\New\Analytics\SalesOverviewBuilder;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderProductDailySummaryService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\ComparablePeriodTrait;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class QaAnswers17NovTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DAY = '2031-07-15';

    private const PERIOD_QUERY = ['period' => AnalyticsPeriod::CUSTOM, 'from' => self::DAY, 'to' => self::DAY];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        session(['local' => 'en']);
        app()->setLocale('en');
    }

    #[Test]
    public function growth_cards_show_an_arrow_instead_of_a_sign(): void
    {
        $presenter = new class
        {
            use AnalyticsPresentationTrait;
            use ComparablePeriodTrait;
        };

        $this->assertSame('↓ 12.5%', $presenter->growthPercentText(percent: -12.5));
        $this->assertSame('↑ 25.0%', $presenter->growthPercentText(percent: 25.0));
        $this->assertSame('0.0%', $presenter->growthPercentText(percent: 0.0));
        $this->assertSame('New', $presenter->growthPercentText(percent: null));

        $cards = (new ReflectionMethod(OrderOverviewController::class, 'kpiCards'))->invoke(
            app(OrderOverviewController::class),
            8,
            10,
            ['total_sales' => 80.0, 'total_orders' => 8],
            ['total_sales' => 100.0, 'total_orders' => 10],
            ['completed' => [], 'cancelled' => []],
        );

        $this->assertSame('↓ 20.0%', $cards['growth']['value']);
        $this->assertFalse($cards['growth']['positive']);
    }

    #[Test]
    public function a_one_day_period_labels_the_comparison_today_and_yesterday(): void
    {
        $presenter = new class
        {
            use AnalyticsPresentationTrait;
            use ComparablePeriodTrait;
        };

        $today = ['start' => now()->startOfDay(), 'end' => now()->endOfDay(), 'previous_start' => now()->subDay()->startOfDay(), 'previous_end' => now()->subDay()->endOfDay()];
        $this->assertSame(['current' => 'Today', 'previous' => 'Yesterday', 'versus' => 'Vs yesterday'], $presenter->comparisonLabels(period: $today));

        $pastDay = ['start' => Carbon::parse(self::DAY)->startOfDay(), 'end' => Carbon::parse(self::DAY)->endOfDay(), 'previous_start' => Carbon::parse(self::DAY)->subDay()->startOfDay(), 'previous_end' => Carbon::parse(self::DAY)->subDay()->endOfDay()];
        $this->assertSame(['current' => '15 Jul 2031', 'previous' => '14 Jul 2031', 'versus' => 'Vs 14 Jul 2031'], $presenter->comparisonLabels(period: $pastDay));

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.vendor-report', ['period' => AnalyticsPeriod::TODAY]))->assertOk();
        $this->assertSame('Today', $response->viewData('salesComparison')['currentLabel']);
        $this->assertArrayNotHasKey('previousLabel', $response->viewData('salesComparison'));
        $response->assertSee('<span class="bo-legend bo-legend--current">Today</span>', false);

        $week = $this->withSession(['local' => 'en'])->get(route('admin.analytics.vendor-report', ['period' => AnalyticsPeriod::LAST_7_DAYS]))->assertOk();
        $this->assertSame('Current period', $week->viewData('salesComparison')['currentLabel']);
    }

    #[Test]
    public function categories_without_sales_are_not_listed(): void
    {
        $groups = (new ReflectionMethod(SalesOverviewBuilder::class, 'groupBreakdown'))->invoke(
            app(SalesOverviewBuilder::class),
            [1 => ['sales' => 50.0], 2 => ['sales' => 0.0], 3 => ['sales' => 20.0]],
            [],
            [1 => ['category_id' => 11], 2 => ['category_id' => 12], 3 => ['category_id' => 13]],
            SalesOverviewBuilder::GROUP_CATEGORY,
            6,
        );

        $this->assertSame([11, 13], array_keys($groups['top']));
        $this->assertSame(70.0, $groups['total']);
    }

    #[Test]
    public function an_approved_refund_lowers_total_sales_on_the_sales_overview(): void
    {
        $orderId = $this->placeOrder(amount: 300, status: 'delivered');
        $keptLine = $this->orderLine(orderId: $orderId, price: 100);
        $refundedLine = $this->orderLine(orderId: $orderId, price: 200);
        $this->refreshSummaries();

        $this->assertSame(300.0, $this->salesOverviewTotal());

        $refund = RefundRequest::query()->create([
            'order_details_id' => $refundedLine, 'customer_id' => 1, 'status' => 'pending', 'amount' => 200, 'product_id' => 1,
            'order_id' => $orderId, 'refund_reason' => 'QA', 'created_at' => self::DAY.' 13:00:00', 'updated_at' => self::DAY.' 13:00:00',
        ]);
        OrderDetail::query()->whereKey($refundedLine)->first()->update(['refund_request' => 1]);

        $this->assertSame(300.0, $this->salesOverviewTotal());

        $refund->update(['status' => 'approved']);
        OrderDetail::query()->whereKey($refundedLine)->first()->update(['refund_request' => 2]);

        $this->assertSame(100.0, $this->salesOverviewTotal());
        $this->assertNotNull($keptLine);
    }

    #[Test]
    public function a_delivered_order_makes_its_deliveryman_active_for_the_period_it_was_placed_in(): void
    {
        $deliveryManId = (int) DB::table('delivery_men')->insertGetId(['f_name' => 'Qa', 'l_name' => 'Rider', 'phone' => '0170017117', 'password' => 'x', 'is_active' => 1, 'created_at' => self::DAY.' 08:00:00', 'updated_at' => self::DAY.' 08:00:00']);
        $orderId = $this->placeOrder(amount: 50, status: 'out_for_delivery', deliveryManId: $deliveryManId);

        $this->assertSame('0', $this->activeDeliverymen(query: self::PERIOD_QUERY));

        Order::query()->whereKey($orderId)->first()->update(['order_status' => 'delivered']);

        $this->assertSame('1', $this->activeDeliverymen(query: self::PERIOD_QUERY));
        $this->assertSame('0', $this->activeDeliverymen(query: ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-07-16', 'to' => '2031-07-16']));
    }

    #[Test]
    public function new_users_badge_compares_with_the_users_who_joined_in_the_previous_period(): void
    {
        $this->insertCustomers(count: 2, day: '2031-07-14');
        $this->insertCustomers(count: 2, day: self::DAY);

        $twoAgainstTwo = $this->withSession(['local' => 'en'])->get(route('admin.analytics.user-overview', self::PERIOD_QUERY))->assertOk()->viewData('userBase');
        $this->assertSame('2', $twoAgainstTwo['new']);
        $this->assertSame('0.0%', $twoAgainstTwo['new_growth']['text']);

        $this->insertCustomers(count: 1, day: self::DAY);
        $threeAgainstTwo = $this->withSession(['local' => 'en'])->get(route('admin.analytics.user-overview', self::PERIOD_QUERY))->assertOk()->viewData('userBase');
        $this->assertSame('3', $threeAgainstTwo['new']);
        $this->assertSame('50.0%', $threeAgainstTwo['new_growth']['text']);
        $this->assertSame('up', $threeAgainstTwo['new_growth']['direction']);
    }

    #[Test]
    public function deal_type_and_clearance_bars_are_shares_of_their_total(): void
    {
        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.promotional-deals', self::PERIOD_QUERY))->assertOk();

        foreach ($response->viewData('overall')['types'] as $type) {
            $this->assertSame(0.0, $type['bar']);
            $this->assertSame('0.0%', $type['share']);
        }

        $method = new ReflectionMethod(PromotionalDealsController::class, 'overall');
        $byType = array_fill_keys(array_keys((new ReflectionClassConstant(PromotionalDealsController::class, 'TYPE_TONES'))->getValue()), ['units' => 1, 'orders' => 1, 'sales' => 0.0]);
        $keys = array_keys($byType);
        $byType[$keys[0]]['sales'] = 75.0;
        $byType[$keys[1]]['sales'] = 25.0;
        $period = ['start' => Carbon::parse(self::DAY)->startOfDay(), 'end' => Carbon::parse(self::DAY)->endOfDay()];
        $overall = $method->invoke(app(PromotionalDealsController::class), ['orders' => 2, 'sales' => 100.0], $byType, $period, null, null);
        $types = array_values($overall['types']);

        $this->assertSame(75.0, $types[0]['bar']);
        $this->assertSame('25.0%', $types[1]['share']);
        $this->assertSame(100.0, array_sum(array_column($types, 'bar')));
    }

    #[Test]
    public function a_vendor_total_sales_is_the_same_amount_on_every_vendor_figure(): void
    {
        $sellerId = (int) DB::table('sellers')->insertGetId(['f_name' => 'Qavendor', 'l_name' => 'Seventeen', 'email' => 'qa-vendor-17@example.test', 'status' => 'approved', 'created_at' => self::DAY.' 08:00:00', 'updated_at' => self::DAY.' 08:00:00']);
        $orderId = $this->placeOrder(amount: 300, status: 'delivered', sellerId: $sellerId);
        $this->orderLine(orderId: $orderId, price: 100, sellerId: $sellerId);
        $refundedLine = $this->orderLine(orderId: $orderId, price: 200, sellerId: $sellerId);
        DB::table('refund_requests')->insert(['order_details_id' => $refundedLine, 'customer_id' => 1, 'status' => 'approved', 'amount' => 200, 'product_id' => 1, 'order_id' => $orderId, 'refund_reason' => 'QA', 'created_at' => self::DAY.' 12:00:00', 'updated_at' => self::DAY.' 12:00:00']);
        DB::table('order_details')->where('id', $refundedLine)->update(['refund_request' => 2]);
        $this->placeOrder(amount: 999, status: 'canceled', sellerId: $sellerId);
        $this->refreshSummaries();

        $vendorPage = $this->withSession(['local' => 'en'])->get(route('admin.analytics.vendor-report', self::PERIOD_QUERY + ['search' => 'Qavendor']))->assertOk();
        $listRow = collect($vendorPage->viewData('vendorRows'))->firstWhere('name', 'Qavendor Seventeen');
        $topRow = collect($vendorPage->viewData('topVendors'))->firstWhere('name', 'Qavendor Seventeen');

        $this->assertSame('$100.00', $listRow['sales']);
        $this->assertSame('$100.00', $topRow['sales']);
    }

    #[Test]
    public function business_overview_hides_the_marketing_summary_for_auction_only(): void
    {
        $allModules = $this->withSession(['local' => 'en'])->get(route('admin.analytics.business-overview', self::PERIOD_QUERY))->assertOk();
        $this->assertNotSame([], $allModules->viewData('marketing'));
        $allModules->assertSee('Marketing summary');

        if (! isset(businessModuleManager()->permittedBusinessModules()[BusinessModule::AUCTION])) {
            $this->markTestSkipped('Auction is not active in the test database.');
        }

        $auction = $this->withSession(['local' => 'en'])->get(route('admin.analytics.business-overview', self::PERIOD_QUERY + ['business_module' => BusinessModule::AUCTION]))->assertOk();
        $this->assertSame([], $auction->viewData('marketing'));
        $auction->assertDontSee('Marketing summary');
    }

    private function salesOverviewTotal(): float
    {
        $kpis = $this->withSession(['local' => 'en'])->get(route('admin.analytics.sales-overview', self::PERIOD_QUERY))->assertOk()->viewData('kpis');

        return (float) preg_replace('/[^0-9.]/', '', $kpis[0]['title']);
    }

    private function activeDeliverymen(array $query): string
    {
        return $this->withSession(['local' => 'en'])->get(route('admin.analytics.user-overview', $query))->assertOk()->viewData('groups')['delivery_men']['active_value'];
    }

    private function placeOrder(float $amount, string $status, ?int $deliveryManId = null, ?int $sellerId = null): int
    {
        return (int) DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => $sellerId ?? 1, 'seller_is' => $sellerId === null ? 'admin' : 'seller', 'order_status' => $status,
            'payment_status' => 'paid', 'order_type' => 'default_type', 'order_amount' => $amount, 'delivery_man_id' => $deliveryManId,
            'business_module' => 'retail', 'created_at' => self::DAY.' 10:00:00', 'updated_at' => self::DAY.' 10:00:00',
        ]);
    }

    private function orderLine(int $orderId, float $price, int $sellerId = 1): int
    {
        return (int) DB::table('order_details')->insertGetId([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => $sellerId, 'qty' => 1, 'price' => $price, 'tax' => 0, 'discount' => 0,
            'delivery_status' => 'delivered', 'payment_status' => 'paid', 'created_at' => self::DAY.' 10:00:00', 'updated_at' => self::DAY.' 10:00:00',
        ]);
    }

    private function refreshSummaries(): void
    {
        app(OrderDailySummaryService::class)->refreshDays(days: [self::DAY]);
        app(OrderProductDailySummaryService::class)->refreshDays(days: [self::DAY]);
        CacheGroupObserver::forgetGroupsOf(model: Order::class);
    }

    private function insertCustomers(int $count, string $day): void
    {
        foreach (range(1, $count) as $index) {
            DB::table('users')->insert([
                'name' => 'QA '.$day.' '.$index, 'f_name' => 'QA', 'l_name' => 'User', 'email' => 'qa-'.$day.'-'.$index.'-'.uniqid().'@example.test',
                'phone' => '017'.random_int(10000000, 99999999), 'password' => 'x', 'created_at' => $day.' 09:00:00', 'updated_at' => $day.' 09:00:00',
            ]);
        }

        CacheGroupObserver::forgetGroupsOf(model: User::class);
    }
}
