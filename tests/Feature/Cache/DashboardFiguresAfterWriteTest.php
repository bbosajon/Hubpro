<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\Seller;
use App\Models\SellerWallet;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\AdminDashboardBuilder;
use App\Services\New\Analytics\WishlistAnalyticsService;
use App\Services\New\OrderService;
use App\Services\New\WishlistService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

use function Illuminate\Support\defer;

class DashboardFiguresAfterWriteTest extends TestCase
{
    use DatabaseTransactions;

    private const PROBE_KEY = 'probes.dashboard-after-write';

    private const WISHLIST_PROBE_KEY = 'probes.dashboard-after-wishlist-write';

    private int $probeBuilds = 0;

    private int $wishlistProbeBuilds = 0;

    private int $readingProbeBuilds = 0;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public function test_a_new_order_shows_on_the_very_next_dashboard_view(): void
    {
        $before = $this->dashboardFigures();

        $this->createRetailOrder();

        $after = $this->dashboardFigures();

        $this->assertSame($before['order'] + 1, $after['order'], 'The first view after an order must count it.');
        $this->assertSame($before['confirmed'] + 1, $after['confirmed']);
        $this->assertCount(0, defer(), 'The figures must be rebuilt inline, not after the response.');
    }

    public function test_a_new_customer_shows_on_the_very_next_dashboard_view(): void
    {
        $before = $this->dashboardFigures();

        $this->createCustomer();

        $this->assertSame($before['customer'] + 1, $this->dashboardFigures()['customer']);
    }

    public function test_a_new_vendor_shows_on_the_very_next_dashboard_view(): void
    {
        $before = $this->dashboardFigures();

        (new Seller)->forceFill(['f_name' => 'Fresh', 'l_name' => 'Vendor', 'email' => $this->uniqueEmail(), 'phone' => $this->uniquePhone(), 'password' => 'secret'])->save();

        $this->assertSame($before['store'] + 1, $this->dashboardFigures()['store']);
    }

    public function test_a_delivery_man_write_refreshes_the_dashboard_figures(): void
    {
        $this->readProbe();
        $buildsBefore = $this->probeBuilds;

        (new DeliveryMan)->forceFill(['f_name' => 'Fresh', 'phone' => $this->uniquePhone(), 'password' => 'secret'])->save();
        $this->readProbe();

        $this->assertSame($buildsBefore + 1, $this->probeBuilds, 'A delivery man write must refresh the dashboard figures on the next view.');
    }

    public function test_review_and_customer_writes_refresh_only_the_figures_that_read_them(): void
    {
        $customer = $this->createCustomer();
        $productId = $this->createProduct();
        $writes = [
            'review' => [CacheGroup::REVIEW_REPORTS, fn () => (new Review)->forceFill(['customer_id' => $customer->id, 'product_id' => $productId, 'rating' => 5])->save()],
            'customer' => [CacheGroup::CUSTOMER_REPORTS, fn () => $this->createCustomer()],
        ];

        foreach ($writes as $label => [$readGroup, $write]) {
            $readingProbe = fn (): int => AppCache::rememberStale(group: [CacheGroup::REPORTS, $readGroup], key: self::PROBE_KEY.'.'.$label, build: fn (): int => ++$this->readingProbeBuilds);
            $this->readProbe();
            $readingProbe();
            [$orderFigureBuilds, $readingFigureBuilds] = [$this->probeBuilds, $this->readingProbeBuilds];

            $write();
            $this->readProbe();
            $readingProbe();

            $this->assertSame($orderFigureBuilds, $this->probeBuilds, "A {$label} write must not rebuild report figures that never read it.");
            $this->assertSame($readingFigureBuilds + 1, $this->readingProbeBuilds, "A {$label} write must refresh the figures that read it on the next view.");
        }
    }

