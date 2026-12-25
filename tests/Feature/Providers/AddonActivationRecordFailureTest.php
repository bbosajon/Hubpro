<?php

namespace Tests\Feature\Providers;

use App\Services\New\AddonService;
use App\Traits\AddonListResponseTrait;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\Feature\Concerns\RequiresEnforcedFilePermissions;
use Tests\TestCase;

class AddonActivationRecordFailureTest extends TestCase
{
    use RequiresEnforcedFilePermissions;

    private const FIXTURE_MODULE = 'ZzRecordFailureFixture';

    private const FIXTURE_PATH = 'Modules/'.self::FIXTURE_MODULE;

    private const FIXTURE_VERSION = '1.0';

    private const RECORD_FAILURE_MESSAGE = 'The addon version could not be recorded. Make the storage folder writable and try again.';

    private string $scratchRoot;

    private string $originalStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratchRoot = sys_get_temp_dir().'/addon-record-failure-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->originalStoragePath = $this->app->storagePath();

        File::ensureDirectoryExists($this->scratchRoot.'/storage/app');
        $this->app->useStoragePath($this->scratchRoot.'/storage');
        config(['modules.activators.file.statuses-file' => $this->scratchRoot.'/modules_statuses.json']);
        file_put_contents($this->scratchRoot.'/modules_statuses.json', json_encode([self::FIXTURE_MODULE => false]));

        $this->createFixtureModule();
        file_put_contents(getAddonInstallationRecordFile(), json_encode([self::FIXTURE_MODULE => ['version' => self::FIXTURE_VERSION, 'is_published' => 0]]));
        forgetAddonPublishedStatuses();
    }

    protected function tearDown(): void
    {
        chmod($this->scratchRoot.'/storage/app', 0755);
        chmod(getAddonInstallationRecordFile(), 0644);
        $this->app->useStoragePath($this->originalStoragePath);
        config(['modules.activators.file.statuses-file' => base_path('modules_statuses.json')]);
        File::deleteDirectory(base_path(self::FIXTURE_PATH));
        File::deleteDirectory($this->scratchRoot);
        forgetAddonPublishedStatuses();

        parent::tearDown();
    }

    public function test_publishing_reports_a_record_that_cannot_be_written(): void
    {
        $this->makeStorageUnwritable();

        $result = app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: true);

        $this->assertFalse($result['status']);
        $this->assertSame(AddonService::REASON_INSTALLATION_RECORD_NOT_WRITABLE, $result['reason']);
        $this->assertSame(getAddonInstallationRecordFile(), $result['detail']);
        $this->assertSame(0, getAddonInstallationRecords(refresh: true)[self::FIXTURE_MODULE]['is_published']);
        $this->assertStringStartsWith(translate(self::RECORD_FAILURE_MESSAGE), $this->failureMessage(result: $result));
    }

    public function test_publishing_with_a_writable_record_syncs_the_activation(): void
    {
        $result = app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: true);

        $this->assertTrue($result['status']);
        $this->assertSame(1, getAddonInstallationRecords(refresh: true)[self::FIXTURE_MODULE]['is_published']);
    }

    public function test_domain_activation_reports_a_record_that_cannot_be_written(): void
    {
        Http::fake(['*' => Http::response(['active' => base64_encode('1')])]);
        $this->makeStorageUnwritable();

        $result = app(AddonService::class)->activateByDomain(path: self::FIXTURE_PATH, username: 'buyer', purchaseCode: 'code');

        $this->assertSame(1, $result['status']);
        $this->assertSame(AddonService::REASON_INSTALLATION_RECORD_NOT_WRITABLE, $result['reason']);
        $this->assertSame(getAddonInstallationRecordFile(), $result['detail']);
        $this->assertNull(getAddonInstallationRecords(refresh: true)[self::FIXTURE_MODULE]['purchase_code'] ?? null);
        $this->assertStringStartsWith(translate(self::RECORD_FAILURE_MESSAGE), $this->failureMessage(result: $result));
    }

    public function test_domain_activation_with_a_writable_record_reports_no_failure(): void
    {
        Http::fake(['*' => Http::response(['active' => base64_encode('1')])]);

        $result = app(AddonService::class)->activateByDomain(path: self::FIXTURE_PATH, username: 'buyer', purchaseCode: 'code');

        $this->assertSame(1, $result['status']);
        $this->assertNull($result['reason']);
        $this->assertSame('code', getAddonInstallationRecords(refresh: true)[self::FIXTURE_MODULE]['purchase_code']);
    }

    private function makeStorageUnwritable(): void
    {
        $this->requireEnforcedFilePermissions();
        chmod(getAddonInstallationRecordFile(), 0444);
        chmod($this->scratchRoot.'/storage/app', 0555);
    }

    private function failureMessage(array $result): string
    {
        $responder = new class
        {
            use AddonListResponseTrait;
        };

        return (new ReflectionMethod($responder, 'failureMessage'))->invoke($responder, $result);
    }

    private function createFixtureModule(): void
    {
        $modulePath = base_path(self::FIXTURE_PATH);

        File::ensureDirectoryExists($modulePath.'/Addon');
        file_put_contents($modulePath.'/module.json', json_encode(['name' => self::FIXTURE_MODULE]));
        file_put_contents($modulePath.'/Addon/info.php', '<?php return '.var_export([
            'name' => self::FIXTURE_MODULE,
            'module_name' => self::FIXTURE_MODULE,
            'is_published' => 0,
            'purchase_code' => null,
            'username' => null,
            'version' => self::FIXTURE_VERSION,
        ], true).';');
    }
}
