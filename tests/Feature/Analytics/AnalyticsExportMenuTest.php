<?php

namespace Tests\Feature\Analytics;

use App\Models\Admin;
use App\Models\Seller;
use App\Utils\AnalyticsMenu;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AnalyticsExportMenuTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SIDEBAR_PARTIAL = 'layouts.admin.partials.v2.sidebar.areas._analytics';

    private const RAIL_PARTIAL = 'layouts.admin.partials.v2.rail.areas._analytics';

    private const ADMIN_EXPORTS_SECTION = 'analytics-exports';

    private const VENDOR_EXPORTS_SECTION = 'vendor-analytics-exports';

    private const EXPORT_HISTORY_ITEM = 'export-history';

    private const ADMIN_EXPORTS_URL = '/admin/analytics/exports';

    private const VENDOR_EXPORTS_URL = '/vendor/analytics/exports';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_exports_sections_are_no_longer_listed_in_the_analytics_area(): void
    {
        $this->assertNotContains(self::ADMIN_EXPORTS_SECTION, config('business_modules.common.analytics.sections'));
        $this->assertNotContains(self::VENDOR_EXPORTS_SECTION, config('business_modules.common.analytics.panels.vendor.sections'));
    }

    public function test_the_admin_analytics_menu_lists_no_export_history_item(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');
        $this->app->instance('request', Request::create('/admin/analytics/business'));

        $this->assertMenuHasNoExportHistory(sections: AnalyticsMenu::sections(), sectionKey: self::ADMIN_EXPORTS_SECTION, exportsUrl: self::ADMIN_EXPORTS_URL);
    }

    public function test_the_vendor_analytics_menu_lists_no_export_history_item(): void
    {
        $this->actingAs($this->seller(), 'seller');
        $this->app->instance('request', Request::create('/vendor/analytics/sales'));

        $this->assertMenuHasNoExportHistory(sections: AnalyticsMenu::sections(panel: AnalyticsMenu::PANEL_VENDOR), sectionKey: self::VENDOR_EXPORTS_SECTION, exportsUrl: self::VENDOR_EXPORTS_URL);
    }

    public function test_a_super_admin_sidebar_and_rail_no_longer_link_to_export_history(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $this->assertNoExportsInBothPartials();
    }

    public function test_an_operations_only_employee_sidebar_and_rail_no_longer_link_to_export_history(): void
    {
        $this->actingAs($this->employeeHolding(permissions: ['reports.operations']), 'admin');

        $this->assertNoExportsInBothPartials();
    }

    public function test_an_employee_without_any_report_permission_sees_no_exports_section(): void
    {
        $this->actingAs($this->employeeHolding(permissions: ['catalog']), 'admin');
        $this->app->instance('request', Request::create('/admin/analytics/business'));

        $this->assertStringNotContainsString('data-section="'.self::ADMIN_EXPORTS_SECTION.'"', view(self::SIDEBAR_PARTIAL)->render());
    }

    private function assertMenuHasNoExportHistory(array $sections, string $sectionKey, string $exportsUrl): void
    {
        $this->assertNotSame([], $sections);
        $this->assertNotContains($sectionKey, array_column($sections, 'key'));

        foreach ($sections as $section) {
            foreach ($section['items'] as $item) {
                foreach ([$item, ...$item['children']] as $entry) {
                    $this->assertNotSame(self::EXPORT_HISTORY_ITEM, $entry['key']);
                    $this->assertStringNotContainsString($exportsUrl, (string) $entry['url']);
                }
            }
        }
    }

    private function assertNoExportsInBothPartials(): void
    {
        $this->app->instance('request', Request::create('/admin/analytics/business'));

        $sidebar = view(self::SIDEBAR_PARTIAL)->render();
        $rail = view(self::RAIL_PARTIAL)->render();

        $this->assertStringContainsString('data-section="', $sidebar);
        $this->assertStringNotContainsString('data-section="'.self::ADMIN_EXPORTS_SECTION.'"', $sidebar);
        $this->assertStringNotContainsString(self::ADMIN_EXPORTS_URL, $sidebar);
        $this->assertStringNotContainsString('data-section="'.self::ADMIN_EXPORTS_SECTION.'"', $rail);
        $this->assertStringNotContainsString(self::ADMIN_EXPORTS_URL, $rail);
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }

    private function seller(): Seller
    {
        return $this->requireFixture(Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->first(), 'approved vendor');
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'export menu fixture '.uniqid(),
            'status' => 1,
            'module_access' => json_encode(array_values($permissions)),
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'export menu employee',
            'email' => uniqid('menu').'@example.test',
            'password' => bcrypt('secret'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }
}
