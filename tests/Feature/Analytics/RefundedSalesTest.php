<?php

namespace Tests\Feature\Analytics;

use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RefundedSalesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990001;

    private const ORDER_DATE = '2031-03-10 12:00:00';

    private const PAYOUT_DATE = '2031-04-15 09:00:00';

    private const REFUND_FLAGS = ['pending' => 1, 'approved' => 2, 'rejected' => 3, 'refunded' => 4];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_partly_refunded_order_reduces_sales_by_the_refunded_item(): void
    {
        $orderId = $this->order(status: 'delivered', amount: 300);
        $this->line(orderId: $orderId, price: 100, qty: 1);
        $refundedLine = $this->line(orderId: $orderId, price: 200, qty: 1);
        $this->refund(orderId: $orderId, lineId: $refundedLine, amount: 200, status: 'refunded');

        $summary = app(OrderDailySummaryAnalyticsService::class)->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID);

        $this->assertSame(100.0, $summary['total_sales']);
        $this->assertSame(1, $summary['total_orders']);
        $this->assertSame(1, app(OrderDailySummaryAnalyticsService::class)->getQuantitySold(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(200.0, app(OrderDailySummaryAnalyticsService::class)->getAcceptedRefundSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['amount']);
    }

    public function test_an_approved_refund_reduces_sales_before_it_is_paid_out(): void
    {
        $orderId = $this->order(status: 'delivered', amount: 300);
        $this->line(orderId: $orderId, price: 100, qty: 1);
        $line = $this->line(orderId: $orderId, price: 200, qty: 1);
        $this->refund(orderId: $orderId, lineId: $line, amount: 200, status: 'approved');

        $this->assertSame(100.0, app(OrderDailySummaryAnalyticsService::class)->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['total_sales']);
        $this->assertSame(1, app(OrderDailySummaryAnalyticsService::class)->getQuantitySold(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
        $this->assertSame(200.0, app(OrderDailySummaryAnalyticsService::class)->getAcceptedRefundLineAmount(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
    }

    public function test_a_pending_or_rejected_refund_leaves_sales_unchanged(): void
    {
        $orderId = $this->order(status: 'delivered', amount: 300);
        $this->refund(orderId: $orderId, lineId: $this->line(orderId: $orderId, price: 100, qty: 1), amount: 100, status: 'pending');
        $this->refund(orderId: $orderId, lineId: $this->line(orderId: $orderId, price: 200, qty: 1), amount: 200, status: 'rejected');

        $this->assertSame(300.0, app(OrderDailySummaryAnalyticsService::class)->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['total_sales']);
        $this->assertSame(2, app(OrderDailySummaryAnalyticsService::class)->getQuantitySold(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID));
    }

    public function test_a_returned_order_is_not_subtracted_twice(): void
    {
        $returnedOrder = $this->order(status: 'returned', amount: 500);
        $line = $this->line(orderId: $returnedOrder, price: 500, qty: 1);
        $this->refund(orderId: $returnedOrder, lineId: $line, amount: 500, status: 'refunded');
        $this->order(status: 'delivered', amount: 80);

        $this->assertSame(80.0, app(OrderDailySummaryAnalyticsService::class)->getSalesSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['total_sales']);
        $this->assertSame(0.0, app(OrderDailySummaryAnalyticsService::class)->getAcceptedRefundSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['amount']);
    }

    public function test_refunded_tax_counts_from_approval_and_keeps_its_approval_date_after_payout(): void
    {
        $orderId = $this->order(status: 'delivered', amount: 240);
        $lineId = DB::table('order_details')->insertGetId([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => 1, 'price' => 200,
            'tax' => 40, 'tax_model' => 'exclude', 'discount' => 0, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
        $this->refund(orderId: $orderId, lineId: $lineId, amount: 240, status: 'approved');
        $refundId = (int) DB::table('refund_requests')->where('order_details_id', $lineId)->value('id');
        DB::table('refund_statuses')->insert(['refund_request_id' => $refundId, 'change_by' => 'admin', 'change_by_id' => 1, 'status' => 'approved', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE]);
        $taxService = app(OrderDetailAnalyticsService::class);

        $this->assertSame(40.0, $taxService->getAcceptedRefundLineTax(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)[OrderDetailAnalyticsService::TAX_GROUP_TOTAL]['tax']);

        DB::table('refund_requests')->where('id', $refundId)->update(['status' => 'refunded', 'updated_at' => self::PAYOUT_DATE]);
        DB::table('refund_statuses')->insert(['refund_request_id' => $refundId, 'change_by' => 'admin', 'change_by_id' => 1, 'status' => 'refunded', 'created_at' => self::PAYOUT_DATE, 'updated_at' => self::PAYOUT_DATE]);

        $this->assertSame(40.0, $taxService->getAcceptedRefundLineTax(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)[OrderDetailAnalyticsService::TAX_GROUP_TOTAL]['tax']);
        $this->assertSame([], $taxService->getAcceptedRefundLineTax(from: Carbon::parse(self::PAYOUT_DATE)->startOfDay(), to: Carbon::parse(self::PAYOUT_DATE)->endOfDay(), sellerId: self::SELLER_ID));
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->startOfDay();
    }

    private function periodEnd(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->endOfDay();
    }

    private function order(string $status, float $amount): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller',
            'order_status' => $status, 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => $amount, 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function line(int $orderId, float $price, int $qty): int
    {
        return DB::table('order_details')->insertGetId([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => $qty, 'price' => $price,
            'tax' => 0, 'discount' => 0, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function refund(int $orderId, int $lineId, float $amount, string $status): void
    {
        DB::table('refund_requests')->insert([
            'order_details_id' => $lineId, 'customer_id' => 1, 'status' => $status, 'amount' => $amount, 'product_id' => 1,
            'order_id' => $orderId, 'refund_reason' => 'test', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
        DB::table('order_details')->where('id', $lineId)->update(['refund_request' => self::REFUND_FLAGS[$status]]);
    }
}
