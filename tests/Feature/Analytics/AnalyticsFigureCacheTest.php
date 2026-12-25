<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Events\AnalyticsParticipantSalesRequestedEvent;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderDiscountDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\SalesOverviewBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AnalyticsFigureCacheTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR_ID = 9100177;

    private const FIRST_PRODUCT = 9100101;

    private const SECOND_PRODUCT = 9100102;

    private const THIRD_PRODUCT = 9100103;

    private const PLACEHOLDER_LIMIT = 65535;

    private Carbon $from;

    private Carbon $to;

    private int $firstOrderId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->from = Carbon::parse('2001-01-01 00:00:00');
        $this->to = Carbon::parse('2001-01-31 23:59:59');
        Cache::flush();

        $this->firstOrderId = $this->order(sellerIs: 'seller', status: 'delivered', createdAt: '2001-01-10 10:00:00');
        $this->line(orderId: $this->firstOrderId, productId: self::FIRST_PRODUCT, qty: 2, price: 50, discount: 10, discountType: 'percent', name: 'Cached figure first');
        $this->line(orderId: $this->firstOrderId, productId: self::SECOND_PRODUCT, qty: 1, price: 40, discount: 5, discountType: 'flat', name: 'Cached figure second');

        $secondOrderId = $this->order(sellerIs: 'admin', status: 'confirmed', createdAt: '2001-01-12 09:00:00');
        $this->line(orderId: $secondOrderId, productId: self::FIRST_PRODUCT, qty: 1, price: 50, discount: 20, discountType: 'percent', name: 'Cached figure first renamed');
        $this->line(orderId: $secondOrderId, productId: self::THIRD_PRODUCT, qty: 4, price: 10, discount: 0, discountType: 'flat', name: 'Cached figure third');
    }

    public function test_a_repeated_period_figure_is_served_from_the_reports_cache(): void
    {
        $service = app(OrderDailySummaryAnalyticsService::class);
        $first = $service->getSalesSummary(from: $this->from, to: $this->to);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $second = $service->getSalesSummary(from: $this->from, to: $this->to);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($first, $second);
        $this->assertSame(0, $queries);
        $this->assertSame(2, $first['total_orders']);
    }

    public function test_an_order_write_refreshes_a_cached_period_figure_on_the_next_read(): void
    {
        $service = app(OrderDailySummaryAnalyticsService::class);
        $discountService = app(OrderDiscountDailySummaryAnalyticsService::class);
        $cachedSales = $service->getSalesSummary(from: $this->from, to: $this->to);
        $cachedDiscounts = $discountService->getProductDiscountByType(from: $this->from, to: $this->to);

        Order::query()->findOrFail($this->firstOrderId)->update(['order_status' => 'canceled']);

        $this->assertSame($cachedSales['total_orders'] - 1, $service->getSalesSummary(from: $this->from, to: $this->to)['total_orders']);
        $this->assertNotSame($cachedDiscounts, $discountService->getProductDiscountByType(from: $this->from, to: $this->to));
    }

    public function test_an_order_line_write_refreshes_the_cached_discount_list(): void
    {
        $service = app(OrderDetailAnalyticsService::class);
        $before = $service->getDiscountedProductList(from: $this->from, to: $this->to, businessModule: null, searchValue: null, dataLimit: 10, page: 1)->items();

        OrderDetail::query()->where('order_id', $this->firstOrderId)->where('product_id', self::SECOND_PRODUCT)->firstOrFail()->update(['discount' => 15]);

        $after = $service->getDiscountedProductList(from: $this->from, to: $this->to, businessModule: null, searchValue: null, dataLimit: 10, page: 1)->items();

        $this->assertEqualsWithDelta(5.0, (float) collect($before)->firstWhere('product_id', self::SECOND_PRODUCT)->discount, 0.0001);
        $this->assertEqualsWithDelta(15.0, (float) collect($after)->firstWhere('product_id', self::SECOND_PRODUCT)->discount, 0.0001);
    }

    public function test_the_discounted_product_list_equals_the_single_grouped_query_it_replaced(): void
    {
        foreach ([null, 'renamed', 'second'] as $searchValue) {
            $page = app(OrderDetailAnalyticsService::class)->getDiscountedProductList(from: $this->from, to: $this->to, businessModule: null, searchValue: $searchValue, dataLimit: 10, page: 1);

            $this->assertSame($this->referenceDiscountedProducts(searchValue: $searchValue), array_map(fn (object $row): array => (array) $row, $page->items()));
            $this->assertSame(count($page->items()), $page->total());
        }
    }

    public function test_the_discounted_product_list_pages_like_the_single_query(): void
    {
        $reference = $this->referenceDiscountedProducts(searchValue: null);
        $service = app(OrderDetailAnalyticsService::class);
        $first = $service->getDiscountedProductList(from: $this->from, to: $this->to, businessModule: null, searchValue: null, dataLimit: 1, page: 1);
        $second = $service->getDiscountedProductList(from: $this->from, to: $this->to, businessModule: null, searchValue: null, dataLimit: 1, page: 2);

        $this->assertSame(2, $first->total());
        $this->assertSame([$reference[0]], array_map(fn (object $row): array => (array) $row, $first->items()));
        $this->assertSame([$reference[1]], array_map(fn (object $row): array => (array) $row, $second->items()));
        $this->assertSame(2, $second->currentPage());
    }

    public function test_the_sales_overview_product_figures_equal_the_per_product_totals(): void
    {
        $figures = app(SalesOverviewBuilder::class)->getProductFigures(from: $this->from, to: $this->to, businessModule: null, sellerIs: null, ranking: AnalyticsPeriod::RANK_BY_SALES, topLimit: 2, groupLimit: 6, needsGroups: true);
        $byQuantity = app(SalesOverviewBuilder::class)->getProductFigures(from: $this->from, to: $this->to, businessModule: null, sellerIs: null, ranking: AnalyticsPeriod::RANK_BY_QUANTITY, topLimit: 2, groupLimit: 6, needsGroups: true);
        $totals = app(OrderProductDailySummaryAnalyticsService::class)->getProductSalesTotals(from: $this->from, to: $this->to);

        $this->assertEqualsWithDelta(array_sum(array_column($totals, 'sales')), $figures['product_sales'], 0.0001);
        $this->assertSame([self::FIRST_PRODUCT, self::THIRD_PRODUCT], array_keys($figures['top']));
        $this->assertSame([self::THIRD_PRODUCT, self::FIRST_PRODUCT], array_keys($byQuantity['top']));
        $this->assertSame($totals[self::FIRST_PRODUCT], $figures['top'][self::FIRST_PRODUCT]);
        $this->assertEqualsWithDelta($figures['product_sales'], $figures[SalesOverviewBuilder::GROUP_CATEGORY]['total'], 0.0001);
        $this->assertSame([SalesOverviewBuilder::NO_GROUP], array_keys($figures[SalesOverviewBuilder::GROUP_BRAND]['top']));
        $this->assertSame(2, $figures[SalesOverviewBuilder::GROUP_BRAND]['top'][SalesOverviewBuilder::NO_GROUP]['orders']);
    }

    public function test_counting_active_customers_accepts_more_participants_than_mysql_placeholders(): void
    {
        $withoutBidders = app(OrderAnalyticsService::class)->countActiveParticipants(from: $this->from, to: $this->to)['customers'];
        Cache::flush();
        $bidderIds = range(800000001, 800000000 + self::PLACEHOLDER_LIMIT + 10);
        Event::listen(AnalyticsParticipantSalesRequestedEvent::class, function (AnalyticsParticipantSalesRequestedEvent $event) use ($bidderIds): void {
            $event->bidderIds = $bidderIds;
        });

        $active = app(OrderAnalyticsService::class)->countActiveParticipants(from: $this->from, to: $this->to);

        $this->assertSame($withoutBidders + count($bidderIds), $active['customers']);
    }

    public function test_catalog_attributes_skip_the_review_eager_load(): void
    {
        $productId = (int) $this->requireFixture(fixture: DB::table('products')->orderBy('id')->value('id'), description: 'product');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $attributes = app(ProductAnalyticsService::class)->getCatalogAttributes(productIds: [$productId]);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([], array_values(array_filter($queries, fn (string $query): bool => str_contains($query, '`reviews`'))));
        $this->assertSame([$productId], array_keys($attributes));
    }

    private function referenceDiscountedProducts(?string $searchValue): array
    {
        $name = "JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.name'))";
        $kind = "COALESCE(order_details.promotion_discount_type, JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.discount_type')))";

        return DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->whereBetween('orders.created_at', [$this->from, $this->to])
            ->whereIn('orders.order_status', OrderAnalyticsService::salesStatuses())
            ->whereNotIn('order_details.refund_request', [2, 4])
            ->where('order_details.discount', '>', 0)
            ->when($searchValue, fn ($query) => $query->whereRaw("{$name} LIKE ?", ["%{$searchValue}%"]))
            ->selectRaw("order_details.product_id, MAX({$name}) AS product_name, MAX(CASE WHEN {$kind} = 'percent' THEN 'percent' ELSE 'flat' END) AS discount_kind")
            ->selectRaw('COUNT(DISTINCT order_details.order_id) AS orders, COALESCE(SUM(order_details.qty), 0) AS units, COALESCE(SUM(order_details.discount), 0) AS discount, COALESCE(SUM(order_details.price * order_details.qty - order_details.discount), 0) AS sales')
            ->groupBy('order_details.product_id')
            ->orderByDesc('discount')
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    private function order(string $sellerIs, string $status, string $createdAt): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => $sellerIs === 'admin' ? 1 : self::VENDOR_ID,
            'seller_is' => $sellerIs,
            'order_status' => $status,
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => 'retail',
            'order_amount' => 100,
            'admin_commission' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function line(int $orderId, int $productId, int $qty, float $price, float $discount, string $discountType, string $name): void
    {
        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => $productId,
            'seller_id' => self::VENDOR_ID,
            'product_details' => json_encode(['id' => $productId, 'name' => $name, 'discount_type' => $discountType, 'purchase_price' => 0]),
            'qty' => $qty,
            'price' => $price,
            'tax' => 0,
            'discount' => $discount,
            'tax_model' => 'exclude',
            'delivery_status' => 'delivered',
            'payment_status' => 'paid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 0,
            'refund_request' => 0,
            'created_at' => '2001-01-10 10:00:00',
            'updated_at' => '2001-01-10 10:00:00',
        ]);
    }
}
