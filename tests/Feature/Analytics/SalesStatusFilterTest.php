<?php

namespace Tests\Feature\Analytics;

use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\OrderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SalesStatusFilterTest extends TestCase
{
    use DatabaseTransactions;

    private const SELLER_ID = 9300011;

    private const PRODUCT_ID = 9300021;

    private Carbon $from;

    private Carbon $to;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->from = Carbon::parse('2001-02-01 00:00:00');
        $this->to = Carbon::parse('2001-02-28 23:59:59');

        foreach (OrderService::ORDER_STATUSES as $status) {
            foreach (['2001-01-31 23:59:59', '2001-02-01 00:00:00', '2001-02-28 23:59:59', '2001-03-01 00:00:00'] as $createdAt) {
                $this->orderWithLine(status: $status, createdAt: $createdAt);
            }
        }
    }

    #[Test]
    public function the_sales_statuses_are_every_known_status_except_the_excluded_ones(): void
    {
        $salesStatuses = OrderAnalyticsService::salesStatuses();

        $this->assertSame([], array_intersect($salesStatuses, OrderAnalyticsService::SALES_EXCLUDED_STATUSES));
        $this->assertEqualsCanonicalizing(OrderService::ORDER_STATUSES, [...$salesStatuses, ...OrderAnalyticsService::SALES_EXCLUDED_STATUSES]);
    }

    #[Test]
    public function period_sales_count_the_same_boundary_orders_as_excluding_the_closed_statuses(): void
    {
        $expectedOrders = DB::table('orders')
            ->where('seller_id', self::SELLER_ID)
            ->whereBetween('created_at', [$this->from, $this->to])
            ->whereNotIn('order_status', OrderAnalyticsService::SALES_EXCLUDED_STATUSES)
            ->count();

        $sales = app(OrderDailySummaryAnalyticsService::class)->getSalesSummary(from: $this->from, to: $this->to, sellerId: self::SELLER_ID);
        $summary = app(OrderProductDailySummaryAnalyticsService::class)->getProductPerformanceSummary(from: $this->from, to: $this->to, limit: 5, sellerId: self::SELLER_ID);

        $this->assertSame(10, $expectedOrders);
        $this->assertSame($expectedOrders, $sales['total_orders']);
        $this->assertSame($expectedOrders, app(OrderDailySummaryAnalyticsService::class)->countOrdersWithSoldLines(from: $this->from, to: $this->to, sellerId: self::SELLER_ID));
        $this->assertSame($expectedOrders * 2, $summary['top']['quantity'][self::PRODUCT_ID]['quantity']);
    }

    #[Test]
    public function period_filters_name_the_statuses_they_keep_so_the_status_index_can_range_over_them(): void
    {
        app(OrderDailySummaryAnalyticsService::class)->refreshPeriod(fromDay: $this->from->format('Y-m-d'), untilDay: $this->to->copy()->addDay()->format('Y-m-d'));
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(OrderDailySummaryAnalyticsService::class)->getSalesSummary(from: $this->from, to: $this->to, sellerId: self::SELLER_ID);
        app(OrderDailySummaryAnalyticsService::class)->getQuantitySold(from: $this->from, to: $this->to, sellerId: self::SELLER_ID);
        app(OrderDailySummaryAnalyticsService::class)->getAcceptedRefundSummary(from: $this->from, to: $this->to, sellerId: self::SELLER_ID);

        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, '`order_status`'));
        DB::disableQueryLog();

        $this->assertCount(3, $queries);

        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/`order_status` not in/i', $query);
            $this->assertMatchesRegularExpression('/`order_status` in/i', $query);
        }
    }

    private function orderWithLine(string $status, string $createdAt): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => self::SELLER_ID,
            'seller_is' => 'seller',
            'order_status' => $status,
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => 'retail',
            'order_amount' => 20,
            'admin_commission' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => self::PRODUCT_ID,
            'seller_id' => self::SELLER_ID,
            'product_details' => json_encode(['id' => self::PRODUCT_ID, 'name' => 'Status filter product', 'purchase_price' => 0]),
            'qty' => 2,
            'price' => 10,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => $status,
            'payment_status' => 'paid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 0,
            'refund_request' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
