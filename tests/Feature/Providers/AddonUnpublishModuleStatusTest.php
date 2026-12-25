<?php

namespace Tests\Feature\Providers;

use App\Services\New\AddonService;
use App\Traits\AddonListResponseTrait;
use Illuminate\Support\Facades\File;
use ReflectionMethod;
use Tests\Feature\Concerns\RequiresEnforcedFilePermissions;
use Tests\TestCase;

class AddonUnpublishModuleStatusTest extends TestCase
{
    use RequiresEnforcedFilePermissions;

    private const FIXTURE_MODULE = 'ZzUnpublishFixture';

    private const FIXTURE_PATH = 'Modules/'.self::FIXTURE_MODULE;

    private const NEIGHBOUR_MODULE = 'ZzNeighbourFixture';

    private string $scratchRoot;

    private string $originalStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratchRoot = sys_get_temp_dir().'/addon-unpublish-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->originalStoragePath = $this->app->storagePath();

        File::ensureDirectoryExists($this->scratchRoot.'/storage/app');
        $this->app->useStoragePath($this->scratchRoot.'/storage');
        config(['modules.activators.file.statuses-file' => $this->statusesFile()]);
        file_put_contents($this->statusesFile(), json_encode([self::FIXTURE_MODULE => true, self::NEIGHBOUR_MODULE => true]));

        $this->createFixtureModule();
        forgetAddonPublishedStatuses();
    }

    protected function tearDown(): void
    {
        if (is_file($this->statusesFile())) {
            chmod($this->statusesFile(), 0644);
        }

        $this->app->useStoragePath($this->originalStoragePath);
        config(['modules.activators.file.statuses-file' => base_path('modules_statuses.json')]);
        File::deleteDirectory(base_path(self::FIXTURE_PATH));
        File::deleteDirectory($this->scratchRoot);
        forgetAddonPublishedStatuses();
        getModuleStatuses(refresh: true);

        parent::tearDown();
    }

    public function test_unpublishing_an_addon_disables_its_module_status(): void
    {
        $result = app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: false);

        $this->assertTrue($result['status']);
        $this->assertSame(0, app(AddonService::class)->find(id: self::FIXTURE_PATH)['is_published']);
        $this->assertSame([self::FIXTURE_MODULE => false, self::NEIGHBOUR_MODULE => true], $this->statuses());
        $this->assertSame(0, computeAddonPublishedStatus(moduleName: self::FIXTURE_MODULE));
    }

    public function test_publishing_again_re_enables_the_module_status(): void
    {
        app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: false);
        $result = app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: true);

        $this->assertTrue($result['status']);
        $this->assertSame(1, app(AddonService::class)->find(id: self::FIXTURE_PATH)['is_published']);
        $this->assertSame([self::FIXTURE_MODULE => true, self::NEIGHBOUR_MODULE => true], $this->statuses());
    }

    public function test_unpublishing_with_payments_in_progress_is_refused_and_changes_nothing(): void
    {
        $result = app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: false, hasPaymentsInProgress: true);

        $this->assertFalse($result['status']);
        $this->assertSame(AddonService::REASON_PAYMENTS_IN_PROGRESS, $result['reason']);
        $this->assertSame(1, app(AddonService::class)->find(id: self::FIXTURE_PATH)['is_published']);
        $this->assertSame([self::FIXTURE_MODULE => true, self::NEIGHBOUR_MODULE => true], $this->statuses());
        $this->assertSame(translate('This addon has payments in progress. Try again after they finish.'), $this->failureMessage(result: $result));
    }

    public function test_an_unwritable_statuses_file_fails_unpublish_and_publish_and_keeps_the_published_flag(): void
    {
        $this->requireEnforcedFilePermissions();
        chmod($this->statusesFile(), 0444);

        $unpublish = app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: false);

        $this->assertFalse($unpublish['status']);
        $this->assertSame(AddonService::REASON_MODULE_STATUSES_NOT_WRITABLE, $unpublish['reason']);
        $this->assertSame($this->statusesFile(), $unpublish['detail']);
        $this->assertSame(1, app(AddonService::class)->find(id: self::FIXTURE_PATH)['is_published']);

        chmod($this->statusesFile(), 0644);
        app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: false);
        chmod($this->statusesFile(), 0444);

        $publish = app(AddonService::class)->updateStatus(id: self::FIXTURE_PATH, status: true);

        $this->assertFalse($publish['status']);
        $this->assertSame(AddonService::REASON_MODULE_STATUSES_NOT_WRITABLE, $publish['reason']);
        $this->assertSame(0, app(AddonService::class)->find(id: self::FIXTURE_PATH)['is_published']);
        $this->assertStringStartsWith(translate('The module status file could not be saved. Make it writable and try again.'), $this->failureMessage(result: $publish));
    }

    private function failureMessage(array $result): string
    {
        $responder = new class
        {
            use AddonListResponseTrait;
        };

        return (new ReflectionMethod($responder, 'failureMessage'))->invoke($responder, $result);
    }

    private function statusesFile(): string
    {
        return $this->scratchRoot.'/modules_statuses.json';
    }

    private function statuses(): array
    {
        return json_decode((string) file_get_contents($this->statusesFile()), true);
    }

    private function createFixtureModule(): void
    {
        $modulePath = base_path(self::FIXTURE_PATH);

        File::ensureDirectoryExists($modulePath.'/Addon');
        file_put_contents($modulePath.'/module.json', json_encode(['name' => self::FIXTURE_MODULE]));
        file_put_contents($modulePath.'/Addon/info.php', '<?php return '.var_export([
            'name' => self::FIXTURE_MODULE,
            'module_name' => self::FIXTURE_MODULE,
            'is_published' => 1,
            'purchase_code' => 'code',
            'username' => 'buyer',
            'version' => '1.0',
        ], true).';');
    }
}
