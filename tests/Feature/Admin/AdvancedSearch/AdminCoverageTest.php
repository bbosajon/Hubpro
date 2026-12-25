<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\AddFundBonusCategories;
use App\Models\Admin;
use App\Models\Banner;
use App\Models\Currency;
use App\Models\HelpTopic;
use App\Models\LoyaltyPointTransaction;
use App\Models\Product;
use App\Models\Review;
use App\Models\VendorRegistrationReason;
use App\Models\WithdrawRequest;
use App\Services\New\AddFundBonusCategoryService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\BannerService;
use App\Services\New\CurrencyService;
use App\Services\New\HelpTopicService;
use App\Services\New\ProductRetailService;
use App\Services\New\VendorRegistrationReasonService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class AdminCoverageTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxcoverage';

    private const SUPER_ADMIN_ID = 1;

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const WITHDRAW_AMOUNT = '987654.32';

    private const WITHDRAW_ACCOUNT_NUMBER = '5550123498761';

    private const BANNER_TYPE = 'Main Banner';

    private const RETAIL_PREFIX = 'Retail › ';

    private const WHOLESALE_PREFIX = 'Wholesale › ';

    private const NEW_SOURCES = [
        BusinessModule::RETAIL => ['reviews', 'banners'],
        BusinessModule::WHOLESALE => ['banners'],
        BusinessModule::COMMON => ['vendor_registration_faqs', 'vendor_registration_reasons', 'wallet_bonuses', 'currencies', 'vendor_withdraws', 'loyalty_point_transactions'],
    ];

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

    public function test_every_new_source_is_registered_with_its_route_permission(): void
    {
        $sources = app(AdvancedSearchService::class)->forPanel(panel: AdvancedSearchService::PANEL_ADMIN)->getSources();
        $expectedPermissions = [
            'reviews' => 'people.customers',
            'banners' => [BusinessModule::RETAIL => 'retail.marketing', BusinessModule::WHOLESALE => 'wholesale.marketing'],
            'vendor_registration_faqs' => 'settings.business',
            'vendor_registration_reasons' => 'settings.business',
            'wallet_bonuses' => 'people.customers',
            'currencies' => 'settings.system',
            'vendor_withdraws' => 'people.vendors',
            'loyalty_point_transactions' => 'people.customers',
        ];

        foreach (self::NEW_SOURCES as $businessModule => $types) {
            foreach ($types as $type) {
                $this->assertArrayHasKey($type, $sources[$businessModule] ?? [], "{$businessModule}.{$type} is not registered or its route is missing");

                $permission = is_array($expectedPermissions[$type]) ? $expectedPermissions[$type][$businessModule] : $expectedPermissions[$type];

                $this->assertSame($permission, $sources[$businessModule][$type]['permission']);
                $this->assertSame([[$permission]], $sources[$businessModule][$type]['route_permissions']);
            }
        }
    }

    public function test_a_retail_review_is_found_by_its_product_name_including_inactive_ones_and_never_a_delivery_man_review(): void
    {
        $reviewedProduct = $this->createProduct(name: self::PROBE.' reviewed product');
        $deliveryProduct = $this->createProduct(name: self::PROBE.' delivery product');
        $this->createReview(product: $reviewedProduct, status: 0);
        $this->createReview(product: $deliveryProduct, status: 1, deliveryManId: (int) $this->requireFixture(DB::table('delivery_men')->value('id'), 'delivery man'));

        $reviews = $this->titlesByUri(response: $this->search(keyword: self::PROBE.' reviewed'), type: 'reviews');
        $reviewUri = $this->relativeRoute(name: 'admin.people.reviews.list', parameters: ['business_module' => BusinessModule::RETAIL, 'product_id' => $reviewedProduct->id]);

        $this->assertSame(self::RETAIL_PREFIX.self::PROBE.' reviewed product', $reviews[$reviewUri] ?? null);
        $this->assertSame([], $this->titlesByUri(response: $this->search(keyword: self::PROBE.' delivery'), type: 'reviews'));
        $this->assertSame([], $this->titlesByUri(response: $this->search(keyword: self::PROBE.' reviewed', admin: $this->employeeHolding(permissions: ['retail.dashboard', 'retail.catalog'])), type: 'reviews'));
    }

    public function test_a_retail_banner_is_found_by_its_title_and_a_banner_without_title_by_its_type(): void
    {
        $titledId = $this->createBanner(businessModule: BusinessModule::RETAIL, title: self::PROBE.' summer banner');
        $untitledId = $this->createBanner(businessModule: BusinessModule::RETAIL, title: null, subTitle: self::PROBE.' untitled');

        $banners = $this->titlesByUri(response: $this->search(keyword: self::PROBE), type: 'banners');

        $this->assertSame(self::RETAIL_PREFIX.self::PROBE.' summer banner', $banners[$this->relativeRoute(name: 'admin.retail.banner.update', parameters: ['id' => $titledId])] ?? null);
        $this->assertSame(self::RETAIL_PREFIX.self::BANNER_TYPE, $banners[$this->relativeRoute(name: 'admin.retail.banner.update', parameters: ['id' => $untitledId])] ?? null);
        $this->assertSame(mb_strtolower(self::BANNER_TYPE), $this->indexRecord(type: 'banners', id: $untitledId)?->title);
    }

    public function test_a_wholesale_banner_links_to_the_wholesale_edit_page_and_needs_the_wholesale_marketing_permission(): void
    {
        if (! businessModuleManager()->isAvailableInPanel(BusinessModule::WHOLESALE)) {
            $this->markTestSkipped('the Wholesale module is not available in the admin panel');
        }

        $retailId = $this->createBanner(businessModule: BusinessModule::RETAIL, title: self::PROBE.' retail banner');
        $wholesaleId = $this->createBanner(businessModule: BusinessModule::WHOLESALE, title: self::PROBE.' wholesale banner');
        $retailUri = $this->relativeRoute(name: 'admin.retail.banner.update', parameters: ['id' => $retailId]);
        $wholesaleUri = $this->relativeRoute(name: 'admin.wholesale.banner.update', parameters: ['id' => $wholesaleId]);

        $banners = $this->titlesByUri(response: $this->search(keyword: self::PROBE), type: 'banners');
        $employeeBanners = $this->titlesByUri(response: $this->search(keyword: self::PROBE, admin: $this->employeeHolding(permissions: ['retail.dashboard', 'retail.marketing'])), type: 'banners');

        $this->assertSame(self::WHOLESALE_PREFIX.self::PROBE.' wholesale banner', $banners[$wholesaleUri] ?? null);
        $this->assertArrayHasKey($retailUri, $employeeBanners);
        $this->assertArrayNotHasKey($wholesaleUri, $employeeBanners);
    }

    public function test_the_banner_list_search_matches_the_title_and_treats_like_wildcards_literally(): void
    {
        $bannerId = $this->createBanner(businessModule: BusinessModule::RETAIL, title: self::PROBE.' list banner');

        $this->assertContains($bannerId, app(BannerService::class)->getList(searchValue: self::PROBE.' list', dataLimit: 'all')->pluck('id')->all());
        $this->assertNotContains($bannerId, app(BannerService::class)->getList(searchValue: '%', dataLimit: 'all')->pluck('id')->all());
    }

    public function test_settings_and_wallet_rows_are_found_and_link_to_their_filtered_list(): void
    {
        $faqId = DB::table('help_topics')->insertGetId(['type' => HelpTopicService::TYPE_VENDOR_REGISTRATION, 'question' => self::PROBE.' vendor faq', 'answer' => 'Answer', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $defaultTopicId = DB::table('help_topics')->insertGetId(['type' => HelpTopicService::TYPE_DEFAULT, 'question' => self::PROBE.' customer faq', 'answer' => 'Answer', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $reasonId = DB::table('vendor_registration_reasons')->insertGetId(['title' => self::PROBE.' reason', 'description' => 'Reach more buyers', 'priority' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $bonusId = DB::table('add_fund_bonus_categories')->insertGetId(['title' => self::PROBE.' bonus', 'description' => 'Top up bonus', 'bonus_type' => 'percentage', 'bonus_amount' => 5, 'min_add_money_amount' => 10, 'is_active' => 1, 'start_date_time' => now(), 'end_date_time' => now()->addWeek(), 'created_at' => now(), 'updated_at' => now()]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => self::PROBE.' dollar', 'symbol' => 'Z$', 'code' => 'ZQX', 'exchange_rate' => 1, 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->indexAdvancedSearchRecord(modelClass: HelpTopic::class, id: $faqId);
        $this->indexAdvancedSearchRecord(modelClass: HelpTopic::class, id: $defaultTopicId);
        $this->indexAdvancedSearchRecord(modelClass: VendorRegistrationReason::class, id: $reasonId);
        $this->indexAdvancedSearchRecord(modelClass: AddFundBonusCategories::class, id: $bonusId);
        $this->indexAdvancedSearchRecord(modelClass: Currency::class, id: $currencyId);

        $response = $this->search(keyword: self::PROBE);

        $this->assertSame([$this->relativeRoute(name: 'admin.settings.pages-and-media.vendor-registration-settings.faq', parameters: ['searchValue' => self::PROBE.' vendor faq']) => self::PROBE.' vendor faq'], $this->titlesByUri(response: $response, type: 'vendor_registration_faqs'));
        $this->assertNotContains(self::PROBE.' vendor faq', $this->titlesByUri(response: $response, type: 'help_topics'));
        $this->assertContains(self::PROBE.' customer faq', $this->titlesByUri(response: $response, type: 'help_topics'));
        $this->assertSame([$this->relativeRoute(name: 'admin.settings.pages-and-media.vendor-registration-settings.with-us', parameters: ['searchValue' => self::PROBE.' reason']) => self::PROBE.' reason'], $this->titlesByUri(response: $response, type: 'vendor_registration_reasons'));
        $this->assertSame([$this->relativeRoute(name: 'admin.people.customer.wallet.bonus-setup', parameters: ['search' => self::PROBE.' bonus']) => self::PROBE.' bonus'], $this->titlesByUri(response: $response, type: 'wallet_bonuses'));
        $this->assertSame([$this->relativeRoute(name: 'admin.settings.system-setup.currency.view', parameters: ['searchValue' => 'ZQX']) => self::PROBE.' dollar'], $this->titlesByUri(response: $response, type: 'currencies'));
        $this->assertArrayHasKey($this->relativeRoute(name: 'admin.settings.system-setup.currency.view', parameters: ['searchValue' => 'ZQX']), $this->titlesByUri(response: $this->search(keyword: 'zqx'), type: 'currencies'));
    }

    public function test_the_settings_and_wallet_list_searches_treat_like_wildcards_literally(): void
    {
        $rows = [
            HelpTopicService::class => DB::table('help_topics')->insertGetId(['type' => HelpTopicService::TYPE_VENDOR_REGISTRATION, 'question' => self::PROBE.' vendor faq', 'answer' => 'Answer', 'status' => 1]),
            VendorRegistrationReasonService::class => DB::table('vendor_registration_reasons')->insertGetId(['title' => self::PROBE.' reason', 'priority' => 1, 'status' => 1]),
            AddFundBonusCategoryService::class => DB::table('add_fund_bonus_categories')->insertGetId(['title' => self::PROBE.' bonus', 'bonus_type' => 'percentage', 'bonus_amount' => 5, 'min_add_money_amount' => 10, 'is_active' => 1]),
            CurrencyService::class => DB::table('currencies')->insertGetId(['name' => self::PROBE.' dollar', 'symbol' => 'Z$', 'code' => 'ZQX', 'exchange_rate' => 1, 'status' => 0]),
        ];

        foreach ($rows as $serviceClass => $id) {
            $this->assertContains($id, app($serviceClass)->getList(searchValue: self::PROBE, dataLimit: 'all')->pluck('id')->all(), $serviceClass);
            $this->assertNotContains($id, app($serviceClass)->getList(searchValue: '%', dataLimit: 'all')->pluck('id')->all(), $serviceClass);
            $this->assertNotContains($id, app($serviceClass)->getList(searchValue: self::PROBE.'_', dataLimit: 'all')->pluck('id')->all(), $serviceClass);
        }
    }

    public function test_an_employee_sees_only_the_settings_and_wallet_rows_its_role_allows(): void
    {
        $faqId = DB::table('help_topics')->insertGetId(['type' => HelpTopicService::TYPE_VENDOR_REGISTRATION, 'question' => self::PROBE.' vendor faq', 'answer' => 'Answer', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $bonusId = DB::table('add_fund_bonus_categories')->insertGetId(['title' => self::PROBE.' bonus', 'bonus_type' => 'percentage', 'bonus_amount' => 5, 'min_add_money_amount' => 10, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => self::PROBE.' dollar', 'symbol' => 'Z$', 'code' => 'ZQX', 'exchange_rate' => 1, 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->indexAdvancedSearchRecord(modelClass: HelpTopic::class, id: $faqId);
        $this->indexAdvancedSearchRecord(modelClass: AddFundBonusCategories::class, id: $bonusId);
        $this->indexAdvancedSearchRecord(modelClass: Currency::class, id: $currencyId);

        $result = $this->search(keyword: self::PROBE, admin: $this->employeeHolding(permissions: ['retail.dashboard', 'settings.business']))->json('result');

        $this->assertArrayHasKey('vendor_registration_faqs', $result);
        $this->assertArrayNotHasKey('wallet_bonuses', $result);
        $this->assertArrayNotHasKey('currencies', $result);
    }

    public function test_a_vendor_withdraw_is_found_live_by_its_amount_only_and_its_payment_details_are_never_searchable(): void
    {
        $sellerId = (int) $this->requireFixture(DB::table('sellers')->value('id'), 'vendor');
        $withdrawId = DB::table('withdraw_requests')->insertGetId([
            'seller_id' => $sellerId,
            'amount' => self::WITHDRAW_AMOUNT,
            'withdrawal_method_fields' => json_encode(['method_name' => 'Bank', 'account_number' => self::WITHDRAW_ACCOUNT_NUMBER]),
            'approved' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deliveryWithdrawId = DB::table('withdraw_requests')->insertGetId([
            'delivery_man_id' => (int) $this->requireFixture(DB::table('delivery_men')->value('id'), 'delivery man'),
            'admin_id' => 0,
            'amount' => self::WITHDRAW_AMOUNT,
            'approved' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $withdrawUri = $this->relativeRoute(name: 'admin.people.vendors.withdraw-view', parameters: ['withdrawId' => $withdrawId, 'vendorId' => $sellerId]);

        $withdraws = $this->titlesByUri(response: $this->search(keyword: self::WITHDRAW_AMOUNT), type: 'vendor_withdraws');

        $this->assertArrayHasKey($withdrawUri, $withdraws);
        $this->assertSame([], array_filter(array_keys($withdraws), fn (string $uri): bool => str_contains($uri, '/'.$deliveryWithdrawId.'/')));
        $this->assertArrayNotHasKey('vendor_withdraws', $this->search(keyword: self::WITHDRAW_ACCOUNT_NUMBER)->json('result'));
        $this->assertArrayNotHasKey('vendor_withdraws', $this->search(keyword: (string) DB::table('sellers')->where('id', $sellerId)->value('f_name').' withdraw')->json('result') ?? []);
        $this->assertArrayNotHasKey('vendor_withdraws', $this->search(keyword: self::WITHDRAW_AMOUNT, admin: $this->employeeHolding(permissions: ['retail.dashboard', 'people.customers']))->json('result') ?? []);
        $this->assertNull(app(AdvancedSearchService::class)->forPanel(panel: AdvancedSearchService::PANEL_ADMIN)->getRecordDefinition(modelClass: WithdrawRequest::class));
        $this->assertFalse(DB::table('advanced_search_records')->where('search_text', 'like', '%'.self::WITHDRAW_ACCOUNT_NUMBER.'%')->exists());
    }

    public function test_a_loyalty_point_transaction_is_found_live_by_its_transaction_id_only(): void
    {
        $customerId = (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer');
        $transactionId = (string) Str::uuid();
        DB::table('loyalty_point_transactions')->insert([
            'user_id' => $customerId,
            'business_module' => BusinessModule::RETAIL,
            'transaction_id' => $transactionId,
            'credit' => 10,
            'balance' => 10,
            'reference' => self::PROBE.' reference',
            'transaction_type' => 'order_place',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $transactionUri = $this->relativeRoute(name: 'admin.people.customer.loyalty.report', parameters: ['business_module' => BusinessModule::RETAIL, 'searchValue' => $transactionId]);

        $transactions = $this->titlesByUri(response: $this->search(keyword: $transactionId), type: 'loyalty_point_transactions');

        $this->assertSame($transactionId, $transactions[$transactionUri] ?? null);
        $this->assertArrayNotHasKey('loyalty_point_transactions', $this->search(keyword: self::PROBE.' reference')->json('result') ?? []);
        $this->assertArrayNotHasKey('loyalty_point_transactions', $this->search(keyword: $transactionId, admin: $this->employeeHolding(permissions: ['retail.dashboard', 'people.vendors']))->json('result') ?? []);
        $this->assertNull(app(AdvancedSearchService::class)->forPanel(panel: AdvancedSearchService::PANEL_ADMIN)->getRecordDefinition(modelClass: LoyaltyPointTransaction::class));
    }

    private function search(string $keyword, ?Admin $admin = null): TestResponse
    {
        return $this->actingAs($admin ?? $this->superAdmin(), 'admin')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL]))
            ->assertOk();
    }

    private function titlesByUri(TestResponse $response, string $type): array
    {
        return collect($response->json('result.'.$type) ?? [])->pluck('page_title_value', 'uri')->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function indexRecord(string $type, int $id): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', $type)->where('record_id', $id)->first();
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Advanced search coverage role',
            'module_access' => json_encode($permissions),
            'status' => 1,
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'Advanced search coverage employee',
            'email' => 'advanced-search-coverage-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('advanced-search-coverage'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function createBanner(string $businessModule, ?string $title, ?string $subTitle = null): int
    {
        $bannerId = DB::table('banners')->insertGetId([
            'banner_type' => self::BANNER_TYPE,
            'theme' => theme_root_path(),
            'business_module' => $businessModule,
            'published' => 0,
            'title' => $title,
            'sub_title' => $subTitle,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: Banner::class, id: $bannerId);

        return $bannerId;
    }

    private function createProduct(string $name): Product
    {
        return Product::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            'user_id' => self::SUPER_ADMIN_ID,
            'shop_id' => 0,
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'code' => Str::upper(Str::random(10)),
            'category_id' => (int) DB::table('categories')->where('position', 0)->where('business_module', BusinessModule::RETAIL)->value('id'),
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'details' => $name,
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

    private function createReview(Product $product, int $status, ?int $deliveryManId = null): int
    {
        $reviewId = DB::table('reviews')->insertGetId([
            'product_id' => $product->id,
            'customer_id' => (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer'),
            'delivery_man_id' => $deliveryManId,
            'comment' => self::PROBE.' review',
            'rating' => 5,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: Review::class, id: $reviewId);

        return $reviewId;
    }
}
