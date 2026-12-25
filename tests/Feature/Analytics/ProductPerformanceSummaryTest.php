<?php

namespace Tests\Feature\Analytics;

use App\Enums\CacheGroup;
use App\Models\Order;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

use function Illuminate\Support\defer;

class ProductPerformanceSummaryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR_ID = 9100077;

    private const IN_HOUSE_FIRST = 9100001;

    private const IN_HOUSE_SECOND = 9100002;

    private const VENDOR_FIRST = 9100003;

    private const VENDOR_SECOND = 9100004;

    private Carbon $from;

    private Carbon $to;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->from = Carbon::parse('2001-01-01 00:00:00');
        $this->to = Carbon::parse('2001-01-31 23:59:59');
        Cache::flush();

        $inHouseOrder = $this->order(sellerIs: 'admin', sellerId: 1, commission: 0, status: 'delivered');
        $this->line(orderId: $inHouseOrder, productId: self::IN_HOUSE_FIRST, qty: 2, price: 10, purchasePrice: 4);
        $this->line(orderId: $inHouseOrder, productId: self::IN_HOUSE_SECOND, qty: 1, price: 30, purchasePrice: 0);

        $vendorOrder = $this->order(sellerIs: 'seller', sellerId: self::VENDOR_ID, commission: 10, status: 'confirmed');
        $this->line(orderId: $vendorOrder, productId: self::VENDOR_FIRST, qty: 3, price: 10, purchasePrice: 0);
        $this->line(orderId: $vendorOrder, productId: self::VENDOR_SECOND, qty: 1, price: 20, purchasePrice: 0);

        $canceledOrder = $this->order(sellerIs: 'seller', sellerId: self::VENDOR_ID, commission: 10, status: 'canceled');
        $this->line(orderId: $canceledOrder, productId: self::VENDOR_SECOND, qty: 90, price: 99, purchasePrice: 0);
    }

    public function test_summary_totals_add_up_every_product_of_the_period(): void
    {
        $totals = $this->summary()['totals'];

        $this->assertEqualsWithDelta(100.0, $totals['sales'], 0.0001);
        $this->assertSame(4, $totals['orders']);
        $this->assertSame(2, $this->distinctOrders());
        $this->assertEqualsWithDelta(60.0, $totals['revenue'], 0.0001);
        $this->assertEqualsWithDelta(50.0, $totals['inhouse_sales'], 0.0001);
        $this->assertSame(2, $totals['inhouse_orders']);
        $this->assertEqualsWithDelta(8.0, $totals['inhouse_cost'], 0.0001);
        $this->assertEqualsWithDelta(20.0, $totals['inhouse_priced_sales'], 0.0001);
        $this->assertSame(1, $totals['inhouse_unpriced_products']);
    }

    public function test_each_ranking_orders_by_its_figure_then_product_id(): void
    {
        $top = $this->summary()['top'];

        $this->assertSame([self::IN_HOUSE_SECOND, self::VENDOR_FIRST, self::IN_HOUSE_FIRST, self::VENDOR_SECOND], array_keys($top['sales']));
        $this->assertSame([self::VENDOR_FIRST, self::IN_HOUSE_FIRST, self::IN_HOUSE_SECOND, self::VENDOR_SECOND], array_keys($top['quantity']));
        $this->assertSame([self::IN_HOUSE_SECOND, self::IN_HOUSE_FIRST, self::VENDOR_FIRST, self::VENDOR_SECOND], array_keys($top['revenue']));
        $this->assertSame([self::IN_HOUSE_SECOND, self::IN_HOUSE_FIRST], array_keys($top[OrderDetailAnalyticsService::TOP_INHOUSE]));
        $this->assertSame([self::VENDOR_FIRST, self::VENDOR_SECOND], array_keys($top[OrderDetailAnalyticsService::TOP_VENDOR]));
    }

    public function test_ranked_rows_carry_the_same_figures_as_the_per_product_performance(): void
    {
        $performance = app(OrderProductDailySummaryAnalyticsService::class)->getProductPerformance(from: $this->from, to: $this->to);
        $ranked = $this->summary()['top']['sales'];

        foreach ($ranked as $productId => $row) {
            $this->assertSame($performance[$productId], $row);
        }
    }

    public function test_the_limit_trims_every_list_and_a_vendor_scope_keeps_its_own_lines(): void
    {
        $top = $this->summary(limit: 1)['top'];
        $this->assertSame([self::IN_HOUSE_SECOND], array_keys($top['sales']));
        $this->assertSame([self::VENDOR_FIRST], array_keys($top[OrderDetailAnalyticsService::TOP_VENDOR]));

        $vendor = $this->summary(sellerId: self::VENDOR_ID);
        $this->assertEqualsWithDelta(50.0, $vendor['totals']['sales'], 0.0001);
        $this->assertSame([], $vendor['top'][OrderDetailAnalyticsService::TOP_INHOUSE]);
    }

    public function test_a_summary_cached_under_an_earlier_key_is_never_served(): void
    {
        $legacyTotals = ['sales' => 1.0, 'orders' => 1, 'revenue' => 1.0, 'inhouse_sales' => 0.0, 'inhouse_orders' => 0, 'inhouse_cost' => 0.0];

        foreach (['analytics.product-performance-summary', 'analytics.product-performance-summary-with-distinct-orders', 'analytics.product-performance-summary-from-daily-summaries'] as $legacyKey) {
            AppCache::rememberStale(
                group: CacheGroup::REPORTS,
                key: $legacyKey,
                build: fn (): array => ['totals' => $legacyTotals + ['distinct_orders' => 1], 'top' => []],
                params: ['from' => $this->from->format('Y-m-d H:i:s'), 'to' => $this->to->format('Y-m-d H:i:s'), 'business_module' => null, 'seller_id' => null, 'limit' => 8],
            );
        }

        $this->assertEqualsWithDelta(100.0, $this->summary()['totals']['sales'], 0.0001);
        $this->assertArrayNotHasKey('distinct_orders', $this->summary()['totals']);
    }

    public function test_a_repeated_summary_is_served_from_the_reports_cache(): void
    {
        $first = $this->summary();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $second = $this->summary();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($first, $second);
        $this->assertSame(0, $queries);
    }

    public function test_delivering_an_order_shows_the_last_summary_then_the_delivery_once_it_rebuilds_after_the_response(): void
    {
        $cached = $this->summary();
        $orderId = (int) DB::table('orders')->where('seller_id', self::VENDOR_ID)->where('order_status', 'canceled')->value('id');

        Order::query()->findOrFail($orderId)->update(['order_status' => 'delivered']);

        $this->assertSame($cached, $this->summary(), 'The first read after a delivery shows the last figures while they rebuild.');
        $this->assertCount(1, defer());

        defer()->invoke();
        $refreshed = $this->summary();

        $this->assertNotSame($cached, $refreshed, 'The read after the rebuild must show the delivery.');
        $this->assertSame(3, $this->distinctOrders());
        $this->assertSame(97, array_sum(array_column($refreshed['top']['quantity'], 'quantity')));
    }

    private function summary(int $limit = 8, ?int $sellerId = null): array
    {
        return app(OrderProductDailySummaryAnalyticsService::class)->getProductPerformanceSummary(from: $this->from, to: $this->to, limit: $limit, sellerId: $sellerId);
    }

    private function distinctOrders(): int
    {
        return app(OrderDailySummaryAnalyticsService::class)->countOrdersWithSoldLines(from: $this->from, to: $this->to);
    }

    private function order(string $sellerIs, int $sellerId, float $commission, string $status): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'order_status' => $status,
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => 'retail',
            'order_amount' => 100,
            'admin_commission' => $commission,
            'created_at' => '2001-01-15 10:00:00',
            'updated_at' => '2001-01-15 10:00:00',
        ]);
    }

    private function line(int $orderId, int $productId, int $qty, float $price, float $purchasePrice): void
    {
        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => $productId,
            'seller_id' => self::VENDOR_ID,
            'product_details' => json_encode(['id' => $productId, 'name' => 'Summary product '.$productId, 'purchase_price' => $purchasePrice]),
            'qty' => $qty,
            'price' => $price,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => 'delivered',
            'payment_status' => 'paid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 0,
            'refund_request' => 0,
            'created_at' => '2001-01-15 10:00:00',
            'updated_at' => '2001-01-15 10:00:00',
        ]);
    }
}
