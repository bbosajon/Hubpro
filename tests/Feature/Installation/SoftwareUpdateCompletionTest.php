<?php

namespace Tests\Feature\Installation;

use App\Http\Controllers\Admin\Settings\EnvironmentSettingsController;
use App\Http\Controllers\UpdateController;
use App\Http\Requests\Shared\System\PurchaseCodeUpdateRequest;
use App\Services\New\SoftwareUpdateService;
use App\Traits\UpdateClass;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SoftwareUpdateCompletionTest extends TestCase
{
    private const INSTALLED_VERSION = '16.6';

    private const CUSTOMER_APP_NAME = 'MyShop';

    private const CUSTOMER_SESSION_LIFETIME = '120';

    private const NON_LOCAL_ADDRESS = '203.0.113.10';

    private string $environmentDirectory;

    private string $originalEnvironmentPath;

    private string $originalEnvironmentFile;

    private ?string $originalActivationConfig = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalEnvironmentPath = $this->app->environmentPath();
        $this->originalEnvironmentFile = $this->app->environmentFile();
        $this->environmentDirectory = sys_get_temp_dir().'/software-update-test-'.uniqid();
        mkdir($this->environmentDirectory);
        $this->app->useEnvironmentPath($this->environmentDirectory);
        $this->app->loadEnvironmentFrom('.env');

        $activationConfig = base_path('config/system-addons.php');
        $this->originalActivationConfig = is_file($activationConfig) ? file_get_contents($activationConfig) : null;
    }

    protected function tearDown(): void
    {
        $activationConfig = base_path('config/system-addons.php');
        $this->originalActivationConfig === null ? @unlink($activationConfig) : file_put_contents($activationConfig, $this->originalActivationConfig);

        @unlink($this->environmentDirectory.'/.env');
        @rmdir($this->environmentDirectory);
        $this->app->useEnvironmentPath($this->originalEnvironmentPath);
        $this->app->loadEnvironmentFrom($this->originalEnvironmentFile);
        RequestMemo::flush();

        parent::tearDown();
    }

    public function test_a_failed_licence_check_keeps_the_update_screen_open_and_the_customer_environment(): void
    {
        $this->writeEnvironment(lines: [
            'SOFTWARE_VERSION='.self::INSTALLED_VERSION,
            'APP_NAME='.self::CUSTOMER_APP_NAME,
            'SESSION_LIFETIME='.self::CUSTOMER_SESSION_LIFETIME,
        ]);
        config(['app.development_environment' => false, 'app.mode' => 'live']);
        Http::fake(['*' => Http::response(['active' => base64_encode('0'), 'errors' => ['Invalid purchase code']])]);
        $request = PurchaseCodeUpdateRequest::create('/update-system', 'POST', [
            'name' => 'Shop Owner',
            'email' => 'owner@example.test',
            'username' => 'owner',
            'purchase_key' => 'not-a-real-key',
        ], server: ['REMOTE_ADDR' => self::NON_LOCAL_ADDRESS]);
        $this->app->instance('request', $request);

        app(UpdateController::class)->updateSoftware($request);
        RequestMemo::flush();

        $this->assertSame(self::INSTALLED_VERSION, envFileValue('SOFTWARE_VERSION'));
        $this->assertTrue(isSoftwareUpdateUnfinished());
        $this->assertSame(self::CUSTOMER_APP_NAME, envFileValue('APP_NAME'));
        $this->assertSame(self::CUSTOMER_SESSION_LIFETIME, envFileValue('SESSION_LIFETIME'));
    }

    public function test_a_missing_environment_value_is_filled_and_a_present_one_is_kept(): void
    {
        $this->writeEnvironment(lines: ['APP_NAME='.self::CUSTOMER_APP_NAME]);

        Helpers::setEnvironmentValueWhenMissing(envKey: 'APP_NAME', envValue: 'replacement');
        Helpers::setEnvironmentValueWhenMissing(envKey: 'SESSION_LIFETIME', envValue: '60');

        $this->assertSame(self::CUSTOMER_APP_NAME, envFileValue('APP_NAME'));
        $this->assertSame('60', envFileValue('SESSION_LIFETIME'));
    }

    public function test_an_update_moves_a_live_environment_to_production_and_drops_the_unused_log_key(): void
    {
        $this->writeEnvironment(lines: ['APP_ENV=live', 'APP_LOG_LEVEL=debug', 'LOG_LEVEL=warning']);

        $this->makeUpdater()->normalizeLegacyEnvironmentKeys();

        $this->assertSame('production', envFileValue('APP_ENV'));
        $this->assertNull(envFileValue('APP_LOG_LEVEL'));
        $this->assertSame('warning', envFileValue('LOG_LEVEL'));
    }

    public function test_an_update_keeps_any_other_environment_name(): void
    {
        $this->writeEnvironment(lines: ['APP_ENV=staging']);

        $this->makeUpdater()->normalizeLegacyEnvironmentKeys();

        $this->assertSame('staging', envFileValue('APP_ENV'));
    }

    public function test_finishing_an_update_clears_the_caches_and_fills_the_missing_search_records_after_the_response(): void
    {
        $this->withoutDefer();
        Artisan::spy();

        app(SoftwareUpdateService::class)->refreshApplicationCaches();

        Artisan::shouldHaveReceived('call')->with('optimize:clear')->once();
        Artisan::shouldHaveReceived('call')->with('queue:restart')->once();
        Artisan::shouldHaveReceived('call')->with('advanced-search:rebuild', ['--missing' => true])->once();
        Artisan::shouldHaveReceived('call')->with('advanced-search:rebuild', ['--pages' => true])->once();
    }

    public function test_the_admin_migrate_button_runs_without_a_production_confirmation(): void
    {
        config(['app.mode' => 'live']);
        Artisan::shouldReceive('call')->once()->with('migrate', ['--force' => true])->andReturn(0);

        app(EnvironmentSettingsController::class)->optimizeSystem(Request::create('/', 'POST', ['optimize_type' => 'migrate']));
    }

    private function writeEnvironment(array $lines): void
    {
        file_put_contents($this->environmentDirectory.'/.env', implode(PHP_EOL, $lines).PHP_EOL);
        RequestMemo::flush();
    }

    private function makeUpdater(): object
    {
        return new class
        {
            use UpdateClass;
        };
    }
}
