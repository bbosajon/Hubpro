<?php

namespace Tests\Feature\Analytics;

use App\Enums\DealExposureType;
use App\Enums\PromotionType;
use App\Models\Admin;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\Promotion\PromotionAttributionResolver;
use App\Traits\AnalyticsPresentationTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class OpenRowsPartTwoTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DAY = '2001-06-12 10:00:00';

    private const COUPON_CODE = 'OPENROWS10';

    private const PRODUCT_ID = 9320011;

    #[Test]
    public function a_fully_refunded_coupon_order_drops_out_and_a_partly_refunded_one_stays(): void
    {
        Cache::flush();
        $this->couponOrder(refundRequests: [OrderDetailService::REFUND_REQUEST_APPROVED]);
        $this->couponOrder(refundRequests: [OrderDetailService::REFUND_REQUEST_REFUNDED, 0]);
        $this->couponOrder(refundRequests: [0]);
        [$from, $to] = [Carbon::parse(self::DAY)->startOfDay(), Carbon::parse(self::DAY)->endOfDay()];

        $usage = app(OrderAnalyticsService::class)->getCouponUsageByCode(from: $from, to: $to, businessModule: 'retail');
        $summary = app(OrderDailySummaryAnalyticsService::class)->getCouponRedemptionSummary(from: $from, to: $to, businessModule: 'retail');

        $this->assertSame(2, $usage[self::COUPON_CODE]['orders']);
        $this->assertEqualsWithDelta(20.0, $usage[self::COUPON_CODE]['discount'], 0.001);
        $this->assertSame(2, $summary['redeemed']);
        $this->assertEqualsWithDelta(20.0, $summary['discount'], 0.001);
    }

    #[Test]
    public function free_delivery_for_reaching_the_amount_counts_as_free_shipping(): void
    {
        Cache::flush();
        $orderId = $this->couponOrder(refundRequests: [0], couponCode: null);
        DB::table('orders')->where('id', $orderId)->update(['extra_discount' => 7, 'extra_discount_type' => OrderAnalyticsService::EXTRA_DISCOUNT_TYPE_FREE_SHIPPING, 'is_shipping_free' => 1]);
        $this->signInAdmin();

        $response = $this->get(route('admin.analytics.discount-performance', ['period' => 'custom_date', 'from' => '2001-06-12', 'to' => '2001-06-12', 'business_module' => 'retail']))->assertOk();
        $types = array_column($response->viewData('types'), null, 'key');

        $this->assertSame('1', $types['free_shipping']['full_orders']);
        $this->assertStringContainsString('7.00', $types['free_shipping']['full_discount']);
    }

    #[Test]
    public function a_clearance_line_is_not_credited_to_a_deal(): void
    {
        $resolver = app(PromotionAttributionResolver::class);
        $exposure = ['deals' => [5 => ['type' => DealExposureType::FLASH, 'id' => 3, 'title' => 'Flash']], 'campaigns' => []];
        $clearanceProduct = ['discount_type' => 'flat', 'clearanceSale' => ['setup_id' => 9, 'discount_type' => 'flat']];
        $plainProduct = ['discount_type' => 'flat'];

        $clearance = $resolver->attributionFor(productId: 5, product: $clearanceProduct, unitPrice: 100, exposure: $exposure, discountPerUnit: 10);
        $plain = $resolver->attributionFor(productId: 5, product: $plainProduct, unitPrice: 100, exposure: $exposure, discountPerUnit: 10);

        $this->assertSame(PromotionType::CLEARANCE, $clearance['promotion_type']);
        $this->assertNull($clearance['deal_type']);
        $this->assertSame(DealExposureType::FLASH, $plain['deal_type']);
    }

    #[Test]
    public function compared_series_carry_the_previous_period_labels(): void
    {
        $presenter = new class
        {
            use AnalyticsPresentationTrait;
        };
        $period = [
            'start' => Carbon::parse('2026-11-03'), 'end' => Carbon::parse('2026-11-08')->endOfDay(),
            'previous_start' => Carbon::parse('2026-10-28'), 'previous_end' => Carbon::parse('2026-11-02')->endOfDay(),
            'interval' => 'daily',
        ];

        $series = $presenter->compareSeries(period: $period, current: [], previous: [], value: fn (?array $bucket): float => 0.0);

        $this->assertSame('08 Nov', end($series['labels']));
        $this->assertSame('02 Nov', end($series['previous_labels']));
        $this->assertCount(count($series['labels']), $series['previous_labels']);
    }

    #[Test]
    public function the_discount_trend_and_marketing_trend_draw_only_the_current_period(): void
    {
        $this->signInAdmin();

        $discount = $this->get(route('admin.analytics.discount-performance'))->assertOk()->viewData('trend')['chart'];
        $marketing = $this->get(route('admin.analytics.marketing-overview'))->assertOk()->viewData('trend');

        $this->assertSame(['Current period'], array_column($discount['bars'], 'name'));
        $this->assertArrayNotHasKey('previousLabels', $discount);
        $this->assertArrayNotHasKey('previousLabels', $marketing);
        $this->assertSame('Promotional orders', $marketing['tabs']['redemptions']);
    }

    #[Test]
    public function the_profit_card_says_tax_is_not_income(): void
    {
        $this->signInAdmin();

        $kpis = array_column($this->get(route('admin.analytics.business-overview'))->assertOk()->viewData('kpis'), null, 'key');

        $this->assertSame('Tax collected is not income', $kpis['profit']['note']);
        $this->assertNull($kpis['sales']['note']);
    }

    private function couponOrder(array $refundRequests, ?string $couponCode = self::COUPON_CODE): int
    {
        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => 1,
            'seller_is' => OrderService::SELLER_IS_ADMIN,
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => 'retail',
            'order_amount' => 90,
            'coupon_code' => $couponCode,
            'discount_amount' => $couponCode === null ? 0 : 10,
            'admin_commission' => 0,
            'created_at' => self::DAY,
            'updated_at' => self::DAY,
        ]);

        foreach ($refundRequests as $refundRequest) {
            DB::table('order_details')->insert([
                'order_id' => $orderId,
                'product_id' => self::PRODUCT_ID,
                'seller_id' => 1,
                'product_details' => json_encode(['id' => self::PRODUCT_ID, 'name' => 'Open rows product', 'purchase_price' => 0]),
                'qty' => 1,
                'price' => 50,
                'tax' => 0,
                'discount' => 0,
                'tax_model' => 'exclude',
                'delivery_status' => OrderService::STATUS_DELIVERED,
                'payment_status' => 'paid',
                'discount_type' => 'discount_on_product',
                'is_stock_decreased' => 0,
                'refund_request' => $refundRequest,
                'created_at' => self::DAY,
                'updated_at' => self::DAY,
            ]);
        }

        return $orderId;
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }
}
