<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderReportService;
use App\Services\New\OrderService;
use App\Services\New\VendorSaleReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SummaryBackedReportFiguresTest extends TestCase
{
    use DatabaseTransactions;

    private const VENDOR_ID = 990421;

    private const OTHER_VENDOR_ID = 990422;

    private const IN_HOUSE_SELLER_ID = 1;

    private const FIRST_DAY = '2001-03-04';

    private const SECOND_DAY = '2001-03-19';

    private const PERIOD_FROM = '2001-03-01';

    private const PERIOD_TO = '2001-03-31';

    private const FREE_DELIVERY_COUPON = 'B4COLDFREE2001';

    private const PLAIN_COUPON = 'B4COLDPLAIN2001';

    private const REFUND_FLAGS = ['approved' => 2, 'rejected' => 3, 'refunded' => 4];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedOrders();
        app(OrderDailySummaryService::class)->refreshPeriod(fromDay: self::PERIOD_FROM, untilDay: Carbon::parse(self::PERIOD_TO)->addDay()->format('Y-m-d'));
    }

    public function test_order_report_figures_from_the_daily_summary_equal_the_live_report(): void
    {
        $service = app(OrderReportService::class);
        $summary = app(OrderDailySummaryAnalyticsService::class);
        $period = $service->getReportPeriod(dateType: OrderReportService::DATE_TYPE_CUSTOM, from: self::PERIOD_FROM, to: self::PERIOD_TO);

        foreach ([null, OrderReportService::SELLER_IN_HOUSE, self::VENDOR_ID] as $sellerId) {
            $scope = $service->getSummaryScope(sellerId: $sellerId);
            $figures = $summary->getOrderReportFigures(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL, sellerIs: $scope['seller_is'], sellerId: $scope['seller_id']);
            $bucketAmounts = $summary->getOrderAmountsByBucket(from: $period['start'], to: $period['end'], createdAtBucketExpression: $period['bucket_expression'], businessModule: BusinessModule::RETAIL, sellerIs: $scope['seller_is'], sellerId: $scope['seller_id'], statuses: [OrderService::STATUS_DELIVERED]);
            $arguments = ['dateType' => OrderReportService::DATE_TYPE_CUSTOM, 'from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO, 'sellerId' => $sellerId];

            $this->assertSameLive(live: fn (): array => $service->getOrderStatusCounts(...$arguments), summarised: fn (): array => $service->getOrderStatusCounts(...$arguments, reportFigures: $figures));
            $this->assertSameLive(live: fn (): array => $service->getOrderAmountSummary(...$arguments), summarised: fn (): array => $service->getOrderAmountSummary(...$arguments, reportFigures: $figures));
            $this->assertSameLive(live: fn (): array => $service->getPaymentStatistics(...$arguments), summarised: fn (): array => $service->getPaymentStatistics(...$arguments, reportFigures: $figures));
            $this->assertSameLive(live: fn (): array => $service->getOrderAmountChart(...$arguments), summarised: fn (): array => $service->getOrderAmountChart(...$arguments, bucketAmounts: $bucketAmounts));
            $this->assertSameLive(
                live: fn (): array => [$service->getOrderList(...$arguments, dataLimit: 2)->total(), $service->getOrderList(...$arguments, dataLimit: 2)->pluck('id')->all()],
                summarised: fn (): array => [$service->getOrderList(...$arguments, dataLimit: 2, reportFigures: $figures)->total(), $service->getOrderList(...$arguments, dataLimit: 2, reportFigures: $figures)->pluck('id')->all()],
            );
        }

        $this->assertSame(['ongoing_order' => 1, 'canceled_order' => 1, 'delivered_order' => 2, 'total_order' => 4], $service->getOrderStatusCounts(...['dateType' => OrderReportService::DATE_TYPE_CUSTOM, 'from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO, 'sellerId' => self::VENDOR_ID]));
    }

    public function test_expense_figures_from_the_daily_summary_equal_the_live_report(): void
    {
        $service = app(ExpenseTransactionReportService::class);
        $summary = app(OrderDailySummaryAnalyticsService::class);
        $arguments = ['dateType' => ExpenseTransactionReportService::DATE_TYPE_CUSTOM, 'from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO];
        $period = $service->getReportPeriod(...$arguments);
        $figures = $summary->getExpenseFigures(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL);
        $bucketFigures = $summary->getExpenseFigures(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL, createdAtBucketExpression: $period['bucket_expression']);

        $this->assertSameLive(live: fn (): array => $service->getExpenseSummary(...$arguments), summarised: fn (): array => $service->getExpenseSummary(...$arguments, expenseFigures: $figures));
        $this->assertSameLive(live: fn (): array => $service->getExpenseChart(...$arguments), summarised: fn (): array => $service->getExpenseChart(...$arguments, bucketFigures: $bucketFigures));
        $this->assertSameLive(
            live: fn (): array => [$service->getExpenseTransactionList(...$arguments, dataLimit: 2)->total(), $service->getExpenseTransactionList(...$arguments, dataLimit: 2)->pluck('id')->all()],
            summarised: fn (): array => [$service->getExpenseTransactionList(...$arguments, dataLimit: 2, expenseFigures: $figures)->total(), $service->getExpenseTransactionList(...$arguments, dataLimit: 2, expenseFigures: $figures)->pluck('id')->all()],
        );
        $this->assertSame(25.0, $service->getExpenseSummary(...$arguments, expenseFigures: $figures)['total_free_delivery']);
    }

    public function test_vendor_sale_figures_from_the_daily_summary_equal_the_live_report(): void
    {
        $service = app(VendorSaleReportService::class);
        $summary = app(OrderDailySummaryAnalyticsService::class);

        foreach ([null, self::VENDOR_ID] as $sellerId) {
            $arguments = ['dateType' => VendorSaleReportService::DATE_TYPE_CUSTOM, 'from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO, 'sellerId' => $sellerId];
            $period = $service->getReportPeriod(dateType: $arguments['dateType'], from: self::PERIOD_FROM, to: self::PERIOD_TO);
            $sellerFigures = $summary->getVendorSaleFiguresBySeller(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL, sellerId: $sellerId);
            $orderTotals = $summary->getVendorSaleTotals(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL, sellerId: $sellerId);
            $bucketAmounts = $summary->getOrderAmountsByBucket(from: $period['start'], to: $period['end'], createdAtBucketExpression: $period['bucket_expression'], businessModule: BusinessModule::RETAIL, sellerIs: OrderService::SELLER_IS_SELLER, sellerId: $sellerId, statuses: $service->getOrderAmountChartStatuses(dateType: $arguments['dateType']));

            $this->assertSameLive(live: fn (): array => $service->getVendorSaleSummary(...$arguments), summarised: fn (): array => $service->getVendorSaleSummary(...$arguments, orderTotals: $orderTotals));
            $this->assertSameLive(live: fn (): array => $service->getOrderAmountChart(...$arguments), summarised: fn (): array => $service->getOrderAmountChart(...$arguments, bucketAmounts: $bucketAmounts));
            $this->assertSameLive(
                live: fn (): array => [$service->getVendorSaleList(...$arguments, dataLimit: 1)->total(), $service->getVendorSaleList(...$arguments, dataLimit: 1, page: 2)->items()],
                summarised: fn (): array => [$service->getVendorSaleList(...$arguments, dataLimit: 1, sellerFigures: $sellerFigures)->total(), $service->getVendorSaleList(...$arguments, dataLimit: 1, page: 2, sellerFigures: $sellerFigures)->items()],
            );
        }

        $this->assertCount(2, $summary->getVendorSaleFiguresBySeller(from: Carbon::parse(self::PERIOD_FROM), to: Carbon::parse(self::PERIOD_TO)->endOfDay(), businessModule: BusinessModule::RETAIL));
    }

    public function test_the_accepted_refund_summary_from_the_daily_summary_counts_every_accepted_refund_row(): void
    {
        $refunds = app(OrderDailySummaryAnalyticsService::class)->getAcceptedRefundSummary(from: Carbon::parse(self::PERIOD_FROM), to: Carbon::parse(self::PERIOD_TO)->endOfDay(), businessModule: BusinessModule::RETAIL, sellerId: self::VENDOR_ID);
        $live = DB::table('refund_requests')
            ->whereIn('status', ['approved', 'refunded'])
            ->whereIn('order_id', DB::table('orders')->where('seller_is', 'seller')->where('seller_id', self::VENDOR_ID)->whereIn('order_status', OrderAnalyticsService::salesStatuses())->select('id'))
            ->selectRaw('COUNT(*) AS refunds, COUNT(DISTINCT order_id) AS orders, COALESCE(SUM(amount), 0) AS amount')
            ->first();

        $this->assertSame(['refunds' => 3, 'orders' => 2, 'amount' => 70.0], $refunds);
        $this->assertSame([(int) $live->refunds, (int) $live->orders, (float) $live->amount], array_values($refunds));
    }

    private function assertSameLive(callable $live, callable $summarised): void
    {
        AppCache::forgetAll();
        $expected = $live();
        AppCache::forgetAll();

        $this->assertEquals($expected, $summarised());
    }

    private function seedOrders(): void
    {
        DB::table('coupons')->insert([
            ['code' => self::FREE_DELIVERY_COUPON, 'coupon_type' => 'free_delivery', 'title' => 'b4 free delivery', 'added_by' => 'admin', 'coupon_bearer' => 'inhouse', 'status' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['code' => self::PLAIN_COUPON, 'coupon_type' => 'discount_on_purchase', 'title' => 'b4 plain', 'added_by' => 'admin', 'coupon_bearer' => 'inhouse', 'status' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $deliveredVendorOrder = $this->order(day: self::FIRST_DAY, sellerIs: 'seller', sellerId: self::VENDOR_ID, status: 'delivered', amount: 300, extra: [
            'payment_method' => 'cash_on_delivery', 'init_order_amount' => 300, 'refer_and_earn_discount' => 5, 'admin_commission' => 30,
            'coupon_code' => self::FREE_DELIVERY_COUPON, 'coupon_discount_bearer' => 'inhouse', 'discount_type' => 'coupon_discount', 'discount_amount' => 25,
            'shipping_responsibility' => 'sellerwise_shipping', 'shipping_cost' => 12, 'delivery_type' => 'self_delivery', 'deliveryman_charge' => 4,
        ]);
        $this->refund(orderId: $deliveredVendorOrder, amount: 40, status: 'refunded');
        $this->refund(orderId: $deliveredVendorOrder, amount: 10, status: 'approved');
        $this->refund(orderId: $deliveredVendorOrder, amount: 99, status: 'rejected');

        $secondVendorOrder = $this->order(day: self::SECOND_DAY, sellerIs: 'seller', sellerId: self::VENDOR_ID, status: 'delivered', amount: 150, extra: [
            'payment_method' => 'pay_by_wallet', 'init_order_amount' => 150, 'admin_commission' => 15, 'is_shipping_free' => 1,
            'free_delivery_bearer' => 'admin', 'extra_discount_type' => 'free_shipping_over_order_amount', 'extra_discount' => 7,
        ]);
        $this->refund(orderId: $secondVendorOrder, amount: 20, status: 'refunded');

        $this->order(day: self::SECOND_DAY, sellerIs: 'seller', sellerId: self::VENDOR_ID, status: 'pending', amount: 80, extra: ['payment_method' => 'ssl_commerz', 'init_order_amount' => 80]);
        $this->order(day: self::FIRST_DAY, sellerIs: 'seller', sellerId: self::VENDOR_ID, status: 'canceled', amount: 60);
        $this->order(day: self::FIRST_DAY, sellerIs: 'seller', sellerId: self::OTHER_VENDOR_ID, status: 'delivered', amount: 90, extra: ['payment_method' => 'offline_payment', 'init_order_amount' => 90, 'admin_commission' => 9]);
        $this->order(day: self::SECOND_DAY, sellerIs: 'admin', sellerId: self::IN_HOUSE_SELLER_ID, status: 'delivered', amount: 210, extra: [
            'payment_method' => 'cash', 'init_order_amount' => 210, 'coupon_code' => self::PLAIN_COUPON, 'coupon_discount_bearer' => 'seller', 'discount_type' => 'coupon_discount', 'discount_amount' => 11, 'refer_and_earn_discount' => 3,
        ]);
        $this->order(day: self::SECOND_DAY, sellerIs: 'admin', sellerId: self::IN_HOUSE_SELLER_ID, status: 'delivered', amount: 120, extra: [
            'payment_method' => 'cash', 'init_order_amount' => 120, 'coupon_code' => self::PLAIN_COUPON, 'discount_amount' => 6,
        ]);
        $this->order(day: self::SECOND_DAY, sellerIs: 'admin', sellerId: self::IN_HOUSE_SELLER_ID, status: 'returned', amount: 45);
    }

    private function order(string $day, string $sellerIs, int $sellerId, string $status, float $amount, array $extra = []): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => $sellerId, 'seller_is' => $sellerIs, 'business_module' => BusinessModule::RETAIL,
            'order_status' => $status, 'payment_status' => 'paid', 'order_type' => 'default_type', 'order_amount' => $amount,
            'created_at' => $day.' 10:00:00', 'updated_at' => $day.' 10:00:00',
            ...$extra,
        ]);
    }

    private function refund(int $orderId, float $amount, string $status): void
    {
        $lineId = DB::table('order_details')->insertGetId([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => self::VENDOR_ID, 'qty' => 1, 'price' => $amount,
            'tax' => 0, 'discount' => 0, 'delivery_status' => 'delivered', 'payment_status' => 'paid', 'refund_request' => self::REFUND_FLAGS[$status],
            'created_at' => self::FIRST_DAY.' 10:00:00', 'updated_at' => self::FIRST_DAY.' 10:00:00',
        ]);
        DB::table('refund_requests')->insert([
            'order_details_id' => $lineId, 'customer_id' => 1, 'status' => $status, 'amount' => $amount, 'product_id' => 1,
            'order_id' => $orderId, 'refund_reason' => 'test', 'created_at' => self::FIRST_DAY.' 10:00:00', 'updated_at' => self::FIRST_DAY.' 10:00:00',
        ]);
    }
}
