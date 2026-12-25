<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class SidebarSearchParityTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const SUPER_ADMIN_ID = 1;

    private const ROOT_URL = 'http://localhost';

    private const ADMIN_LANDING_ROUTES = [
        'admin.retail.dashboard.index',
        'admin.wholesale.dashboard.index',
        'admin.auction.dashboard.index',
        'admin.people.customer.list',
        'admin.analytics.business-overview',
        'admin.settings.business-settings.web-config.index',
    ];

    private const VENDOR_LANDING_ROUTES = [
        'vendor.retail.dashboard.index',
        'vendor.wholesale.dashboard.index',
        'vendor.auction.dashboard.index',
        'vendor.messages.index',
        'vendor.analytics.store-overview',
    ];

    private int $checkedPathCount = 0;

    private array $environmentBefore = [];

    public function createApplication()
    {
        $this->environmentBefore = ['server' => $_SERVER['APP_URL'] ?? null, 'env' => $_ENV['APP_URL'] ?? null];
        $_SERVER['APP_URL'] = self::ROOT_URL;
        $_ENV['APP_URL'] = self::ROOT_URL;

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl(self::ROOT_URL);
        Cache::flush();
        RequestMemo::flush();
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach (['server' => '_SERVER', 'env' => '_ENV'] as $key => $global) {
            if ($this->environmentBefore[$key] === null) {
                unset($GLOBALS[$global]['APP_URL']);
            } else {
                $GLOBALS[$global]['APP_URL'] = $this->environmentBefore[$key];
            }
        }
    }

    public function test_every_admin_sidebar_link_has_a_search_entry(): void
    {
        $admin = Admin::query()->find(self::SUPER_ADMIN_ID);

        if ($admin === null) {
            $this->markTestSkipped('The test database has no super admin.');
        }

        $this->assertSame([], $this->getMissingSidebarPaths(
            guard: 'admin',
            user: $admin,
            panel: AdvancedSearchService::PANEL_ADMIN,
            landingRoutes: self::ADMIN_LANDING_ROUTES,
        ));
        $this->assertGreaterThan(0, $this->checkedPathCount);
    }

    public function test_every_vendor_sidebar_link_has_a_search_entry(): void
    {
        $seller = Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->first();

        if ($seller === null) {
            $this->markTestSkipped('The test database has no approved vendor with a shop.');
        }

        $this->assertSame([], $this->getMissingSidebarPaths(
            guard: 'seller',
            user: $seller,
            panel: AdvancedSearchService::PANEL_VENDOR,
            landingRoutes: self::VENDOR_LANDING_ROUTES,
        ));
        $this->assertGreaterThan(0, $this->checkedPathCount);
    }

    private function getMissingSidebarPaths(string $guard, object $user, string $panel, array $landingRoutes): array
    {
        $searchService = app(AdvancedSearchService::class)->forPanel(panel: $panel);
        $navigationPaths = array_map(fn (array $entry): string => (string) strtok($entry['uri'], '?'), $searchService->getNavigation(searcherId: (int) $user->id));
        $missing = [];

        foreach ($landingRoutes as $landingRoute) {
            $response = $this->actingAs($user, $guard)->withSession(self::ENGLISH_SESSION)->get(route($landingRoute));

            $this->assertSame(200, $response->status(), $landingRoute.' did not render');

            foreach ($this->getSidebarPaths(html: (string) $response->getContent(), searchService: $searchService) as $path) {
                $this->checkedPathCount++;

                if (! in_array($path, $navigationPaths, true)) {
                    $missing[] = $path.' ('.$landingRoute.')';
                }
            }
        }

        return array_values(array_unique($missing));
    }

    private function getSidebarPaths(string $html, AdvancedSearchService $searchService): array
    {
        $start = strpos($html, 'id="v2-ctxpanel"');

        if ($start === false) {
            return [];
        }

        preg_match_all('/href="([^"#]+)"/', substr($html, $start, (int) strpos($html, '</aside>', $start) - $start), $matches);
        $panelHosts = array_filter([parse_url(url('/'), PHP_URL_HOST), config('app.host_domain')]);
        $paths = [];

        foreach ($matches[1] as $href) {
            $href = html_entity_decode($href);
            $path = in_array(parse_url($href, PHP_URL_HOST), $panelHosts, true) ? ltrim((string) parse_url($href, PHP_URL_PATH), '/') : '';

            if ($path !== '' && $searchService->isPanelUri(uri: $path)) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }
}
