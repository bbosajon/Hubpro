<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Order;
use App\Services\New\ProductPortfolioCountService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\Dashboard\DashboardService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class DashboardSalesFiguresTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private int $sellerId = 0;

    private int $nextOrderId = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->skipUnlessWholesaleAddonPublished();

        Cache::flush();
        RequestMemo::flush();

        $this->sellerId = (int) Order::query()->max('seller_id') + random_int(100000, 900000);

        $this->createSellerOrder(orderStatus: 'delivered', orderAmount: 100);
        $this->createSellerOrder(orderStatus: 'pending', orderAmount: 50);
        $this->createSellerOrder(orderStatus: 'canceled', orderAmount: 70);
        $this->createSellerOrder(orderStatus: 'returned', orderAmount: 30);
        $this->createSellerOrder(orderStatus: 'failed', orderAmount: 20);
    }

    public function test_vendor_stats_count_every_order_and_leave_closed_orders_out_of_gmv(): void
    {
        $stats = app(DashboardService::class)->getVendorStats(sellerId: $this->sellerId);

        $this->assertSame(5, $stats['orders']);
        $this->assertSame(array_sum($stats['status_counts']), $stats['orders']);
        $this->assertEqualsWithDelta(150, $stats['gmv'], 0.0001);
        $this->assertEqualsWithDelta(20.0, $stats['fulfillment_rate'], 0.0001);
        $this->assertSame(1, $stats['status_counts']['canceled']);
        $this->assertSame(1, $stats['status_counts']['returned']);
        $this->assertSame(1, $stats['status_counts']['failed']);
    }

    public function test_admin_stats_order_count_matches_the_status_tiles(): void
    {
        $stats = app(DashboardService::class)->getAdminStats();

        $this->assertSame(array_sum($stats['status_counts']), $stats['orders']);
        $this->assertGreaterThanOrEqual(1, $stats['status_counts']['canceled']);
    }

    public function test_all_time_admin_stats_carry_the_manufacturer_count_the_caller_resolved(): void
    {
        $this->assertSame(7, app(DashboardService::class)->getAdminStats(allTimeManufacturerCount: 7)['manufacturers']);
    }

    public function test_the_overall_admin_dashboard_shows_the_portfolio_manufacturer_count(): void
    {
        $this->applyHttpViewSettings();
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $cards = $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.wholesale.dashboard.index'))
            ->assertOk()
            ->viewData('analyticsCards');

        $this->assertSame(
            app(ProductPortfolioCountService::class)->countVendorsWithApprovedProducts(businessModule: BusinessModule::WHOLESALE),
            array_column($cards, 'value', 'icon')['total-stores.png'],
        );
    }

    public function test_performance_metrics_leave_closed_orders_out_of_gmv_and_average_order_value(): void
    {
        $metrics = app(DashboardService::class)->getPerformanceMetrics(sellerId: $this->sellerId);

        $this->assertEqualsWithDelta(150, $metrics['gmv'], 0.0001);
        $this->assertEqualsWithDelta(75, $metrics['average_order_value'], 0.0001);
    }

    public function test_repeat_buyer_rate_counts_customers_with_more_than_one_open_or_delivered_order(): void
    {
        $this->createSellerOrder(orderStatus: 'delivered', orderAmount: 10, customerId: 1);
        $this->createSellerOrder(orderStatus: 'pending', orderAmount: 10, customerId: 1);
        $this->createSellerOrder(orderStatus: 'delivered', orderAmount: 10, customerId: 2);
        $this->createSellerOrder(orderStatus: 'canceled', orderAmount: 10, customerId: 2);
        $this->createSellerOrder(orderStatus: 'delivered', orderAmount: 10, customerId: 3);

        DB::enableQueryLog();
        $metrics = app(DashboardService::class)->getPerformanceMetrics(sellerId: $this->sellerId);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertEquals(33, $metrics['repeat_buyer_rate']);
        $this->assertTrue($queries->contains(fn (string $sql): bool => str_starts_with($sql, 'select count(*) as aggregate from (select `customer_id` from `orders`')));
    }

    private function createSellerOrder(string $orderStatus, float $orderAmount, ?int $customerId = null): void
    {
        $order = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order')->replicate();

        $order->forceFill([
            'id' => $this->nextOrderId(),
            'business_module' => BusinessModule::WHOLESALE,
            'seller_is' => 'seller',
            'seller_id' => $this->sellerId,
            'order_status' => $orderStatus,
            'order_type' => 'default_type',
            'order_group_id' => 'wholesale-dashboard-'.Str::lower(Str::random(16)),
            'order_amount' => $orderAmount,
            'customer_id' => $customerId ?? 0,
            'is_guest' => $customerId === null ? 1 : 0,
        ])->save();
    }

    private function nextOrderId(): int
    {
        if ($this->nextOrderId === 0) {
            $this->nextOrderId = (int) Order::query()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextOrderId;
    }
}
