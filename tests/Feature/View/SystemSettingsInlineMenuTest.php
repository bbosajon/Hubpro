<?php

namespace Tests\Feature\View;

use App\Models\Admin;
use App\Services\New\AdminRoleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SystemSettingsInlineMenuTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_master_admin_sees_the_software_update_tab(): void
    {
        $this->actingAs($this->admin(isMasterAdmin: true), 'admin');

        $this->assertStringContainsString(route('admin.settings.system-setup.software-update'), $this->renderMenu());
    }

    public function test_an_employee_does_not_see_the_software_update_tab(): void
    {
        $this->actingAs($this->admin(isMasterAdmin: false), 'admin');

        $this->assertStringNotContainsString(route('admin.settings.system-setup.software-update'), $this->renderMenu());
    }

    private function renderMenu(): string
    {
        return view('admin-views.system-setup.system-settings-inline-menu')->render();
    }

    private function admin(bool $isMasterAdmin): Admin
    {
        $query = Admin::query()->orderBy('id');

        return $this->requireFixture(
            $isMasterAdmin
                ? $query->where('admin_role_id', AdminRoleService::SUPER_ADMIN_ROLE_ID)->first()
                : $query->where('admin_role_id', '!=', AdminRoleService::SUPER_ADMIN_ROLE_ID)->first() ?? (new Admin)->forceFill(['id' => 0, 'admin_role_id' => 2]),
            'admin',
        );
    }
}
