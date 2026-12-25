<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Enums\LedgerAccount;
use App\Exports\Analytics\ProductDetailsExport;
use App\Models\RefundRequest;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\EarningReportService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\VendorTaxReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReportFigureRulesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990002;

    private const ORDER_DATE = '2031-05-10 12:00:00';

    private const EXPENSE_ACCOUNT_PREFIX = '5';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_free_delivery_coupons_are_counted_and_the_free_shipping_rule_is_left_out(): void
    {
        $this->order(attributes: ['coupon_code' => 'SHIPFREE', 'discount_amount' => 15, 'discount_type' => 'coupon_discount']);
        $this->order(attributes: ['coupon_code' => 'TENOFF', 'discount_amount' => 10, 'discount_type' => 'coupon_discount']);
        $this->order(attributes: ['extra_discount' => 20, 'extra_discount_type' => OrderAnalyticsService::EXTRA_DISCOUNT_TYPE_FREE_SHIPPING, 'is_shipping_free' => 1]);
        $service = app(OrderAnalyticsService::class);

        $freeDelivery = $service->getCouponDiscountTotals(from: $this->periodStart(), to: $this->periodEnd(), couponCodes: ['SHIPFREE'], sellerId: self::SELLER_ID);

        $this->assertSame(1, $freeDelivery['orders']);
        $this->assertSame(15.0, $freeDelivery['discount']);
        $this->assertSame([], $service->getExtraDiscountByType(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID, excludedTypes: [OrderAnalyticsService::EXTRA_DISCOUNT_TYPE_FREE_SHIPPING]));
        $this->assertSame(1, $service->getDiscountedOrderSummary(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID, excludedExtraTypes: [OrderAnalyticsService::EXTRA_DISCOUNT_TYPE_FREE_SHIPPING], couponCodes: ['SHIPFREE'])['orders']);
    }

    public function test_orders_influenced_counts_only_lines_saved_with_a_flash_or_featured_deal(): void
    {
        $this->line(orderId: $this->order(), attributes: ['deal_type' => DealExposureType::FLASH]);
        $this->line(orderId: $this->order(), attributes: ['deal_type' => DealExposureType::FEATURED]);
        $this->line(orderId: $this->order(), attributes: ['deal_type' => DealExposureType::DEAL_OF_THE_DAY]);
        $this->line(orderId: $this->order());

        $totals = app(OrderDetailAnalyticsService::class)->getAttributionTotals(from: $this->periodStart(), to: $this->periodEnd(), dimension: OrderDetailAnalyticsService::ATTRIBUTION_DEAL, types: [DealExposureType::FLASH, DealExposureType::FEATURED], sellerId: self::SELLER_ID);

        $this->assertSame(2, $totals['orders']);
    }

    public function test_campaign_orders_and_sales_are_grouped_by_the_campaign_saved_on_the_line(): void
    {
        $this->line(orderId: $this->order(), attributes: ['campaign_id' => 71, 'price' => 50, 'qty' => 2]);
        $this->line(orderId: $this->order(), attributes: ['campaign_id' => 71, 'price' => 30, 'qty' => 1]);
        $this->line(orderId: $this->order(), attributes: ['campaign_id' => 72, 'price' => 40, 'qty' => 1]);
        $this->line(orderId: $this->order(), attributes: ['price' => 99, 'qty' => 1]);

        $totals = app(OrderDetailAnalyticsService::class)->getCampaignTotalsById(from: $this->periodStart(), to: $this->periodEnd(), sellerId: self::SELLER_ID);

        $this->assertSame(['orders' => 2, 'sales' => 130.0], $totals[71]);
        $this->assertSame(['orders' => 1, 'sales' => 40.0], $totals[72]);
        $this->assertCount(2, $totals);
    }

    public function test_a_vendor_stock_limit_replaces_the_global_limit_for_that_vendors_products(): void
    {
        $productId = $this->requireFixture(DB::table('products')->where('product_type', 'physical')->where('business_module', BusinessModule::RETAIL)->value('id'), 'physical product');
        $sellerId = $this->requireFixture(DB::table('sellers')->value('id'), 'seller');
        DB::table('products')->where('user_id', $sellerId)->where('added_by', 'seller')->update(['user_id' => self::SELLER_ID]);
        DB::table('products')->where('id', $productId)->update(['added_by' => 'seller', 'user_id' => $sellerId, 'current_stock' => 8]);
        DB::table('products_retail')->where('product_id', $productId)->update(['lowest_variation_stock' => null]);
        $service = app(ProductAnalyticsService::class);

        DB::table('sellers')->where('id', $sellerId)->update(['stock_limit' => 0]);
        $withGlobalLimit = $service->getStockRiskByVendor(stockLimit: 5)[(string) $sellerId];
        DB::table('sellers')->where('id', $sellerId)->update(['stock_limit' => 10]);
        $withVendorLimit = $service->getStockRiskByVendor(stockLimit: 5)[(string) $sellerId];

        $this->assertSame(0, $withGlobalLimit[ProductAnalyticsService::STOCK_BAND_LOW]);
        $this->assertSame(1, $withVendorLimit[ProductAnalyticsService::STOCK_BAND_LOW]);
    }

    public function test_generating_the_same_tax_report_again_refreshes_one_saved_row(): void
    {
        $service = app(VendorTaxReportService::class);
        $settings = ['seller_id' => self::SELLER_ID, 'from_date' => '2031-04-01', 'to_date' => '2031-06-30', 'business_module' => 'all', 'group_by' => 'month'];

        $service->updateOrInsert(params: $settings, data: []);
        $service->updateOrInsert(params: $settings, data: []);
        $service->updateOrInsert(params: ['group_by' => 'category'] + $settings, data: []);

        $this->assertSame(2, $service->getList(dataLimit: 10, filters: ['seller_id' => self::SELLER_ID])->total());
        $this->assertSame(0, $service->getList(dataLimit: 10, filters: ['seller_id' => self::SELLER_ID + 1])->total());
    }

    public function test_a_ledger_refund_never_posts_to_an_expense_account(): void
    {
        $refund = ['amount' => 100, 'tax' => 10, 'admin_commission_share' => 20, 'seller_id' => self::SELLER_ID, 'customer_party' => [LedgerAccount::PARTY_CUSTOMER, 1], 'to_wallet' => false];
        $service = app(LedgerPostingService::class);

        $inHouseAccounts = array_column($service->buildRefundLines(refund: $refund + ['seller_is' => LedgerPostingService::OWNER_ADMIN]), 'account');
        $vendorAccounts = array_column($service->buildRefundLines(refund: $refund + ['seller_is' => LedgerPostingService::OWNER_VENDOR]), 'account');

        $this->assertContains(LedgerAccount::INHOUSE_SALES, $inHouseAccounts);
        $this->assertContains(LedgerAccount::PAYABLE_TO_VENDORS, $vendorAccounts);
        foreach ([...$inHouseAccounts, ...$vendorAccounts] as $account) {
            $this->assertStringStartsNotWith(self::EXPENSE_ACCOUNT_PREFIX, $account);
        }
    }

    public function test_a_legacy_refund_lowers_earnings_once_and_leaves_expenses_alone(): void
    {
        $earnings = fn (): float => (float) app(EarningReportService::class)->getAdminEarningReport(dateType: 'custom_date', from: '2031-05-10', to: '2031-05-10')['summary']['total_earning'];
        $expenses = fn (): float => (float) app(ExpenseTransactionReportService::class)->getExpenseSummary(dateType: 'custom_date', from: '2031-05-10', to: '2031-05-10')['total_expense'];
        $orderId = $this->order(attributes: ['seller_id' => 0, 'seller_is' => 'admin', 'business_module' => BusinessModule::RETAIL]);
        $lineId = $this->line(orderId: $orderId);
        $earningsBefore = $earnings();
        $expensesBefore = $expenses();

        DB::table('refund_requests')->insert([
            'order_details_id' => $lineId, 'customer_id' => 1, 'status' => 'refunded', 'amount' => 40, 'product_id' => 1,
            'order_id' => $orderId, 'refund_reason' => 'test', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
        CacheGroupObserver::forgetGroupsOf(model: RefundRequest::class);

        $this->assertEqualsWithDelta($earningsBefore - 40, $earnings(), 0.001);
        $this->assertEqualsWithDelta($expensesBefore, $expenses(), 0.001);
    }

    public function test_the_product_details_export_has_no_revenue_column(): void
    {
        $headers = (new ProductDetailsExport(rows: [], filters: []))->view()->getData()['sections'][0]['headers'];

        $this->assertContains(translate('Sales'), $headers);
        $this->assertNotContains(translate('Revenue'), $headers);
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->startOfDay();
    }

    private function periodEnd(): Carbon
    {
        return Carbon::parse(self::ORDER_DATE)->endOfDay();
    }

    private function order(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller',
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => 100, 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }

    private function line(int $orderId, array $attributes = []): int
    {
        return DB::table('order_details')->insertGetId($attributes + [
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => 1, 'price' => 100,
            'tax' => 0, 'discount' => 0, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);
    }
}
