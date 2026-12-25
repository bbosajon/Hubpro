<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Enums\DealType;
use App\Models\BusinessSetting;
use App\Models\SocialMedia;
use App\Services\Cache\AppCache;
use App\Services\New\BrandService;
use App\Services\New\BusinessSettingService;
use App\Services\New\CategoryService;
use App\Services\New\LoginSetupService;
use App\View\Composers\Web\HeaderComposer;
use App\View\Composers\WebConfigComposer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use ReflectionMethod;
use Tests\TestCase;

class StorefrontWebConfigTest extends TestCase
{
    use DatabaseTransactions;

    private const EXPECTED_KEYS = [
        'primary_color', 'secondary_color', 'primary_color_light', 'panel_sidebar_color',
        'name', 'company_name', 'phone', 'web_logo', 'mob_logo', 'fav_icon', 'email', 'about',
        'footer_logo', 'copyright_text', 'decimal_point_settings', 'seller_registration',
        'wallet_status', 'loyalty_point_status', 'guest_checkout_status', 'digital_product_setting',
        'language', 'publishing_houses_header', 'publishing_houses',
        'firebase_otp_verification', 'firebase_otp_verification_status', 'meta_title',
        'meta_description', 'cookie_setting', 'announcement', 'wholesale_announcement',
        'auction_announcement', 'currency_model', 'currencies',
        'business_mode', 'auction_customer_listing_open', 'social_media', 'ios', 'android', 'refund_policy',
        'return_policy', 'cancellation_policy', 'shipping_policy', 'flash_deals',
        'flash_deals_products', 'shops', 'brand_setting', 'discount_product', 'recaptcha',
        'socials_login', 'social_login_text', 'popup_banner', 'header_banner', 'payments_list',
        'ref_earning_status', 'customer_login_options', 'customer_social_login_options',
        'customer_phone_verification', 'customer_email_verification', 'default_meta_content',
        'analytic_scripts', 'clearance_sale_product_count', 'business_pages',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetGroup(CacheGroup::SETTINGS);
        AppCache::forgetGroup(...CacheGroup::CATALOG_GROUPS);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWebConfig(): array
    {
        $composer = app(WebConfigComposer::class);
        $build = new ReflectionMethod($composer, 'build');

        return $build->invoke($composer);
    }

    /**
     * @return array<int, array{query: string}>
     */
    private function queriesTouching(array $log, string $table): array
    {
        return array_values(array_filter($log, fn (array $query): bool => str_contains($query['query'], "`{$table}`")));
    }

    public function test_warm_build_does_not_requery_the_settings_tables_it_now_reads_through_their_owning_services(): void
    {
        $this->buildWebConfig();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->buildWebConfig();

        $log = DB::getQueryLog();
        DB::disableQueryLog();

        foreach (['business_settings', 'currencies', 'social_media', 'analytic_scripts', 'settings', 'login_setups'] as $table) {
            $this->assertCount(0, $this->queriesTouching($log, $table), "expected no warm-cache query against `{$table}`");
        }
    }

    public function test_warm_build_runs_an_exact_number_of_queries(): void
    {
        $this->buildWebConfig();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->buildWebConfig();

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(5, $queries);
    }

    public function test_build_output_keys_and_value_types_are_stable(): void
    {
        $this->freezeSecond();

        $webConfig = $this->buildWebConfig();

        $this->assertSame(self::EXPECTED_KEYS, array_keys($webConfig));
        $this->assertInstanceOf(Collection::class, $webConfig['currencies']);
        $this->assertInstanceOf(Collection::class, $webConfig['social_media']);
        $this->assertInstanceOf(Collection::class, $webConfig['analytic_scripts']);
        $this->assertInstanceOf(Collection::class, $webConfig['payments_list']);
        $this->assertIsBool($webConfig['social_login_text']);
        $this->assertIsArray($webConfig['customer_login_options']);
        $this->assertIsArray($webConfig['customer_social_login_options']);
        $this->assertContainsOnlyInstancesOf(Fluent::class, $webConfig['publishing_houses']);
        $this->assertContainsOnlyInstancesOf(Fluent::class, $webConfig['publishing_houses_header']);
        $this->assertIsList($webConfig['flash_deals_products']);
        $this->assertContainsOnlyInt($webConfig['flash_deals_products']);
    }

    public function test_build_reflects_a_saved_company_name(): void
    {
        $original = BusinessSetting::where('type', 'company_name')->value('value');
        $service = app(BusinessSettingService::class);

        $service->updateBy(params: ['type' => 'company_name'], data: ['value' => 'CA-T18 Storefront']);

        $webConfig = $this->buildWebConfig();

        $this->assertSame('CA-T18 Storefront', $webConfig['company_name']);

        $service->updateBy(params: ['type' => 'company_name'], data: ['value' => $original]);
    }

    public function test_build_reflects_a_saved_social_link(): void
    {
        $social = SocialMedia::create([
            'name' => 'ca-t18-'.uniqid(),
            'link' => 'https://example.test/ca-t18',
            'active_status' => 1,
            'status' => 1,
        ]);

        $names = $this->buildWebConfig()['social_media']->pluck('name');

        $this->assertTrue($names->contains($social->name));

        $social->update(['active_status' => 0]);

        $namesAfter = $this->buildWebConfig()['social_media']->pluck('name');

        $this->assertFalse($namesAfter->contains($social->name));
    }

    public function test_build_reflects_a_saved_login_setup(): void
    {
        $service = app(LoginSetupService::class);

        $service->updateOrInsert(
            ['key' => 'login_options'],
            ['value' => json_encode(['manual_login' => 1, 'otp_login' => 0, 'social_login' => 0])],
        );

        $this->assertSame(0, $this->buildWebConfig()['customer_login_options']['social_login']);

        $service->updateOrInsert(
            ['key' => 'login_options'],
            ['value' => json_encode(['manual_login' => 1, 'otp_login' => 0, 'social_login' => 1])],
        );

        $webConfig = $this->buildWebConfig();

        $this->assertSame(
            in_array(1, $webConfig['customer_social_login_options'], true) ? 1 : 0,
            $webConfig['customer_login_options']['social_login'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildHeaderConfig(): array
    {
        $composer = app(HeaderComposer::class);
        $build = new ReflectionMethod($composer, 'build');

        return $build->invoke($composer);
    }

    public function test_header_composer_reuses_the_category_and_brand_services_own_cache(): void
    {
        $this->createRunningFeaturedDeal();
        $categoryService = app(CategoryService::class);
        $brandService = app(BrandService::class);

        $expectedCategories = $categoryService->getCachedHeaderList(limit: 11);
        $expectedBrands = $brandService->getCachedMenuList(limit: 9);

        $header = $this->buildHeaderConfig();

        $this->assertSame($expectedCategories->toArray(), $header['headerCategories']->toArray());
        $this->assertSame($expectedBrands->toArray(), $header['headerBrands']->toArray());

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->buildHeaderConfig();

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(2, $queries);
    }

    private function createRunningFeaturedDeal(): void
    {
        DB::table('flash_deals')->insert([
            'title' => 'Header featured deal',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'status' => 1,
            'featured' => 0,
            'deal_type' => DealType::FEATURED,
            'slug' => 'header-featured-deal-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
