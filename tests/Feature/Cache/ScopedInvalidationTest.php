<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\AdminDashboardBuilder;
use App\Services\New\CustomerService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\ProductPortfolioCountService;
use App\Services\New\ProductRetailService;
use App\Services\New\VendorWalletService;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScopedInvalidationTest extends TestCase
{
    use DatabaseTransactions;

    private const VERSION_KEY_PREFIX = AppCache::PREFIX.'ver:';

    private array $rotatedGroups = [];

    private array $summaryCountsSeenAtReportRotation = [];

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::groupVersions(...CacheGroup::ALL);

        Event::listen(KeyWritten::class, function (KeyWritten $event): void {
            if (str_starts_with($event->key, self::VERSION_KEY_PREFIX)) {
                $this->rotatedGroups[] = substr($event->key, strlen(self::VERSION_KEY_PREFIX));
            }
        });
    }

    public function test_editing_a_category_refreshes_only_the_category_caches(): void
    {
        $category = Category::query()->findOrFail($this->insertCategory());

        $rotated = $this->rotationsDuring(fn () => $category->update(['name' => 'Renamed category']));

        $this->assertSame([CacheGroup::CATEGORIES], $rotated, 'A category edit must leave brands, attributes, taxonomy, products and reports cached.');
    }

    public function test_a_brand_name_edit_leaves_categories_and_products_cached_but_a_status_change_refreshes_products(): void
    {
        $brand = Brand::query()->findOrFail($this->insertBrand());

        $this->assertSame([CacheGroup::BRANDS], $this->rotationsDuring(fn () => $brand->update(['name' => 'Renamed brand'])));

        $rotated = $this->rotationsDuring(fn () => $brand->update(['status' => 0]));

        $this->assertEqualsCanonicalizing([CacheGroup::BRANDS, CacheGroup::PRODUCTS], $rotated, 'A brand status change hides or shows its products, so product lists rebuild too.');
        $this->assertNotContains(CacheGroup::CATEGORIES, $rotated);
    }

    public function test_a_vendor_order_refreshes_admin_reports_and_only_that_vendors_reports(): void
    {
        $vendorId = $this->createVendor();
        $otherVendorId = $this->createVendor();

        $rotated = $this->rotationsDuring(fn () => $this->createOrder(vendorId: $vendorId));

        $this->assertContains(CacheGroup::REPORTS, $rotated);
        $this->assertContains(CacheGroup::vendorReports(vendorId: $vendorId), $rotated);
        $this->assertNotContains(CacheGroup::vendorReports(vendorId: $otherVendorId), $rotated, 'Another vendor\'s dashboard must stay cached.');
        $this->assertNotContains(CacheGroup::VENDOR_REPORTS, $rotated, 'A single vendor\'s order must not clear every vendor.');
    }

    public function test_an_in_house_order_refreshes_admin_reports_and_no_vendor_reports(): void
    {
        $rotated = $this->rotationsDuring(fn () => $this->createOrder(vendorId: null));

        $this->assertContains(CacheGroup::REPORTS, $rotated);
        $this->assertSame([], array_values(array_filter($rotated, fn (string $group): bool => str_starts_with($group, CacheGroup::VENDOR_REPORTS))));
    }

    public function test_a_vendor_scope_entry_is_rebuilt_after_its_vendor_changes_and_kept_for_another_vendor(): void
    {
        $vendorId = $this->createVendor();
        $otherVendorId = $this->createVendor();
        $builds = [];
        $read = function (int $id) use (&$builds): string {
            return AppCache::rememberStale(group: CacheGroup::vendorReports(vendorId: $id), key: 'probes.vendor-scope', build: function () use ($id, &$builds): string {
                $builds[$id] = ($builds[$id] ?? 0) + 1;

                return 'built-'.$builds[$id];
            });
        };

        $read($vendorId);
        $read($otherVendorId);

        $this->createOrder(vendorId: $vendorId);
        RequestMemo::flush();

        $this->assertSame('built-2', $read($vendorId));
        $this->assertSame('built-1', $read($otherVendorId));

        AppCache::forgetGroup(CacheGroup::VENDOR_REPORTS);
        RequestMemo::flush();

        $this->assertSame('built-2', $read($otherVendorId), 'Clearing the vendor-reports family must clear every vendor.');
    }

    public function test_clearing_a_report_group_from_the_console_also_clears_its_owner_scopes(): void
    {
        $vendorId = $this->createVendor();

        $rotated = $this->rotationsDuring(fn () => $this->artisan('appcache:clear', ['group' => CacheGroup::REPORTS])->assertSuccessful());

        $this->assertContains(CacheGroup::REPORTS, $rotated);
        $this->assertContains(CacheGroup::VENDOR_REPORTS, $rotated, 'Clearing reports must reach every vendor dashboard too.');
        $this->assertContains(CacheGroup::AUCTION_OWNER_REPORTS, $this->rotationsDuring(fn () => $this->artisan('appcache:clear', ['group' => CacheGroup::AUCTION_REPORTS])->assertSuccessful()));
        $this->assertNotContains(CacheGroup::vendorReports(vendorId: $vendorId), $rotated);
    }

    public function test_a_withdraw_request_refreshes_the_top_vendors_by_earning(): void
    {
        $vendorId = $this->createVendor();
        DB::table('seller_wallets')->insert(['seller_id' => $vendorId, 'total_earning' => 100, 'withdrawn' => 0, 'commission_given' => 0, 'pending_withdraw' => 0, 'delivery_charge_earned' => 0, 'collected_cash' => 0]);

        $rotated = $this->rotationsDuring(fn () => app(VendorWalletService::class)->reserveWithdraw(sellerId: $vendorId, amount: 10));

        $this->assertSame([CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS], $rotated);
    }

    public function test_an_order_edit_written_with_the_query_builder_refreshes_reports_for_its_vendor(): void
    {
        $vendorId = $this->createVendor();
        $orderId = $this->createOrder(vendorId: $vendorId);
        DB::table('order_details')->insert([
            ['order_id' => $orderId, 'product_id' => 1, 'seller_id' => $vendorId, 'qty' => 1, 'price' => 5],
            ['order_id' => $orderId, 'product_id' => 2, 'seller_id' => $vendorId, 'qty' => 1, 'price' => 5],
        ]);
        $keptLineId = (int) DB::table('order_details')->where('order_id', $orderId)->min('id');

        $orderRotations = $this->rotationsDuring(fn () => app(OrderService::class)->updateWhere(params: ['id' => $orderId], data: ['order_amount' => 5]));
        $lineRotations = $this->rotationsDuring(fn () => app(OrderDetailService::class)->deleteLinesExcept(orderId: $orderId, keepIds: [$keptLineId]));

        foreach (['order' => $orderRotations, 'removed line' => $lineRotations] as $label => $rotated) {
            $this->assertContains(CacheGroup::REPORTS, $rotated, "An edited {$label} must refresh admin reports.");
            $this->assertContains(CacheGroup::vendorReports(vendorId: $vendorId), $rotated, "An edited {$label} must refresh its vendor's reports.");
        }
    }

    public function test_reports_are_refreshed_again_after_a_past_day_summary_is_rebuilt(): void
    {
        $vendorId = $this->createVendor();
        $yesterday = Carbon::yesterday()->setTime(10, 0);
        $orderId = $this->createOrder(vendorId: $vendorId, createdAt: $yesterday);

        Event::listen(KeyWritten::class, function (KeyWritten $event) use ($vendorId, $yesterday): void {
            if ($event->key === self::VERSION_KEY_PREFIX.CacheGroup::REPORTS) {
                $this->summaryCountsSeenAtReportRotation[] = (int) DB::table('order_daily_summaries')
                    ->where('summary_date', $yesterday->toDateString())
                    ->where('seller_id', $vendorId)
                    ->where('order_status', OrderService::STATUS_DELIVERED)
                    ->sum('order_count');
            }
        });

        Order::query()->findOrFail($orderId)->update(['order_status' => OrderService::STATUS_DELIVERED]);

        $this->assertNotEmpty($this->summaryCountsSeenAtReportRotation);
        $this->assertSame(1, last($this->summaryCountsSeenAtReportRotation), 'The last report refresh must happen after the summary already counts the change.');
    }

    public function test_product_portfolio_counts_follow_creates_status_changes_and_stock_sales_at_once(): void
    {
        $portfolio = app(ProductPortfolioCountService::class);
        $this->insertProduct(stock: 5);
        $portfolio->rebuild();
        $before = $portfolio->getCounts(businessModule: BusinessModule::RETAIL);

        $productId = $this->createProduct(stock: 2);
        $afterCreate = $portfolio->getCounts(businessModule: BusinessModule::RETAIL);

        app(ProductRetailService::class)->updateStatus(id: $productId, status: false);
        $afterDeactivate = $portfolio->getCounts(businessModule: BusinessModule::RETAIL);

        app(ProductRetailService::class)->updateStatus(id: $productId, status: true);
        app(ProductRetailService::class)->deductStockForOrderItem(product: ['id' => $productId, 'product_type' => 'physical'], variant: null, quantity: 2);
        $afterSellOut = $portfolio->getCounts(businessModule: BusinessModule::RETAIL);

        $this->assertSame($before['total'] + 1, $afterCreate['total']);
        $this->assertSame($before['active'] + 1, $afterCreate['active']);
        $this->assertSame($before['inactive'] + 1, $afterDeactivate['inactive']);
        $this->assertSame($before['active'], $afterDeactivate['active']);
        $this->assertSame($before['out_of_stock'] + 1, $afterSellOut['out_of_stock'], 'Selling the last unit must show as out of stock without waiting for a rebuild.');
        $this->assertSame($afterSellOut, $this->rebuiltCounts(portfolio: $portfolio), 'The kept counts must match a full rebuild.');
    }

    public function test_blocking_a_customer_refreshes_the_top_customers(): void
    {
        $customerId = $this->createCustomer();

        $this->assertSame([CacheGroup::CUSTOMER_REPORTS], $this->rotationsDuring(fn () => app(CustomerService::class)->updateStatus(id: $customerId, status: false)));
    }

    public function test_an_exchange_rate_change_refreshes_chart_amounts_but_a_currency_rename_does_not(): void
    {
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Probe', 'symbol' => 'P', 'code' => 'PRB', 'exchange_rate' => 2, 'status' => 1]);
        $currency = Currency::query()->findOrFail($currencyId);

        $this->assertSame([CacheGroup::SETTINGS], $this->rotationsDuring(fn () => $currency->update(['name' => 'Renamed probe'])));
        $this->assertEqualsCanonicalizing([CacheGroup::SETTINGS, CacheGroup::REPORTS, CacheGroup::VENDOR_REPORTS, CacheGroup::CATALOG_REPORTS], $this->rotationsDuring(fn () => $currency->update(['exchange_rate' => 3])));
    }

    public function test_relative_period_figures_are_keyed_by_the_day(): void
    {
        app(AdminDashboardBuilder::class)->getOrderStatusFigures(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE);

        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::ORDER_STATUS_CACHE_GROUPS, key: AdminDashboardBuilder::ORDER_STATUS_CACHE_KEY, params: AdminDashboardBuilder::orderStatusCacheParams(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE)));

        $this->travel(1)->days();

        $this->assertNull(AppCache::get(group: AdminDashboardBuilder::ORDER_STATUS_CACHE_GROUPS, key: AdminDashboardBuilder::ORDER_STATUS_CACHE_KEY, params: AdminDashboardBuilder::orderStatusCacheParams(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE)), 'A new day must not reuse yesterday\'s "today" figures.');
    }

    private function rotationsDuring(Closure $write): array
    {
        $this->rotatedGroups = [];
        $write();

        return array_values(array_unique($this->rotatedGroups));
    }

    private function rebuiltCounts(ProductPortfolioCountService $portfolio): array
    {
        $portfolio->rebuild();

        return $portfolio->getCounts(businessModule: BusinessModule::RETAIL);
    }

    private function createVendor(): int
    {
        $vendor = (new Seller)->forceFill(['f_name' => 'Scoped', 'l_name' => 'Vendor', 'email' => $this->uniqueEmail(), 'phone' => $this->uniquePhone(), 'password' => 'secret', 'status' => 'approved']);
        $vendor->save();

        return (int) $vendor->id;
    }

    private function createCustomer(): int
    {
        $customer = (new User)->forceFill(['f_name' => 'Scoped', 'l_name' => 'Customer', 'email' => $this->uniqueEmail(), 'phone' => $this->uniquePhone(), 'password' => 'secret', 'referral_code' => Str::upper(Str::random(10)), 'is_active' => 1]);
        $customer->save();

        return (int) $customer->id;
    }

    private function createOrder(?int $vendorId, ?Carbon $createdAt = null): int
    {
        $order = (new Order)->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->createCustomer(),
            'is_guest' => 0,
            'seller_is' => $vendorId === null ? OrderService::SELLER_IS_ADMIN : OrderService::SELLER_IS_SELLER,
            'seller_id' => $vendorId ?? 1,
            'order_group_id' => 'scoped-invalidation-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_CONFIRMED,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => 10,
            'created_at' => $createdAt ?? now(),
        ]);
        $order->save();

        return (int) $order->id;
    }

    private function insertCategory(): int
    {
        return DB::table('categories')->insertGetId(['name' => 'Scoped category', 'slug' => 'scoped-category-'.Str::lower(Str::random(8)), 'parent_id' => 0, 'position' => 0, 'business_module' => BusinessModule::RETAIL]);
    }

    private function insertBrand(): int
    {
        return DB::table('brands')->insertGetId(['name' => 'Scoped brand', 'slug' => 'scoped-brand-'.Str::lower(Str::random(8)), 'status' => 1, 'business_module' => BusinessModule::RETAIL]);
    }

    private function insertProduct(int $stock): int
    {
        return DB::table('products')->insertGetId($this->productAttributes(stock: $stock));
    }

    private function createProduct(int $stock): int
    {
        $product = (new Product)->forceFill($this->productAttributes(stock: $stock));
        $product->save();

        return (int) $product->id;
    }

    private function productAttributes(int $stock): array
    {
        return [
            'name' => 'Scoped product',
            'slug' => 'scoped-product-'.Str::lower(Str::random(10)),
            'code' => Str::upper(Str::random(10)),
            'business_module' => BusinessModule::RETAIL,
            'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            'user_id' => 1,
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
            'status' => 1,
            'current_stock' => $stock,
            'unit_price' => 10,
        ];
    }

    private function uniqueEmail(): string
    {
        return 'scoped-invalidation-'.Str::lower(Str::random(12)).'@example.test';
    }

    private function uniquePhone(): string
    {
        return '01'.random_int(100000000, 999999999);
    }
}
