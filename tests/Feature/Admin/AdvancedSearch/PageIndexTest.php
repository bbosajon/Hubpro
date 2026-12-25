<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\AdvancedSearch\PageScanner;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PageIndexTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SUPER_ADMIN_ID = 1;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const BUSINESS_SETUP_URI = 'admin/settings/business-settings/web-config';

    private const MAINTENANCE_MODE = 'Maintenance Mode';

    private const MAINTENANCE_MODE_RESULT = 'Business Setup › Maintenance Mode';

    private const VENDOR_DISBURSEMENT = 'Vendor disbursement';

    private const VENDOR_DISBURSEMENT_URI = 'admin/analytics/vendor-disbursement';

    private const DISBURSEMENT_VIEW = 'views/admin-views/analytics/disbursement.blade.php';

    private const SUBSCRIBER_LIST = 'Subscriber list';

    private const SUBSCRIBER_LIST_URI = 'admin/people/customer/subscriber-list';

    private const STORE_AVAILABILITY = 'Store Availability';

    private const IN_HOUSE_SHOP_URI = 'admin/settings/business-settings/inhouse-shop';

    private const RECORD_PAGE_URIS = ['admin/retail/category/update', 'admin/settings/content/blog/edit', 'admin/settings/pages-and-media/update', 'admin/auction/products/view'];

    private const PANELS = [AdvancedSearchService::PANEL_ADMIN, AdvancedSearchService::PANEL_VENDOR];

    private const PANEL_GUARDS = [AdvancedSearchService::PANEL_ADMIN => 'admin', AdvancedSearchService::PANEL_VENDOR => 'seller'];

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

    public function test_searching_maintenance_mode_returns_the_business_setup_section(): void
    {
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);

        $response = $this->searchAsAdmin(keyword: self::MAINTENANCE_MODE)->assertOk();
        $item = $this->pageItems(response: $response)->firstWhere('uri', self::BUSINESS_SETUP_URI);

        $this->assertNotNull($item, 'Maintenance Mode did not return the Business Setup page');
        $this->assertSame(self::MAINTENANCE_MODE_RESULT, $item['page_title_value']);
        $this->assertSame(self::MAINTENANCE_MODE_RESULT, $this->pageItems(response: $response)->first()['page_title_value']);
        $this->assertStringContainsString('<mark>Maintenance</mark>', (string) $response->json('htmlView'));
    }

    public function test_a_page_title_that_differs_from_its_menu_title_is_found(): void
    {
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);

        $uris = $this->pageItems(response: $this->searchAsAdmin(keyword: self::SUBSCRIBER_LIST)->assertOk())->pluck('uri')->all();

        $this->assertContains(self::SUBSCRIBER_LIST_URI, $uris);
    }

    public function test_a_heading_of_the_view_an_action_renders_by_default_is_found(): void
    {
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);

        $uris = $this->pageItems(response: $this->searchAsAdmin(keyword: self::STORE_AVAILABILITY)->assertOk())->pluck('uri')->all();

        $this->assertContains(self::IN_HOUSE_SHOP_URI, $uris);
    }

    public function test_a_page_that_needs_a_record_id_is_never_indexed(): void
    {
        $uris = array_column($this->scan(panel: AdvancedSearchService::PANEL_ADMIN)['pages'], 'uri');

        foreach (self::RECORD_PAGE_URIS as $uri) {
            $this->assertNotContains($uri, $uris, "{$uri} opens without a record and redirects away");
        }
    }

    public function test_a_section_is_found_by_its_translation_in_every_active_language(): void
    {
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);
        $searchService = app(AdvancedSearchService::class);

        foreach (getActiveLanguageCodes() as $locale) {
            $translatedKeyword = $searchService->getTranslatedText(key: self::MAINTENANCE_MODE, locale: $locale);

            $uris = $this->pageItems(response: $this->searchAsAdmin(keyword: $translatedKeyword, session: ['local' => $locale])->assertOk())->pluck('uri')->all();

            $this->assertContains(self::BUSINESS_SETUP_URI, $uris, "{$locale}: {$translatedKeyword} did not find Business Setup");
        }
    }

    public function test_a_title_the_controller_hands_to_the_view_is_indexed_and_found(): void
    {
        $page = collect($this->scan(panel: AdvancedSearchService::PANEL_ADMIN)['pages'])->firstWhere('uri', self::VENDOR_DISBURSEMENT_URI);

        $this->assertNotNull($page, 'the vendor disbursement page is not indexed');
        $this->assertStringNotContainsString("translate('".self::VENDOR_DISBURSEMENT."')", (string) file_get_contents(resource_path(self::DISBURSEMENT_VIEW)));
        $this->assertContains(mb_strtolower(self::VENDOR_DISBURSEMENT), array_map('mb_strtolower', [$page['title'], ...$page['headings']]));

        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);

        $uris = $this->pageItems(response: $this->searchAsAdmin(keyword: self::VENDOR_DISBURSEMENT)->assertOk())->pluck('uri')->all();

        $this->assertContains(self::VENDOR_DISBURSEMENT_URI, $uris);
    }

    public function test_an_employee_without_the_business_settings_permission_does_not_see_the_section(): void
    {
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);

        $uris = $this->pageItems(response: $this->searchAsAdmin(keyword: self::MAINTENANCE_MODE, admin: $this->employeeHolding(permissions: ['dashboard']))->assertOk())->pluck('uri')->all();

        $this->assertNotContains(self::BUSINESS_SETUP_URI, $uris);
    }

    public function test_a_page_no_menu_links_to_is_found_by_its_own_title(): void
    {
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);
        $searchService = app(AdvancedSearchService::class)->forPanel(panel: AdvancedSearchService::PANEL_ADMIN);
        $navigationUris = array_column($searchService->getNavigation(searcherId: self::SUPER_ADMIN_ID), 'uri');
        $page = collect($this->scan(panel: AdvancedSearchService::PANEL_ADMIN)['pages'])
            ->first(fn (array $page): bool => $page['title'] !== '' && $page['business_module'] === BusinessModule::COMMON && ! in_array($page['uri'], $navigationUris, true));

        $this->assertNotNull($page, 'every admin page already has a menu entry');

        $uris = $this->pageItems(response: $this->searchAsAdmin(keyword: $page['title'])->assertOk())->pluck('uri')->all();

        $this->assertContains($page['uri'], $uris, "{$page['title']} did not find {$page['uri']}");
    }

    public function test_a_vendor_finds_a_section_of_their_own_panel_and_never_an_admin_page(): void
    {
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_VENDOR);
        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);
        $seller = $this->approvedSeller();
        $page = collect($this->scan(panel: AdvancedSearchService::PANEL_VENDOR)['pages'])
            ->first(fn (array $page): bool => $page['uri'] === 'vendor/shop/payment-information');

        $this->assertNotNull($page, 'the vendor payment information page is not indexed');
        $this->assertNotEmpty($page['headings']);

        $items = $this->pageItems(response: $this->searchAsVendor(seller: $seller, keyword: $page['headings'][0])->assertOk());

        $this->assertContains($page['uri'], $items->pluck('uri')->all());
        $this->assertEmpty($items->pluck('uri')->filter(fn (string $uri): bool => ! str_starts_with($uri, 'vendor/'))->all());
    }

    public function test_every_admin_and_vendor_page_route_is_indexed_or_excluded(): void
    {
        foreach (self::PANELS as $panel) {
            $searchService = app(AdvancedSearchService::class)->forPanel(panel: $panel);
            $scan = $this->scan(panel: $panel);

            $this->assertSame([], $scan['issues'], "{$panel} pages the index cannot read (add an @section('title', translate(...)) or list the uri in page_exclusions): ".json_encode($scan['issues']));
            $this->assertNotEmpty($scan['pages']);

            $this->rebuildPages(panel: $panel);

            $indexedUris = DB::table('advanced_search_records')->where('record_type', $searchService->getPageRecordType())->distinct()->pluck('reference')->all();

            foreach (array_filter($scan['pages'], fn (array $page): bool => $page['title'] !== '' || $page['headings'] !== []) as $page) {
                $this->assertContains($page['uri'], $indexedUris, "{$panel} page {$page['route']} ({$page['uri']}) is not in the search index");
                $this->assertStringNotContainsStringIgnoringCase('ajax', $page['uri']);
                $this->assertTrue(in_array(self::PANEL_GUARDS[$panel], Route::getRoutes()->getByName($page['route'])->middleware(), true), "{$page['uri']} is not behind the {$panel} guard");
            }

            $this->assertSame(count($scan['pages']), count(array_unique(array_column($scan['pages'], 'uri'))), "{$panel} indexes a page twice");
        }
    }

    public function test_rebuild_drops_pages_that_no_longer_exist(): void
    {
        $recordType = app(AdvancedSearchService::class)->forPanel(panel: AdvancedSearchService::PANEL_ADMIN)->getPageRecordType();

        DB::table('advanced_search_records')->insert([
            'record_type' => $recordType,
            'record_id' => crc32('admin/removed-page'),
            'business_module' => BusinessModule::COMMON,
            'title' => 'Removed page',
            'search_text' => 'removed page',
            'reference' => 'admin/removed-page',
            'updated_at' => now()->subDay(),
        ]);

        $this->rebuildPages(panel: AdvancedSearchService::PANEL_ADMIN);

        $this->assertFalse(DB::table('advanced_search_records')->where('record_type', $recordType)->where('reference', 'admin/removed-page')->exists());
    }

    private function rebuildPages(string $panel): void
    {
        $this->artisan('advanced-search:rebuild', ['type' => app(AdvancedSearchService::class)->forPanel(panel: $panel)->getPageRecordType()])->assertSuccessful();

        $this->app->forgetInstance(BusinessModuleManager::class);
        RequestMemo::flush();
    }

    private function scan(string $panel): array
    {
        $searchService = app(AdvancedSearchService::class)->forPanel(panel: $panel);

        return app(PageScanner::class)->scanPanel(
            panel: $panel,
            knownUris: array_values(array_unique(array_column($searchService->getNavigation(searcherId: null), 'uri'))),
            excludedUris: $searchService->getPageExclusions(),
        );
    }

    private function searchAsAdmin(string $keyword, array $session = [], ?Admin $admin = null): TestResponse
    {
        return $this->actingAs($admin ?? $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin'), 'admin')
            ->withSession([...self::ENGLISH_SESSION, ...$session])
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL]));
    }

    private function searchAsVendor(Seller $seller, string $keyword): TestResponse
    {
        $this->app->forgetInstance(BusinessModuleManager::class);

        return $this->actingAs($seller, 'seller')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('vendor.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL]));
    }

    private function pageItems(TestResponse $response): Collection
    {
        return collect($response->json('result.page') ?? []);
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Page index probe role',
            'module_access' => json_encode($permissions),
            'status' => 1,
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'Page index probe employee',
            'email' => 'page-index-probe-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('page-index-probe'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );
    }
}
