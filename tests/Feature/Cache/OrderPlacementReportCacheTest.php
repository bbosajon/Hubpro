<?php

namespace Tests\Feature\Cache;

use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderPlacementReportCacheTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PLACED_AT = '2031-07-14 10:00:00';

    private const SELLER_ID = 990061;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_placed_order_reaches_the_cached_sales_figures_without_clearing_the_cache(): void
    {
        Cache::flush();
        Carbon::setTestNow(self::PLACED_AT);
        $figures = app(OrderDailySummaryAnalyticsService::class);
        $day = Carbon::parse(self::PLACED_AT);

        $before = $figures->getSalesSummary(from: $day->copy()->startOfDay(), to: $day->copy()->endOfDay());
        $vendorBefore = $figures->getSalesSummary(from: $day->copy()->startOfDay(), to: $day->copy()->endOfDay(), sellerId: self::SELLER_ID);

        $this->placeOrder(amount: 250);

        $after = $figures->getSalesSummary(from: $day->copy()->startOfDay(), to: $day->copy()->endOfDay());
        $vendorAfter = $figures->getSalesSummary(from: $day->copy()->startOfDay(), to: $day->copy()->endOfDay(), sellerId: self::SELLER_ID);

        $this->assertSame($before['total_orders'] + 1, $after['total_orders']);
        $this->assertEqualsWithDelta($before['total_sales'] + 250, $after['total_sales'], 0.001);
        $this->assertSame($vendorBefore['total_orders'] + 1, $vendorAfter['total_orders']);
    }

    private function placeOrder(float $amount): void
    {
        app(OrderService::class)->createPlacedOrder(
            orderGroupId: 'report-cache-'.Str::random(8),
            customerId: 0,
            isGuest: 1,
            vendorCart: [
                'seller_id' => self::SELLER_ID,
                'seller_is' => OrderService::SELLER_IS_SELLER,
                'coupon_discount' => 0,
                'discount_type' => null,
                'coupon_code' => null,
                'coupon_bearer' => 'inhouse',
                'order_amount_with_tax' => $amount,
                'refer_and_earn_discount' => 0,
                'total_tax_amount' => 0,
                'shipping_address_id' => null,
                'billing_address_id' => null,
                'shipping_cost' => 0,
                'free_delivery_discount' => 0,
                'extra_discount_type' => null,
                'free_delivery_bearer' => null,
                'is_shipping_free' => 0,
                'shipping_method_id' => 0,
                'shipping_type' => null,
            ],
            orderData: [
                'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
                'order_status' => OrderService::STATUS_PENDING,
                'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            ],
            adminCommission: 0.0,
            shippingAddress: null,
            billingAddress: null,
        );
    }
}
