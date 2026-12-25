<?php

namespace Tests\Feature\Providers;

use App\Services\New\AddonService;
use App\Services\New\SoftwareUpdateService;
use App\Traits\AddonListResponseTrait;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use Tests\Feature\Concerns\RequiresEnforcedFilePermissions;
use Tests\TestCase;
use ZipArchive;

class AddonUpdatePreservationTest extends TestCase
{
    use RequiresEnforcedFilePermissions;

    private const GATED_ADDON = 'Wholesale';

    private const GATED_ADDON_PATH = 'Modules/'.self::GATED_ADDON;

    private const CUSTOMER_ACTIVATION = ['is_published' => 1, 'purchase_code' => 'customer-purchase-code', 'username' => 'customer-buyer'];

    private const PACKAGER_ACTIVATION = ['is_published' => 1, 'purchase_code' => '123456', 'username' => 'user'];

    private const PACKAGE_FILE = 'storage/app/uploads/update.zip';

    private const RECORD_MIGRATION = 'database/migrations/2026_10_15_120000_record_installed_addon_versions.php';

    private const INFO_FAILURE_MESSAGE = 'The addon details could not be saved. Make the addon folder writable and try again.';

    private string $customerBasePath;

    private string $releaseBasePath;

    private string $originalBasePath;

    private string $originalStoragePath;

    private array $enabledModulePaths = [];

    private array $migrationPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        $scratchRoot = sys_get_temp_dir().'/addon-update-preservation-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->customerBasePath = $scratchRoot.'/customer';
        $this->releaseBasePath = $scratchRoot.'/release';
        $this->originalBasePath = $this->app->basePath();
        $this->originalStoragePath = $this->app->storagePath();

