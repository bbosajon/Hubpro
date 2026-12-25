<?php

namespace Tests\Feature\Report;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderStatusHistoryAnalyticsService;
use App\Services\New\EarningReportService;
use App\Services\New\ProductWishlistReportService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportFigureScaleTest extends TestCase
{
    use DatabaseTransactions;

    private const SELLER_ID = 990031;

    private const DELIVERY_MAN_ID = 990032;

    private const REPORT_DAY = '2001-05-10';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_vendor_sales_total_is_served_from_cache_until_an_order_changes(): void
    {
        $orderId = $this->order(attributes: ['seller_id' => self::SELLER_ID, 'created_at' => self::REPORT_DAY.' 12:00:00', 'order_amount' => 100]);
        $period = app(EarningReportService::class)->getAdminEarningPeriod(dateType: EarningReportService::DATE_TYPE_CUSTOM, from: self::REPORT_DAY, to: self::REPORT_DAY);
        $salesTotal = fn (): float => app(OrderDailySummaryAnalyticsService::class)->getVendorSalesTotal(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL);

        $this->assertEqualsWithDelta(100.0, $salesTotal(), 0.0001);
        $this->assertSame([], $this->orderQueriesDuring(callback: $salesTotal));

        Order::query()->findOrFail($orderId)->update(['order_amount' => 150]);

        $this->assertEqualsWithDelta(150.0, $salesTotal(), 0.0001);
    }

    public function test_the_wishlist_report_sorts_by_the_maintained_count_without_counting_wishlists_per_product(): void
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $products = app(ProductWishlistReportService::class)->getProductWishlistList(dataLimit: 5, page: 1);
        $wishlistCounts = $products->getCollection()->pluck('wishlist_count')->all();
        $sortedCounts = $wishlistCounts;
        rsort($sortedCounts);

        $this->assertSame($sortedCounts, $wishlistCounts);
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from `wishlists`'))));
        $this->assertNotEmpty(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'order by `wishlist_count` desc, `id` asc')));
    }

    public function test_delivery_man_figures_follow_the_report_rules_and_are_aggregated_in_sql(): void
    {
        $onTime = $this->order(attributes: ['created_at' => '2001-05-02 10:00:00', 'expected_delivery_date' => '2001-05-03', 'deliveryman_charge' => 5]);
        $this->history(orderId: $onTime, status: 'out_for_delivery', at: '2001-05-03 08:00:00');
        $this->history(orderId: $onTime, status: 'delivered', at: '2001-05-03 09:30:00');
        $placedEarlier = $this->order(attributes: ['created_at' => '2001-04-25 10:00:00', 'expected_delivery_date' => '2001-05-01', 'deliveryman_charge' => 7]);
        $this->history(orderId: $placedEarlier, status: 'delivered', at: '2001-05-04 12:00:00');
        $this->order(attributes: ['created_at' => '2001-05-05 10:00:00', 'order_status' => 'returned']);
        $this->order(attributes: ['created_at' => '2001-05-06 10:00:00', 'deliveryman_charge' => 3]);
        $deliveredLater = $this->order(attributes: ['created_at' => '2001-05-02 11:00:00']);
        $this->history(orderId: $deliveredLater, status: 'delivered', at: '2001-06-10 12:00:00');

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });
        $figures = $this->deliveryManFigures(from: Carbon::parse('2001-05-01')->startOfDay(), to: Carbon::parse('2001-05-31')->endOfDay());

        $this->assertSame(4, $figures['assigned']);
        $this->assertSame(1, $figures['failed_returned']);
        $this->assertSame(3, $figures['delivered']);
        $this->assertSame(2, $figures['scored']);
        $this->assertSame(1, $figures['on_time']);
        $this->assertSame(['total' => 90.0, 'count' => 1], $figures['minutes']);
        $this->assertSame(3, $figures['couriers'][self::DELIVERY_MAN_ID]['delivered']);
        $this->assertEqualsWithDelta(15.0, $figures['couriers'][self::DELIVERY_MAN_ID]['revenue'], 0.0001);
        $this->assertSame(['assigned' => 2, 'delivered' => 0, 'on_time' => 0, 'scored' => 0], $figures['buckets']['2001-05-02']);
        $this->assertSame(['assigned' => 0, 'delivered' => 1, 'on_time' => 1, 'scored' => 1], $figures['buckets']['2001-05-03']);
        $this->assertSame(['assigned' => 0, 'delivered' => 1, 'on_time' => 0, 'scored' => 1], $figures['buckets']['2001-05-04']);
        $this->assertSame(['assigned' => 1, 'delivered' => 1, 'on_time' => 0, 'scored' => 0], $figures['buckets']['2001-05-06']);
        $this->assertLessThanOrEqual(4, $queryCount);
    }

    private function deliveryManFigures(Carbon $from, Carbon $to): array
    {
        $histories = app(OrderStatusHistoryAnalyticsService::class);

        return app(OrderAnalyticsService::class)->getDeliveryManFigures(
            from: $from,
            to: $to,
            interval: 'daily',
            businessModule: BusinessModule::RETAIL,
            firstDeliveredQuery: $histories->getFirstReachedStatusBetweenQuery(status: OrderAnalyticsService::STATUS_DELIVERED, from: $from, to: $to),
            dispatchedAtQuery: $histories->getFirstReachedStatusTimeQuery(status: OrderAnalyticsService::STATUS_OUT_FOR_DELIVERY, orderIdColumn: OrderAnalyticsService::QUALIFIED_ID_COLUMN),
            deliveredHistoryQuery: $histories->getReachedStatusQuery(status: OrderAnalyticsService::STATUS_DELIVERED, orderIdColumn: OrderAnalyticsService::QUALIFIED_ID_COLUMN),
        );
    }

    private function orderQueriesDuring(callable $callback): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'from `orders`')) {
                $queries[] = $query->sql;
            }
        });

        $callback();

        return $queries;
    }

    private function order(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller',
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'business_module' => BusinessModule::RETAIL, 'delivery_man_id' => self::DELIVERY_MAN_ID,
            'order_amount' => 100, 'created_at' => self::REPORT_DAY.' 12:00:00', 'updated_at' => self::REPORT_DAY.' 12:00:00',
        ]);
    }

    private function history(int $orderId, string $status, string $at): void
    {
        DB::table('order_status_histories')->insert([
            'order_id' => $orderId, 'user_id' => self::DELIVERY_MAN_ID, 'user_type' => 'delivery_man', 'status' => $status,
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }
}
