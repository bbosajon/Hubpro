<?php

namespace Tests\Feature\Promotion;

use App\Enums\DealExposureType;
use App\Enums\PromotionType;
use App\Http\Controllers\Admin\Analytics\MarketingOverviewController;
use App\Http\Controllers\Admin\Analytics\PromotionalDealsController;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Models\Admin;
use App\Services\New\Analytics\CouponAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use Carbon\Carbon;
use ReflectionMethod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PromotionReportsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_DATE = '2031-03-10 12:00:00';

    private const SELLER_ID = 990402;

    private const FLASH_DEAL_ID = 990403;

    private const CLEARANCE_SETUP_ID = 990404;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->seedOrders();
    }

    public function test_a_deal_breakdown_counts_orders_units_discount_sales_and_customers_of_tagged_items(): void
    {
        $breakdown = app(OrderDetailAnalyticsService::class)->getAttributionBreakdown(from: $this->start(), to: $this->end(), dimension: OrderDetailAnalyticsService::ATTRIBUTION_DEAL);
        $flash = $breakdown[DealExposureType::FLASH.':'.self::FLASH_DEAL_ID];

        $this->assertSame('Flash X', $flash['title']);
        $this->assertSame(2, $flash['orders']);
        $this->assertSame(3, $flash['units']);
        $this->assertSame(2, $flash['customers']);
        $this->assertEqualsWithDelta(50.0, $flash['discount'], 0.0001);
        $this->assertEqualsWithDelta(190.0, $flash['sales'], 0.0001);
    }

    public function test_the_promotion_dimension_is_separate_from_the_deal_dimension(): void
    {
        $service = app(OrderDetailAnalyticsService::class);

        $clearance = $service->getAttributionTotals(from: $this->start(), to: $this->end(), dimension: OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION, types: [PromotionType::CLEARANCE]);
        $productDiscount = $service->getAttributionTotals(from: $this->start(), to: $this->end(), dimension: OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION, types: [PromotionType::PRODUCT_DISCOUNT]);

        $this->assertSame(1, $clearance['orders']);
        $this->assertEqualsWithDelta(40.0, $clearance['sales'], 0.0001);
        $this->assertSame(2, $productDiscount['orders']);
    }

    public function test_the_union_counts_an_order_once_even_when_it_has_a_deal_and_a_clearance_item(): void
    {
        $totals = app(OrderDetailAnalyticsService::class)->getAttributionUnionTotals(from: $this->start(), to: $this->end(), dealTypes: DealExposureType::values(), promotionTypes: [PromotionType::CLEARANCE]);

        $this->assertSame(3, $totals['orders']);
        $this->assertEqualsWithDelta(230.0, $totals['sales'], 0.0001);
    }

    public function test_discounted_items_without_a_recorded_promotion_are_reported_as_unattributed(): void
    {
        $unattributed = app(OrderDetailAnalyticsService::class)->getUnattributedDiscountTotals(from: $this->start(), to: $this->end());

        $this->assertSame(1, $unattributed['orders']);
        $this->assertEqualsWithDelta(5.0, $unattributed['discount'], 0.0001);
    }

    public function test_attributed_and_unattributed_discount_add_up_to_the_total_item_discount(): void
    {
        $service = app(OrderDetailAnalyticsService::class);
        $attributed = array_sum(array_column($service->getAttributionBreakdown(from: $this->start(), to: $this->end(), dimension: OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION), 'discount'));
        $unattributed = $service->getUnattributedDiscountTotals(from: $this->start(), to: $this->end())['discount'];
        $total = app(OrderDailySummaryAnalyticsService::class)->getProductDiscountSummary(from: $this->start(), to: $this->end())['discount'];

        $this->assertEqualsWithDelta(65.0, $total, 0.0001);
        $this->assertEqualsWithDelta($total, $attributed + $unattributed, 0.0001);
    }

    public function test_the_trend_buckets_attributed_orders_by_day(): void
    {
        $trend = app(OrderDetailAnalyticsService::class)->getAttributionTrend(from: $this->start(), to: $this->end(), dimension: OrderDetailAnalyticsService::ATTRIBUTION_DEAL, interval: 'daily', types: [DealExposureType::FLASH]);

        $this->assertSame(2, array_sum(array_column($trend, 'orders')));
    }

    public function test_an_order_with_a_coupon_and_an_attributed_item_is_one_promotional_order(): void
    {
        $service = app(OrderAnalyticsService::class);

        $all = $service->getAttributedPromotionalOrderSummary(from: $this->start(), to: $this->end());
        $coupon = $service->getAttributedPromotionalOrderSummary(from: $this->start(), to: $this->end(), scope: OrderAnalyticsService::PROMOTIONAL_SCOPE_COUPON);
        $items = $service->getAttributedPromotionalOrderSummary(from: $this->start(), to: $this->end(), scope: OrderAnalyticsService::PROMOTIONAL_SCOPE_ITEMS);

        $this->assertSame(4, $all['orders']);
        $this->assertSame(2, $coupon['orders']);
        $this->assertSame(3, $items['orders']);
        $this->assertSame($coupon['orders'] + $items['orders'] - 1, $all['orders']);
    }

    public function test_the_promotional_trend_counts_each_order_once_per_day(): void
    {
        $trend = app(OrderAnalyticsService::class)->getAttributedPromotionalOrderTrend(from: $this->start(), to: $this->end(), interval: 'daily');

        $this->assertSame(4, array_sum(array_column($trend, 'orders')));
    }

    public function test_the_promotional_deals_page_lists_the_attributed_deal_with_its_figures(): void
    {
        $data = $this->viewData(controller: PromotionalDealsController::class, uri: '/admin/analytics/deals');
        $row = collect($data['deals']->items())->firstWhere('title', 'Flash X');

        $this->assertNotNull($row);
        $this->assertSame(DealExposureType::FLASH, $row['type']);
        $this->assertSame('2', $row['orders']);
        $this->assertSame('3', $row['units']);
        $this->assertSame('2', $row['customers']);
        $this->assertSame(number_format(190 / 50, 2), $row['sales_per_discount']);
        $this->assertSame('1', $data['overall']['unattributed']['orders']);
    }

    public function test_the_marketing_overview_counts_promotional_orders_once(): void
    {
        $data = $this->viewData(controller: MarketingOverviewController::class, uri: '/admin/analytics/marketing');
        $promotionalOrders = collect($data['kpis'])->firstWhere('label', translate('Promotional orders'));

        $this->assertSame('4', $promotionalOrders['value']);
    }

    private function viewData(string $controller, string $uri): array
    {
        $this->actingAs($this->superAdmin(), 'admin');
        $this->app->instance('request', Request::create($uri, 'GET', $this->period()));

        $requestClass = (new ReflectionMethod($controller, 'index'))->getParameters()[0]->getType()->getName();

        return app($controller)->index(app($requestClass), ...$this->extraArguments(controller: $controller))->getData();
    }

    private function extraArguments(string $controller): array
    {
        return $controller === MarketingOverviewController::class ? [app(CouponAnalyticsService::class)] : [];
    }

    private function seedOrders(): void
    {
        $flashOnly = $this->order(customerId: 990411, amount: 160, couponCode: null);
        $this->line(orderId: $flashOnly, price: 100, qty: 2, discount: 40, attribution: ['promotion_type' => PromotionType::PRODUCT_DISCOUNT, 'deal_type' => DealExposureType::FLASH, 'deal_id' => self::FLASH_DEAL_ID, 'deal_title' => 'Flash X']);

        $clearance = $this->order(customerId: 990412, amount: 40, couponCode: null);
        $this->line(orderId: $clearance, price: 50, qty: 1, discount: 10, attribution: ['promotion_type' => PromotionType::CLEARANCE, 'promotion_id' => self::CLEARANCE_SETUP_ID]);

        $legacy = $this->order(customerId: 990413, amount: 25, couponCode: null);
        $this->line(orderId: $legacy, price: 30, qty: 1, discount: 5, attribution: []);

        $couponOnly = $this->order(customerId: 990414, amount: 90, couponCode: 'SAVE10');
        $this->line(orderId: $couponOnly, price: 100, qty: 1, discount: 0, attribution: []);

        $couponAndItem = $this->order(customerId: 990412, amount: 70, couponCode: 'SAVE10');
        $this->line(orderId: $couponAndItem, price: 40, qty: 1, discount: 10, attribution: ['promotion_type' => PromotionType::PRODUCT_DISCOUNT, 'deal_type' => DealExposureType::FLASH, 'deal_id' => self::FLASH_DEAL_ID, 'deal_title' => 'Flash X']);
    }

    private function order(int $customerId, float $amount, ?string $couponCode): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => $customerId, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller',
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => $amount, 'coupon_code' => $couponCode, 'discount_amount' => 0, 'extra_discount' => 0, 'is_shipping_free' => 0,
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function line(int $orderId, float $price, int $qty, float $discount, array $attribution): void
    {
        DB::table('order_details')->insert([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => $qty, 'price' => $price,
            'tax' => 0, 'discount' => $discount, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ] + $attribution);
    }

    private function period(): array
    {
        return ['period' => 'custom_date', 'from' => '2031-03-10', 'to' => '2031-03-10'];
    }

    private function start(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->startOfDay();
    }

    private function end(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->endOfDay();
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