    public function test_an_order_write_leaves_the_vendor_and_rating_rankings_cached(): void
    {
        $builder = app(AdminDashboardBuilder::class);
        $builder->getTopVendors();
        $builder->getTopLists();

        $this->createRetailOrder();

        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::TOP_VENDORS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_VENDORS_CACHE_KEY));
        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::MOST_RATED_RANKS_CACHE_GROUPS, key: AdminDashboardBuilder::MOST_RATED_RANKS_CACHE_KEY));
        $this->assertNull(AppCache::get(group: AdminDashboardBuilder::TOP_SELLING_RANKS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_SELLING_RANKS_CACHE_KEY));
        $this->assertNull(AppCache::get(group: AdminDashboardBuilder::TOP_CUSTOMERS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_CUSTOMERS_CACHE_KEY));
    }

    public function test_seller_wallet_and_product_writes_rebuild_the_top_vendor_rankings(): void
    {
        $seller = (new Seller)->forceFill(['f_name' => 'Fresh', 'l_name' => 'Vendor', 'email' => $this->uniqueEmail(), 'phone' => $this->uniquePhone(), 'password' => 'secret']);
        $writes = [
            'seller' => fn () => $seller->save(),
            'seller wallet' => fn () => (new SellerWallet)->forceFill(['seller_id' => $seller->id, 'total_earning' => 10])->save() && SellerWallet::query()->where('seller_id', $seller->id)->first()->forceFill(['total_earning' => 25])->save(),
            'product' => fn () => (new Product)->forceFill(['name' => 'Top vendor probe', 'slug' => 'top-vendor-probe-'.Str::lower(Str::random(12)), 'business_module' => BusinessModule::RETAIL, 'added_by' => 'seller', 'user_id' => $seller->id])->save(),
        ];

        foreach ($writes as $label => $write) {
            app(AdminDashboardBuilder::class)->getTopVendors();
            $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::TOP_VENDORS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_VENDORS_CACHE_KEY));

            $write();

            $this->assertNull(AppCache::get(group: AdminDashboardBuilder::TOP_VENDORS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_VENDORS_CACHE_KEY), "A {$label} write must rebuild the top vendor rankings.");
        }
    }

    public function test_wishlist_writes_refresh_only_the_figures_that_read_wishlists(): void
    {
        $customer = $this->createCustomer();
        $productId = $this->createProduct();
        $writes = [
            'wishlist added' => fn () => app(WishlistService::class)->create(data: ['customer_id' => $customer->id, 'product_id' => $productId]),
            'wishlist removed' => fn () => app(WishlistService::class)->deleteBy(params: ['customer_id' => $customer->id]),
        ];

        foreach ($writes as $label => $write) {
            $this->readProbe();
            $this->readWishlistProbe();
            [$orderFigureBuilds, $wishlistFigureBuilds] = [$this->probeBuilds, $this->wishlistProbeBuilds];

            $write();
            $this->readProbe();
            $this->readWishlistProbe();

            $this->assertSame($orderFigureBuilds, $this->probeBuilds, "A {$label} write must not rebuild report figures that never read wishlists.");
            $this->assertSame($wishlistFigureBuilds + 1, $this->wishlistProbeBuilds, "A {$label} write must refresh the wishlist figures on the next view.");
        }
    }

    public function test_the_top_vendor_lists_are_rebuilt_after_a_wishlist_write(): void
    {
        $customer = $this->createCustomer();
        $productId = $this->createProduct();
        $this->topVendorQueriesReadingWishlists();

        $this->assertSame(0, $this->topVendorQueriesReadingWishlists(), 'The second view must be served from the cache.');

        app(WishlistService::class)->create(data: ['customer_id' => $customer->id, 'product_id' => $productId]);

        $this->assertGreaterThan(0, $this->topVendorQueriesReadingWishlists(), 'The vendors ranked by wishlisted products must be rebuilt after a wishlist write.');
    }

    public function test_the_wishlist_figures_count_a_new_wishlist_on_the_very_next_view(): void
    {
        $customer = $this->createCustomer();
        $productId = $this->createProduct();
        $period = [now()->subDay(), now()->addDay()];
        $analytics = app(WishlistAnalyticsService::class);
        $countBefore = $analytics->countBetween(from: $period[0], to: $period[1]);
        $mostWishlistedBefore = $analytics->getMostWishlistedProducts(limit: 1000, productIds: [$productId]);

        app(WishlistService::class)->create(data: ['customer_id' => $customer->id, 'product_id' => $productId]);

        $this->assertSame($countBefore + 1, $analytics->countBetween(from: $period[0], to: $period[1]));
        $this->assertSame([], $mostWishlistedBefore);
        $this->assertSame([$productId => 1], $analytics->getMostWishlistedProducts(limit: 1000, productIds: [$productId]));
    }

    private function dashboardFigures(): array
    {
        return app(AdminDashboardBuilder::class)->getOrderStatusFigures(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE);
    }

    private function readProbe(): int
    {
        return AppCache::rememberStale(group: CacheGroup::REPORTS, key: self::PROBE_KEY, build: fn (): int => ++$this->probeBuilds);
    }

    private function readWishlistProbe(): int
    {
        return AppCache::rememberStale(group: [CacheGroup::REPORTS, CacheGroup::WISHLIST_REPORTS], key: self::WISHLIST_PROBE_KEY, build: fn (): int => ++$this->wishlistProbeBuilds);
    }

    private function topVendorQueriesReadingWishlists(): int
    {
        $wishlistQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$wishlistQueries): void {
            $wishlistQueries += (int) str_contains($query->sql, 'wishlists');
        });

        app(AdminDashboardBuilder::class)->getTopVendors();

        return $wishlistQueries;
    }

    private function createProduct(): int
    {
        return DB::table('products')->insertGetId(['name' => 'Dashboard probe', 'slug' => 'dashboard-probe-'.Str::lower(Str::random(12)), 'business_module' => BusinessModule::RETAIL]);
    }

    private function createRetailOrder(): void
    {
        (new Order)->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->createCustomer()->id,
            'is_guest' => 0,
            'seller_is' => 'admin',
            'seller_id' => 1,
            'order_group_id' => 'dashboard-after-write-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_CONFIRMED,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => 10,
        ])->save();
    }

    private function createCustomer(): User
    {
        $customer = (new User)->forceFill([
            'f_name' => 'Fresh',
            'l_name' => 'Customer',
            'email' => $this->uniqueEmail(),
            'phone' => $this->uniquePhone(),
            'password' => 'secret',
            'referral_code' => Str::upper(Str::random(10)),
            'is_active' => 1,
        ]);
        $customer->save();

        return $customer;
    }

    private function uniqueEmail(): string
    {
        return 'dashboard-after-write-'.Str::lower(Str::random(12)).'@example.test';
    }

    private function uniquePhone(): string
    {
        return '01'.random_int(100000000, 999999999);
    }
}
