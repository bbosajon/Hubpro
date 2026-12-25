<?php

namespace Tests\Feature\Analytics;

use App\Services\New\Analytics\CouponAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\StockClearanceProductAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PromotionDiscountTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990002;

    private const ORDER_DATE = '2031-03-10 12:00:00';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_percent_extra_discount_counts_as_the_amount_it_took_off(): void
    {
        $orderId = $this->order(amount: 70.38, extraDiscount: 10, extraDiscountType: 'percent', couponDiscount: 0);
        $this->line(orderId: $orderId, price: 39, qty: 2, discount: 10);

        $service = app(OrderAnalyticsService::class);

        $this->assertEqualsWithDelta(6.8, $service->getExtraDiscountByType(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['percent']['discount'], 0.001);
        $this->assertEqualsWithDelta(6.8, array_sum(array_column($service->getExtraDiscountTrend(from: $this->periodStart(), to: $this->periodEnd(), interval: 'daily', sellerId: self::SELLER_ID), 'discount')), 0.001);
        $this->assertEqualsWithDelta(6.8, $service->getSellerFundedOrderDiscounts(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['extra'], 0.001);
        $this->assertEqualsWithDelta(6.8, app(OrderDailySummaryAnalyticsService::class)->getSalesAmountParts(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['discounts'], 0.001);
    }

    public function test_a_percent_extra_discount_is_taken_after_the_coupon(): void
    {
        $orderId = $this->order(amount: 162, extraDiscount: 10, extraDiscountType: 'percent', couponDiscount: 20);
        $this->line(orderId: $orderId, price: 200, qty: 1, discount: 0);

        $this->assertEqualsWithDelta(18.0, app(OrderAnalyticsService::class)->getExtraDiscountByType(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['percent']['discount'], 0.001);
    }

    public function test_an_amount_extra_discount_is_counted_as_stored(): void
    {
        $orderId = $this->order(amount: 45, extraDiscount: 5, extraDiscountType: 'amount', couponDiscount: 0);
        $this->line(orderId: $orderId, price: 50, qty: 1, discount: 0);

        $this->assertSame(5.0, app(OrderAnalyticsService::class)->getExtraDiscountByType(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID)['amount']['discount']);
    }

    public function test_a_paused_clearance_product_is_not_counted_as_on_clearance(): void
    {
        $setupId = 990003;
        DB::table('stock_clearance_products')->insert([
            ['added_by' => 'admin', 'product_id' => 1, 'setup_id' => $setupId, 'is_active' => 1],
            ['added_by' => 'admin', 'product_id' => 2, 'setup_id' => $setupId, 'is_active' => 0],
        ]);

        $this->assertSame([$setupId => [1]], app(StockClearanceProductAnalyticsService::class)->getProductIdsBySetup(setupIds: [$setupId]));
    }

    public function test_only_coupons_valid_during_the_range_are_counted_as_running(): void
    {
        $service = app(CouponAnalyticsService::class);
        $baseline = $service->countOverlapping(from: $this->periodStart(), to: $this->periodEnd());

        $this->coupon(code: 'QA-RUNNING', startDate: '2031-03-01', expireDate: '2031-03-31');
        $this->coupon(code: 'QA-EXPIRED', startDate: '2031-01-01', expireDate: '2031-03-09');
        $this->coupon(code: 'QA-LATER', startDate: '2031-03-11', expireDate: '2031-03-31');

        $this->assertSame($baseline + 1, $service->countOverlapping(from: $this->periodStart(), to: $this->periodEnd()));
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->startOfDay();
    }

    private function periodEnd(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->endOfDay();
    }

    private function order(float $amount, float $extraDiscount, string $extraDiscountType, float $couponDiscount): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller',
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'POS',
            'order_amount' => $amount, 'extra_discount' => $extraDiscount, 'extra_discount_type' => $extraDiscountType,
            'discount_amount' => $couponDiscount, 'is_shipping_free' => 0,
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function line(int $orderId, float $price, int $qty, float $discount): void
    {
        DB::table('order_details')->insert([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => $qty, 'price' => $price,
            'tax' => 0, 'discount' => $discount, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function coupon(string $code, string $startDate, string $expireDate): void
    {
        DB::table('coupons')->insert([
            'business_module' => 'retail', 'added_by' => 'admin', 'coupon_type' => 'discount_on_purchase', 'title' => $code,
            'code' => $code, 'start_date' => $startDate, 'expire_date' => $expireDate, 'status' => 1,
            'created_at' => '2031-01-01 00:00:00', 'updated_at' => '2031-01-01 00:00:00',
        ]);
    }
}
