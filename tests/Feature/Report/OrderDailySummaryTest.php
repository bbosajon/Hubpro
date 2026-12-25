<?php

namespace Tests\Feature\Report;

use App\Models\Order;
use App\Models\OrderDailySummary;
use App\Models\OrderTransaction;
use App\Models\OrderTransactionDailySummary;
use App\Services\DashboardChartService;
use App\Services\DashboardService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionDailySummaryService;
use App\Services\New\OrderTransactionService;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\Dashboard\DashboardChartService as WholesaleDashboardChartService;
use Modules\Wholesale\app\Services\OrderService as WholesaleOrderService;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class OrderDailySummaryTest extends TestCase
{
    use DatabaseTransactions;

    private const TODAY = '2026-06-15 12:00:00';

    private const VENDOR_A = 9600001;

    private const VENDOR_B = 9600002;

    private const ADMIN_ID = 1;

    private const STATISTICS_TYPES = [OrderTransactionService::STATISTICS_YEAR, OrderTransactionService::STATISTICS_MONTH, OrderTransactionService::STATISTICS_WEEK];

    private array $orderIds = [];

    private array $transactionIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::TODAY);
        OrderDailySummary::query()->delete();
        OrderTransactionDailySummary::query()->delete();
    }

    #[Test]
    public function the_charts_read_from_the_summaries_match_the_charts_computed_from_orders_and_transactions(): void
    {
        $this->seedSales();

        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();

        $this->assertSummariesMatchSource();
        $this->assertChartsMatchSource();
    }

    #[Test]
    public function edits_status_flips_settlements_and_returns_on_old_orders_refresh_their_day_without_a_rebuild(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();

        app(OrderService::class)->updateWhere(params: ['id' => $this->orderIds['admin_feb']], data: ['order_amount' => 75.5]);
        Order::query()->find($this->orderIds['vendor_a_jun_2'])->update(['payment_status' => OrderService::PAYMENT_STATUS_UNPAID]);
        app(OrderService::class)->settleEditDueAmount(order: Order::query()->find($this->orderIds['admin_mar_3']));
        app(OrderTransactionService::class)->markDisbursedAsReturned(orderId: $this->orderIds['vendor_b_jun_9']);
        app(OrderTransactionService::class)->updateWhere(params: ['order_id' => $this->orderIds['vendor_a_jan']], data: ['seller_amount' => 150.75]);
        OrderTransaction::query()->find($this->transactionIds['vendor_a_jun_2_hold'])->update(['status' => OrderTransactionService::STATUS_DISBURSE]);
        app(WholesaleOrderService::class)->updateWhere(params: ['id' => $this->orderIds['wholesale_vendor_a_delivered']], data: ['order_amount' => 450]);
        Order::query()->find($this->orderIds['admin_unpaid_feb'])->delete();

        $this->assertSummariesMatchSource();
        $this->assertChartsMatchSource();
    }

    #[Test]
    public function the_month_chart_keeps_each_day_apart_instead_of_folding_same_weekdays_together(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();
        $month = app(DashboardService::class)->getDateTypeData(dateType: OrderTransactionService::STATISTICS_MONTH);

        $amounts = app(DashboardChartService::class)->getOrderStatisticsData(from: $month['from'], until: $month['until'], range: $month['range'], type: $month['type'], sellerIs: OrderService::SELLER_IS_ADMIN);

        $this->assertEquals(usdToDefaultCurrency(amount: 40), $amounts[2]);
        $this->assertEquals(usdToDefaultCurrency(amount: 60), $amounts[9]);
        $this->assertEquals(usdToDefaultCurrency(amount: 15), $amounts[14]);
        $this->assertEquals(usdToDefaultCurrency(amount: 25), $amounts[15]);
        $this->assertSame(0, $amounts[16]);
    }

    #[Test]
    public function todays_orders_are_counted_live_and_today_is_never_stored(): void
    {
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();
        $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-06-15 09:30:00', amount: 42);
        $this->insertTransaction(orderId: 0, sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-06-15 10:00:00', sellerAmount: 30, commission: 3);

        $charts = app(DashboardChartService::class)->getAdminYearCharts();

        $this->assertEquals(usdToDefaultCurrency(amount: 42), $charts['inHouseOrderEarningArray'][6]);
        $this->assertEquals(usdToDefaultCurrency(amount: 30), $charts['vendorEarning'][6]);
        $this->assertEquals(usdToDefaultCurrency(amount: 3), $charts['commissionEarn'][6]);
        $this->assertSame(0, OrderDailySummary::query()->where('summary_date', '>=', '2026-06-15')->count());
        $this->assertSame(0, OrderTransactionDailySummary::query()->where('summary_date', '>=', '2026-06-15')->count());
    }

    #[Test]
    public function a_past_day_never_summarised_is_built_on_the_first_read(): void
    {
        $this->insertOrder(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-04-20 08:00:00', amount: 64);

        $orderAmounts = app(DashboardChartService::class)->getAdminYearCharts()['vendorOrderEarningArray'];

        $this->assertEquals(usdToDefaultCurrency(amount: 64), $orderAmounts[4]);
        $this->assertTrue($this->isDaySummarised(day: '2026-04-20'));
        $this->assertTrue($this->isDaySummarised(day: '2026-01-01'));
        $this->assertFalse($this->isDaySummarised(day: '2026-06-15'));
    }

    #[Test]
    public function a_warm_year_chart_build_reads_only_summary_rows_and_todays_orders(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();
        $charts = app(DashboardChartService::class);
        usdToDefaultCurrency(amount: 0);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $charts->getAdminYearCharts();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $writes = array_filter($queries, fn (string $query): bool => preg_match('/^\s*(insert|delete|update)\b/i', $query) === 1);
        $this->assertSame([], array_values($writes), 'A built summary must not be rewritten on read.');
        $this->assertLessThanOrEqual(10, count($queries), 'Each of the five series reads its day markers and one summed union.');
    }

    #[Test]
    public function the_rebuild_command_covers_the_requested_days_and_repairs_rows_changed_behind_its_back(): void
    {
        $this->seedSales();

        $this->artisan('reports:rebuild-daily-summaries', ['--days' => 3])->assertSuccessful();

        $this->assertFalse($this->isDaySummarised(day: '2026-06-11'));
        $this->assertTrue($this->isDaySummarised(day: '2026-06-12'));
        $this->assertTrue($this->isDaySummarised(day: '2026-06-14'));
        $this->assertFalse($this->isDaySummarised(day: '2026-06-15'));

        $this->artisan('reports:rebuild-daily-summaries', ['--from' => '2026-03-01', '--to' => '2026-03-31'])->assertSuccessful();

        $this->assertTrue($this->isDaySummarised(day: '2026-03-01'));
        $this->assertTrue($this->isDaySummarised(day: '2026-03-31'));
        $this->assertFalse($this->isDaySummarised(day: '2026-04-01'));

        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();
        DB::table('orders')->where('id', $this->orderIds['admin_feb'])->update(['order_amount' => 1234]);
        $this->assertNotEquals(usdToDefaultCurrency(amount: 1234), app(DashboardChartService::class)->getAdminYearCharts()['inHouseOrderEarningArray'][2]);

        $this->artisan('reports:rebuild-daily-summaries', ['--days' => 400])->assertSuccessful();

        $this->assertEquals(usdToDefaultCurrency(amount: 1234), app(DashboardChartService::class)->getAdminYearCharts()['inHouseOrderEarningArray'][2]);
        $this->assertSummariesMatchSource();
    }

    #[Test]
    public function a_rolled_back_past_day_update_leaves_the_summary_unchanged(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();

        DB::beginTransaction();
        app(OrderService::class)->updateWhere(params: ['id' => $this->orderIds['admin_feb']], data: ['order_amount' => 9999]);
        DB::rollBack();

        $this->assertSummariesMatchSource();
        $this->assertEquals(usdToDefaultCurrency(amount: 50), app(DashboardChartService::class)->getAdminYearCharts()['inHouseOrderEarningArray'][2]);
    }

    #[Test]
    public function a_refresh_that_throws_is_reported_and_never_fails_the_write(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();
        Exceptions::fake();
        $this->app->instance(OrderDailySummaryService::class, $this->failingOrderSummaries());

        $updatedCount = app(OrderService::class)->updateWhere(params: ['id' => $this->orderIds['admin_feb']], data: ['order_amount' => 75]);

        $this->assertSame(1, $updatedCount);
        $this->assertEquals(75, DB::table('orders')->where('id', $this->orderIds['admin_feb'])->value('order_amount'));
        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    public function a_read_whose_fill_fails_sums_the_missing_days_from_the_source(): void
    {
        $this->seedSales();
        Exceptions::fake();
        $this->app->instance(OrderDailySummaryService::class, $this->failingOrderSummaries());
        $this->app->instance(OrderTransactionDailySummaryService::class, $this->failingTransactionSummaries());

        $this->assertChartsMatchSource();
        $this->assertSame(0, OrderDailySummary::query()->count());
        $this->assertSame(0, OrderTransactionDailySummary::query()->count());
        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    public function deleting_or_upserting_past_rows_refreshes_their_days(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();
        $transactions = app(OrderTransactionService::class);

        OrderTransaction::query()->find($this->transactionIds['vendor_b_jun_9'])->delete();
        $transactions->updateOrInsert(params: ['order_id' => $this->orderIds['vendor_a_jan']], data: ['seller_amount' => 99.5]);
        $transactions->updateOrInsert(params: ['order_id' => 9700001], data: [
            'seller_id' => self::VENDOR_A, 'seller_is' => OrderService::SELLER_IS_SELLER, 'status' => OrderTransactionService::STATUS_DISBURSE,
            'seller_amount' => 33, 'admin_commission' => 3, 'received_by' => 'admin', 'created_at' => '2026-04-01 10:00:00', 'updated_at' => '2026-04-01 10:00:00',
        ]);
        app(OrderService::class)->updateWhere(params: ['id' => $this->orderIds['admin_jun_2']], data: ['created_at' => '2026-05-20 10:00:00']);

        $this->assertSummariesMatchSource();
        $this->assertChartsMatchSource();
    }

    #[Test]
    public function deleting_an_order_moves_its_transactions_out_of_its_business_module(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();

        Order::query()->find($this->orderIds['wholesale_vendor_a_delivered'])->delete();

        $this->assertSummariesMatchSource();
        $this->assertTrue(OrderTransactionDailySummary::query()->where(['summary_date' => '2026-05-07', 'business_module' => OrderTransactionDailySummaryService::BUSINESS_MODULE_UNLINKED])->exists());
        $this->assertChartsMatchSource();
    }

    #[Test]
    public function writes_to_one_day_inside_a_transaction_refresh_it_once_after_commit(): void
    {
        $this->seedSales();
        $this->artisan('reports:rebuild-daily-summaries')->assertSuccessful();
        $orders = app(OrderService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        DB::transaction(function () use ($orders): void {
            $orders->updateWhere(params: ['id' => $this->orderIds['admin_feb']], data: ['order_amount' => 61]);
            $orders->updateWhere(params: ['id' => $this->orderIds['admin_unpaid_feb']], data: ['order_amount' => 62]);
        });
        $summaryDeletes = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_starts_with($query, 'delete from `order_daily_summaries`'));
        DB::disableQueryLog();

        $this->assertCount(1, $summaryDeletes);
        $this->assertSummariesMatchSource();
    }

    #[Test]
    public function yesterday_is_read_live_for_the_first_minutes_after_midnight(): void
    {
        $this->travelTo('2026-06-15 00:05:00');
        $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-06-14 23:59:59', amount: 21);

        $this->assertEquals(usdToDefaultCurrency(amount: 21), app(DashboardChartService::class)->getAdminYearCharts()['inHouseOrderEarningArray'][6]);
        $this->assertFalse($this->isDaySummarised(day: '2026-06-14'));
        $this->assertTrue($this->isDaySummarised(day: '2026-06-13'));

        $this->travelTo('2026-06-15 00:'.(OrderDailySummaryService::MIDNIGHT_GRACE_MINUTES + 1).':00');

        $this->assertEquals(usdToDefaultCurrency(amount: 21), app(DashboardChartService::class)->getAdminYearCharts()['inHouseOrderEarningArray'][6]);
        $this->assertTrue($this->isDaySummarised(day: '2026-06-14'));
    }

    #[Test]
    public function an_empty_period_sums_nothing(): void
    {
        $this->seedSales();

        $this->assertCount(0, app(OrderDailySummaryService::class)->sumOrderAmounts(from: '2026-06-01 00:00:00', until: '2026-06-01 00:00:00', bucket: OrderDailySummaryService::BUCKET_DAY, filters: ['seller_is' => OrderService::SELLER_IS_ADMIN]));
        $this->assertCount(0, app(OrderDailySummaryService::class)->sumOrderAmounts(from: '2026-06-02 00:00:00', until: '2026-06-01 00:00:00', bucket: OrderDailySummaryService::BUCKET_DAY, filters: ['seller_is' => OrderService::SELLER_IS_ADMIN]));
    }

    #[Test]
    public function the_rebuild_command_refuses_a_malformed_day_or_count(): void
    {
        $this->artisan('reports:rebuild-daily-summaries', ['--days' => 'many'])->assertFailed();
        $this->artisan('reports:rebuild-daily-summaries', ['--days' => '0'])->assertFailed();
        $this->artisan('reports:rebuild-daily-summaries', ['--from' => 'yesterday-ish'])->assertFailed();
        $this->artisan('reports:rebuild-daily-summaries', ['--from' => '2026-02-31'])->assertFailed();
        $this->artisan('reports:rebuild-daily-summaries', ['--to' => '2026-13-01'])->assertFailed();
        $this->artisan('reports:rebuild-daily-summaries', ['--days' => 3, '--from' => '2026-06-01'])->assertFailed();
    }

    #[Test]
    public function the_rebuild_command_starts_at_the_first_order_after_the_year_2000(): void
    {
        $this->removeOrdersAndTransactionsBefore(day: '2025-12-31');
        $this->seedSales();
        $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '1990-01-01 10:00:00', amount: 5);

        $this->artisan('reports:rebuild-daily-summaries')
            ->expectsOutputToContain('Rebuilt orders from 2025-12-31')
            ->assertSuccessful();

        $this->assertFalse($this->isDaySummarised(day: '1990-01-01'));
    }

    #[Test]
    public function the_last_four_hundred_days_are_reconciled_every_night(): void
    {
        $reconcile = collect($this->app->make(Schedule::class)->events())
            ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'reports:rebuild-daily-summaries'));

        $this->assertNotNull($reconcile, 'The daily summaries must be reconciled on a schedule.');
        $this->assertStringContainsString('--days=400', (string) $reconcile->command);
        $this->assertSame('20 3 * * *', $reconcile->expression);
        $this->assertTrue($reconcile->withoutOverlapping);
        $this->assertTrue($reconcile->onOneServer);
    }

    private function failingOrderSummaries(): OrderDailySummaryService
    {
        return new class(new OrderDailySummary) extends OrderDailySummaryService
        {
            public function refreshDays(array $days): int
            {
                throw new RuntimeException('The order summaries cannot be written.');
            }
        };
    }

    private function failingTransactionSummaries(): OrderTransactionDailySummaryService
    {
        return new class(new OrderTransactionDailySummary) extends OrderTransactionDailySummaryService
        {
            public function refreshDays(array $days): int
            {
                throw new RuntimeException('The transaction summaries cannot be written.');
            }
        };
    }

    private function isDaySummarised(string $day): bool
    {
        return OrderDailySummary::query()->where(['business_module' => '', 'seller_is' => ''])->where('summary_date', $day)->exists();
    }

    private function removeOrdersAndTransactionsBefore(string $day): void
    {
        DB::table('order_transactions')->where('created_at', '<', $day)->delete();
        DB::table('orders')->where('created_at', '<', $day)->delete();
    }

    private function seedSales(): void
    {
        $this->orderIds = [
            'admin_last_year' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2025-12-31 23:00:00', amount: 999),
            'admin_jan' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-01-10 10:00:00', amount: 100.25),
            'admin_feb' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-02-03 11:00:00', amount: 50),
            'admin_unpaid_feb' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-02-03 12:00:00', amount: 999, paymentStatus: OrderService::PAYMENT_STATUS_UNPAID),
            'admin_mar_3' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-03-03 09:00:00', amount: 70, paymentStatus: OrderService::PAYMENT_STATUS_UNPAID, editDueAmount: 12),
            'admin_mar_10' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-03-10 09:00:00', amount: 30),
            'admin_jun_2' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-06-02 09:00:00', amount: 40),
            'admin_jun_9' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-06-09 23:59:59', amount: 60),
            'admin_jun_14' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-06-14 00:00:00', amount: 15),
            'admin_today' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-06-15 08:00:00', amount: 25),
            'vendor_a_jan' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-01-10 15:00:00', amount: 200),
            'vendor_a_jun_2' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-06-02 15:00:00', amount: 80, orderStatus: OrderService::STATUS_PENDING),
            'vendor_b_jun_9' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_B, createdAt: '2026-06-09 15:00:00', amount: 120),
            'wholesale_admin' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-04-05 10:00:00', amount: 300, businessModule: 'wholesale'),
            'wholesale_vendor_a_delivered' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-05-06 10:00:00', amount: 400, businessModule: 'wholesale'),
            'wholesale_vendor_a_pending' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-05-06 11:00:00', amount: 50, businessModule: 'wholesale', orderStatus: OrderService::STATUS_PENDING),
            'wholesale_vendor_a_today' => $this->insertOrder(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-06-15 07:00:00', amount: 70, businessModule: 'wholesale'),
        ];

        $this->transactionIds = [
            'admin_jan' => $this->insertTransaction(orderId: $this->orderIds['admin_jan'], sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: self::ADMIN_ID, createdAt: '2026-01-11 10:00:00', sellerAmount: 100.25, commission: 0),
            'vendor_a_jan' => $this->insertTransaction(orderId: $this->orderIds['vendor_a_jan'], sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-01-12 10:00:00', sellerAmount: 180, commission: 20),
            'vendor_a_jun_2_hold' => $this->insertTransaction(orderId: $this->orderIds['vendor_a_jun_2'], sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-06-02 15:00:00', sellerAmount: 72, commission: 8, status: OrderTransactionService::STATUS_HOLD),
            'vendor_b_jun_9' => $this->insertTransaction(orderId: $this->orderIds['vendor_b_jun_9'], sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_B, createdAt: '2026-06-10 10:00:00', sellerAmount: 100, commission: 20),
            'unlinked' => $this->insertTransaction(orderId: 0, sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-03-01 10:00:00', sellerAmount: 10, commission: 1),
            'wholesale_vendor_a' => $this->insertTransaction(orderId: $this->orderIds['wholesale_vendor_a_delivered'], sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-05-07 10:00:00', sellerAmount: 360, commission: 40),
            'wholesale_vendor_a_today' => $this->insertTransaction(orderId: $this->orderIds['wholesale_vendor_a_today'], sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::VENDOR_A, createdAt: '2026-06-15 09:00:00', sellerAmount: 63, commission: 7),
        ];
    }

    private function insertOrder(string $sellerIs, int $sellerId, string $createdAt, float $amount, string $paymentStatus = OrderService::PAYMENT_STATUS_PAID, string $orderStatus = OrderService::STATUS_DELIVERED, string $businessModule = 'retail', float $editDueAmount = 0): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'order_type' => 'default_type',
            'business_module' => $businessModule,
            'order_amount' => $amount,
            'edit_due_amount' => $editDueAmount,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function insertTransaction(int $orderId, string $sellerIs, int $sellerId, string $createdAt, float $sellerAmount, float $commission, string $status = OrderTransactionService::STATUS_DISBURSE): int
    {
        return DB::table('order_transactions')->insertGetId([
            'order_id' => $orderId, 'seller_id' => $sellerId, 'seller_is' => $sellerIs, 'status' => $status,
            'order_amount' => $sellerAmount + $commission, 'seller_amount' => $sellerAmount, 'admin_commission' => $commission,
            'received_by' => 'admin', 'delivered_by' => 'admin', 'delivery_charge' => 0, 'tax' => 0, 'customer_id' => 1, 'shop_id' => 0,
            'payment_method' => 'cash_on_delivery', 'transaction_id' => Str::uuid()->toString(), 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    private function assertSummariesMatchSource(): void
    {
        $until = Carbon::today()->format('Y-m-d');
        $expectedOrders = DB::table('orders')
            ->where('created_at', '<', $until)
            ->get()
            ->groupBy(fn (object $order): string => implode('|', [substr($order->created_at, 0, 10), $order->business_module, $order->seller_is ?? '', (int) $order->seller_id, $order->order_status, $order->payment_status]))
            ->map(fn ($orders): array => [$orders->count(), round($orders->sum(fn (object $order): float => (float) $order->order_amount), 6)])
            ->sortKeys()
            ->all();
        $storedOrders = OrderDailySummary::query()
            ->where('seller_is', '!=', '')
            ->get()
            ->mapWithKeys(fn (OrderDailySummary $row): array => [implode('|', [$row->summary_date->format('Y-m-d'), $row->business_module, $row->seller_is, $row->seller_id, $row->order_status, $row->payment_status]) => [$row->order_count, round($row->order_amount, 6)]])
            ->sortKeys()
            ->all();

        $this->assertEquals($expectedOrders, $storedOrders);

        $expectedTransactions = DB::table('order_transactions')
            ->leftJoin('orders', 'orders.id', '=', 'order_transactions.order_id')
            ->where('order_transactions.created_at', '<', $until)
            ->get(['order_transactions.*', 'orders.business_module'])
            ->groupBy(fn (object $transaction): string => implode('|', [substr($transaction->created_at, 0, 10), $transaction->business_module ?? 'none', $transaction->seller_is ?? '', (int) $transaction->seller_id, $transaction->status ?? '']))
            ->map(fn ($transactions): array => [$transactions->count(), round($transactions->sum(fn (object $transaction): float => (float) $transaction->seller_amount), 6), round($transactions->sum(fn (object $transaction): float => (float) $transaction->admin_commission), 6)])
            ->sortKeys()
            ->all();
        $storedTransactions = OrderTransactionDailySummary::query()
            ->where('seller_is', '!=', '')
            ->get()
            ->mapWithKeys(fn (OrderTransactionDailySummary $row): array => [implode('|', [$row->summary_date->format('Y-m-d'), $row->business_module ?? 'none', $row->seller_is, $row->seller_id, $row->status]) => [$row->transaction_count, round($row->seller_amount, 6), round($row->admin_commission, 6)]])
            ->sortKeys()
            ->all();

        $this->assertEquals($expectedTransactions, $storedTransactions);
    }

    private function assertChartsMatchSource(): void
    {
        $dashboard = app(DashboardService::class);
        $charts = app(DashboardChartService::class);
        $transactionSummaries = app(OrderTransactionDailySummaryService::class);

        foreach (self::STATISTICS_TYPES as $statisticsType) {
            ['from' => $from, 'until' => $until, 'range' => $range, 'type' => $type] = $dashboard->getDateTypeData(dateType: $statisticsType);
            $period = [$from, $until, $type];

            foreach ([[OrderService::SELLER_IS_ADMIN, null], [OrderService::SELLER_IS_SELLER, null], [OrderService::SELLER_IS_SELLER, self::VENDOR_A]] as [$sellerIs, $sellerId]) {
                $orderFilters = ['seller_is' => $sellerIs, 'payment_status' => OrderService::PAYMENT_STATUS_PAID] + ($sellerId ? ['seller_id' => $sellerId] : []);
                $transactionFilters = ['seller_is' => $sellerIs, 'status' => OrderTransactionService::STATUS_DISBURSE] + ($sellerId ? ['seller_id' => $sellerId] : []);

                $this->assertEquals(
                    $this->expectedOrderChart(range: $range, sums: $this->sourceSums('orders', 'order_amount', $orderFilters, ...$period)),
                    $charts->getOrderStatisticsData(from: $from, until: $until, range: $range, type: $type, sellerIs: $sellerIs, sellerId: $sellerId),
                    "Retail order chart {$statisticsType} {$sellerIs} {$sellerId}",
                );
                $this->assertEquals(
                    $this->expectedAmountChart(range: $range, sums: $this->sourceSums('order_transactions', 'seller_amount', $transactionFilters, ...$period)),
                    $charts->getEarning(from: $from, until: $until, range: $range, type: $type, sellerIs: $sellerIs, sellerId: $sellerId),
                    "Retail earning chart {$statisticsType} {$sellerIs} {$sellerId}",
                );
            }

            foreach ([null, self::VENDOR_A] as $sellerId) {
                $commissionFilters = ['seller_is' => OrderService::SELLER_IS_SELLER, 'status' => OrderTransactionService::STATUS_DISBURSE] + ($sellerId ? ['seller_id' => $sellerId] : []);

                $this->assertEquals(
                    $this->expectedAmountChart(range: $range, sums: $this->sourceSums('order_transactions', 'admin_commission', $commissionFilters, ...$period)),
                    $charts->getAdminCommission(from: $from, until: $until, range: $range, type: $type, sellerId: $sellerId),
                    "Retail commission chart {$statisticsType} {$sellerId}",
                );
            }

            foreach ([OrderTransactionService::AMOUNT_COLUMN_SELLER_AMOUNT, OrderTransactionService::AMOUNT_COLUMN_ADMIN_COMMISSION] as $amountColumn) {
                $sums = $this->sourceSums('order_transactions', $amountColumn, ['seller_is' => OrderService::SELLER_IS_SELLER, 'seller_id' => self::VENDOR_A, 'status' => OrderTransactionService::STATUS_DISBURSE], ...$period);
                $expected = array_map(fn (int|string $value): float => (float) ($sums[$value] ?? 0), $range);

                $this->assertEqualsWithDelta($expected, array_map(floatval(...), $transactionSummaries->getSellerDisbursedStatistics(sellerId: self::VENDOR_A, amountColumn: $amountColumn, statisticsType: $statisticsType)), 0.000001, "Vendor app {$statisticsType} {$amountColumn}");
            }

            $this->assertWholesaleChartsMatchSource(from: $from, until: $until, range: $range, type: $type);
        }

        ['from' => $yearFrom, 'until' => $yearUntil, 'range' => $months] = $dashboard->getDateTypeData(dateType: OrderTransactionService::STATISTICS_YEAR);
        $monthlySums = $this->sourceSums('order_transactions', 'seller_amount', ['seller_is' => OrderService::SELLER_IS_SELLER, 'seller_id' => self::VENDOR_A, 'status' => OrderTransactionService::STATUS_DISBURSE], $yearFrom, $yearUntil, 'month');

        $this->assertEqualsWithDelta(
            array_map(fn (int $month): float => (float) ($monthlySums[$month] ?? 0), $months),
            array_map(floatval(...), $transactionSummaries->getSellerMonthlyDisbursedTotals(sellerId: self::VENDOR_A, amountColumn: OrderTransactionService::AMOUNT_COLUMN_SELLER_AMOUNT)),
            0.000001,
        );
    }

    private function assertWholesaleChartsMatchSource(string $from, string $until, array $range, string $type): void
    {
        if (! class_exists(WholesaleDashboardChartService::class)) {
            return;
        }

        $wholesaleCharts = app(WholesaleDashboardChartService::class);
        $period = [$from, $until, $type];

        foreach ([[OrderService::SELLER_IS_ADMIN, null, null], [OrderService::SELLER_IS_SELLER, null, null], [OrderService::SELLER_IS_SELLER, self::VENDOR_A, null], [OrderService::SELLER_IS_SELLER, self::VENDOR_A, OrderService::STATUS_DELIVERED]] as [$sellerIs, $sellerId, $orderStatus]) {
            $orderFilters = ['business_module' => 'wholesale', 'seller_is' => $sellerIs, 'payment_status' => OrderService::PAYMENT_STATUS_PAID] + ($sellerId ? ['seller_id' => $sellerId] : []) + ($orderStatus ? ['order_status' => $orderStatus] : []);

            $this->assertEquals(
                $this->expectedAmountChart(range: $range, sums: $this->sourceSums('orders', 'order_amount', $orderFilters, ...$period)),
                $wholesaleCharts->getOrderStatistics(from: $from, until: $until, range: $range, type: $type, sellerIs: $sellerIs, sellerId: $sellerId, orderStatus: $orderStatus),
                "Wholesale order chart {$type} {$sellerIs} {$sellerId} {$orderStatus}",
            );
        }

        foreach ([[OrderService::SELLER_IS_ADMIN, null], [OrderService::SELLER_IS_SELLER, null], [OrderService::SELLER_IS_SELLER, self::VENDOR_A]] as [$sellerIs, $sellerId]) {
            $transactionFilters = ['seller_is' => $sellerIs, 'status' => OrderTransactionService::STATUS_DISBURSE] + ($sellerId ? ['seller_id' => $sellerId] : []);

            $this->assertEquals(
                $this->expectedAmountChart(range: $range, sums: $this->sourceSums('order_transactions', 'seller_amount', $transactionFilters, ...$period, businessModule: 'wholesale')),
                $wholesaleCharts->getEarning(from: $from, until: $until, range: $range, type: $type, sellerIs: $sellerIs, sellerId: $sellerId),
                "Wholesale earning chart {$type} {$sellerIs} {$sellerId}",
            );
        }

        $this->assertEquals(
            $this->expectedAmountChart(range: $range, sums: $this->sourceSums('order_transactions', 'admin_commission', ['seller_is' => OrderService::SELLER_IS_SELLER, 'status' => OrderTransactionService::STATUS_DISBURSE], ...$period, businessModule: 'wholesale')),
            $wholesaleCharts->getCommission(from: $from, until: $until, range: $range, type: $type),
            "Wholesale commission chart {$type}",
        );
    }

    private function sourceSums(string $table, string $amountColumn, array $filters, string $from, string $until, string $bucket, ?string $businessModule = null): array
    {
        $rows = DB::table($table)
            ->where($filters)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->when($businessModule !== null, fn ($query) => $query->whereIn('order_id', DB::table('orders')->select('id')->where('business_module', $businessModule)))
            ->get(['created_at', $amountColumn]);
        $sums = [];

        foreach ($rows as $row) {
            $createdAt = Carbon::parse($row->created_at);
            $key = match ($bucket) {
                'month' => $createdAt->month,
                'day' => $createdAt->day,
                default => $createdAt->englishDayOfWeek,
            };
            $sums[$key] = ($sums[$key] ?? 0) + (float) $row->{$amountColumn};
        }

        return $sums;
    }

    private function expectedOrderChart(array $range, array $sums): array
    {
        $chart = [];

        foreach ($range as $value) {
            $chart[$value] = array_key_exists($value, $sums) ? usdToDefaultCurrency(amount: $sums[$value]) : 0;
        }

        return $chart;
    }

    private function expectedAmountChart(array $range, array $sums): array
    {
        $chart = [];

        foreach ($range as $value) {
            $chart[$value] = usdToDefaultCurrency(amount: $sums[$value] ?? 0);
        }

        return $chart;
    }
}
