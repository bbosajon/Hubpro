<?php

namespace Tests\Feature\Providers;

use App\Providers\BuilderBindingServiceProvider;
use App\Services\New\AddonService;
use App\Utils\VersionGatedModuleActivator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Modules\Builder\app\Contracts\CartProvider;
use Nwidart\Modules\Laravel\Module;
use ReflectionMethod;
use Tests\TestCase;

class AddonManifestTest extends TestCase
{
    private const FIXTURE_MODULE = 'ZzManifestFixture';

    private const VERSION_GATED_MODULE = 'Wholesale';

    private string $scratchRoot;

    private string $statusesFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratchRoot = storage_path('framework/testing/addon-status-'.getmypid());
        $this->statusesFile = $this->scratchRoot.'/modules_statuses.json';

        File::ensureDirectoryExists($this->scratchRoot.'/Modules');
        config([
            'modules.paths.modules' => $this->scratchRoot.'/Modules',
            'modules.activators.file.statuses-file' => $this->statusesFile,
        ]);

        $this->writeStatuses(statuses: []);
        forgetAddonPublishedStatuses();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratchRoot);
        File::deleteDirectory(base_path('Modules/'.self::FIXTURE_MODULE));
        config([
            'modules.paths.modules' => base_path('Modules'),
            'modules.activators.file.statuses-file' => base_path('modules_statuses.json'),
        ]);
        forgetAddonPublishedStatuses();

        parent::tearDown();
    }

    private function writeStatuses(array $statuses): void
    {
        file_put_contents($this->statusesFile, json_encode($statuses, JSON_PRETTY_PRINT).PHP_EOL);
    }

    private function createModule(string $moduleName, ?array $info, ?string $adminRoutes = null, ?string $root = null): string
    {
        $modulePath = ($root ?? $this->scratchRoot.'/Modules').'/'.$moduleName;

        File::ensureDirectoryExists($modulePath.'/Addon');
        file_put_contents($modulePath.'/module.json', json_encode(['name' => $moduleName]));

        if ($info !== null) {
            file_put_contents($modulePath.'/Addon/info.php', '<?php return '.var_export(array_merge(['name' => $moduleName], $info), true).';');
        }

        if ($adminRoutes !== null) {
            file_put_contents($modulePath.'/Addon/admin_routes.php', $adminRoutes);
        }

        return $modulePath;
    }

    private function nextRequest(): void
    {
        forgetAddonPublishedStatuses();
    }

    private function nwidartEnables(string $moduleName): bool
    {
        $modulePath = $this->scratchRoot.'/Modules/'.$moduleName;

        if (! is_file($modulePath.'/module.json')) {
            return false;
        }

        $isEnabledByModule = (new VersionGatedModuleActivator($this->app))->hasStatus(new Module($this->app, $moduleName, $modulePath), true);
        $isEnabledByName = (new VersionGatedModuleActivator($this->app))->hasStatus($moduleName, true);
        $this->assertSame($isEnabledByModule, $isEnabledByName, 'The module manifest looks modules up by name and must get the same answer.');

        return $isEnabledByModule;
    }

    private function assertAgreesWithNwidart(bool $expected): void
    {
        $this->assertSame($expected, $this->nwidartEnables(moduleName: self::VERSION_GATED_MODULE));
        $this->assertSame($expected, addon_published_status(self::VERSION_GATED_MODULE));
    }

    private function recordedVersion(): string
    {
        return (string) getAddonInstallationRecords(refresh: true)[self::VERSION_GATED_MODULE]['version'];
    }

    public function test_version_gate_agrees_with_nwidart_on_the_next_request(): void
    {
        $this->writeStatuses(statuses: [self::VERSION_GATED_MODULE => true]);
        $this->createModule(moduleName: self::VERSION_GATED_MODULE, info: ['is_published' => 1, 'version' => $this->recordedVersion()]);
        $this->nextRequest();
        $this->assertAgreesWithNwidart(expected: true);

        $this->createModule(moduleName: self::VERSION_GATED_MODULE, info: ['is_published' => 1, 'version' => $this->recordedVersion().'.9']);
        $this->nextRequest();
        $this->assertAgreesWithNwidart(expected: false);

        $this->createModule(moduleName: self::VERSION_GATED_MODULE, info: ['is_published' => 1, 'version' => '99.0']);
        $this->nextRequest();
        $this->assertAgreesWithNwidart(expected: false);

        $this->createModule(moduleName: self::VERSION_GATED_MODULE, info: ['is_published' => 1, 'version' => $this->recordedVersion()]);
        $this->nextRequest();
        $this->assertAgreesWithNwidart(expected: true);
    }

    public function test_module_disable_and_deleted_folder_agree_with_nwidart_on_the_next_request(): void
    {
        $this->writeStatuses(statuses: [self::VERSION_GATED_MODULE => true]);
        $modulePath = $this->createModule(moduleName: self::VERSION_GATED_MODULE, info: ['is_published' => 1, 'version' => $this->recordedVersion()]);
        $this->nextRequest();
        $this->assertAgreesWithNwidart(expected: true);

        $this->writeStatuses(statuses: [self::VERSION_GATED_MODULE => false]);
        $this->nextRequest();
        $this->assertAgreesWithNwidart(expected: false);

        $this->writeStatuses(statuses: [self::VERSION_GATED_MODULE => true]);
        File::deleteDirectory($modulePath);
        $this->nextRequest();
        $this->assertAgreesWithNwidart(expected: false);
    }

    public function test_hand_extracted_addon_is_live_on_the_next_request(): void
    {
        $this->writeStatuses(statuses: [self::FIXTURE_MODULE => true]);
        $this->nextRequest();
        $this->assertSame(0, getCheckAddonPublishedStatus(moduleName: self::FIXTURE_MODULE));

        $this->createModule(
            moduleName: self::FIXTURE_MODULE,
            info: ['is_published' => 1, 'version' => '1.0'],
            adminRoutes: "<?php return ['fixture' => 'route'];",
        );
        $this->nextRequest();

        $this->assertSame(1, getCheckAddonPublishedStatus(moduleName: self::FIXTURE_MODULE));
        $this->assertContains(['fixture' => 'route'], getAddonAdminRouteGroups());
    }

    public function test_status_is_memoized_for_the_rest_of_the_request(): void
    {
        $this->writeStatuses(statuses: [self::FIXTURE_MODULE => true]);
        $this->createModule(moduleName: self::FIXTURE_MODULE, info: ['is_published' => 1]);
        $this->nextRequest();

        $this->assertSame(1, getCheckAddonPublishedStatus(moduleName: self::FIXTURE_MODULE));

        $this->writeStatuses(statuses: [self::FIXTURE_MODULE => false]);

        $this->assertSame(1, getCheckAddonPublishedStatus(moduleName: self::FIXTURE_MODULE));

        $this->nextRequest();

        $this->assertSame(0, getCheckAddonPublishedStatus(moduleName: self::FIXTURE_MODULE));
    }

    public function test_always_on_module_is_disabled_only_by_an_explicit_false_key(): void
    {
        $this->createModule(moduleName: 'Courier', info: null);
        $this->createModule(moduleName: 'AI', info: null);
        $this->writeStatuses(statuses: ['Courier' => false]);
        $this->nextRequest();

        $this->assertSame(0, getCheckAddonPublishedStatus(moduleName: 'Courier'));
        $this->assertSame(1, getCheckAddonPublishedStatus(moduleName: 'AI'));
        $this->assertSame(0, getCheckAddonPublishedStatus(moduleName: 'Blog'));
    }

    public function test_admin_routes_follow_the_published_gate(): void
    {
        $this->createModule(moduleName: self::FIXTURE_MODULE, info: ['is_published' => 1], adminRoutes: "<?php return ['fixture' => 'route'];");
        $this->writeStatuses(statuses: [self::FIXTURE_MODULE => true]);
        $this->nextRequest();
        $this->assertContains(['fixture' => 'route'], getAddonAdminRouteGroups());

        $this->createModule(moduleName: self::FIXTURE_MODULE, info: ['is_published' => 0]);
        $this->nextRequest();
        $this->assertNotContains(['fixture' => 'route'], getAddonAdminRouteGroups());

        $this->createModule(moduleName: self::FIXTURE_MODULE, info: ['is_published' => 1]);
        $this->writeStatuses(statuses: []);
        $this->nextRequest();
        $this->assertNotContains(['fixture' => 'route'], getAddonAdminRouteGroups());
    }

    public function test_admin_route_urls_are_built_for_the_current_host(): void
    {
        $this->createModule(
            moduleName: self::FIXTURE_MODULE,
            info: ['is_published' => 1],
            adminRoutes: "<?php return ['url' => url('admin/fixture'), 'path' => 'admin/fixture'];",
        );
        $this->writeStatuses(statuses: [self::FIXTURE_MODULE => true]);
        $this->nextRequest();

        URL::forceScheme('https');
        URL::forceRootUrl('https://shop.example');
        $this->assertSame('https://shop.example/admin/fixture', getAddonAdminRouteGroups()[0]['url']);

        URL::forceScheme('http');
        URL::forceRootUrl('http://www.other.example');
        $this->assertSame('http://www.other.example/admin/fixture', getAddonAdminRouteGroups()[0]['url']);

        URL::forceScheme(null);
        URL::forceRootUrl(null);
    }

    public function test_payment_status_reads_the_gateways_info_live(): void
    {
        $this->assertSame(0, getPaymentGatewaysPublishedStatus());

        $this->createModule(moduleName: 'Gateways', info: ['is_published' => 1]);

        $this->assertSame(1, getPaymentGatewaysPublishedStatus());
    }

    public function test_no_addon_manifest_file_is_written(): void
    {
        $this->createModule(moduleName: self::FIXTURE_MODULE, info: ['is_published' => 1], adminRoutes: "<?php return ['fixture' => 'route'];");
        $this->writeStatuses(statuses: [self::FIXTURE_MODULE => true]);
        $this->nextRequest();

        getCheckAddonPublishedStatus(moduleName: self::FIXTURE_MODULE);
        getAddonAdminRouteGroups();

        $this->assertFileDoesNotExist(base_path('bootstrap/cache/addons.php'));
    }

    public function test_builder_contracts_stay_bound_when_courier_and_builder_are_disabled(): void
    {
        $this->writeStatuses(statuses: ['Courier' => false, 'Builder' => false]);
        $this->nextRequest();

        $this->assertTrue($this->app->bound(CartProvider::class));
        $this->assertFalse(addon_published_status('Builder'));
    }

    public function test_builder_bindings_come_from_generated_arrays(): void
    {
        $hostBindings = config(BuilderBindingServiceProvider::HOST_BINDINGS_CONFIG);
        $defaultBindings = require base_path(BuilderBindingServiceProvider::DEFAULT_BINDINGS_FILE);

        $this->assertNotEmpty($hostBindings);
        $this->assertNotEmpty($defaultBindings);

        foreach (array_merge($defaultBindings, $hostBindings) as $contract => $class) {
            $this->assertTrue($this->app->bound($contract));
            $this->assertTrue(is_subclass_of($class, $contract));
        }
    }

    public function test_module_status_write_keeps_the_file_shape_and_never_clobbers_unparsable_json(): void
    {
        $service = app(AddonService::class);
        $writeModuleStatus = new ReflectionMethod($service, 'writeModuleStatus');
        $this->writeStatuses(statuses: ['Blog' => true]);

        $this->assertTrue($writeModuleStatus->invoke($service, self::FIXTURE_MODULE, true));
        $this->assertSame(
            json_encode(['Blog' => true, self::FIXTURE_MODULE => true], JSON_PRETTY_PRINT).PHP_EOL,
            file_get_contents($this->statusesFile),
        );

        $this->assertTrue($writeModuleStatus->invoke($service, self::FIXTURE_MODULE, false, true));
        $this->assertTrue(json_decode((string) file_get_contents($this->statusesFile), true)[self::FIXTURE_MODULE]);

        file_put_contents($this->statusesFile, '{"Blog": true,');

        $this->assertFalse($writeModuleStatus->invoke($service, self::FIXTURE_MODULE, true));
        $this->assertSame('{"Blog": true,', file_get_contents($this->statusesFile));
    }

    public function test_addon_service_status_flow_updates_statuses_key_and_sidebar(): void
    {
        config(['modules.paths.modules' => base_path('Modules')]);
        $this->createModule(
            moduleName: self::FIXTURE_MODULE,
            info: ['is_published' => 0, 'version' => '1.0'],
            adminRoutes: "<?php return ['fixture' => 'route'];",
            root: base_path('Modules'),
        );
        $service = app(AddonService::class);

        $register = new ReflectionMethod($service, 'registerModuleStatus');
        $register->invoke($service, self::FIXTURE_MODULE, 'Modules/'.self::FIXTURE_MODULE);

        $this->assertFalse(json_decode((string) file_get_contents($this->statusesFile), true)[self::FIXTURE_MODULE]);

        $result = $service->updateStatus(id: 'Modules/'.self::FIXTURE_MODULE, status: true);

        $this->assertTrue($result['status']);
        $this->assertTrue(json_decode((string) file_get_contents($this->statusesFile), true)[self::FIXTURE_MODULE]);
        $this->assertContains(['fixture' => 'route'], getAddonAdminRouteGroups());

        $service->updateStatus(id: 'Modules/'.self::FIXTURE_MODULE, status: false);

        $this->assertNotContains(['fixture' => 'route'], getAddonAdminRouteGroups());
    }
}
