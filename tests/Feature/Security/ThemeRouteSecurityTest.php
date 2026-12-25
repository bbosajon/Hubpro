<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Services\New\AdminRoleService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ThemeRouteSecurityTest extends TestCase
{
    private const FIXTURE_THEME = 'zz_security_fixture';

    protected function setUp(): void
    {
        parent::setUp();

        File::ensureDirectoryExists(base_path('resources/themes/'.self::FIXTURE_THEME.'/public/addon'));
        File::put(base_path('resources/themes/'.self::FIXTURE_THEME.'/public/addon/info.php'), "<?php return ['name' => 'fixture'];");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('resources/themes/'.self::FIXTURE_THEME));

        parent::tearDown();
    }

    private function actAsAdmin(int $roleId, array $modules = ['settings.themes']): void
    {
        $admin = new Admin(['admin_role_id' => $roleId, 'status' => 1]);
        $admin->id = $roleId === AdminRoleService::SUPER_ADMIN_ROLE_ID ? 1 : 999999;
        $admin->setRelation('role', new AdminRole(['status' => 1, 'module_access' => json_encode($modules)]));

        $this->actingAs($admin, 'admin');
    }

    public function test_traversal_and_unknown_theme_names_are_rejected_and_nothing_is_deleted(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        foreach (['../../app', '../themes', '..', '.', 'theme_that_is_not_installed', 'resources/themes/default'] as $theme) {
            $this->postJson('admin/settings/system-setup/theme/delete', ['theme' => $theme])->assertStatus(422);
        }

        $this->assertDirectoryExists(base_path('app'));
        $this->assertDirectoryExists(base_path('resources/themes/default'));
        $this->assertDirectoryExists(base_path('resources/themes/'.self::FIXTURE_THEME));
    }

    public function test_employee_with_the_module_who_is_not_master_admin_cannot_delete_or_install(): void
    {
        $this->actAsAdmin(roleId: 2);

        $this->postJson('admin/settings/system-setup/theme/delete', ['theme' => self::FIXTURE_THEME])->assertForbidden();
        $this->postJson('admin/settings/system-setup/theme/delete', ['theme' => '../../app'])->assertForbidden();
        $this->postJson('admin/settings/system-setup/theme/install', ['theme_upload' => UploadedFile::fake()->create('theme.zip', 10, 'application/zip')])->assertForbidden();

        $this->assertDirectoryExists(base_path('app'));
        $this->assertDirectoryExists(base_path('resources/themes/'.self::FIXTURE_THEME));
    }

    public function test_employee_with_the_module_who_is_not_master_admin_cannot_publish(): void
    {
        $this->actAsAdmin(roleId: 2);

        $this->postJson('admin/settings/system-setup/theme/publish', ['theme' => self::FIXTURE_THEME])->assertForbidden();
        $this->postJson('admin/settings/system-setup/theme/publish', ['theme' => 'theme_that_is_not_installed'])->assertForbidden();
    }

    public function test_master_admin_reaches_theme_publish(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        $this->postJson('admin/settings/system-setup/theme/publish', ['theme' => 'theme_that_is_not_installed'])->assertOk()->assertJson(['flag' => 'invalid']);
    }

    public function test_the_built_in_and_the_active_theme_cannot_be_deleted(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        $this->postJson('admin/settings/system-setup/theme/delete', ['theme' => 'default'])->assertOk()->assertJson(['status' => 'error']);
        $this->assertDirectoryExists(base_path('resources/themes/default'));

        $this->postJson('admin/settings/system-setup/theme/delete', ['theme' => theme_root_path()])->assertOk()->assertJson(['status' => 'error']);
        $this->assertDirectoryExists(base_path('resources/themes/'.theme_root_path()));
    }

    public function test_master_admin_deletes_an_installed_theme(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        $this->postJson('admin/settings/system-setup/theme/delete', ['theme' => self::FIXTURE_THEME])->assertOk()->assertJson(['status' => 'success']);

        $this->assertDirectoryDoesNotExist(base_path('resources/themes/'.self::FIXTURE_THEME));
        $this->assertDirectoryExists(base_path('resources/themes/default'));
    }
}
