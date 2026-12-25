<?php

namespace Tests\Feature\Migration;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FreshInstallModuleMigrationsTest extends TestCase
{
    private const VERSIONED_MODULES = ['Auction', 'Builder', 'Wholesale'];

    private const BOOT_AND_LIST_MIGRATION_PATHS = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo json_encode($app->make("migrator")->paths());';

    private string $scratchStorage;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VERSIONED_MODULES as $moduleName) {
            if (! $this->isShippedAndEnabled(moduleName: $moduleName)) {
                $this->markTestSkipped("{$moduleName} is not shipped, enabled and on a supported version in this tree.");
            }
        }

        $this->scratchStorage = sys_get_temp_dir().'/fresh-install-storage-'.getmypid().'-'.bin2hex(random_bytes(4));

        foreach (['app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'bootstrap-cache'] as $directory) {
            File::ensureDirectoryExists($this->scratchStorage.'/'.$directory);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratchStorage);

        parent::tearDown();
    }

    public function test_one_migrate_on_a_fresh_install_without_a_record_file_loads_every_versioned_module(): void
    {
        $loadedModules = $this->modulesWithLoadedMigrations();

        foreach (self::VERSIONED_MODULES as $moduleName) {
            $this->assertContains($moduleName, $loadedModules, "{$moduleName} migrations must load on the first migrate of a fresh install.");
        }

        $this->assertFileDoesNotExist($this->scratchStorage.'/app/addon-installations.json');
    }

    public function test_an_older_recorded_version_keeps_that_module_out_of_migrate_until_its_installation_is_completed(): void
    {
        $records = [];

        foreach (self::VERSIONED_MODULES as $moduleName) {
            $records[$moduleName] = ['version' => $moduleName === 'Auction' ? '0.9' : $this->shippedVersion(moduleName: $moduleName)];
        }

        file_put_contents($this->scratchStorage.'/app/addon-installations.json', json_encode($records));

        $loadedModules = $this->modulesWithLoadedMigrations();

        $this->assertNotContains('Auction', $loadedModules);
        $this->assertContains('Builder', $loadedModules);
        $this->assertContains('Wholesale', $loadedModules);
    }

    private function modulesWithLoadedMigrations(): array
    {
        $bootstrapCache = $this->scratchStorage.'/bootstrap-cache';
        $process = new Process(
            command: [PHP_BINARY, '-r', self::BOOT_AND_LIST_MIGRATION_PATHS],
            cwd: base_path(),
            env: [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql_testing',
                'DB_DATABASE' => (string) config('database.connections.mysql_testing.database'),
                'DB_TEST_DATABASE' => (string) config('database.connections.mysql_testing.database'),
                'LARAVEL_STORAGE_PATH' => $this->scratchStorage,
                'APP_CONFIG_CACHE' => $bootstrapCache.'/config.php',
                'APP_SERVICES_CACHE' => $bootstrapCache.'/services.php',
                'APP_PACKAGES_CACHE' => $bootstrapCache.'/packages.php',
                'APP_ROUTES_CACHE' => $bootstrapCache.'/routes.php',
                'APP_EVENTS_CACHE' => $bootstrapCache.'/events.php',
            ],
            timeout: 120,
        );
        $process->mustRun();

        $paths = json_decode(trim($process->getOutput()), true);
        $this->assertIsArray($paths, 'The booted app did not list its migration paths: '.$process->getOutput().$process->getErrorOutput());

        $modules = [];

        foreach ($paths as $path) {
            if (preg_match('#/Modules/([^/]+)/database/migrations/?$#', $path, $match) === 1) {
                $modules[] = $match[1];
            }
        }

        return $modules;
    }

    private function isShippedAndEnabled(string $moduleName): bool
    {
        $version = $this->shippedVersion(moduleName: $moduleName);

        return $version !== null
            && (getModuleStatuses(refresh: true)[$moduleName] ?? false) === true
            && isAddonVersionSupported(moduleName: $moduleName, version: $version);
    }

    private function shippedVersion(string $moduleName): ?string
    {
        $infoPath = base_path('Modules/'.$moduleName.'/Addon/info.php');
        $info = is_file($infoPath) ? include $infoPath : null;

        return is_array($info) && isset($info['version']) ? (string) $info['version'] : null;
    }
}
