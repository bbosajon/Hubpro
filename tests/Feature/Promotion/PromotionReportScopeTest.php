<?php

namespace Tests\Feature\Promotion;

use App\Enums\AnalyticsPeriod;
use App\Enums\DealExposureType;
use App\Enums\DealType;
use App\Enums\PromotionType;
use App\Http\Controllers\Admin\Analytics\CouponPerformanceController;
use App\Http\Controllers\Admin\Analytics\DiscountPerformanceController;
use App\Http\Controllers\Admin\Analytics\MarketingOverviewController;
use App\Http\Controllers\Admin\Analytics\PromotionalDealsController;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Models\Admin;
use App\Services\New\Analytics\CouponAnalyticsService;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\CouponService;
use App\Services\New\OrderService;
use ReflectionMethod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class PromotionReportScopeTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_DATE = '2031-03-12 12:00:00';

    private const SELLER_ID = 990502;

    private const FLASH_DEAL_TITLE = 'Scope flash';

    private const IN_HOUSE_COUPON = 'QSCOPEINH';

    private const VENDOR_COUPON = 'QSCOPEVEN';

    private const COUPON_SEARCH = 'QSCOPE';

    private const SCOPES = [AnalyticsPeriod::SCOPE_ALL, AnalyticsPeriod::SCOPE_ADMIN, AnalyticsPeriod::SCOPE_VENDOR];

    private int $flashDealId;

    private int $vendorSetupId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        session(['local' => 'en']);
        $this->seedPromotions();
        $this->seedOrders();
    }

    public function test_discount_figures_follow_the_order_seller_and_add_up_to_all(): void
    {
        $orders = $this->kpiValuesByScope(controller: DiscountPerformanceController::class, uri: '/admin/analytics/discounts', label: 'Discounted orders');

        $this->assertSame([AnalyticsPeriod::SCOPE_ALL => '3', AnalyticsPeriod::SCOPE_ADMIN => '1', AnalyticsPeriod::SCOPE_VENDOR => '2'], $orders);
        $this->assertSame(['1', '1', '1'], array_map(fn (string $scope): string => (string) $this->viewData(controller: DiscountPerformanceController::class, uri: '/admin/analytics/discounts', scope: $scope)['products']->total(), self::SCOPES));
    }

    public function test_coupon_orders_follow_the_order_seller_and_the_coupon_list_follows_its_creator(): void
    {
        $orders = $this->kpiValuesByScope(controller: CouponPerformanceController::class, uri: '/admin/analytics/coupons', label: 'Coupon orders');
        $this->assertSame([AnalyticsPeriod::SCOPE_ALL => '3', AnalyticsPeriod::SCOPE_ADMIN => '1', AnalyticsPeriod::SCOPE_VENDOR => '2'], $orders);

        $codes = [];
        $totals = [];

        foreach (self::SCOPES as $scope) {
            $data = $this->viewData(controller: CouponPerformanceController::class, uri: '/admin/analytics/coupons', scope: $scope, query: ['search' => self::COUPON_SEARCH]);
            $codes[$scope] = array_column($data['couponRows'], 'code');
            sort($codes[$scope]);
            $totals[$scope] = (int) str_replace(',', '', collect($data['kpis'])->firstWhere('label', 'Total coupons')['value']);
        }

        $this->assertSame([self::IN_HOUSE_COUPON, self::VENDOR_COUPON], $codes[AnalyticsPeriod::SCOPE_ALL]);
        $this->assertSame([self::IN_HOUSE_COUPON], $codes[AnalyticsPeriod::SCOPE_ADMIN]);
        $this->assertSame([self::VENDOR_COUPON], $codes[AnalyticsPeriod::SCOPE_VENDOR]);
        $this->assertSame($totals[AnalyticsPeriod::SCOPE_ALL], $totals[AnalyticsPeriod::SCOPE_ADMIN] + $totals[AnalyticsPeriod::SCOPE_VENDOR]);
    }

    public function test_deal_figures_follow_the_order_seller_and_the_list_keeps_an_admin_deal_that_vendor_orders_used(): void
    {
        $flashOrders = [];
        $clearanceOrders = [];
        $overallOrders = [];

        foreach (self::SCOPES as $scope) {
            $data = $this->viewData(controller: PromotionalDealsController::class, uri: '/admin/analytics/deals', scope: $scope);
            $rows = collect($data['deals']->items());
            $overallOrders[$scope] = $data['overall']['orders'];
            $flashOrders[$scope] = $rows->firstWhere('title', self::FLASH_DEAL_TITLE)['orders'] ?? null;
            $clearanceOrders[$scope] = $rows->where('type', PromotionType::CLEARANCE)->sum(fn (array $row): int => (int) $row['orders']);
        }

        $this->assertSame([AnalyticsPeriod::SCOPE_ALL => '3', AnalyticsPeriod::SCOPE_ADMIN => '1', AnalyticsPeriod::SCOPE_VENDOR => '2'], $overallOrders);
        $this->assertSame([AnalyticsPeriod::SCOPE_ALL => '2', AnalyticsPeriod::SCOPE_ADMIN => '1', AnalyticsPeriod::SCOPE_VENDOR => '1'], $flashOrders);
        $this->assertSame([AnalyticsPeriod::SCOPE_ALL => 1, AnalyticsPeriod::SCOPE_ADMIN => 0, AnalyticsPeriod::SCOPE_VENDOR => 1], $clearanceOrders);
    }

    public function test_marketing_figures_follow_the_order_seller_and_promotion_counts_follow_the_creator(): void
    {
        $orders = $this->kpiValuesByScope(controller: MarketingOverviewController::class, uri: '/admin/analytics/marketing', label: 'Promotional orders');
        $this->assertSame([AnalyticsPeriod::SCOPE_ALL => '6', AnalyticsPeriod::SCOPE_ADMIN => '2', AnalyticsPeriod::SCOPE_VENDOR => '4'], $orders);

        $promotions = array_map(fn (string $value): int => (int) str_replace(',', '', $value), $this->kpiValuesByScope(controller: MarketingOverviewController::class, uri: '/admin/analytics/marketing', label: 'Total promotions'));
        $this->assertSame($promotions[AnalyticsPeriod::SCOPE_ALL], $promotions[AnalyticsPeriod::SCOPE_ADMIN] + $promotions[AnalyticsPeriod::SCOPE_VENDOR]);
    }

    public function test_the_chosen_scope_stays_in_the_header_the_export_link_and_the_export(): void
    {
        $html = $this->actingAs($this->superAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.analytics.coupon-performance', $this->period() + ['scope' => AnalyticsPeriod::SCOPE_VENDOR, 'search' => self::COUPON_SEARCH]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<option value="vendor"\s+selected>Vendors<\/option>/', $html);
        $this->assertStringContainsString('In-house</option>', $html);
        $this->assertMatchesRegularExpression('/coupons\/export\?[^"]*scope=vendor/', $html);

        $this->useRequest(uri: '/admin/analytics/coupons/export', scope: AnalyticsPeriod::SCOPE_VENDOR, query: ['search' => self::COUPON_SEARCH]);
        $controller = app(CouponPerformanceController::class);
        $this->assertSame(AnalyticsPeriod::SCOPE_VENDOR, $controller->exportParameters(request: app(MarketingFilterRequest::class))['scope']);
        $this->assertSame(1, $controller->exportRowCount(request: app(MarketingFilterRequest::class)));
        $this->assertStringContainsString('Vendors', $controller->exportDetails(request: app(MarketingFilterRequest::class))->view()->render());
    }

    public function test_an_unknown_scope_is_refused(): void
    {
        $this->actingAs($this->superAdmin(), 'admin')
            ->get(route('admin.analytics.discount-performance', $this->period() + ['scope' => 'everyone']))
            ->assertSessionHasErrors('scope');
    }

    private function kpiValuesByScope(string $controller, string $uri, string $label): array
    {
        $values = [];

        foreach (self::SCOPES as $scope) {
            $values[$scope] = collect($this->viewData(controller: $controller, uri: $uri, scope: $scope)['kpis'])->firstWhere('label', $label)['value'];
        }

        return $values;
    }

    private function viewData(string $controller, string $uri, string $scope, array $query = []): array
    {
        $this->useRequest(uri: $uri, scope: $scope, query: $query);
        $isMarketing = $controller === MarketingOverviewController::class;
        $request = app($this->requestClassOf(controller: $controller));

        return app($controller)->index($request, ...($isMarketing ? [app(CouponAnalyticsService::class)] : []))->getData();
    }

    private function useRequest(string $uri, string $scope, array $query = []): void
    {
        $this->actingAs($this->superAdmin(), 'admin');
        $this->app->instance('request', Request::create($uri, 'GET', $this->period() + ['scope' => $scope] + $query));
    }

    private function seedPromotions(): void
    {
        $this->flashDealId = (int) DB::table('flash_deals')->insertGetId([
            'title' => self::FLASH_DEAL_TITLE, 'start_date' => '2031-03-01', 'end_date' => '2031-03-31', 'status' => 1, 'featured' => 0,
            'deal_type' => DealType::FLASH, 'slug' => 'scope-flash-990502', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
        $this->vendorSetupId = (int) DB::table('stock_clearance_setups')->insertGetId([
            'setup_by' => StockClearanceSetupService::SETUP_BY_VENDOR, 'user_id' => self::SELLER_ID, 'shop_id' => 0, 'is_active' => 1,
            'discount_type' => 'flat', 'discount_amount' => 10, 'duration_start_date' => '2031-03-01 00:00:00', 'duration_end_date' => '2031-03-31 23:59:59',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);

        foreach ([self::IN_HOUSE_COUPON => [CouponService::ADDED_BY_ADMIN, 0], self::VENDOR_COUPON => [CouponService::ADDED_BY_SELLER, self::SELLER_ID]] as $code => [$addedBy, $sellerId]) {
            DB::table('coupons')->insert([
                'added_by' => $addedBy, 'business_module' => 'retail', 'coupon_type' => CouponService::TYPE_DISCOUNT_ON_PURCHASE, 'coupon_bearer' => CouponService::BEARER_INHOUSE,
                'seller_id' => $sellerId, 'customer_id' => 0, 'title' => $code, 'code' => $code, 'start_date' => '2031-03-01', 'expire_date' => '2031-03-31',
                'min_purchase' => 0, 'max_discount' => 0, 'discount' => 5, 'discount_type' => CouponService::DISCOUNT_TYPE_AMOUNT, 'status' => 1, 'limit' => 100,
                'created_at' => '2031-03-01 00:00:00', 'updated_at' => '2031-03-01 00:00:00',
            ]);
        }
    }

    private function seedOrders(): void
    {
        $flash = ['promotion_type' => PromotionType::PRODUCT_DISCOUNT, 'deal_type' => DealExposureType::FLASH, 'deal_id' => $this->flashDealId, 'deal_title' => self::FLASH_DEAL_TITLE];

        $this->line(orderId: $this->order(sellerIs: OrderService::SELLER_IS_ADMIN, amount: 100, couponCode: self::IN_HOUSE_COUPON), price: 110, discount: 0, attribution: []);
        $this->line(orderId: $this->order(sellerIs: OrderService::SELLER_IS_ADMIN, amount: 80, couponCode: null), price: 100, discount: 20, attribution: $flash);
        $this->line(orderId: $this->order(sellerIs: OrderService::SELLER_IS_SELLER, amount: 50, couponCode: self::IN_HOUSE_COUPON), price: 55, discount: 0, attribution: []);
        $this->line(orderId: $this->order(sellerIs: OrderService::SELLER_IS_SELLER, amount: 60, couponCode: null), price: 70, discount: 10, attribution: $flash);
        $this->line(orderId: $this->order(sellerIs: OrderService::SELLER_IS_SELLER, amount: 30, couponCode: null), price: 40, discount: 10, attribution: ['promotion_type' => PromotionType::CLEARANCE, 'promotion_id' => $this->vendorSetupId]);
        $this->line(orderId: $this->order(sellerIs: OrderService::SELLER_IS_SELLER, amount: 45, couponCode: self::VENDOR_COUPON), price: 50, discount: 0, attribution: []);
    }

    private function order(string $sellerIs, float $amount, ?string $couponCode): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 990511, 'is_guest' => 0, 'seller_id' => $sellerIs === OrderService::SELLER_IS_ADMIN ? 1 : self::SELLER_ID, 'seller_is' => $sellerIs,
            'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => $amount, 'coupon_code' => $couponCode, 'discount_amount' => $couponCode === null ? 0 : 5, 'extra_discount' => 0, 'is_shipping_free' => 0,
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function line(int $orderId, float $price, float $discount, array $attribution): void
    {
        DB::table('order_details')->insert([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => 1, 'price' => $price,
            'tax' => 0, 'discount' => $discount, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ] + $attribution);
    }

    private function period(): array
    {
        return ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-03-12', 'to' => '2031-03-12'];
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }

    private function requestClassOf(string $controller): string
    {
        return (new ReflectionMethod($controller, 'index'))->getParameters()[0]->getType()->getName();
    }
}
