<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Models\Admin;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\OrderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class OwnershipScopeFilterTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 9310011;

    private const VENDOR_PRODUCT_ID = 9310021;

    private const INHOUSE_PRODUCT_ID = 9310022;

    private const MODULE = 'retail';

    public static function scopedPages(): array
    {
        return [
            'sales overview' => ['admin.analytics.sales-overview', 'admin.analytics.sales-overview.overview-export'],
            'order overview' => ['admin.analytics.order-overview', 'admin.analytics.order-overview.overview-export'],
            'product overview' => ['admin.analytics.product-overview', 'admin.analytics.product-overview.overview-export'],
            'stock health' => ['admin.analytics.stock-health', 'admin.analytics.stock-health.overview-export'],
        ];
    }

    #[Test]
    public function the_scope_splits_order_figures_between_in_house_and_vendor_orders(): void
    {
        [$from, $to] = $this->seedOrders();
        $summary = app(OrderDailySummaryAnalyticsService::class);

        $all = $summary->getSalesSummary(from: $from, to: $to, businessModule: self::MODULE);
        $inHouse = $summary->getSalesSummary(from: $from, to: $to, businessModule: self::MODULE, sellerIs: OrderService::SELLER_IS_ADMIN);
        $vendor = $summary->getSalesSummary(from: $from, to: $to, businessModule: self::MODULE, sellerIs: OrderService::SELLER_IS_SELLER);

        $this->assertSame(['total_sales' => 30.0, 'total_orders' => 1], $inHouse);
        $this->assertSame(['total_sales' => 40.0, 'total_orders' => 2], $vendor);
        $this->assertSame($inHouse['total_orders'] + $vendor['total_orders'], $all['total_orders']);
        $this->assertEqualsWithDelta($inHouse['total_sales'] + $vendor['total_sales'], $all['total_sales'], 0.001);
        $this->assertSame([OrderService::SELLER_IS_ADMIN], array_keys($summary->getOrderCountsByStore(from: $from, to: $to, businessModule: self::MODULE, sellerIs: OrderService::SELLER_IS_ADMIN)));
        $this->assertSame([self::SELLER_ID], array_keys($summary->getSalesByStore(from: $from, to: $to, businessModule: self::MODULE, sellerIs: OrderService::SELLER_IS_SELLER)));
    }

    #[Test]
    public function the_scope_splits_product_lines_order_lists_and_sales_details(): void
    {
        [$from, $to] = $this->seedOrders();

        $vendorProducts = app(OrderProductDailySummaryAnalyticsService::class)->getProductSalesTotals(from: $from, to: $to, businessModule: self::MODULE, sellerIs: OrderService::SELLER_IS_SELLER);
        $inHouseOrders = app(OrderAnalyticsService::class)->getPeriodOrderList(from: $from, to: $to, businessModule: self::MODULE, searchValue: null, sortBy: null, direction: 'desc', sellerIs: OrderService::SELLER_IS_ADMIN);
        $vendorLines = app(OrderDetailAnalyticsService::class)->getSalesDetails(from: $from, to: $to, businessModule: self::MODULE, searchValue: null, sortBy: null, direction: 'desc', sellerIs: OrderService::SELLER_IS_SELLER);

        $this->assertSame([self::VENDOR_PRODUCT_ID], array_keys($vendorProducts));
        $this->assertSame([OrderService::SELLER_IS_ADMIN], array_values(array_unique(array_map(fn ($order): string => $order->seller_is, $inHouseOrders->items()))));
        $this->assertSame(2, $vendorLines->total());
    }

    #[Test]
    #[DataProvider('scopedPages')]
    public function every_scoped_page_shows_the_ownership_filter_and_answers_each_scope(string $pageRoute, string $overviewExportRoute): void
    {
        $this->signInAdmin();

        foreach (['all', 'admin', 'vendor'] as $scope) {
            $response = $this->get(route($pageRoute, ['scope' => $scope]));

            $response->assertOk();
            $response->assertSee('name="scope"', false);
            $response->assertSee('value="'.$scope.'" selected', false);
            $this->get(route($overviewExportRoute, ['scope' => $scope]))->assertOk();
        }
    }

    public static function scopedSummaryPages(): array
    {
        return [
            'business overview' => ['admin.analytics.business-overview'],
            'module performance' => ['admin.analytics.module-performance'],
        ];
    }

    #[Test]
    #[DataProvider('scopedSummaryPages')]
    public function every_summary_page_shows_the_ownership_filter_and_answers_each_scope(string $pageRoute): void
    {
        $this->signInAdmin();

        foreach (['all', 'admin', 'vendor'] as $scope) {
            $response = $this->get(route($pageRoute, ['scope' => $scope]));

            $response->assertOk();
            $response->assertSee('name="scope"', false);
            $response->assertSee('value="'.$scope.'" selected', false);
        }

        $this->get(route($pageRoute, ['scope' => 'everyone']))->assertSessionHasErrors('scope');
    }

    #[Test]
    public function the_business_overview_export_answers_each_scope(): void
    {
        $this->signInAdmin();

        foreach (['all', 'admin', 'vendor'] as $scope) {
            $this->get(route('admin.analytics.business-overview.export', ['scope' => $scope]))->assertOk();
        }
    }

    #[Test]
    public function module_performance_splits_sales_between_in_house_and_vendors(): void
    {
        [$from, $to] = $this->seedOrders();
        $this->signInAdmin();
        $filters = ['period' => AnalyticsPeriod::CUSTOM, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'business_module' => self::MODULE];
        $sales = fn (string $scope): float => (float) $this->get(route('admin.analytics.module-performance', $filters + ['scope' => $scope]))->assertOk()->viewData('guide')['breakdowns'][0]['check']['total'];

        $this->assertEqualsWithDelta($sales('admin') + $sales('vendor'), $sales('all'), 0.001);
        $this->assertGreaterThan(0, $sales('vendor'));
    }

    #[Test]
    public function business_overview_platform_earnings_match_the_earnings_page(): void
    {
        $this->signInAdmin();
        $filters = ['period' => 'this_year'];
        $earnings = $this->get(route('admin.analytics.earnings-overview', $filters))->assertOk()->viewData('summary');
        $business = $this->get(route('admin.analytics.business-overview', $filters))->assertOk();
        $kpis = array_column($business->viewData('kpis'), null, 'key');
        $financial = array_column($business->viewData('financial'), null, 'key');

        $this->assertSame($earnings[0]['title'], $kpis['earnings']['full_value']);
        $this->assertSame($earnings[0]['title'], $financial['earnings']['full_value']);
        $this->assertSame($earnings[1]['title'], $financial['admin']['full_value']);
    }

    #[Test]
    public function business_overview_platform_earnings_leave_vendor_earnings_out_under_in_house(): void
    {
        $this->signInAdmin();
        $financial = array_column($this->get(route('admin.analytics.business-overview', ['period' => 'this_year', 'scope' => 'admin']))->assertOk()->viewData('financial'), null, 'key');

        $this->assertSame($financial['admin']['full_value'], $financial['earnings']['full_value']);
    }

    #[Test]
    public function business_overview_platform_earnings_note_follows_the_scope(): void
    {
        $this->signInAdmin();
        $note = fn (string $scope): ?string => array_column($this->get(route('admin.analytics.business-overview', ['period' => 'this_year', 'scope' => $scope]))->assertOk()->viewData('kpis'), null, 'key')['earnings']['note'];

        $this->assertSame('Admin plus vendor earnings', $note('all'));
        $this->assertSame('Admin earnings from in-house sales', $note('admin'));
        $this->assertSame('Admin plus vendor earnings from vendor sales', $note('vendor'));
    }

    public static function scopedMoneyPages(): array
    {
        return [
            'financial overview' => ['admin.analytics.financial-overview'],
            'expenses' => ['admin.analytics.expenses-overview'],
            'profit and loss' => ['admin.analytics.profit-loss-overview'],
            'transactions' => ['admin.analytics.transaction-overview'],
            'tax overview' => ['admin.analytics.tax-overview'],
        ];
    }

    #[Test]
    #[DataProvider('scopedMoneyPages')]
    public function every_money_page_answers_each_scope(string $pageRoute): void
    {
        $this->signInAdmin();

        foreach (['all', 'admin', 'vendor'] as $scope) {
            $this->get(route($pageRoute, ['scope' => $scope, 'period' => 'this_year']))->assertOk();
        }
    }

    #[Test]
    #[DataProvider('scopedPages')]
    public function an_unknown_scope_is_refused(string $pageRoute): void
    {
        $this->signInAdmin();

        $this->get(route($pageRoute, ['scope' => 'everyone']))->assertSessionHasErrors('scope');
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }

    private function seedOrders(): array
    {
        Cache::flush();
        $createdAt = '2001-05-10 10:00:00';
        $this->orderWithLine(sellerIs: OrderService::SELLER_IS_ADMIN, sellerId: 1, productId: self::INHOUSE_PRODUCT_ID, amount: 30, createdAt: $createdAt);
        $this->orderWithLine(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::SELLER_ID, productId: self::VENDOR_PRODUCT_ID, amount: 15, createdAt: $createdAt);
        $this->orderWithLine(sellerIs: OrderService::SELLER_IS_SELLER, sellerId: self::SELLER_ID, productId: self::VENDOR_PRODUCT_ID, amount: 25, createdAt: $createdAt);

        return [Carbon::parse('2001-05-01 00:00:00'), Carbon::parse('2001-05-31 23:59:59')];
    }

    private function orderWithLine(string $sellerIs, int $sellerId, int $productId, float $amount, string $createdAt): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => self::MODULE,
            'order_amount' => $amount,
            'admin_commission' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => $productId,
            'seller_id' => $sellerId,
            'product_details' => json_encode(['id' => $productId, 'name' => 'Scope filter product', 'purchase_price' => 0]),
            'qty' => 1,
            'price' => $amount,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => 'paid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 0,
            'refund_request' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