        File::ensureDirectoryExists($this->customerBasePath.'/Modules');
        File::ensureDirectoryExists($this->customerBasePath.'/storage/app');
        File::ensureDirectoryExists($this->releaseBasePath);
        $this->useCustomerInstall();
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBasePath);
        $this->app->useStoragePath($this->originalStoragePath);
        config([
            'modules.paths.modules' => base_path('Modules'),
            'modules.activators.file.statuses-file' => base_path('modules_statuses.json'),
        ]);
        File::deleteDirectory(dirname($this->customerBasePath));
        forgetAddonPublishedStatuses();

        parent::tearDown();
    }

    public function test_a_recorded_active_addon_keeps_its_purchase_code_through_the_update_and_its_completion(): void
    {
        $installedVersion = $this->supportedVersion();
        $shippedVersion = $installedVersion.'.1';
        $this->createCustomerAddon(version: $installedVersion, activation: self::CUSTOMER_ACTIVATION);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);
        $this->writeCustomerRecords(records: [self::GATED_ADDON => addonInstallationRecord(info: ['version' => $installedVersion, ...self::CUSTOMER_ACTIVATION])]);

        $this->applyUpdate(shippedVersion: $shippedVersion);

        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertFalse(addon_published_status(self::GATED_ADDON));
        $this->assertSame(['Modules/Blog', 'Modules/Courier'], $this->enabledModulePaths);
        $this->assertSame([$this->migrationPath(moduleName: 'Blog'), $this->migrationPath(moduleName: 'Courier')], $this->migrationPaths);

        $completion = app(AddonService::class)->completeInstallation(id: self::GATED_ADDON_PATH);

        $this->assertTrue($completion['status']);
        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertSame($shippedVersion, getAddonInstallationRecords(refresh: true)[self::GATED_ADDON]['version']);
        $this->assertSame(self::CUSTOMER_ACTIVATION['purchase_code'], getAddonInstallationRecords()[self::GATED_ADDON]['purchase_code']);
        $this->assertTrue(addon_published_status(self::GATED_ADDON));
    }

    public function test_an_active_addon_on_an_install_without_a_record_stays_active_after_the_update(): void
    {
        $installedVersion = $this->supportedVersion();
        $shippedVersion = $installedVersion.'.1';
        $this->createCustomerAddon(version: $installedVersion, activation: self::CUSTOMER_ACTIVATION);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);

        $this->applyUpdate(shippedVersion: $shippedVersion);

        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertFileDoesNotExist(getAddonInstallationRecordFile());
        $this->assertFileDoesNotExist($this->customerBasePath.'/'.self::GATED_ADDON_PATH.'/'.AddonService::RELEASE_INFO_FILE);
        $this->assertTrue(addon_published_status(self::GATED_ADDON));
        $this->assertContains($this->migrationPath(moduleName: self::GATED_ADDON), $this->migrationPaths);
    }

    public function test_a_record_migration_run_before_the_update_screen_records_the_shipped_versions_and_keeps_activation(): void
    {
        $installedVersion = $this->supportedVersion();
        $shippedVersion = $installedVersion.'.1';
        $this->createCustomerAddon(version: $installedVersion, activation: self::CUSTOMER_ACTIVATION);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);
        $this->extractUpdate(shippedVersion: $shippedVersion);

        $this->runRecordMigration();

        $record = getAddonInstallationRecords(refresh: true)[self::GATED_ADDON];

        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->activation(version: (string) $record['version'], info: $record));
        $this->assertFileDoesNotExist($this->releaseInfoPath());
        $this->assertTrue(addon_published_status(self::GATED_ADDON));
    }

    public function test_complete_installation_applies_release_info_left_by_an_unfinished_update(): void
    {
        $installedVersion = $this->supportedVersion();
        $shippedVersion = $installedVersion.'.1';
        $this->createCustomerAddon(version: $installedVersion, activation: self::CUSTOMER_ACTIVATION);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);
        $this->writeCustomerRecords(records: [self::GATED_ADDON => addonInstallationRecord(info: ['version' => $installedVersion, ...self::CUSTOMER_ACTIVATION])]);
        $this->extractUpdate(shippedVersion: $shippedVersion);

        $this->assertTrue($this->artisanWithCustomerPaths(name: self::GATED_ADDON));

        $this->assertFileDoesNotExist($this->releaseInfoPath());
        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertSame($shippedVersion, getAddonInstallationRecords(refresh: true)[self::GATED_ADDON]['version']);
        $this->assertTrue(addon_published_status(self::GATED_ADDON));
    }

    public function test_release_info_is_kept_and_reported_when_the_installed_info_cannot_be_written(): void
    {
        $this->requireEnforcedFilePermissions();
        $installedVersion = $this->supportedVersion();
        $this->createCustomerAddon(version: $installedVersion, activation: self::CUSTOMER_ACTIVATION);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);
        $this->extractUpdate(shippedVersion: $installedVersion.'.1');
        $infoPath = $this->customerBasePath.'/'.self::GATED_ADDON_PATH.'/Addon/info.php';
        chmod($infoPath, 0444);

        try {
            $release = app(AddonService::class)->applyShippedReleaseInfo();
            $completion = app(AddonService::class)->completeInstallation(id: self::GATED_ADDON_PATH);
        } finally {
            chmod($infoPath, 0644);
        }

        $this->assertFalse($release['status']);
        $this->assertSame(AddonService::REASON_ADDON_INFO_NOT_WRITABLE, $release['reason']);
        $this->assertSame($infoPath, $release['detail']);
        $this->assertSame([], $release['appliedPaths']);
        $this->assertSame(AddonService::REASON_ADDON_INFO_NOT_WRITABLE, $completion['reason']);
        $this->assertFileExists($this->releaseInfoPath());
        $this->assertSame($this->activation(version: $installedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertStringStartsWith(translate(self::INFO_FAILURE_MESSAGE), $this->failureMessage(result: $release));
    }

    public function test_the_record_migration_continues_when_release_info_cannot_be_applied_and_completion_applies_it_later(): void
    {
        $this->requireEnforcedFilePermissions();
        $installedVersion = $this->supportedVersion();
        $shippedVersion = $installedVersion.'.1';
        $this->createCustomerAddon(version: $installedVersion, activation: self::CUSTOMER_ACTIVATION);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);
        $this->extractUpdate(shippedVersion: $shippedVersion);
        $infoPath = $this->customerBasePath.'/'.self::GATED_ADDON_PATH.'/Addon/info.php';
        chmod($infoPath, 0444);

        try {
            $this->runRecordMigration();
        } finally {
            chmod($infoPath, 0644);
        }

        $this->assertFileExists($this->releaseInfoPath());
        $this->assertSame($this->activation(version: $installedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertSame($shippedVersion, getAddonInstallationRecords(refresh: true)[self::GATED_ADDON]['version']);
        $this->assertTrue(isAddonUpdatePending(moduleName: self::GATED_ADDON, version: $installedVersion));
        $this->assertFalse(addon_published_status(self::GATED_ADDON));

        $this->assertTrue(app(AddonService::class)->completeInstallation(id: self::GATED_ADDON_PATH)['status']);
        forgetAddonPublishedStatuses();

        $this->assertFileDoesNotExist($this->releaseInfoPath());
        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertTrue(addon_published_status(self::GATED_ADDON));
    }

    public function test_one_unwritable_addon_does_not_stop_the_others_or_another_addons_completion(): void
    {
        $this->requireEnforcedFilePermissions();
        $installedVersion = $this->supportedVersion();
        $shippedVersion = $installedVersion.'.1';
        $this->createCustomerAddon(version: $installedVersion, activation: self::CUSTOMER_ACTIVATION);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);
        $this->extractUpdate(shippedVersion: $shippedVersion);
        $blockedInfoPath = $this->customerBasePath.'/Modules/Auction/Addon/info.php';
        $this->createModule(basePath: $this->customerBasePath, moduleName: 'Auction', info: ['name' => 'Auction', 'version' => '1.0', ...self::CUSTOMER_ACTIVATION]);
        file_put_contents($this->customerBasePath.'/Modules/Auction/'.AddonService::RELEASE_INFO_FILE, '<?php return '.var_export(['name' => 'Auction', 'version' => '1.1'], true).';');
        chmod($blockedInfoPath, 0444);

        try {
            $release = app(AddonService::class)->applyShippedReleaseInfo();
            $completion = app(AddonService::class)->completeInstallation(id: self::GATED_ADDON_PATH);
        } finally {
            chmod($blockedInfoPath, 0644);
        }

        $this->assertFalse($release['status']);
        $this->assertSame($blockedInfoPath, $release['detail']);
        $this->assertSame(['Modules/Auction'], array_keys($release['failures']));
        $this->assertSame([self::GATED_ADDON_PATH], $release['appliedPaths']);
        $this->assertTrue($completion['status']);
        $this->assertSame($this->activation(version: $shippedVersion, info: self::CUSTOMER_ACTIVATION), $this->customerActivation());
        $this->assertFileExists($this->customerBasePath.'/Modules/Auction/'.AddonService::RELEASE_INFO_FILE);
    }

    public function test_an_addon_new_to_an_install_with_a_record_is_recorded_so_it_can_be_activated(): void
    {
        $this->writeCustomerStatuses(statuses: ['AI' => true]);
        $this->writeCustomerRecords(records: ['Auction' => ['version' => '1.1', 'is_published' => 0]]);

        $this->applyUpdate(shippedVersion: $this->supportedVersion());

        $record = getAddonInstallationRecords(refresh: true)[self::GATED_ADDON];

        $this->assertSame($this->activation(version: $this->supportedVersion(), info: AddonService::NOT_ACTIVATED_INFO), $this->activation(version: (string) $record['version'], info: $record));
        $this->assertFalse(isAddonUpdatePending(moduleName: self::GATED_ADDON, version: $this->supportedVersion()));
        $this->assertTrue(app(AddonService::class)->updateStatus(id: self::GATED_ADDON_PATH, status: true)['status']);
    }

    public function test_the_update_migrates_newly_enabled_modules_in_the_same_run_as_the_core(): void
    {
        $migrateOptions = new ReflectionMethod(SoftwareUpdateService::class, 'migrateOptions');
        $modulePath = $this->migrationPath(moduleName: self::GATED_ADDON);

        $this->assertSame(['--force' => true], $migrateOptions->invoke(app(SoftwareUpdateService::class), []));

        $options = $migrateOptions->invoke(app(SoftwareUpdateService::class), [$modulePath]);

        $this->assertTrue($options['--realpath']);
        $this->assertContains(database_path('migrations'), $options['--path']);
        $this->assertContains($modulePath, $options['--path']);
        $this->assertSame(array_values(array_unique($options['--path'])), $options['--path']);
    }

    public function test_an_addon_the_customer_never_installed_arrives_not_activated(): void
    {
        $this->writeCustomerStatuses(statuses: ['AI' => true]);

        $this->applyUpdate(shippedVersion: $this->supportedVersion());

        $this->assertSame($this->activation(version: $this->supportedVersion(), info: AddonService::NOT_ACTIVATED_INFO), $this->customerActivation());
        $this->assertArrayNotHasKey(self::GATED_ADDON, $this->customerStatuses());
        $this->assertFalse(addon_published_status(self::GATED_ADDON));
    }

    public function test_an_addon_the_customer_has_not_activated_stays_not_activated(): void
    {
        $this->createCustomerAddon(version: $this->supportedVersion(), activation: AddonService::NOT_ACTIVATED_INFO);
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => true]);

        $this->applyUpdate(shippedVersion: $this->supportedVersion());

        $this->assertSame($this->activation(version: $this->supportedVersion(), info: AddonService::NOT_ACTIVATED_INFO), $this->customerActivation());
        $this->assertFalse(addon_published_status(self::GATED_ADDON));
    }

    public function test_the_customers_module_statuses_survive_and_only_a_missing_always_on_module_is_added(): void
    {
        $this->createCustomerAddon(version: $this->supportedVersion(), activation: self::CUSTOMER_ACTIVATION);
        $this->createModule(basePath: $this->customerBasePath, moduleName: 'Blog');
        $this->writeCustomerStatuses(statuses: [self::GATED_ADDON => false, 'Blog' => false]);

        $this->applyUpdate(shippedVersion: $this->supportedVersion());

        $this->assertSame(['Modules/Courier'], $this->enabledModulePaths);
        $this->assertSame([$this->migrationPath(moduleName: 'Courier')], $this->migrationPaths);
        $this->assertSame([self::GATED_ADDON => false, 'Blog' => false, 'Courier' => true], $this->customerStatuses());
        $this->assertFalse(addon_published_status(self::GATED_ADDON));
    }

    private function applyUpdate(string $shippedVersion): void
    {
        $this->extractUpdate(shippedVersion: $shippedVersion);

        $addonService = app(AddonService::class);
        $release = $addonService->applyShippedReleaseInfo();
        $this->enabledModulePaths = $addonService->enableMissingAlwaysOnModules();
        $this->migrationPaths = $addonService->getEnabledMigrationPaths(paths: [...$release['appliedPaths'], ...$this->enabledModulePaths]);
        forgetAddonPublishedStatuses();

        $this->assertTrue($release['status']);
    }

    private function extractUpdate(string $shippedVersion): void
    {
        $this->buildUpdatePackage(shippedVersion: $shippedVersion);
        $this->useCustomerInstall();

        $this->assertTrue(app(SoftwareUpdateService::class)->applyPackage());
    }

    private function runRecordMigration(): void
    {
        (require $this->originalBasePath.'/'.self::RECORD_MIGRATION)->up();
        forgetAddonPublishedStatuses();
    }

    private function releaseInfoPath(): string
    {
        return $this->customerBasePath.'/'.self::GATED_ADDON_PATH.'/'.AddonService::RELEASE_INFO_FILE;
    }

    private function migrationPath(string $moduleName): string
    {
        return $this->customerBasePath.'/Modules/'.$moduleName.'/database/migrations';
    }

    private function buildUpdatePackage(string $shippedVersion): void
    {
        $this->createModule(basePath: $this->releaseBasePath, moduleName: self::GATED_ADDON, info: [
            'software_id' => '10000301',
            'name' => self::GATED_ADDON,
            'module_name' => self::GATED_ADDON,
            ...self::PACKAGER_ACTIVATION,
            'version' => $shippedVersion,
        ]);
        $this->createModule(basePath: $this->releaseBasePath, moduleName: 'Courier');
        $this->createModule(basePath: $this->releaseBasePath, moduleName: 'Blog');
        file_put_contents($this->releaseBasePath.'/modules_statuses.json', json_encode([self::GATED_ADDON => true, 'Blog' => true, 'Courier' => true]));

        $this->app->setBasePath($this->releaseBasePath);
        config(['modules.activators.file.statuses-file' => $this->releaseBasePath.'/modules_statuses.json']);
        $this->assertTrue(app(AddonService::class)->convertShippedAddonsToReleaseInfo());
        $this->assertTrue(app(AddonService::class)->removeShippedModuleStatuses());

        $this->zipDirectory(source: $this->releaseBasePath, target: $this->customerBasePath.'/'.self::PACKAGE_FILE);
    }

    private function useCustomerInstall(): void
    {
        $this->app->setBasePath($this->customerBasePath);
        $this->app->useStoragePath($this->customerBasePath.'/storage');
        config([
            'modules.paths.modules' => $this->customerBasePath.'/Modules',
            'modules.activators.file.statuses-file' => $this->customerBasePath.'/modules_statuses.json',
        ]);
        forgetAddonPublishedStatuses();
    }

    private function artisanWithCustomerPaths(string $name): bool
    {
        return $this->artisan('addon:complete-installation', ['name' => $name])->run() === 0;
    }

    private function failureMessage(array $result): string
    {
        $responder = new class
        {
            use AddonListResponseTrait;

            public function messageFor(array $result): string
            {
                return $this->failureMessage(result: $result);
            }
        };

        return $responder->messageFor(result: $result);
    }

    private function zipDirectory(string $source, string $target): void
    {
        File::ensureDirectoryExists(dirname($target));
        $zip = new ZipArchive;
        $zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
            $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen($source) + 1));
        }

        $zip->close();
    }

    private function createCustomerAddon(string $version, array $activation): void
    {
        $this->createModule(basePath: $this->customerBasePath, moduleName: self::GATED_ADDON, info: [
            'software_id' => '10000301',
            'name' => self::GATED_ADDON,
            'module_name' => self::GATED_ADDON,
            ...$activation,
            'version' => $version,
        ]);
    }

    private function createModule(string $basePath, string $moduleName, ?array $info = null): void
    {
        File::ensureDirectoryExists($basePath.'/Modules/'.$moduleName.'/Addon');
        File::ensureDirectoryExists($basePath.'/Modules/'.$moduleName.'/database/migrations');
        file_put_contents($basePath.'/Modules/'.$moduleName.'/module.json', json_encode(['name' => $moduleName]));
        file_put_contents($basePath.'/Modules/'.$moduleName.'/database/migrations/.gitkeep', '');

        if ($info !== null) {
            file_put_contents($basePath.'/Modules/'.$moduleName.'/Addon/info.php', '<?php return '.var_export($info, true).';');
        }
    }

    private function writeCustomerStatuses(array $statuses): void
    {
        file_put_contents($this->customerBasePath.'/modules_statuses.json', json_encode($statuses));
    }

    private function writeCustomerRecords(array $records): void
    {
        file_put_contents(getAddonInstallationRecordFile(), json_encode($records));
        forgetAddonPublishedStatuses();
    }

    private function customerActivation(): array
    {
        $info = app(AddonService::class)->find(id: self::GATED_ADDON_PATH) ?? [];

        return $this->activation(version: (string) ($info['version'] ?? ''), info: $info);
    }

    private function activation(string $version, array $info): array
    {
        return [
            'version' => $version,
            'is_published' => $info['is_published'] ?? null,
            'purchase_code' => $info['purchase_code'] ?? null,
            'username' => $info['username'] ?? null,
        ];
    }

    private function customerStatuses(): array
    {
        return json_decode((string) file_get_contents($this->customerBasePath.'/modules_statuses.json'), true);
    }

    private function supportedVersion(): string
    {
        return getAddonSupportedVersionMap()[self::GATED_ADDON][0];
    }
}
