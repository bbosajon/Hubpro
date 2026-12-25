<?php

namespace Tests\Feature\Providers;

use App\Services\New\AddonService;
use App\Utils\VersionGatedModuleActivator;
use Illuminate\Support\Facades\File;
use Nwidart\Modules\Laravel\Module;
use RuntimeException;
use Tests\Feature\Concerns\RequiresEnforcedFilePermissions;
use Tests\TestCase;

class AddonInstallationRecordTest extends TestCase
{
    use RequiresEnforcedFilePermissions;

    private const VERSION_GATED_MODULE = 'Wholesale';

    private const SHIPPED_VERSIONS = ['Auction' => '1.1', 'Builder' => '1.1', 'Wholesale' => '1.0'];

    private const RECORD_MIGRATION = 'database/migrations/2026_10_15_120000_record_installed_addon_versions.php';

    private string $scratchRoot;

    private string $originalStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratchRoot = sys_get_temp_dir().'/addon-installation-record-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->originalStoragePath = $this->app->storagePath();

        File::ensureDirectoryExists($this->scratchRoot.'/Modules');
        File::ensureDirectoryExists($this->scratchRoot.'/storage/app');
        $this->app->useStoragePath($this->scratchRoot.'/storage');
        config([
            'modules.paths.modules' => $this->scratchRoot.'/Modules',
            'modules.activators.file.statuses-file' => $this->scratchRoot.'/modules_statuses.json',
        ]);
        file_put_contents($this->scratchRoot.'/modules_statuses.json', json_encode([self::VERSION_GATED_MODULE => true]));
        forgetAddonPublishedStatuses();
    }

    protected function tearDown(): void
    {
        chmod($this->scratchRoot.'/storage/app', 0755);
        $this->app->useStoragePath($this->originalStoragePath);
        config([
            'modules.paths.modules' => base_path('Modules'),
            'modules.activators.file.statuses-file' => base_path('modules_statuses.json'),
        ]);
        File::deleteDirectory($this->scratchRoot);
        forgetAddonPublishedStatuses();

        parent::tearDown();
    }

    public function test_a_fresh_install_without_a_record_file_boots_a_supported_versioned_module(): void
    {
        $this->createModule(version: $this->supportedVersion());

        $this->assertFileDoesNotExist(getAddonInstallationRecordFile());
        $this->assertTrue($this->activatorEnables());
        $this->assertTrue(addon_published_status(self::VERSION_GATED_MODULE));
    }

    public function test_a_fresh_install_still_refuses_an_unsupported_version(): void
    {
        $this->createModule(version: '99.0');

        $this->assertFalse($this->activatorEnables());
        $this->assertFalse(addon_published_status(self::VERSION_GATED_MODULE));
    }

    public function test_an_older_recorded_version_keeps_the_module_off_until_its_installation_is_completed(): void
    {
        $this->createModule(version: $this->supportedVersion());
        $this->writeRecords(records: [self::VERSION_GATED_MODULE => ['version' => '0.9']]);

        $this->assertFalse($this->activatorEnables());
        $this->assertFalse(addon_published_status(self::VERSION_GATED_MODULE));

        $this->writeRecords(records: [self::VERSION_GATED_MODULE => ['version' => $this->supportedVersion()]]);

        $this->assertTrue($this->activatorEnables());
    }

    public function test_a_record_file_without_the_module_keeps_a_hand_extracted_module_off(): void
    {
        $this->createModule(version: $this->supportedVersion());
        $this->writeRecords(records: ['Auction' => ['version' => '1.1']]);

        $this->assertFalse($this->activatorEnables());
    }

    public function test_an_unreadable_record_file_keeps_the_module_off(): void
    {
        $this->createModule(version: $this->supportedVersion());
        file_put_contents(getAddonInstallationRecordFile(), '{"Wholesale":');
        forgetAddonPublishedStatuses();

        $this->assertFalse($this->activatorEnables());
    }

    public function test_recording_shipped_versions_adds_every_shipped_addon_and_keeps_existing_records(): void
    {
        $this->createShippedModules();
        $this->writeRecords(records: ['Auction' => ['version' => '0.9', 'purchase_code' => 'kept']]);

        $this->assertTrue(app(AddonService::class)->recordShippedVersions());

        $records = getAddonInstallationRecords(refresh: true);

        $this->assertSame('0.9', $records['Auction']['version']);
        $this->assertSame('kept', $records['Auction']['purchase_code']);

        $this->assertSame(self::SHIPPED_VERSIONS['Builder'], $records['Builder']['version']);
        $this->assertSame(self::SHIPPED_VERSIONS['Wholesale'], $records['Wholesale']['version']);
    }

    public function test_the_record_migration_writes_the_shipped_versions_on_a_fresh_install(): void
    {
        $this->createShippedModules();

        $this->recordMigration()->up();

        $records = getAddonInstallationRecords(refresh: true);

        foreach (self::SHIPPED_VERSIONS as $moduleName => $version) {
            $this->assertSame($version, $records[$moduleName]['version']);
        }
    }

    public function test_recording_one_addon_without_a_record_file_first_records_the_shipped_versions(): void
    {
        $this->createShippedModules();

        $this->assertTrue(recordAddonInstallation(moduleName: 'Auction', info: ['version' => '1.1', 'is_published' => 1]));

        $records = getAddonInstallationRecords(refresh: true);

        $this->assertSame('1.1', $records['Auction']['version']);
        $this->assertSame(self::SHIPPED_VERSIONS['Builder'], $records['Builder']['version']);
        $this->assertSame(self::SHIPPED_VERSIONS['Wholesale'], $records['Wholesale']['version']);
    }

    public function test_an_unwritable_storage_folder_makes_every_record_write_fail_visibly(): void
    {
        $this->requireEnforcedFilePermissions();
        $this->createShippedModules();
        chmod($this->scratchRoot.'/storage/app', 0555);

        $this->assertFalse(app(AddonService::class)->recordShippedVersions());
        $this->assertFalse(recordAddonInstallation(moduleName: 'Auction', info: ['version' => '1.1', 'is_published' => 1]));
        $this->assertFileDoesNotExist(getAddonInstallationRecordFile());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Make storage/app writable');

        $this->recordMigration()->up();
    }

    public function test_a_read_only_record_file_is_reported_and_left_unchanged(): void
    {
        $this->requireEnforcedFilePermissions();
        $this->createShippedModules();
        $this->writeRecords(records: ['Auction' => ['version' => '1.1']]);
        chmod(getAddonInstallationRecordFile(), 0444);

        $this->assertFalse(recordAddonInstallation(moduleName: 'Builder', info: ['version' => '1.1']));
        $this->assertSame(['Auction'], array_keys(getAddonInstallationRecords(refresh: true)));

        chmod(getAddonInstallationRecordFile(), 0644);
    }

    private function supportedVersion(): string
    {
        return getAddonSupportedVersionMap()[self::VERSION_GATED_MODULE][0];
    }

    private function recordMigration(): object
    {
        return require base_path(self::RECORD_MIGRATION);
    }

    private function createShippedModules(): void
    {
        foreach (self::SHIPPED_VERSIONS as $moduleName => $version) {
            $this->createModule(version: $version, moduleName: $moduleName);
        }
    }

    private function createModule(string $version, string $moduleName = self::VERSION_GATED_MODULE): void
    {
        $modulePath = $this->scratchRoot.'/Modules/'.$moduleName;

        File::ensureDirectoryExists($modulePath.'/Addon');
        file_put_contents($modulePath.'/module.json', json_encode(['name' => $moduleName]));
        file_put_contents($modulePath.'/Addon/info.php', '<?php return '.var_export([
            'name' => $moduleName,
            'is_published' => 1,
            'version' => $version,
        ], true).';');
        forgetAddonPublishedStatuses();
    }

    private function writeRecords(array $records): void
    {
        file_put_contents(getAddonInstallationRecordFile(), json_encode($records));
        forgetAddonPublishedStatuses();
    }

    private function activatorEnables(): bool
    {
        $modulePath = $this->scratchRoot.'/Modules/'.self::VERSION_GATED_MODULE;

        return (new VersionGatedModuleActivator($this->app))->hasStatus(new Module($this->app, self::VERSION_GATED_MODULE, $modulePath), true);
    }
}
