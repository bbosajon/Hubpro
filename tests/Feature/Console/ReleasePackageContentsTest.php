<?php

namespace Tests\Feature\Console;

use App\Services\New\AddonService;
use App\Traits\ReleasePackageTrait;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use ReflectionMethod;
use Tests\Feature\Concerns\RequiresEnforcedFilePermissions;
use Tests\TestCase;
use ZipArchive;

class ReleasePackageContentsTest extends TestCase
{
    use RequiresEnforcedFilePermissions;

    private const PACKAGER_INFO = [
        'Auction' => ['software_id' => '10000300', 'name' => 'Auction', 'module_name' => 'Auction', 'is_published' => 1, 'purchase_code' => 'test', 'username' => 'test', 'version' => '1.1'],
        'Wholesale' => ['software_id' => '10000301', 'name' => 'Wholesale', 'module_name' => 'Wholesale', 'is_published' => 1, 'purchase_code' => '123456', 'username' => 'user', 'version' => '1.0'],
        'AI' => ['software_id' => '12345678', 'name' => 'AI', 'module_name' => 'AI', 'is_published' => 1, 'purchase_code' => '123456', 'username' => 'user'],
        'Gateways' => ['software_id' => '48481246', 'name' => 'Gateways', 'module_name' => 'Gateways', 'is_published' => 1, 'purchase_code' => 'test', 'username' => 'test', 'version' => '1.5'],
    ];

    private const MODULES_WITHOUT_ADDON_INFO = ['Blog', 'ApiPlayground'];

    private const PACKAGER_STORAGE_FILES = [
        'storage/.htaccess',
        'storage/app/public/.htaccess',
        'storage/app/public/product/packager-upload.png',
        'storage/app/decimal-columns-before-30-12.json',
        'storage/app/db-backups/products.sql',
        'storage/app/ledger-backups/orders.json',
        'storage/app/ledger-backfill-issues.json',
        'storage/app/addon-installations.json',
        'storage/app/software-update-completion.json',
        'storage/app/load-test/manifest.json',
        'storage/framework/maintenance.php',
        'storage/framework/sessions/.gitignore',
        'storage/framework/sessions/packager-session',
        'storage/framework/views/compiled.php',
        'storage/logs/.gitignore',
        'storage/logs/laravel.log',
        'storage/debugbar/request.json',
        'storage/data/sidebar-search.json',
        'storage/oauth-private.key',
    ];

    private const SHIPPED_STORAGE_FILES = [
        'storage/.htaccess',
        'storage/app/public/.htaccess',
        'storage/data/sidebar-search.json',
        'storage/framework/maintenance.php',
        'storage/framework/sessions/.gitignore',
        'storage/logs/.gitignore',
    ];

    private string $scratchBasePath;

    private string $originalBasePath;

    private string $originalStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalBasePath = $this->app->basePath();
        $this->originalStoragePath = $this->app->storagePath();
        $this->scratchBasePath = sys_get_temp_dir().'/release-package-contents-'.getmypid().'-'.bin2hex(random_bytes(4));

