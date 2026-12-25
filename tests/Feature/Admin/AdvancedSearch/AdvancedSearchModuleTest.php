<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\AdvancedSearchRecord;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\RefundRequest;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\ItemCondition;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionProduct;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class AdvancedSearchModuleTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxsearchprobe';

    private const SHOP_PROBE = 'Zqxshopprobe';

    private const SUPER_ADMIN_ID = 1;

    private const SUBFOLDER_PATH = '/shop';

    private const FOREIGN_PREFIXES = [
        BusinessModule::RETAIL => ['admin/wholesale/', 'admin/auction/'],
        BusinessModule::WHOLESALE => ['admin/retail/', 'admin/auction/'],
        BusinessModule::AUCTION => ['admin/retail/', 'admin/wholesale/'],
    ];

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const SEARCH_QUERY_BUDGET = 8;

    private const OWNED_PROBE_TYPE = 'zqx_probe_owned';

    private const UNOWNED_PROBE_TYPE = 'zqx_probe_unowned';

    private const PROBE_SELLER_ID = 990001;

    private const OTHER_PROBE_SELLER_ID = 990002;

    private const NON_ENGLISH_LOCALE = 'bd';

    private const NON_ENGLISH_MENU_KEYWORD = 'ইমেল টেমপ্লেট';

    private const NON_ENGLISH_MENU_TITLE = 'Email template';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        config(['search.driver' => 'like']);

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_retail_active_lists_retail_products_first_then_other_modules_products(): void
    {
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $response = $this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL])->assertOk();

        $this->assertSame(
            [$this->retailProductUri(product: $retailProduct), $this->wholesaleProductUri(product: $wholesaleProduct)],
            $this->productUris($response),
        );
        $this->assertCurrentModuleRecordsComeFirst(response: $response, businessModule: BusinessModule::RETAIL);
        $this->assertSame(self::PROBE, $response->json('keyword'));
        $this->assertIsString($response->json('htmlView'));
    }

    public function test_menus_come_from_every_active_module_current_first(): void
    {
        $retailUri = $this->relativeRoute(name: 'admin.retail.products.stock-limit-list');
        $wholesaleUri = $this->relativeRoute(name: 'admin.wholesale.products.stock-limit-list');

        $retailFirst = $this->menuUris($this->search(query: ['keyword' => 'Limited stock', 'business_module' => BusinessModule::RETAIL])->assertOk());
        $wholesaleFirst = $this->menuUris($this->search(query: ['keyword' => 'Limited stock', 'business_module' => BusinessModule::WHOLESALE])->assertOk());

        $this->assertLessThan(array_search($wholesaleUri, $retailFirst, true), array_search($retailUri, $retailFirst, true));
        $this->assertLessThan(array_search($retailUri, $wholesaleFirst, true), array_search($wholesaleUri, $wholesaleFirst, true));

        foreach (['Products', 'Category', 'Report', 'Coupon'] as $keyword) {
            $response = $this->search(query: ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL])->assertOk();

            $this->assertNotEmpty($this->resultUris($response), "no result for {$keyword}");
            $this->assertCurrentModuleRecordsComeFirst(response: $response, businessModule: BusinessModule::RETAIL);
        }
    }

    public function test_records_of_every_active_module_are_found_from_any_module_current_first(): void
    {
        $retailCouponId = $this->createCoupon(businessModule: BusinessModule::RETAIL);
        $wholesaleCouponId = $this->createCoupon(businessModule: BusinessModule::WHOLESALE);
        $retailUri = $this->relativeRoute(name: 'admin.retail.coupon.update', parameters: ['id' => $retailCouponId]);
        $wholesaleUri = $this->relativeRoute(name: 'admin.wholesale.coupon.update', parameters: ['id' => $wholesaleCouponId]);
        $modules = addon_published_status(moduleName: 'Auction')
            ? [BusinessModule::RETAIL, BusinessModule::WHOLESALE, BusinessModule::AUCTION]
            : [BusinessModule::RETAIL, BusinessModule::WHOLESALE];

        foreach ($modules as $businessModule) {
            $response = $this->search(query: ['keyword' => self::PROBE.' coupon', 'business_module' => $businessModule])->assertOk();
            $coupons = $this->titlesByUri($response, type: 'coupons');

            $this->assertSame('Retail › '.self::PROBE.' coupon '.BusinessModule::RETAIL, $coupons[$retailUri] ?? null, "the retail coupon is missing in {$businessModule}");
            $this->assertSame('Wholesale › '.self::PROBE.' coupon '.BusinessModule::WHOLESALE, $coupons[$wholesaleUri] ?? null, "the wholesale coupon is missing in {$businessModule}");
            $this->assertCurrentModuleRecordsComeFirst(response: $response, businessModule: $businessModule);
        }

        $wholesaleFirst = $this->titlesByUri($this->search(query: ['keyword' => self::PROBE.' coupon', 'business_module' => BusinessModule::WHOLESALE])->assertOk(), type: 'coupons');

        $this->assertSame($wholesaleUri, array_key_first($wholesaleFirst));
    }

    public function test_another_modules_records_need_that_modules_permission(): void
    {
        $retailCouponId = $this->createCoupon(businessModule: BusinessModule::RETAIL);
        $wholesaleCouponId = $this->createCoupon(businessModule: BusinessModule::WHOLESALE);
        $employee = $this->employeeHolding(permissions: ['retail.dashboard', 'retail.marketing', 'wholesale.dashboard']);

        $uris = $this->resultUris($this->search(query: ['keyword' => self::PROBE.' coupon', 'business_module' => BusinessModule::WHOLESALE], admin: $employee)->assertOk());

        $this->assertContains($this->relativeRoute(name: 'admin.retail.coupon.update', parameters: ['id' => $retailCouponId]), $uris);
        $this->assertNotContains($this->relativeRoute(name: 'admin.wholesale.coupon.update', parameters: ['id' => $wholesaleCouponId]), $uris);
    }

    public function test_naming_a_module_limits_menus_to_that_module(): void
    {
        $uris = $this->menuUris($this->search(query: ['keyword' => 'Wholesale limited stock', 'business_module' => BusinessModule::RETAIL])->assertOk());

        $this->assertContains($this->relativeRoute(name: 'admin.wholesale.products.stock-limit-list'), $uris);
        $this->assertNotContains($this->relativeRoute(name: 'admin.retail.products.stock-limit-list'), $uris);
    }

    public function test_module_results_carry_their_module_label_and_common_ones_do_not(): void
    {
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $orderMenus = $this->titlesByUri($this->search(query: ['keyword' => 'All orders', 'business_module' => BusinessModule::RETAIL])->assertOk(), type: 'menu');
        $products = $this->titlesByUri($this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL])->assertOk(), type: 'products');
        $commonMenus = $this->titlesByUri($this->search(query: ['keyword' => 'Support ticket', 'business_module' => BusinessModule::RETAIL])->assertOk(), type: 'menu');

        $this->assertSame('Retail › Orders › All', $orderMenus[$this->orderListUri(businessModule: BusinessModule::RETAIL)]);
        $this->assertSame('Wholesale › Orders › All', $orderMenus[$this->orderListUri(businessModule: BusinessModule::WHOLESALE)]);
        $this->assertStringStartsWith('Retail › ', $products[$this->retailProductUri(product: $retailProduct)]);
        $this->assertStringStartsWith('Wholesale › ', $products[$this->wholesaleProductUri(product: $wholesaleProduct)]);
        $this->assertSame('Support ticket', $commonMenus[$this->relativeRoute(name: 'admin.people.support-ticket.view')]);
    }

    public function test_a_page_opened_by_a_menu_is_listed_once_as_that_menu(): void
    {
        $items = $this->resultItems($this->search(query: ['keyword' => 'All orders', 'business_module' => BusinessModule::RETAIL])->assertOk());

        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $businessModule) {
            $this->assertContains($this->orderListUri(businessModule: $businessModule), $items->where('type', 'menu')->pluck('uri')->all());
            $this->assertNotContains($this->orderListUri(businessModule: $businessModule), $items->where('type', 'page')->pluck('uri')->all());
        }
    }

    public function test_inactive_module_contributes_no_menu_page_or_product(): void
    {
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);
        $this->makeModulesUnavailable(keys: [BusinessModule::WHOLESALE]);

        foreach (['All orders', 'Limited stock', 'Coupon', self::PROBE] as $keyword) {
            $uris = $this->resultUris($this->search(query: ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL])->assertOk());

            $this->assertSame([], array_values(array_filter($uris, fn (string $uri): bool => str_contains($uri, 'wholesale'))), "{$keyword} returned an inactive module's result");
        }

        $this->assertNotContains($this->wholesaleProductUri(product: $wholesaleProduct), $this->resultUris($this->search(query: ['keyword' => self::PROBE])->assertOk()));
    }

    public function test_unapplied_gateway_payments_page_is_found_by_finance_report_holders_only(): void
    {
        $pageUri = $this->relativeRoute(name: 'admin.report.retail.transaction.unapplied-payments.index');

        $adminUris = $this->menuUris($this->search(query: ['keyword' => 'Unapplied payments', 'business_module' => BusinessModule::RETAIL])->assertOk());
        $financeUris = $this->menuUris($this->search(query: ['keyword' => 'Unapplied payments', 'business_module' => BusinessModule::RETAIL], admin: $this->employeeHolding(permissions: ['retail.dashboard', 'reports.finance']))->assertOk());
        $otherUris = $this->menuUris($this->search(query: ['keyword' => 'Unapplied payments', 'business_module' => BusinessModule::RETAIL], admin: $this->employeeHolding(permissions: ['retail.dashboard', 'reports.operations']))->assertOk());

        $this->assertContains($pageUri, $adminUris);
        $this->assertContains($pageUri, $financeUris);
        $this->assertNotContains($pageUri, $otherUris);
    }

    public function test_employee_sees_another_modules_menu_when_the_role_allows_that_feature(): void
    {
        $employee = $this->employeeHolding(permissions: ['retail.orders', 'wholesale.orders']);

        $uris = $this->menuUris($this->search(query: ['keyword' => 'All orders', 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk());

        $this->assertContains($this->orderListUri(businessModule: BusinessModule::RETAIL), $uris);
        $this->assertContains($this->orderListUri(businessModule: BusinessModule::WHOLESALE), $uris);
    }

    public function test_employee_without_the_feature_permission_never_sees_that_modules_menu(): void
    {
        $employee = $this->employeeHolding(permissions: ['retail.dashboard', 'retail.orders', 'wholesale.dashboard', 'wholesale.catalog']);

        $uris = $this->resultUris($this->search(query: ['keyword' => 'All orders', 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk());

        $this->assertContains($this->orderListUri(businessModule: BusinessModule::RETAIL), $uris);
        $this->assertSame([], array_values(array_filter($uris, fn (string $uri): bool => str_starts_with($uri, 'admin/wholesale/orders/'))));

        $catalogUris = $this->menuUris($this->search(query: ['keyword' => 'Limited stock', 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk());

        $this->assertContains($this->relativeRoute(name: 'admin.wholesale.products.stock-limit-list'), $catalogUris);
        $this->assertNotContains($this->relativeRoute(name: 'admin.retail.products.stock-limit-list'), $catalogUris);
    }

    public function test_wholesale_active_lists_wholesale_products_first_and_its_own_menu_pages(): void
    {
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $response = $this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::WHOLESALE])->assertOk();

        $this->assertSame(
            [$this->wholesaleProductUri(product: $wholesaleProduct), $this->retailProductUri(product: $retailProduct)],
            $this->productUris($response),
        );
        $this->assertCurrentModuleRecordsComeFirst(response: $response, businessModule: BusinessModule::WHOLESALE);

        $menuResponse = $this->search(query: ['keyword' => 'Limited stock', 'business_module' => BusinessModule::WHOLESALE])->assertOk();

        $this->assertSame($this->relativeRoute(name: 'admin.wholesale.products.stock-limit-list'), $this->menuUris($menuResponse)[0]);
        $this->assertCurrentModuleRecordsComeFirst(response: $menuResponse, businessModule: BusinessModule::WHOLESALE);
        $this->assertSame(
            [BusinessModule::WHOLESALE],
            $this->resultItems($menuResponse)->where('type', 'menu')->where('uri', $this->relativeRoute(name: 'admin.wholesale.products.stock-limit-list'))->pluck('business_module')->unique()->values()->all(),
        );
    }

    public function test_auction_active_finds_auction_products_categories_and_brands(): void
    {
        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $auction = $this->createAuctionFixtures();
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $response = $this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::AUCTION])->assertOk();
        $uris = $this->resultUris($response);

        $this->assertContains($this->relativeRoute(name: 'admin.auction.products.view', parameters: ['id' => $auction['product_id']]), $uris);
        $this->assertContains($this->relativeRoute(name: 'admin.auction.category.view', parameters: ['searchValue' => self::PROBE]), $uris);
        $this->assertContains($this->relativeRoute(name: 'admin.auction.brand.update', parameters: ['id' => $auction['brand_id']]), $uris);
        $this->assertContains($this->retailProductUri(product: $retailProduct), $uris);
        $this->assertContains($this->wholesaleProductUri(product: $wholesaleProduct), $uris);
        $this->assertSame($this->relativeRoute(name: 'admin.auction.products.view', parameters: ['id' => $auction['product_id']]), $this->productUris($response)[0]);
        $this->assertCurrentModuleRecordsComeFirst(response: $response, businessModule: BusinessModule::AUCTION);
    }

    public function test_unpublished_wholesale_addon_falls_back_to_the_default_module(): void
    {
        $this->makeModulesUnavailable(keys: [BusinessModule::WHOLESALE]);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);

        $uris = $this->resultUris($this->search(query: ['keyword' => self::PROBE], session: [$this->sessionKey() => BusinessModule::WHOLESALE])->assertOk());

        $this->assertContains($this->retailProductUri(product: $retailProduct), $uris);
        $this->assertNotContains($this->wholesaleProductUri(product: $wholesaleProduct), $uris);
        $this->assertNoForeignUris(uris: $uris, businessModule: BusinessModule::RETAIL);

        $postedUris = $this->resultUris($this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::WHOLESALE])->assertOk());

        $this->assertNotContains($this->wholesaleProductUri(product: $wholesaleProduct), $postedUris);
        $this->assertNoForeignUris(uris: $postedUris, businessModule: BusinessModule::RETAIL);
    }

    public function test_unavailable_auction_addon_falls_back_to_the_default_module(): void
    {
        $this->makeModulesUnavailable(keys: [BusinessModule::AUCTION]);
        $auction = $this->createAuctionFixtures();
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);

        $uris = $this->resultUris($this->search(query: ['keyword' => self::PROBE], session: [$this->sessionKey() => BusinessModule::AUCTION])->assertOk());

        $this->assertContains($this->retailProductUri(product: $retailProduct), $uris);
        $this->assertNotContains($this->relativeRoute(name: 'admin.auction.products.view', parameters: ['id' => $auction['product_id']]), $uris);
        $this->assertNoForeignUris(uris: $uris, businessModule: BusinessModule::RETAIL);
    }

    public function test_common_menus_link_into_an_available_addon(): void
    {
        $uris = $this->resultUris($this->search(query: ['keyword' => 'pages and media', 'business_module' => BusinessModule::RETAIL])->assertOk());

        foreach ($this->addonContentPages() as $uri) {
            $this->assertContains($uri, $uris);
        }
    }

    public function test_common_menus_never_link_into_an_unavailable_addon(): void
    {
        $this->makeModulesUnavailable(keys: array_keys($this->addonContentPages()));

        $uris = $this->resultUris($this->search(query: ['keyword' => 'pages and media', 'business_module' => BusinessModule::RETAIL])->assertOk());

        foreach ($this->addonContentPages() as $uri) {
            $this->assertNotContains($uri, $uris);
        }
    }

    public function test_recent_search_into_an_unavailable_addon_is_hidden_and_cannot_be_reopened(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();
        $addonPages = $this->addonContentPages();

        foreach ($addonPages as $uri) {
            $this->saveRecent(uri: $uri, title: 'Pages & Media', businessModule: BusinessModule::COMMON)->assertRedirect(url($uri));
        }

        $this->makeModulesUnavailable(keys: array_keys($addonPages));

        $recentUris = $this->resultUris($this->search(query: ['business_module' => BusinessModule::RETAIL])->assertOk());

        foreach ($addonPages as $uri) {
            $this->assertNotContains($uri, $recentUris);
            $this->assertValidationErrorOn(
                response: $this->actingAs($this->superAdmin(), 'admin')
                    ->postJson(route('admin.advanced-search-recent'), $this->recentPayload(uri: $uri, title: 'Pages & Media', businessModule: BusinessModule::COMMON)),
                field: 'routeUri',
            );
        }
    }

    public function test_unavailable_auction_addon_admin_pages_return_not_found(): void
    {
        $this->makeModulesUnavailable(keys: [BusinessModule::AUCTION]);

        $this->actingAs($this->superAdmin(), 'admin')
            ->get(route('admin.settings.auction.hero-section'))
            ->assertNotFound();
    }

    public function test_session_module_is_used_when_nothing_is_posted(): void
    {
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $response = $this->search(query: ['keyword' => self::PROBE], session: [$this->sessionKey() => BusinessModule::WHOLESALE])->assertOk();

        $this->assertSame(
            [$this->wholesaleProductUri(product: $wholesaleProduct), $this->retailProductUri(product: $retailProduct)],
            $this->productUris($response),
        );
    }

    public function test_posted_available_module_wins_over_the_session(): void
    {
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $response = $this->search(
            query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::WHOLESALE],
            session: [$this->sessionKey() => BusinessModule::RETAIL],
        )->assertOk();

        $this->assertSame(
            [$this->wholesaleProductUri(product: $wholesaleProduct), $this->retailProductUri(product: $retailProduct)],
            $this->productUris($response),
        );
        $this->assertNoForeignUris(uris: $this->recordUris($response), businessModule: BusinessModule::WHOLESALE);
    }

    public function test_naming_a_module_limits_products_to_that_module(): void
    {
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $response = $this->search(query: ['keyword' => 'Wholesale '.self::PROBE, 'business_module' => BusinessModule::RETAIL])->assertOk();

        $this->assertSame([$this->wholesaleProductUri(product: $wholesaleProduct)], $this->productUris($response));
        $this->assertNotContains($this->retailProductUri(product: $retailProduct), $this->resultUris($response));
    }

    public function test_posted_module_the_admin_is_not_permitted_to_use_is_ignored(): void
    {
        $employee = $this->employeeHolding(permissions: ['people.customers']);
        $this->createCustomer();
        $wholesaleProduct = $this->createProduct(businessModule: BusinessModule::WHOLESALE);

        $response = $this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::WHOLESALE], admin: $employee)->assertOk();
        $items = $this->resultItems($response);

        $this->assertNotContains($this->wholesaleProductUri(product: $wholesaleProduct), $items->pluck('uri')->all());
        $this->assertNotEmpty($items->where('type', 'customers')->all());
        $this->assertSame([BusinessModule::COMMON], $items->where('type', 'customers')->pluck('business_module')->unique()->values()->all());
    }

    public function test_common_source_results_are_tagged_common_and_their_recent_shows_in_every_module(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();
        $customerId = $this->createCustomer();
        $customerUri = $this->relativeRoute(name: 'admin.people.customer.view', parameters: ['user_id' => $customerId]);

        $customers = $this->resultItems($this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::WHOLESALE])->assertOk())
            ->where('type', 'customers');

        $this->assertContains($customerUri, $customers->pluck('uri')->all());
        $this->assertSame([BusinessModule::COMMON], $customers->pluck('business_module')->unique()->values()->all());

        $this->saveRecent(uri: $customerUri, title: self::PROBE.' Customer', businessModule: BusinessModule::COMMON, type: 'customers')->assertRedirect(url($customerUri));

        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $businessModule) {
            $recentCustomers = $this->resultItems($this->search(query: ['business_module' => $businessModule])->assertOk())->where('type', 'customers');

            $this->assertContains($customerUri, $recentCustomers->pluck('uri')->all(), "common recent missing from {$businessModule}");
        }
    }

    public function test_unknown_posted_module_is_rejected(): void
    {
        $this->assertValidationErrorOn(
            response: $this->search(query: ['keyword' => self::PROBE, 'business_module' => 'marketplace']),
            field: 'business_module',
        );
    }

    public function test_customers_only_role_sees_customers_and_nothing_from_catalog_or_orders(): void
    {
        $employee = $this->employeeHolding(permissions: ['people.customers']);
        $customerId = $this->createCustomer();
        $retailProduct = $this->createProduct(businessModule: BusinessModule::RETAIL);

        $items = $this->resultItems($this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk());

        $this->assertSame(['customers'], $items->pluck('type')->unique()->values()->all());
        $this->assertContains($this->relativeRoute(name: 'admin.people.customer.view', parameters: ['user_id' => $customerId]), $items->pluck('uri')->all());
        $this->assertNotContains($this->retailProductUri(product: $retailProduct), $items->pluck('uri')->all());

        foreach (['Products', 'Orders', 'Category'] as $keyword) {
            $types = $this->resultItems($this->search(query: ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk())
                ->pluck('type')->unique()->all();

            $this->assertEmpty(array_intersect($types, ['products', 'categories', 'sub_categories', 'sub_sub_categories', 'brands', 'orders', 'refund_requests', 'coupons']), "{$keyword} leaked catalog or order results");
        }
    }

    public function test_content_only_role_finds_a_content_settings_page(): void
    {
        $employee = $this->employeeHolding(permissions: ['settings.content']);
        $contentPageUri = $this->relativeRoute(name: 'admin.settings.pages-and-media.social-media');

        $navigationUris = $this->navigationUris($this->search(query: ['keyword' => 'Social Media', 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk());

        $this->assertContains($contentPageUri, $navigationUris);
    }

    public function test_pos_only_role_gets_no_retail_catalog_pages(): void
    {
        $employee = $this->employeeHolding(permissions: ['retail.pos']);
        $posUri = $this->relativeRoute(name: 'admin.retail.pos.index');

        foreach (['Category', 'Brand List', 'Product Gallery'] as $keyword) {
            $retailUris = $this->resultItems($this->search(query: ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk())
                ->pluck('uri')
                ->filter(fn (string $uri): bool => str_starts_with($uri, 'admin/retail/') && $uri !== $posUri)
                ->all();

            $this->assertEmpty($retailUris, "{$keyword} returned retail pages the role cannot open");
        }

        $this->assertContains($posUri, $this->navigationUris($this->search(query: ['keyword' => 'POS', 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk()));
    }

    public function test_recent_search_rejects_an_unknown_type(): void
    {
        $uri = $this->relativeRoute(name: 'admin.people.customer.list');

        $this->assertValidationErrorOn(
            response: $this->actingAs($this->superAdmin(), 'admin')
                ->postJson(route('admin.advanced-search-recent'), $this->recentPayload(uri: $uri, title: 'Customer list', businessModule: BusinessModule::COMMON, type: 'not_a_source')),
            field: 'type',
        );
    }

    public function test_recent_search_stores_a_server_built_response(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();
        $uri = $this->relativeRoute(name: 'admin.people.customer.list');

        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.advanced-search-recent'), [
                ...$this->recentPayload(uri: $uri, title: 'Customer list', businessModule: BusinessModule::COMMON),
                'response' => json_encode(['type' => '<script>', 'priority' => 0, 'injected' => true]),
            ])
            ->assertRedirect(url($uri));

        $stored = json_decode((string) DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->where('route_uri', $uri)->value('response'), true);

        $this->assertSame('menu', $stored['type']);
        $this->assertSame(1, $stored['priority']);
        $this->assertArrayNotHasKey('injected', $stored);
    }

    public function test_stored_recent_with_an_unknown_type_is_dropped(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();
        $uri = $this->relativeRoute(name: 'admin.people.customer.list');

        DB::table('recent_searches')->insert([
            'user_id' => self::SUPER_ADMIN_ID,
            'user_type' => 'admin',
            'business_module' => BusinessModule::COMMON,
            'route_uri' => $uri,
            'title' => 'Customer list',
            'response' => json_encode(['page_title_value' => 'Customer list', 'uri' => $uri, 'type' => '<b>injected</b>', 'priority' => 1]),
            'route_full_url' => url($uri),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->search(query: ['business_module' => BusinessModule::RETAIL])->assertOk();

        $this->assertSame([], $response->json('result'));
        $this->assertStringNotContainsString('injected', (string) $response->json('htmlView'));
    }

    public function test_group_headers_come_from_the_registry_labels(): void
    {
        $this->createCustomer();

        $html = (string) $this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL])->assertOk()->json('htmlView');

        $this->assertStringContainsString(translate('Customers'), $html);
        $this->assertStringNotContainsString('>customers<', preg_replace('/\s+/', '', $html));
    }

    public function test_no_record_source_titles_its_results_by_a_bare_id(): void
    {
        foreach ([AdvancedSearchService::PANEL_ADMIN, AdvancedSearchService::PANEL_VENDOR] as $panel) {
            foreach (app(AdvancedSearchService::class)->forPanel(panel: $panel)->getSources() as $businessModule => $sources) {
                foreach ($sources as $type => $source) {
                    $this->assertNotSame(['id'], $source['title'], "{$panel} {$businessModule}.{$type} shows an id instead of a name");
                }
            }
        }
    }

    public function test_a_refund_request_result_shows_the_customer_name_and_its_reference_on_a_show_more_page(): void
    {
        $refund = DB::table('refund_requests')
            ->join('users', 'users.id', '=', 'refund_requests.customer_id')
            ->join('orders', 'orders.id', '=', 'refund_requests.order_id')
            ->where('orders.business_module', BusinessModule::RETAIL)
            ->where('users.f_name', '!=', '')
            ->select('refund_requests.id', 'users.f_name', 'users.l_name')
            ->orderByDesc('refund_requests.id')
            ->first();

        if ($refund === null) {
            $this->markTestSkipped('the snapshot has no refund request with a customer');
        }

        $this->indexAdvancedSearchRecord(modelClass: RefundRequest::class, id: (int) $refund->id);

        $customerName = trim($refund->f_name.' '.$refund->l_name);
        $response = $this->search(query: ['keyword' => $customerName, 'business_module' => BusinessModule::RETAIL, 'type' => 'refund_requests', 'page' => 2])->assertOk();
        $item = collect($response->json('result.refund_requests'))->first(fn (array $item): bool => str_ends_with($item['uri'], '/'.$refund->id));

        $this->assertNotNull($item, "refund #{$refund->id} was not found by its customer's name");
        $this->assertSame('Retail › '.$customerName, $item['page_title_value']);
        $this->assertStringContainsString('#'.$refund->id, (string) $response->json('htmlView'));
    }

    public function test_every_registered_source_has_a_route_a_service_and_a_model_definition_or_a_live_search(): void
    {
        foreach ([AdvancedSearchService::PANEL_ADMIN, AdvancedSearchService::PANEL_VENDOR] as $panel) {
            $searchService = app(AdvancedSearchService::class)->forPanel(panel: $panel);
            $definitions = $searchService->getRecordDefinitions();

            foreach ($searchService->getSources() as $businessModule => $sources) {
                foreach ($sources as $type => $source) {
                    $this->assertTrue(Route::has($source['route']), "{$panel} {$businessModule}.{$type} has no route");
                    $this->assertTrue(class_exists($source['service']), "{$panel} {$businessModule}.{$type} has no service");
                    $this->assertArrayHasKey('model', $source, "{$panel} {$businessModule}.{$type} names no model");
                }
            }

            $this->assertNotEmpty($definitions);
        }
    }

    public function test_recent_searches_show_every_active_modules_items_in_any_workspace(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();

        $wholesaleUri = $this->relativeRoute(name: 'admin.wholesale.products.stock-limit-list');
        $commonUri = $this->relativeRoute(name: 'admin.people.customer.list');

        $this->insertRecent(uri: $wholesaleUri, title: 'Wholesale › Limited stock', businessModule: BusinessModule::WHOLESALE);
        $this->insertRecent(uri: $commonUri, title: 'Customer list', businessModule: BusinessModule::COMMON);

        $retailResponse = $this->search(query: ['keyword' => '', 'business_module' => BusinessModule::RETAIL])->assertOk();
        $retailUris = $this->resultUris($retailResponse);

        $this->assertSame('', $retailResponse->json('keyword'));
        $this->assertContains($commonUri, $retailUris);
        $this->assertContains($wholesaleUri, $retailUris);

        $wholesaleUris = $this->resultUris($this->search(query: ['business_module' => BusinessModule::WHOLESALE])->assertOk());

        $this->assertContains($commonUri, $wholesaleUris);
        $this->assertContains($wholesaleUri, $wholesaleUris);

        $this->makeModulesUnavailable(keys: [BusinessModule::WHOLESALE]);

        $this->assertNotContains($wholesaleUri, $this->resultUris($this->search(query: ['keyword' => '', 'business_module' => BusinessModule::RETAIL])->assertOk()));
    }

    public function test_recent_search_rejects_absolute_urls_and_never_redirects_off_site(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();
        $previousUrl = route('admin.retail.dashboard.index');

        foreach (['https://evil.example/phish', '//evil.example/phish', 'javascript:alert(1)', '\\\\evil.example'] as $uri) {
            $response = $this->actingAs($this->superAdmin(), 'admin')
                ->from($previousUrl)
                ->post(route('admin.advanced-search-recent'), $this->recentPayload(uri: $uri, title: 'Phish', businessModule: BusinessModule::RETAIL));

            $response->assertRedirect($previousUrl)->assertSessionHasErrors(['routeUri']);
            $this->assertStringNotContainsString('evil.example', (string) $response->headers->get('Location'));

            $this->assertValidationErrorOn(
                response: $this->actingAs($this->superAdmin(), 'admin')
                    ->postJson(route('admin.advanced-search-recent'), $this->recentPayload(uri: $uri, title: 'Phish', businessModule: BusinessModule::RETAIL)),
                field: 'routeUri',
            );
        }

        $this->assertSame(0, DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->count());
    }

    public function test_keyword_without_a_match_returns_the_empty_state(): void
    {
        $response = $this->search(query: ['keyword' => 'Qzvxnomatchprobe', 'business_module' => BusinessModule::RETAIL])->assertOk();

        $this->assertSame([], $response->json('result'));
        $this->assertIsString($response->json('htmlView'));
    }

    public function test_keywords_with_wildcard_path_and_regex_characters_run_without_error(): void
    {
        foreach (['%', '_', '/', '50%_off/', '(.*', '[a-z]+', '\\', '^$|?', "O'Brien", '/admin/../'] as $keyword) {
            foreach (BusinessModule::values() as $businessModule) {
                $this->search(query: ['keyword' => $keyword, 'business_module' => $businessModule])->assertOk()->assertJsonStructure(['keyword', 'result', 'htmlView']);
            }
        }
    }

    public function test_keyword_longer_than_255_characters_is_rejected(): void
    {
        $this->assertValidationErrorOn(response: $this->search(query: ['keyword' => str_repeat('a', 256)]), field: 'keyword');

        $this->search(query: ['keyword' => str_repeat('a', 255)])->assertOk();
    }

    public function test_non_english_default_language_still_matches_menus(): void
    {
        $response = $this->search(
            query: ['keyword' => self::NON_ENGLISH_MENU_KEYWORD, 'business_module' => BusinessModule::RETAIL],
            session: ['local' => self::NON_ENGLISH_LOCALE],
        )->assertOk();

        $this->assertContains(self::NON_ENGLISH_MENU_TITLE, $this->resultItems($response)->where('type', 'menu')->pluck('page_title')->all());
    }

    public function test_a_subfolder_install_still_finds_menus(): void
    {
        $orderListUri = $this->orderListUri(businessModule: BusinessModule::RETAIL);

        URL::forceRootUrl(rtrim(url('/'), '/').self::SUBFOLDER_PATH);

        $searchService = app(AdvancedSearchService::class)->forPanel(panel: AdvancedSearchService::PANEL_ADMIN);

        $this->assertTrue($searchService->isReachable(uri: $orderListUri));
        $this->assertFalse($searchService->isReachable(uri: 'admin/'.self::PROBE));
    }

    public function test_a_plural_keyword_finds_the_singular_menu(): void
    {
        $uris = $this->menuUris($this->search(query: ['keyword' => 'Coupons', 'business_module' => BusinessModule::RETAIL])->assertOk());

        $this->assertContains($this->relativeRoute(name: 'admin.retail.coupon.add'), $uris);
    }

    public function test_profile_opens_the_signed_in_admins_own_profile(): void
    {
        $employee = $this->employeeHolding(permissions: ['retail.dashboard']);

        $uris = $this->menuUris($this->search(query: ['keyword' => 'Profile', 'business_module' => BusinessModule::RETAIL], admin: $employee)->assertOk());

        $this->assertContains($this->relativeRoute(name: 'admin.profile.update', parameters: ['id' => $employee->id]), $uris);
        $this->assertNotContains($this->relativeRoute(name: 'admin.profile.update', parameters: ['id' => self::SUPER_ADMIN_ID]), $uris);
    }

    public function test_an_old_report_name_finds_its_analytics_page_for_report_holders_only(): void
    {
        $orderOverviewUri = $this->relativeRoute(name: 'admin.analytics.order-overview');

        $operationsUris = $this->menuUris($this->search(query: ['keyword' => 'Order report', 'business_module' => BusinessModule::RETAIL], admin: $this->employeeHolding(permissions: ['retail.dashboard', 'reports.operations']))->assertOk());
        $financeUris = $this->menuUris($this->search(query: ['keyword' => 'Order report', 'business_module' => BusinessModule::RETAIL], admin: $this->employeeHolding(permissions: ['retail.dashboard', 'reports.finance']))->assertOk());

        $this->assertContains($orderOverviewUri, $operationsUris);
        $this->assertNotContains($orderOverviewUri, $financeUris);
    }

    public function test_an_employee_role_is_found_by_its_name(): void
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => self::PROBE.' role',
            'module_access' => json_encode(['retail.dashboard']),
            'status' => 1,
        ]);
        $this->indexAdvancedSearchRecord(modelClass: AdminRole::class, id: $roleId);

        $roles = $this->resultItems($this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL])->assertOk())
            ->where('type', 'roles')
            ->pluck('uri')
            ->all();

        $this->assertSame([$this->relativeRoute(name: 'admin.people.custom-role.update', parameters: ['id' => $roleId])], $roles);
    }

    public function test_the_record_index_follows_a_create_a_rename_and_a_delete(): void
    {
        $product = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $record = fn () => DB::table('advanced_search_records')->where('record_type', 'products')->where('record_id', $product->id)->first();

        $this->assertSame(BusinessModule::RETAIL, $record()?->business_module);

        $product->update(['name' => self::PROBE.' renamed']);

        $this->assertStringContainsString('renamed', (string) $record()?->search_text);

        $product->delete();

        $this->assertNull($record());
    }

    public function test_saving_a_recent_search_keeps_one_row_per_link_and_only_the_newest_ten(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();
        $statuses = ['all', 'pending', 'confirmed', 'processing', 'out_for_delivery', 'delivered', 'returned', 'failed', 'canceled'];
        $uris = [
            ...array_map(fn (string $status): string => $this->relativeRoute(name: 'admin.retail.orders.list', parameters: ['status' => $status]), $statuses),
            $this->relativeRoute(name: 'admin.people.customer.list'),
            $this->relativeRoute(name: 'admin.retail.coupon.add'),
            $this->relativeRoute(name: 'admin.people.support-ticket.view'),
        ];

        foreach ($uris as $uri) {
            $this->saveRecent(uri: $uri, title: 'Recent probe', businessModule: BusinessModule::RETAIL)->assertRedirect(url($uri));
        }

        $this->saveRecent(uri: end($uris), title: 'Recent probe', businessModule: BusinessModule::RETAIL)->assertRedirect(url(end($uris)));

        $stored = DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->pluck('route_uri')->all();

        $this->assertCount(10, $stored);
        $this->assertSame(array_values(array_unique($stored)), $stored);
        $this->assertNotContains($uris[0], $stored);
        $this->assertContains(end($uris), $stored);
    }

    public function test_a_search_runs_a_bounded_number_of_queries_and_writes_nothing_to_disk(): void
    {
        $this->createProduct(businessModule: BusinessModule::RETAIL);
        $this->search(query: ['keyword' => 'order', 'business_module' => BusinessModule::RETAIL])->assertOk();

        $bufferFiles = $this->translationBufferSnapshot();
        $searchQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$searchQueries): void {
            if (preg_match('/advanced_search_records|from `(products|orders|categories|brands|coupons|users|admins)`/', $query->sql) === 1) {
                $searchQueries++;
            }
        });

        $this->search(query: ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL])->assertOk();

        $this->assertLessThanOrEqual(self::SEARCH_QUERY_BUDGET, $searchQueries);
        $this->assertSame($bufferFiles, $this->translationBufferSnapshot());
    }

    public function test_candidates_keep_the_best_ranked_rows_of_each_type_with_an_exact_reference_first(): void
    {
        $keyword = 'zqx7rank';
        $recordIds = ['other_text' => 990000001, 'exact_title' => 990000002, 'title_prefix' => 990000003, 'reference' => 990000004];
        $rows = [
            ['record_type' => 'coupons', 'record_id' => $recordIds['other_text'], 'title' => 'note', 'search_text' => 'note '.$keyword, 'reference' => null],
            ['record_type' => 'coupons', 'record_id' => $recordIds['exact_title'], 'title' => $keyword, 'search_text' => $keyword, 'reference' => null],
            ['record_type' => 'coupons', 'record_id' => $recordIds['title_prefix'], 'title' => $keyword.' sale', 'search_text' => $keyword.' sale', 'reference' => null],
            ['record_type' => 'brands', 'record_id' => $recordIds['reference'], 'title' => 'note', 'search_text' => 'note '.$keyword, 'reference' => $keyword],
        ];
        DB::table('advanced_search_records')->insert(array_map(fn (array $row): array => [...$row, 'business_module' => BusinessModule::RETAIL, 'updated_at' => now()], $rows));

        $candidates = app(AdvancedSearchRecordService::class)->getMatchingRecords(keyword: $keyword, recordTypes: ['coupons', 'brands'], limitPerType: 2);

        $this->assertSame(
            [['brands', $recordIds['reference'], -1], ['coupons', $recordIds['exact_title'], 0], ['coupons', $recordIds['title_prefix'], 1]],
            array_map(fn (array $candidate): array => [$candidate['record_type'], $candidate['record_id'], $candidate['title_rank']], $candidates),
        );
    }

    public function test_title_matches_rank_first_and_every_contains_match_is_kept(): void
    {
        $keyword = 'zqx8cap';
        $this->insertSearchRecords(recordType: self::OWNED_PROBE_TYPE, titles: [
            990000101 => 'note '.$keyword.' one',
            990000102 => 'note '.$keyword.' two',
            990000103 => 'note '.$keyword.' three',
            990000104 => 'note '.$keyword.' four',
            990000105 => 'note '.$keyword.' five',
            990000106 => $keyword,
            990000107 => $keyword.' sale',
            990000108 => $keyword.' deal',
        ]);

        $candidates = app(AdvancedSearchRecordService::class)->getMatchingRecords(keyword: $keyword, recordTypes: [self::OWNED_PROBE_TYPE]);

        $this->assertSame([[990000106, 0], [990000108, 1], [990000107, 1]], array_slice($this->candidateIdsAndRanks(candidates: $candidates), 0, 3));
        $this->assertCount(5, array_filter($candidates, fn (array $candidate): bool => $candidate['title_rank'] > 1));
    }

    public function test_title_matches_keep_the_per_type_limit_in_a_stable_title_then_id_order(): void
    {
        $keyword = 'zqx8order';
        $this->insertSearchRecords(recordType: self::OWNED_PROBE_TYPE, titles: [
            990000201 => $keyword.' zeta',
            990000202 => $keyword.' beta',
            990000203 => $keyword.' alpha',
            990000204 => $keyword.' alpha',
            990000205 => $keyword,
            990000206 => 'note '.$keyword,
        ]);
        $service = app(AdvancedSearchRecordService::class);

        $firstPage = $service->getMatchingRecords(keyword: $keyword, recordTypes: [self::OWNED_PROBE_TYPE], limitPerType: 3);
        $secondPage = $service->getMatchingRecords(keyword: $keyword, recordTypes: [self::OWNED_PROBE_TYPE], limitPerType: 5);

        $this->assertSame([[990000205, 0], [990000203, 1], [990000204, 1]], $this->candidateIdsAndRanks(candidates: $firstPage));
        $this->assertSame($this->candidateIdsAndRanks(candidates: $firstPage), $this->candidateIdsAndRanks(candidates: $service->getMatchingRecords(keyword: $keyword, recordTypes: [self::OWNED_PROBE_TYPE], limitPerType: 3)));
        $this->assertSame([[990000205, 0], [990000203, 1], [990000204, 1], [990000202, 1], [990000201, 1]], $this->candidateIdsAndRanks(candidates: $secondPage));
    }

    public function test_a_vendor_gets_only_its_own_rows_of_owned_types_and_every_row_of_unowned_types(): void
    {
        $keyword = 'zqx8seller';
        $this->insertSearchRecords(recordType: self::OWNED_PROBE_TYPE, titles: [990000301 => $keyword.' mine', 990000303 => 'note '.$keyword.' mine'], sellerId: self::PROBE_SELLER_ID);
        $this->insertSearchRecords(recordType: self::OWNED_PROBE_TYPE, titles: [990000302 => $keyword.' theirs', 990000304 => 'note '.$keyword.' theirs'], sellerId: self::OTHER_PROBE_SELLER_ID);
        $this->insertSearchRecords(recordType: self::UNOWNED_PROBE_TYPE, titles: [990000305 => $keyword.' open', 990000306 => 'note '.$keyword.' open']);

        $candidates = app(AdvancedSearchRecordService::class)->getMatchingRecords(
            keyword: $keyword,
            recordTypes: [self::OWNED_PROBE_TYPE, self::UNOWNED_PROBE_TYPE],
            sellerId: self::PROBE_SELLER_ID,
            unownedRecordTypes: [self::UNOWNED_PROBE_TYPE],
        );

        $recordIdsByType = collect($candidates)->groupBy('record_type')->map(fn (Collection $rows): array => $rows->pluck('record_id')->sort()->values()->all())->all();
        $this->assertSame([990000301, 990000303], $recordIdsByType[self::OWNED_PROBE_TYPE]);
        $this->assertSame([990000305, 990000306], $recordIdsByType[self::UNOWNED_PROBE_TYPE]);
    }

    public function test_a_keyword_fulltext_cannot_serve_finds_title_prefixes_without_a_keyword_match(): void
    {
        config(['search.driver' => 'fulltext']);
        $keyword = 'zq';
        $this->insertSearchRecords(recordType: self::OWNED_PROBE_TYPE, titles: [990000401 => $keyword.'x8short', 990000402 => 'note '.$keyword.'x8short', 990000403 => $keyword]);
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $candidates = app(AdvancedSearchRecordService::class)->getMatchingRecords(keyword: $keyword, recordTypes: [self::OWNED_PROBE_TYPE]);

        $this->assertSame([[990000403, 0], [990000401, 1]], $this->candidateIdsAndRanks(candidates: $candidates));
        $this->assertSame([], array_filter($statements, fn (string $sql): bool => str_contains($sql, 'MATCH(') || str_contains($sql, 'search_text')));
    }

    public function test_the_rebuild_indexes_every_shop_and_drops_rows_whose_record_is_gone(): void
    {
        $vendorShopId = (int) $this->requireFixture(DB::table('shops')->where('author_type', 'vendor')->value('id'), 'vendor shop');
        DB::table('advanced_search_records')->insert([
            'record_type' => 'shops',
            'record_id' => PHP_INT_MAX,
            'business_module' => BusinessModule::COMMON,
            'title' => 'gone',
            'search_text' => 'gone',
            'updated_at' => now()->subDay(),
        ]);

        $this->artisan('advanced-search:rebuild', ['type' => 'shops'])->assertSuccessful();

        $shopRecordIds = DB::table('advanced_search_records')->where('record_type', 'shops')->pluck('record_id')->all();

        $this->assertContains($vendorShopId, $shopRecordIds);
        $this->assertNotContains(PHP_INT_MAX, $shopRecordIds);
    }

    public function test_a_failing_index_write_never_breaks_the_business_save(): void
    {
        $this->app->instance(AdvancedSearchRecordService::class, new class(new AdvancedSearchRecord) extends AdvancedSearchRecordService
        {
            public function upsertRecords(array $records): void
            {
                throw new RuntimeException('The search index is unavailable');
            }
        });

        $product = $this->createProduct(businessModule: BusinessModule::RETAIL);

        $this->assertTrue(Product::query()->withoutGlobalScopes()->whereKey($product->id)->exists());
    }

    public function test_a_shop_name_finds_the_products_of_that_shop(): void
    {
        $shop = $this->requireFixture(DB::table('shops')->where('author_type', 'vendor')->where('seller_id', '>', 0)->first(), 'vendor shop');
        DB::table('shops')->where('id', $shop->id)->update(['name' => self::SHOP_PROBE.' Store']);
        $this->indexAdvancedSearchRecord(modelClass: Shop::class, id: (int) $shop->id);
        $product = $this->createProduct(businessModule: BusinessModule::RETAIL);
        $product->update(['name' => 'Unrelated item', 'added_by' => ProductRetailService::ADDED_BY_SELLER, 'user_id' => $shop->seller_id]);

        $productUris = $this->productUris($this->search(query: ['keyword' => self::SHOP_PROBE, 'business_module' => BusinessModule::RETAIL])->assertOk());

        $this->assertContains($this->retailProductUri(product: $product->fresh()), $productUris);
    }

    public function test_reopening_a_recent_result_moves_it_to_the_top(): void
    {
        DB::table('recent_searches')->where('user_id', self::SUPER_ADMIN_ID)->where('user_type', 'admin')->delete();
        $customerListUri = $this->relativeRoute(name: 'admin.people.customer.list');
        $couponUri = $this->relativeRoute(name: 'admin.retail.coupon.add');

        $this->saveRecent(uri: $customerListUri, title: 'Customer list', businessModule: BusinessModule::COMMON);
        $this->travel(1)->minutes();
        $this->saveRecent(uri: $couponUri, title: 'Coupon setup', businessModule: BusinessModule::RETAIL);
        $this->travel(1)->minutes();
        $this->saveRecent(uri: $customerListUri, title: 'Customer list', businessModule: BusinessModule::COMMON);

        $this->assertSame($customerListUri, $this->resultUris($this->search(query: ['business_module' => BusinessModule::RETAIL])->assertOk())[0] ?? null);
    }

    private function search(array $query, array $session = [], ?Admin $admin = null): TestResponse
    {
        return $this->actingAs($admin ?? $this->superAdmin(), 'admin')
            ->withSession([...self::ENGLISH_SESSION, ...$session])
            ->getJson(route('admin.v2.advanced-search', $query));
    }

    private function saveRecent(string $uri, string $title, string $businessModule, string $type = 'menu'): TestResponse
    {
        return $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.advanced-search-recent'), $this->recentPayload(uri: $uri, title: $title, businessModule: $businessModule, type: $type));
    }

    private function recentPayload(string $uri, string $title, string $businessModule, string $type = 'menu'): array
    {
        return [
            'routeName' => $title,
            'routeUri' => $uri,
            'searchKeyword' => '',
            'business_module' => $businessModule,
            'type' => $type,
            'image' => '',
        ];
    }

    private function resultItems(TestResponse $response): Collection
    {
        return collect($response->json('result'))->flatten(depth: 1);
    }

    private function resultUris(TestResponse $response): array
    {
        return $this->resultItems($response)->pluck('uri')->all();
    }

    private function productUris(TestResponse $response): array
    {
        return $this->resultItems($response)->where('type', 'products')->pluck('uri')->values()->all();
    }

    private function titlesByUri(TestResponse $response, string $type): array
    {
        return $this->resultItems($response)->where('type', $type)->pluck('page_title_value', 'uri')->all();
    }

    private function insertRecent(string $uri, string $title, string $businessModule, string $type = 'menu'): void
    {
        DB::table('recent_searches')->insert([
            'user_id' => self::SUPER_ADMIN_ID,
            'user_type' => 'admin',
            'business_module' => $businessModule,
            'title' => $title,
            'keyword' => null,
            'route_uri' => $uri,
            'route_full_url' => url($uri),
            'response' => json_encode([
                'page_title' => $title,
                'page_title_value' => $title,
                'uri' => $uri,
                'type' => $type,
                'priority' => 1,
                'image' => null,
                'business_module' => $businessModule,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function orderListUri(string $businessModule): string
    {
        return $this->relativeRoute(name: 'admin.'.$businessModule.'.orders.list', parameters: ['status' => 'all']);
    }

    private function menuUris(TestResponse $response): array
    {
        return $this->resultItems($response)->where('type', 'menu')->pluck('uri')->values()->all();
    }

    private function navigationUris(TestResponse $response): array
    {
        return $this->resultItems($response)->whereIn('type', ['menu', 'page'])->pluck('uri')->values()->all();
    }

    private function translationBufferSnapshot(): array
    {
        $directory = getTranslationBufferDirectory();

        return collect(is_dir($directory) ? File::allFiles($directory) : [])
            ->mapWithKeys(fn (SplFileInfo $file): array => [$file->getPathname() => $file->getSize()])
            ->all();
    }

    private function recordUris(TestResponse $response): array
    {
        return $this->resultItems($response)->whereNotIn('type', ['products', 'menu', 'page'])->pluck('uri')->values()->all();
    }

    private function assertValidationErrorOn(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $this->assertContains($field, collect($response->json('errors'))->pluck('error_code')->all());
    }

    private function assertCurrentModuleRecordsComeFirst(TestResponse $response, string $businessModule): void
    {
        foreach ((array) $response->json('result') as $type => $items) {
            if (in_array($type, ['menu', 'page'], true)) {
                continue;
            }

            $modules = array_column($items, 'business_module');
            $firstOtherModulePosition = array_key_first(array_filter($modules, fn (string $module): bool => $module !== $businessModule));
            $modulesAfterIt = $firstOtherModulePosition === null ? [] : array_slice($modules, $firstOtherModulePosition);

            $this->assertNotContains($businessModule, $modulesAfterIt, "{$type}: a {$businessModule} record is listed after another module's record");
        }
    }

    private function assertNoForeignUris(array $uris, string $businessModule): void
    {
        foreach ($uris as $uri) {
            foreach (self::FOREIGN_PREFIXES[$businessModule] as $prefix) {
                $this->assertStringStartsNotWith($prefix, (string) $uri, "{$businessModule} search returned {$uri}");
            }
        }
    }

    private function addonContentPages(): array
    {
        return [
            BusinessModule::WHOLESALE => $this->relativeRoute(name: 'admin.settings.wholesale.pages-and-media.index'),
            BusinessModule::AUCTION => $this->relativeRoute(name: 'admin.settings.auction.hero-section'),
        ];
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function retailProductUri(Product $product): string
    {
        return $this->relativeRoute(name: 'admin.retail.products.view', parameters: [
            'addedBy' => $product->added_by === 'seller' ? 'vendor' : 'in-house',
            'id' => $product->id,
        ]);
    }

    private function wholesaleProductUri(Product $product): string
    {
        return $this->relativeRoute(name: 'admin.wholesale.products.view.overview', parameters: ['id' => $product->id]);
    }

    private function insertSearchRecords(string $recordType, array $titles, ?int $sellerId = null): void
    {
        DB::table('advanced_search_records')->insert(array_map(fn (int $recordId, string $title): array => [
            'record_type' => $recordType,
            'record_id' => $recordId,
            'business_module' => BusinessModule::RETAIL,
            'seller_id' => $sellerId,
            'title' => $title,
            'search_text' => $title,
            'reference' => null,
            'updated_at' => now(),
        ], array_keys($titles), $titles));
    }

    private function candidateIdsAndRanks(array $candidates): array
    {
        return array_map(fn (array $candidate): array => [$candidate['record_id'], $candidate['title_rank']], $candidates);
    }

    private function sessionKey(): string
    {
        return BusinessModuleManager::SESSION_KEY;
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Advanced search probe role',
            'module_access' => json_encode($permissions),
            'status' => 1,
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'Advanced search probe employee',
            'email' => 'advanced-search-probe-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('advanced-search-probe'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function createCoupon(string $businessModule): int
    {
        $id = DB::table('coupons')->insertGetId([
            'added_by' => 'admin',
            'coupon_bearer' => 'inhouse',
            'business_module' => $businessModule,
            'coupon_type' => 'discount_on_purchase',
            'title' => self::PROBE.' coupon '.$businessModule,
            'code' => Str::upper(Str::random(8)),
            'discount' => 5,
            'discount_type' => 'amount',
            'status' => 1,
            'start_date' => now()->subDay(),
            'expire_date' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: Coupon::class, id: $id);

        return $id;
    }

    private function createCustomer(): int
    {
        $customerId = DB::table('users')->insertGetId([
            'f_name' => self::PROBE,
            'l_name' => 'Customer',
            'email' => Str::lower(self::PROBE).'-'.Str::lower(Str::random(6)).'@example.test',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'password' => bcrypt('advanced-search-probe'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: User::class, id: $customerId);

        return $customerId;
    }

    private function createProduct(string $businessModule): Product
    {
        return Product::query()->create([
            'business_module' => $businessModule,
            'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            'user_id' => self::SUPER_ADMIN_ID,
            'shop_id' => 0,
            'name' => self::PROBE.' '.$businessModule,
            'slug' => Str::slug(self::PROBE.'-'.$businessModule).'-'.uniqid(),
            'code' => Str::upper(Str::random(10)),
            'category_id' => (int) DB::table('categories')->where('position', 0)->where('business_module', $businessModule)->value('id'),
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'details' => self::PROBE,
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'attributes' => json_encode([]),
            'images' => json_encode([]),
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => 'flat',
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
        ]);
    }

    private function createAuctionFixtures(): array
    {
        $categoryId = DB::table('categories')->insertGetId([
            'name' => self::PROBE,
            'slug' => Str::slug(self::PROBE).'-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'business_module' => BusinessModule::AUCTION,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $brandId = DB::table('brands')->insertGetId([
            'name' => self::PROBE,
            'status' => 1,
            'business_module' => BusinessModule::AUCTION,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = DB::table('auction_products')->insertGetId([
            'owner_type' => OwnerType::ADMIN,
            'owner_id' => self::SUPER_ADMIN_ID,
            'name' => self::PROBE.' auction',
            'slug' => Str::slug(self::PROBE.'-auction').'-'.uniqid(),
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'item_condition' => ItemCondition::NEW,
            'approval_status' => ApprovalStatus::APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: Category::class, id: $categoryId);
        $this->indexAdvancedSearchRecord(modelClass: Brand::class, id: $brandId);
        $this->indexAdvancedSearchRecord(modelClass: AuctionProduct::class, id: $productId);

        return ['category_id' => $categoryId, 'brand_id' => $brandId, 'product_id' => $productId];
    }

    private function makeModulesUnavailable(array $keys): void
    {
        $this->app->instance(BusinessModuleManager::class, new class($keys) extends BusinessModuleManager
        {
            public function __construct(private readonly array $unavailableKeys) {}

            public function isInstalled(string $key): bool
            {
                return ! in_array($key, $this->unavailableKeys, true) && parent::isInstalled($key);
            }
        });

        app('router')->getRoutes()->getByName('admin.v2.advanced-search')->controller = null;
    }
}
