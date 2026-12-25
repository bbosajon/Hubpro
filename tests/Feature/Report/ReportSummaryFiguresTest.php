<?php

namespace Tests\Feature\Report;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Services\New\Analytics\CustomerAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\EarningReportService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderProductDailySummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReportSummaryFiguresTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990771;

    private const FIRST_DAY = '2001-05-10';

    private const SECOND_DAY = '2001-05-11';

    private const PRODUCT_ID = 990772;

    private const OTHER_PRODUCT_ID = 990773;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $first = $this->order(day: self::FIRST_DAY, status: 'delivered', amount: 300, tax: 12, shipping: 8, discount: 5, coupon: 'SAVE5');
        $this->line(orderId: $first, productId: self::PRODUCT_ID, price: 100, qty: 1, discount: 0);
        $refundedLine = $this->line(orderId: $first, productId: self::OTHER_PRODUCT_ID, price: 200, qty: 1, discount: 4);
        $this->refundRow(orderId: $first, lineId: $refundedLine, amount: 200, status: 'pending');

        $second = $this->order(day: self::SECOND_DAY, status: 'confirmed', amount: 150, tax: 0, shipping: 0, discount: 0, coupon: null);
        $this->line(orderId: $second, productId: self::PRODUCT_ID, price: 50, qty: 3, discount: 0);

        $canceled = $this->order(day: self::SECOND_DAY, status: 'canceled', amount: 999, tax: 0, shipping: 0, discount: 0, coupon: null);
        $this->line(orderId: $canceled, productId: self::PRODUCT_ID, price: 999, qty: 1, discount: 0);
    }

    public function test_summary_backed_order_figures_equal_the_figures_counted_from_the_orders(): void
    {
        $this->refreshSummaries();
        $service = app(OrderDailySummaryAnalyticsService::class);

        $this->assertSame(['total_sales' => 450.0, 'total_orders' => 2], $service->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(['tax' => 12.0, 'shipping' => 8.0, 'discounts' => 5.0, 'refunds' => 0.0], $service->getSalesAmountParts(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $statusCounts = $service->getStatusCountsBetween(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID);
        ksort($statusCounts);
        $this->assertSame(['canceled' => 1, 'confirmed' => 1, 'delivered' => 1], $statusCounts);
        $this->assertSame([self::FIRST_DAY => ['sales' => 300.0, 'orders' => 1], self::SECOND_DAY => ['sales' => 150.0, 'orders' => 1]], $service->getSalesTrend(from: $this->periodStart(), to: $this->periodEnd(), interval: AnalyticsPeriod::INTERVAL_DAILY, sellerId: self::SELLER_ID));
        $this->assertSame(5, $service->getQuantitySold(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(3, $service->countSoldLines(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(2, $service->countOrdersWithSoldLines(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(['redeemed' => 1, 'discount' => 4.0], $service->getProductDiscountSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(['redeemed' => 1, 'discount' => 5.0], $service->getCouponRedemptionSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame($this->rawSalesTotal(), $service->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['total_sales']);
    }

    public function test_a_period_with_unsummarised_days_reads_the_same_figures_from_the_orders(): void
    {
        $service = app(OrderDailySummaryAnalyticsService::class);
        $summarised = $service->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID);

        DB::table('order_daily_summaries')->whereBetween('summary_date', [self::FIRST_DAY, self::SECOND_DAY])->delete();
        $partial = $service->getSalesSummary(from: Carbon::parse(self::FIRST_DAY.' 06:00:00'), to: $this->periodEnd(), sellerId: self::SELLER_ID);

        $this->assertSame(['total_sales' => 450.0, 'total_orders' => 2], $summarised);
        $this->assertSame(['total_sales' => 450.0, 'total_orders' => 2], $partial);
    }

    public function test_approving_a_refund_on_a_past_order_counts_it_once_in_the_summary(): void
    {
        $this->refreshSummaries();
        $service = app(OrderDailySummaryAnalyticsService::class);
        $refund = RefundRequest::query()->where('order_id', $this->orderId(day: self::FIRST_DAY))->firstOrFail();
        $line = OrderDetail::query()->findOrFail($refund->order_details_id);

        DB::transaction(function () use ($refund, $line): void {
            $line->update(['refund_request' => 2]);
            $refund->update(['status' => 'approved']);
        });

        $this->assertSame(['total_sales' => 250.0, 'total_orders' => 2], $service->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(200.0, $service->getSalesAmountParts(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['refunds']);
        $this->assertSame(196.0, $service->getAcceptedRefundLineAmount(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(4, $service->getQuantitySold(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame($this->rawSalesTotal(), 250.0);
        $this->assertArrayNotHasKey(self::OTHER_PRODUCT_ID, app(OrderProductDailySummaryAnalyticsService::class)->getProductSalesTotals(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
    }

    public function test_product_figures_from_the_summary_equal_the_order_lines(): void
    {
        $this->refreshSummaries();
        $totals = app(OrderProductDailySummaryAnalyticsService::class)->getProductSalesTotals(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID);

        $this->assertSame([
            self::PRODUCT_ID => ['product_id' => self::PRODUCT_ID, 'name' => 'Summary product', 'store_key' => (string) self::SELLER_ID, 'quantity' => 4, 'sales' => 250.0, 'orders' => 2],
            self::OTHER_PRODUCT_ID => ['product_id' => self::OTHER_PRODUCT_ID, 'name' => 'Summary product', 'store_key' => (string) self::SELLER_ID, 'quantity' => 1, 'sales' => 196.0, 'orders' => 1],
        ], $totals);
    }

    public function test_the_admin_earning_buckets_from_the_summary_equal_the_live_buckets(): void
    {
        $this->refreshSummaries();
        DB::table('orders')->where('seller_id', self::SELLER_ID)->update(['seller_is' => 'admin', 'admin_commission' => 7, 'refer_and_earn_discount' => 2]);
        $this->refreshSummaries();
        $earningService = app(EarningReportService::class);
        $period = $earningService->getAdminEarningPeriod(dateType: 'custom_date', from: self::FIRST_DAY, to: self::SECOND_DAY);
        $summaryAmounts = app(OrderDailySummaryAnalyticsService::class)->getAdminEarningAmountsByBucket(from: $period['start'], to: $period['end'], createdAtBucketExpression: $period['bucket_expression'], businessModule: BusinessModule::RETAIL);

        $live = $earningService->getAdminEarningReport(dateType: 'custom_date', from: self::FIRST_DAY, to: self::SECOND_DAY);
        $fromSummary = $earningService->getAdminEarningReport(dateType: 'custom_date', from: self::FIRST_DAY, to: self::SECOND_DAY, orderAmounts: $summaryAmounts);

        $this->assertNotSame(0.0, (float) $summaryAmounts->sum('in_house_earning'));
        $this->assertEquals($live, $fromSummary);
    }

    public function test_joined_until_counts_are_the_same_with_and_without_the_customer_list_total(): void
    {
        $service = app(CustomerAnalyticsService::class);
        $untils = [Carbon::now()->endOfDay(), Carbon::now()->subDays(30)->endOfDay(), Carbon::now()->subDays(60)->endOfDay()];
        $listTotal = $service->getList(dataLimit: 1, filters: [CustomerAnalyticsService::FILTER_EXCLUDE_WALKING_CUSTOMER => true])->total();
        $direct = array_map(fn (Carbon $until): int => $service->count(filters: [CustomerAnalyticsService::FILTER_EXCLUDE_WALKING_CUSTOMER => true, CustomerAnalyticsService::FILTER_JOINED_BETWEEN => ['1970-01-01 00:00:00', $until]]), $untils);

        $this->assertSame($direct, $service->countJoinedUntil(since: '1970-01-01 00:00:00', untils: $untils));
        $this->assertSame($direct, $service->countJoinedUntil(since: '1970-01-01 00:00:00', untils: $untils, customerCount: $listTotal));
    }

    private function refreshSummaries(): void
    {
        app(OrderDailySummaryService::class)->refreshDays(days: [self::FIRST_DAY, self::SECOND_DAY]);
        app(OrderProductDailySummaryService::class)->refreshDays(days: [self::FIRST_DAY, self::SECOND_DAY]);
    }

    private function rawSalesTotal(): float
    {
        return (float) DB::table('orders')
            ->where('seller_id', self::SELLER_ID)
            ->whereBetween('created_at', [$this->periodStart(), $this->periodEnd()])
            ->whereIn('order_status', OrderAnalyticsService::salesStatuses())
            ->sum(DB::raw('order_amount - COALESCE((SELECT SUM(amount) FROM refund_requests WHERE refund_requests.order_id = orders.id AND refund_requests.status IN (\'approved\', \'refunded\')), 0)'));
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse(self::FIRST_DAY)->startOfDay();
    }

    private function periodEnd(): Carbon
    {
        return Carbon::parse(self::SECOND_DAY)->endOfDay();
    }

    private function orderId(string $day): int
    {
        return (int) DB::table('orders')->where('seller_id', self::SELLER_ID)->whereDate('created_at', $day)->where('order_status', 'delivered')->value('id');
    }

    private function order(string $day, string $status, float $amount, float $tax, float $shipping, float $discount, ?string $coupon): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller', 'business_module' => 'retail',
            'order_status' => $status, 'payment_status' => 'paid', 'order_type' => 'default_type', 'order_amount' => $amount,
            'total_tax_amount' => $tax, 'shipping_cost' => $shipping, 'discount_amount' => $discount, 'coupon_code' => $coupon,
            'created_at' => $day.' 12:00:00', 'updated_at' => $day.' 12:00:00',
        ]);
    }

    private function line(int $orderId, int $productId, float $price, int $qty, float $discount): int
    {
        return DB::table('order_details')->insertGetId([
            'order_id' => $orderId, 'product_id' => $productId, 'seller_id' => self::SELLER_ID, 'qty' => $qty, 'price' => $price,
            'tax' => 0, 'discount' => $discount, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'product_details' => json_encode(['name' => 'Summary product']), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function refundRow(int $orderId, int $lineId, float $amount, string $status): void
    {
        DB::table('refund_requests')->insert([
            'order_details_id' => $lineId, 'customer_id' => 1, 'status' => $status, 'amount' => $amount, 'product_id' => self::OTHER_PRODUCT_ID,
            'order_id' => $orderId, 'refund_reason' => 'test', 'created_at' => self::FIRST_DAY.' 12:00:00', 'updated_at' => self::FIRST_DAY.' 12:00:00',
        ]);
        DB::table('order_details')->where('id', $lineId)->update(['refund_request' => 1]);
    }
}
