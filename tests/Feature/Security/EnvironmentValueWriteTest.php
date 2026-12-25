<?php

namespace Tests\Feature\Security;

use App\Http\Requests\Admin\Setting\System\EnvironmentUpdateRequest;
use App\Http\Requests\Admin\Setting\System\SoftwareUpdateRequest;
use App\Models\Admin;
use App\Services\New\AdminRoleService;
use App\Traits\SettingsTrait;
use App\Utils\Helpers;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Tests\TestCase;

class EnvironmentValueWriteTest extends TestCase
{
    private string $environmentDirectory;

    private string $originalEnvironmentPath;

    private string $originalEnvironmentFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalEnvironmentPath = $this->app->environmentPath();
        $this->originalEnvironmentFile = $this->app->environmentFile();
        $this->environmentDirectory = sys_get_temp_dir().'/env-write-test-'.uniqid();
        mkdir($this->environmentDirectory);
        file_put_contents($this->environmentDirectory.'/.env', "APP_MODE=live\nAPP_DEBUG=false\n");
        $this->app->useEnvironmentPath($this->environmentDirectory);
        $this->app->loadEnvironmentFrom('.env');
    }

    protected function tearDown(): void
    {
        @unlink($this->environmentDirectory.'/.env');
        @rmdir($this->environmentDirectory);
        $this->app->useEnvironmentPath($this->originalEnvironmentPath);
        $this->app->loadEnvironmentFrom($this->originalEnvironmentFile);

        parent::tearDown();
    }

    public function test_a_value_with_a_line_break_or_quote_never_reaches_the_environment_file(): void
    {
        $writer = new class
        {
            use SettingsTrait;
        };

        foreach (["false\nDB_HOST=evil", 'false"', "live\r\nAPP_KEY=x", 'a\\'] as $value) {
            try {
                $writer->setEnvironmentValue(envKey: 'APP_DEBUG', envValue: $value);
                $this->fail('An injected environment value was written.');
            } catch (InvalidArgumentException) {
            }

            try {
                Helpers::setEnvironmentValue('APP_DEBUG', $value);
                $this->fail('An injected environment value was written through the helper.');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame("APP_MODE=live\nAPP_DEBUG=false\n", file_get_contents($this->environmentDirectory.'/.env'));
    }

    public function test_a_plain_value_is_still_written(): void
    {
        $writer = new class
        {
            use SettingsTrait;
        };

        $writer->setEnvironmentValue(envKey: 'APP_MODE', envValue: 'dev');

        $this->assertStringContainsString('APP_MODE=dev', file_get_contents($this->environmentDirectory.'/.env'));
    }

    public function test_the_environment_form_accepts_only_the_listed_values(): void
    {
        $rules = (new EnvironmentUpdateRequest)->rules();

        $this->assertTrue(Validator::make(['app_debug' => 'true', 'app_mode' => 'dev'], $rules)->passes());
        $this->assertTrue(Validator::make(['app_debug' => "false\nDB_HOST=evil"], $rules)->fails());
        $this->assertTrue(Validator::make(['app_mode' => 'demo'], $rules)->fails());
    }

    public function test_only_the_master_admin_may_upload_a_software_update(): void
    {
        $employee = new Admin;
        $employee->forceFill(['id' => 999001, 'admin_role_id' => AdminRoleService::SUPER_ADMIN_ROLE_ID + 1]);
        $master = new Admin;
        $master->forceFill(['id' => 999002, 'admin_role_id' => AdminRoleService::SUPER_ADMIN_ROLE_ID]);

        $this->actingAs($employee, 'admin');
        $this->assertFalse((new SoftwareUpdateRequest)->authorize());

        $this->actingAs($master, 'admin');
        $this->assertTrue((new SoftwareUpdateRequest)->authorize());
    }
}
