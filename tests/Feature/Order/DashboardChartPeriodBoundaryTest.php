<?php

namespace Tests\Feature\Order;

use App\Services\DashboardChartService;
use App\Services\DashboardService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderTransactionDailySummaryService;
use App\Services\New\OrderTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\Dashboard\DashboardChartService as WholesaleDashboardChartService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardChartPeriodBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    private const SELLER_ID = 9400001;

    private const AMOUNT = 100;

    private const LAST_DAY_EVENING = '2026-12-31 18:00:00';

    private const FIRST_MOMENT = '2026-01-01 00:00:00';

    private const OUTSIDE_TIMES = ['2025-12-31 23:59:59', '2027-01-01 00:00:00'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 12:00:00');
    }

    #[Test]
    public function the_year_charts_keep_the_last_evening_of_the_year_and_nothing_outside_it(): void
    {
        $this->paidOrdersAt(businessModule: 'retail', times: [self::LAST_DAY_EVENING, self::FIRST_MOMENT, ...self::OUTSIDE_TIMES]);
        $year = app(DashboardService::class)->getDateTypeData(dateType: OrderTransactionService::STATISTICS_YEAR);
        $charts = app(DashboardChartService::class);

        $orderAmounts = $charts->getOrderStatisticsData(from: $year['from'], until: $year['until'], range: $year['range'], type: $year['type'], sellerIs: 'seller', sellerId: self::SELLER_ID);
        $earnings = $charts->getVendorYearCharts(vendorId: self::SELLER_ID)['vendorEarning'];

        $this->assertGreaterThan(0, $orderAmounts[12]);
        $this->assertEquals($orderAmounts[1], $orderAmounts[12]);
        $this->assertGreaterThan(0, $earnings[12]);
        $this->assertEquals($earnings[1], $earnings[12]);
    }

    #[Test]
    public function the_vendor_app_disbursed_statistics_keep_the_last_evening_of_the_year(): void
    {
        $this->paidOrdersAt(businessModule: 'retail', times: [self::LAST_DAY_EVENING, self::FIRST_MOMENT, ...self::OUTSIDE_TIMES]);
        $transactions = app(OrderTransactionDailySummaryService::class);

        $statistics = $transactions->getSellerDisbursedStatistics(sellerId: self::SELLER_ID, amountColumn: 'seller_amount', statisticsType: OrderTransactionService::STATISTICS_YEAR);
        $monthly = $transactions->getSellerMonthlyDisbursedTotals(sellerId: self::SELLER_ID, amountColumn: 'seller_amount');

        $this->assertEquals(self::AMOUNT, $statistics[11]);
        $this->assertEquals(self::AMOUNT, $statistics[0]);
        $this->assertEquals(self::AMOUNT, $monthly[11]);
        $this->assertEquals(self::AMOUNT, $monthly[0]);
    }

    #[Test]
    public function the_month_and_week_charts_keep_their_last_evening(): void
    {
        $this->travelTo('2026-06-13 12:00:00');
        $this->paidOrdersAt(businessModule: 'retail', times: ['2026-06-30 18:00:00', '2026-06-13 18:00:00', '2026-07-01 00:00:00', '2026-06-14 00:00:00']);
        $dashboard = app(DashboardService::class);
        $charts = app(DashboardChartService::class);

        $month = $dashboard->getDateTypeData(dateType: OrderTransactionService::STATISTICS_MONTH);
        $week = $dashboard->getDateTypeData(dateType: OrderTransactionService::STATISTICS_WEEK);
        $monthAmounts = $charts->getOrderStatisticsData(from: $month['from'], until: $month['until'], range: $month['range'], type: $month['type'], sellerIs: 'seller', sellerId: self::SELLER_ID);
        $weekAmounts = $charts->getOrderStatisticsData(from: $week['from'], until: $week['until'], range: $week['range'], type: $week['type'], sellerIs: 'seller', sellerId: self::SELLER_ID);

        $this->assertCount(30, $month['range']);
        $this->assertGreaterThan(0, $monthAmounts[30]);
        $this->assertEquals($monthAmounts[13], $monthAmounts[30]);
        $this->assertGreaterThan(0, $weekAmounts['Saturday']);
        $this->assertEquals(0, $weekAmounts['Sunday']);
    }

    #[Test]
    public function the_wholesale_year_charts_keep_the_last_evening_of_the_year(): void
    {
        if (! class_exists(WholesaleDashboardChartService::class)) {
            $this->markTestSkipped('The Wholesale module is not installed.');
        }

        $this->paidOrdersAt(businessModule: 'wholesale', times: [self::LAST_DAY_EVENING, self::FIRST_MOMENT, ...self::OUTSIDE_TIMES]);

        $charts = app(WholesaleDashboardChartService::class)->getVendorYearCharts(sellerId: self::SELLER_ID);

        $this->assertGreaterThan(0, $charts['orderAmount'][12]);
        $this->assertEquals($charts['orderAmount'][1], $charts['orderAmount'][12]);
        $this->assertEquals($charts['earning'][1], $charts['earning'][12]);
    }

    private function paidOrdersAt(string $businessModule, array $times): void
    {
        foreach ($times as $createdAt) {
            $orderId = DB::table('orders')->insertGetId([
                'customer_id' => 1,
                'is_guest' => 0,
                'seller_id' => self::SELLER_ID,
                'seller_is' => 'seller',
                'order_status' => 'delivered',
                'payment_status' => 'paid',
                'order_type' => 'default_type',
                'business_module' => $businessModule,
                'order_amount' => self::AMOUNT,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            DB::table('order_transactions')->insert([
                'order_id' => $orderId, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller', 'status' => 'disburse',
                'order_amount' => self::AMOUNT, 'seller_amount' => self::AMOUNT, 'admin_commission' => 0, 'received_by' => 'admin',
                'delivered_by' => 'admin', 'delivery_charge' => 0, 'tax' => 0, 'customer_id' => 1, 'shop_id' => 0,
                'payment_method' => 'cash_on_delivery', 'transaction_id' => Str::uuid()->toString(), 'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
        }

        app(OrderDailySummaryService::class)->refreshDays(days: $times);
        app(OrderTransactionDailySummaryService::class)->refreshDays(days: $times);
    }
}
