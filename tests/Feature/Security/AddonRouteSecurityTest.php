<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Services\New\AddonService;
use App\Services\New\AdminRoleService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddonRouteSecurityTest extends TestCase
{
    private const FIXTURE_ADDON = 'ZzSecurityFixture';

    private string $activationConfigHash;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);

        $this->activationConfigHash = md5_file(config_path('system-addons.php'));
        $this->partialMock(AddonService::class, function (MockInterface $mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('syncPublicModuleLinks')->andReturnNull();
        });
        File::ensureDirectoryExists(base_path('Modules/'.self::FIXTURE_ADDON.'/Addon'));
        File::put(base_path('Modules/'.self::FIXTURE_ADDON.'/Addon/info.php'), "<?php return ['name' => 'fixture'];");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('Modules/'.self::FIXTURE_ADDON));

        parent::tearDown();
    }

    private function actAsAdmin(int $roleId, array $modules = []): void
    {
        $admin = new Admin(['admin_role_id' => $roleId, 'status' => 1]);
        $admin->id = $roleId === AdminRoleService::SUPER_ADMIN_ROLE_ID ? 1 : 999999;
        $admin->setRelation('role', new AdminRole(['status' => 1, 'module_access' => json_encode($modules)]));

        $this->actingAs($admin, 'admin');
    }

    private function zip(): UploadedFile
    {
        return UploadedFile::fake()->create('addon.zip', 10, 'application/zip');
    }

    public function test_employee_without_the_module_cannot_use_any_addon_action(): void
    {
        $this->actAsAdmin(roleId: 2, modules: ['retail.orders']);

        foreach (['publish', 'activation', 'upload', 'delete'] as $action) {
            $response = $this->post('admin/settings/system-setup/addon/'.$action, ['path' => 'Modules/'.self::FIXTURE_ADDON, 'file_upload' => $this->zip()]);
            $this->assertContains($response->getStatusCode(), [302, 403], $action);
            $this->assertDirectoryExists(base_path('Modules/'.self::FIXTURE_ADDON), $action);
        }
    }

    public function test_employee_with_the_module_who_is_not_master_admin_cannot_upload_or_delete(): void
    {
        $this->actAsAdmin(roleId: 2, modules: ['settings.themes']);

        $this->post('admin/settings/system-setup/addon/upload', ['file_upload' => $this->zip()])->assertForbidden();
        $this->post('admin/settings/system-setup/addon/delete', ['path' => 'Modules/'.self::FIXTURE_ADDON])->assertForbidden();
        $this->assertDirectoryExists(base_path('Modules/'.self::FIXTURE_ADDON));
    }

    public function test_employee_with_the_module_who_is_not_master_admin_cannot_publish(): void
    {
        $this->actAsAdmin(roleId: 2, modules: ['settings.themes']);

        $this->postJson('admin/settings/system-setup/addon/publish', ['path' => 'Modules/'.self::FIXTURE_ADDON])->assertForbidden();
        $this->postJson('admin/settings/system-setup/addon/publish', ['path' => 'Modules/NotInstalled'])->assertForbidden();
    }

    public function test_master_admin_reaches_addon_publish(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        $this->postJson('admin/settings/system-setup/addon/publish', ['path' => 'Modules/NotInstalled'], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
    }

    public function test_master_admin_delete_rejects_paths_that_are_not_installed_addons(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        foreach (['app', 'config', 'Modules/../app', 'Modules/NotInstalled', '../'] as $path) {
            $this->postJson('admin/settings/system-setup/addon/delete', ['path' => $path])->assertStatus(422);
        }

        $this->assertDirectoryExists(base_path('app'));
        $this->assertDirectoryExists(base_path('config'));
    }

    public function test_master_admin_deletes_an_installed_addon(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        $this->postJson('admin/settings/system-setup/addon/delete', ['path' => 'Modules/'.self::FIXTURE_ADDON], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertJson(['status' => 'success']);

        $this->assertDirectoryDoesNotExist(base_path('Modules/'.self::FIXTURE_ADDON));
    }

    public function test_addon_actions_are_served_only_by_the_system_setup_group(): void
    {
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        foreach (['index', 'publish', 'activation', 'upload', 'delete'] as $action) {
            $this->assertFalse(Route::has('admin.settings.addon.'.$action), $action);
            $this->assertTrue(Route::has('admin.settings.system-setup.addon.'.$action), $action);
        }

        $this->assertTrue(Route::has('admin.addon.index'));
        $this->post('admin/settings/addon/delete', ['path' => 'Modules/'.self::FIXTURE_ADDON])->assertNotFound();
        $this->assertDirectoryExists(base_path('Modules/'.self::FIXTURE_ADDON));
    }

    public function test_anonymous_activation_check_post_is_refused_and_config_is_untouched(): void
    {
        $this->post('activation-check', ['username' => 'x', 'purchase_key' => 'y', 'email' => 'a@b.test'])->assertNotFound();

        $this->assertSame($this->activationConfigHash, md5_file(config_path('system-addons.php')));
    }

    public static function throttledRoutes(): array
    {
        return [
            'captcha session code' => ['post', 'get-session-recaptcha-code', 30],
            'captcha response store' => ['post', 'g-recaptcha-response-store', 30],
            'captcha session store' => ['get', 'g-recaptcha-session-store', 30],
            'topic subscription' => ['post', 'system/subscribe-to-topic', 10],
        ];
    }

    private function useFreshIp(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.'.random_int(1, 250).'.'.random_int(1, 250).'.'.random_int(1, 250)]);
    }

    #[DataProvider('throttledRoutes')]
    public function test_each_route_is_rate_limited_after_its_limit(string $method, string $uri, int $limit): void
    {
        $this->useFreshIp();

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->assertNotSame(429, $this->{$method}($uri)->getStatusCode(), $uri);
        }

        $this->{$method}($uri)->assertStatus(429);
    }

    public function test_one_routes_limit_does_not_block_another_route_from_the_same_ip(): void
    {
        $this->useFreshIp();

        for ($attempt = 0; $attempt <= 10; $attempt++) {
            $this->post('system/subscribe-to-topic');
        }
        $this->post('system/subscribe-to-topic')->assertStatus(429);

        foreach (['get-session-recaptcha-code' => 'post', 'g-recaptcha-response-store' => 'post', 'g-recaptcha-session-store' => 'get'] as $uri => $method) {
            $this->assertNotSame(429, $this->{$method}($uri)->getStatusCode(), $uri);
        }
    }
}