        $this->createPackagerTree();
        $this->app->setBasePath($this->scratchBasePath);
        $this->app->useStoragePath($this->scratchBasePath.'/storage');
        config(['modules.activators.file.statuses-file' => $this->scratchBasePath.'/modules_statuses.json']);
        forgetAddonPublishedStatuses();
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBasePath);
        $this->app->useStoragePath($this->originalStoragePath);
        config(['modules.activators.file.statuses-file' => base_path('modules_statuses.json')]);
        forgetAddonPublishedStatuses();
        File::deleteDirectory($this->scratchBasePath);

        parent::tearDown();
    }

    public function test_the_update_package_ships_addon_release_info_without_any_activation(): void
    {
        $this->runUpdatePackageCommand();

        $this->assertSame([], glob($this->scratchBasePath.'/Modules/*/Addon/info.php'));

        $releaseInfo = include $this->scratchBasePath.'/Modules/AI/'.AddonService::RELEASE_INFO_FILE;

        $this->assertSame(array_diff_key(self::PACKAGER_INFO['AI'], AddonService::NOT_ACTIVATED_INFO), $releaseInfo);

        foreach (['Auction', 'Wholesale', 'Builder', 'Gateways', 'ApiPlayground'] as $moduleName) {
            $this->assertDirectoryDoesNotExist($this->scratchBasePath.'/Modules/'.$moduleName);
            $this->assertDirectoryDoesNotExist($this->scratchBasePath.'/public/Modules/'.$moduleName);
        }
    }

    public function test_the_update_package_never_ships_the_packagers_module_statuses_environment_or_activation_config(): void
    {
        $this->runUpdatePackageCommand();

        $this->assertFileDoesNotExist($this->scratchBasePath.'/modules_statuses.json');
        $this->assertFileDoesNotExist($this->scratchBasePath.'/.env');
        $this->assertFileDoesNotExist($this->scratchBasePath.'/config/system-addons.php');
        $this->assertStringEqualsFile($this->scratchBasePath.'/app/Providers/RouteServiceProvider.php', 'update-routes');
    }

    public function test_the_update_package_ships_no_cached_bootstrap_file(): void
    {
        $this->runUpdatePackageCommand();

        $this->assertSame([], glob($this->scratchBasePath.'/bootstrap/cache/*.php'));
        $this->assertFileExists($this->scratchBasePath.'/bootstrap/cache/.gitignore');
    }

    public function test_the_update_package_drops_the_end_to_end_test_folders_and_saved_sessions(): void
    {
        foreach (['playwright/.auth/admin.json', 'playwright-report/index.html', 'test-results/run/trace.zip', 'tests-e2e/admin/login.spec.ts'] as $path) {
            $this->writeFile(path: $path, contents: 'local');
        }

        $this->runUpdatePackageCommand();

        foreach (['playwright', 'playwright-report', 'test-results', 'tests-e2e'] as $directory) {
            $this->assertDirectoryDoesNotExist($this->scratchBasePath.'/'.$directory);
        }
    }

    public function test_the_update_package_keeps_only_the_release_storage_files_and_shipped_themes(): void
    {
        $this->runUpdatePackageCommand();

        $this->assertSame(self::SHIPPED_STORAGE_FILES, $this->storageFiles());
        $this->assertDirectoryExists($this->scratchBasePath.'/resources/themes/default');
        $this->assertDirectoryExists($this->scratchBasePath.'/resources/themes/theme_aster');
        $this->assertDirectoryDoesNotExist($this->scratchBasePath.'/resources/themes/client_theme');
    }

    public function test_the_installable_package_ships_every_addon_and_its_module_status_not_activated(): void
    {
        $addonService = app(AddonService::class);
        $this->invokePackageStep(method: 'removeModules', arguments: [['Gateways']]);

        $this->assertTrue($addonService->deactivateShippedAddons());
        $this->assertTrue($addonService->deactivateShippedModuleStatuses());

        foreach (['Auction', 'Wholesale', 'AI'] as $moduleName) {
            $info = include $this->scratchBasePath.'/Modules/'.$moduleName.'/Addon/info.php';

            $this->assertSame(array_merge(self::PACKAGER_INFO[$moduleName], AddonService::NOT_ACTIVATED_INFO), $info);
        }

        $this->assertSame(
            ['Blog' => true, 'AI' => true, 'Auction' => false, 'Wholesale' => false, 'ApiPlayground' => true],
            json_decode((string) file_get_contents($this->scratchBasePath.'/modules_statuses.json'), true),
        );
    }

    public function test_the_installable_package_ships_a_clean_activation_config(): void
    {
        $this->invokePackageStep(method: 'removeDevelopmentFiles');

        $this->assertTrue(app(AddonService::class)->writeDefaultActivationConfig());

        $activationConfig = include $this->scratchBasePath.'/config/system-addons.php';

        $this->assertSame(['admin_panel', 'vendor_panel', 'user_app', 'vendor_app', 'deliveryman_app', 'theme_lifestyle'], array_keys($activationConfig));

        foreach ($activationConfig as $appConfig) {
            $this->assertSame('0', $appConfig['active']);
            $this->assertSame('', $appConfig['purchase_key']);
            $this->assertSame('', $appConfig['username']);
        }
    }

    public function test_release_packages_strip_storage_down_to_the_release_files(): void
    {
        $this->invokePackageStep(method: 'removeDevelopmentFiles');

        $this->assertSame(self::SHIPPED_STORAGE_FILES, $this->storageFiles());
        $this->assertFileDoesNotExist($this->scratchBasePath.'/config/system-addons.php');
        $this->assertSame([], glob($this->scratchBasePath.'/bootstrap/cache/*.php'));
        $this->assertFileExists($this->scratchBasePath.'/bootstrap/cache/.gitignore');
    }

    public function test_both_package_commands_refuse_a_git_checkout_without_force(): void
    {
        File::ensureDirectoryExists($this->scratchBasePath.'/.git');

        $this->runPackageCommand(command: 'prepare:updatable')->assertFailed();
        $this->runPackageCommand(command: 'prepare:installable')->assertFailed();

        $this->assertPackagerTreeUntouched();
    }

    public function test_both_package_commands_refuse_dev_packages_outside_a_local_environment(): void
    {
        $this->writeFile(path: 'vendor/composer/installed.json', contents: json_encode(['dev' => true, 'packages' => []]));

        $this->runPackageCommand(command: 'prepare:updatable')->assertFailed();
        $this->runPackageCommand(command: 'prepare:installable')->assertFailed();

        $this->assertPackagerTreeUntouched();
    }

    public function test_a_local_environment_builds_the_update_package_with_dev_packages_installed(): void
    {
        $this->writeFile(path: 'vendor/composer/installed.json', contents: json_encode(['dev' => true, 'packages' => []]));
        $this->app['env'] = 'local';

        $this->runPackageCommand(command: 'prepare:updatable')
            ->expectsOutputToContain('Building anyway because APP_ENV is local')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->scratchBasePath.'/.env');
    }

    public function test_force_builds_the_update_package_from_a_git_checkout(): void
    {
        File::ensureDirectoryExists($this->scratchBasePath.'/.git');

        $this->runPackageCommand(command: 'prepare:updatable', options: ['--force' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertFileDoesNotExist($this->scratchBasePath.'/.env');
        $this->assertSame([], glob($this->scratchBasePath.'/Modules/*/Addon/info.php'));
    }

    public function test_an_interactive_run_stops_unless_the_in_place_build_is_confirmed(): void
    {
        $this->runPackageCommand(command: 'prepare:updatable', options: [])
            ->expectsConfirmation('This rewrites '.$this->scratchBasePath.' in place and deletes .env, local storage files and addon activation. Continue?', 'no')
            ->assertFailed();

        $this->assertPackagerTreeUntouched();
    }

    public function test_the_update_package_fails_when_an_addon_release_file_cannot_be_written(): void
    {
        $this->requireEnforcedFilePermissions();
        $addonDirectory = $this->scratchBasePath.'/Modules/AI/Addon';
        chmod($addonDirectory, 0555);

        try {
            $this->runUpdatePackageCommandExpectingFailure();
        } finally {
            chmod($addonDirectory, 0755);
        }

        $this->assertFileDoesNotExist($addonDirectory.'/'.basename(AddonService::RELEASE_INFO_FILE));
    }

    public function test_the_installable_package_is_built_end_to_end_with_nothing_activated(): void
    {
        $this->createInstallerFiles();

        $this->runPackageCommand(command: 'prepare:installable')->assertSuccessful();

        foreach (['Auction', 'Wholesale', 'Gateways', 'ApiPlayground'] as $moduleName) {
            $this->assertDirectoryDoesNotExist($this->scratchBasePath.'/Modules/'.$moduleName);
        }

        $aiInfo = include $this->scratchBasePath.'/Modules/AI/Addon/info.php';
        $activationConfig = include $this->scratchBasePath.'/config/system-addons.php';

        $this->assertSame(array_merge(self::PACKAGER_INFO['AI'], AddonService::NOT_ACTIVATED_INFO), $aiInfo);
        $this->assertSame(['Blog' => true, 'AI' => true], json_decode((string) file_get_contents($this->scratchBasePath.'/modules_statuses.json'), true));
        $this->assertSame(['0'], array_values(array_unique(array_column($activationConfig, 'active'))));
        $this->assertSame([''], array_values(array_unique(array_column($activationConfig, 'purchase_key'))));
        $this->assertStringEqualsFile($this->scratchBasePath.'/.env', 'APP_KEY=');
        $this->assertStringEqualsFile($this->scratchBasePath.'/app/Providers/RouteServiceProvider.php', 'install-routes');
        $this->assertFileExists($this->scratchBasePath.'/storage/app/banner/default.png');
        $this->assertFileDoesNotExist($this->scratchBasePath.'/storage/app/db-backups/products.sql');
        $this->assertFileDoesNotExist($this->scratchBasePath.'/storage/app/public/product/packager-upload.png');
        $this->assertSame([], glob($this->scratchBasePath.'/bootstrap/cache/*.php'));
    }

    public function test_the_installable_package_fails_when_an_addon_info_cannot_be_written(): void
    {
        $this->requireEnforcedFilePermissions();
        $this->createInstallerFiles();
        $infoPath = $this->scratchBasePath.'/Modules/AI/Addon/info.php';
        chmod($infoPath, 0444);

        try {
            $this->runPackageCommand(command: 'prepare:installable')->assertFailed();
        } finally {
            chmod($infoPath, 0644);
        }

        $this->assertSame(self::PACKAGER_INFO['AI'], include $infoPath);
    }

    private function runUpdatePackageCommandExpectingFailure(): void
    {
        $this->runPackageCommand(command: 'prepare:updatable')->assertFailed();
    }

    private function createInstallerFiles(): void
    {
        $this->writeFile(path: '.env.example', contents: 'APP_KEY=');
        $this->writeFile(path: 'installation/activate_install_routes.txt', contents: 'install-routes');

        File::ensureDirectoryExists($this->scratchBasePath.'/installation/backup');
        $zip = new ZipArchive;
        $zip->open($this->scratchBasePath.'/installation/backup/public.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('banner/default.png', 'default-image');
        $zip->close();
    }

    private function runUpdatePackageCommand(): void
    {
        $this->runPackageCommand(command: 'prepare:updatable')->assertSuccessful();
    }

    private function runPackageCommand(string $command, array $options = ['--no-interaction' => true]): PendingCommand
    {
        Artisan::command('debugbar:clear', fn (): int => 0);
        Artisan::command('optimize:clear', fn (): int => 0);

        return $this->artisan($command, $options);
    }

    private function assertPackagerTreeUntouched(): void
    {
        $this->assertStringEqualsFile($this->scratchBasePath.'/.env', 'APP_KEY=packager-secret');
        $this->assertFileExists($this->scratchBasePath.'/Modules/Auction/Addon/info.php');
        $this->assertFileExists($this->scratchBasePath.'/storage/app/db-backups/products.sql');
    }

    private function invokePackageStep(string $method, array $arguments = []): void
    {
        $package = new class
        {
            use ReleasePackageTrait;
        };

        (new ReflectionMethod($package, $method))->invoke($package, ...$arguments);
    }

    private function storageFiles(): array
    {
        $files = array_map(
            fn ($file): string => 'storage/'.str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname()),
            File::allFiles(directory: $this->scratchBasePath.'/storage', hidden: true),
        );
        sort($files);

        return $files;
    }

    private function createPackagerTree(): void
    {
        foreach (self::PACKAGER_INFO as $moduleName => $info) {
            $this->writeFile(path: 'Modules/'.$moduleName.'/module.json', contents: json_encode(['name' => $moduleName]));
            $this->writeFile(path: 'Modules/'.$moduleName.'/Addon/info.php', contents: '<?php return '.var_export($info, true).';');
        }

        foreach (self::MODULES_WITHOUT_ADDON_INFO as $moduleName) {
            $this->writeFile(path: 'Modules/'.$moduleName.'/module.json', contents: json_encode(['name' => $moduleName]));
        }

        foreach (self::PACKAGER_STORAGE_FILES as $file) {
            $this->writeFile(path: $file, contents: 'fixture');
        }

        $this->writeFile(path: 'public/Modules/Gateways/module-assets/logo.png', contents: 'fixture');
        $this->writeFile(path: 'modules_statuses.json', contents: json_encode(['Blog' => true, 'Gateways' => true, 'AI' => true, 'Auction' => true, 'Wholesale' => true, 'ApiPlayground' => true, 'Builder' => true]));
        $this->writeFile(path: '.env', contents: 'APP_KEY=packager-secret');
        $this->writeFile(path: 'config/system-addons.php', contents: "<?php return ['admin_panel' => ['active' => '1', 'purchase_key' => 'packager-key']];");
        $this->writeFile(path: 'vendor/composer/installed.json', contents: json_encode(['dev' => false, 'packages' => []]));
        $this->writeFile(path: 'installation/activate_update_routes.txt', contents: 'update-routes');
        $this->writeFile(path: 'app/Providers/RouteServiceProvider.php', contents: 'live-routes');
        $this->writeFile(path: 'bootstrap/cache/config.php', contents: "<?php return ['app' => ['key' => 'packager-app-key']];");
        $this->writeFile(path: 'bootstrap/cache/storage_files.php', contents: '<?php return [];');
        $this->writeFile(path: 'bootstrap/cache/.gitignore', contents: '*');
        $this->writeFile(path: 'resources/themes/default/theme.php', contents: 'fixture');
        $this->writeFile(path: 'resources/themes/theme_aster/theme.php', contents: 'fixture');
        $this->writeFile(path: 'resources/themes/client_theme/theme.php', contents: 'fixture');
    }

    private function writeFile(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($this->scratchBasePath.'/'.$path));
        file_put_contents($this->scratchBasePath.'/'.$path, $contents);
    }
}
