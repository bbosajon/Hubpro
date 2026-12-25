<?php

namespace Tests\Feature\Providers;

use App\Services\New\SoftwareUpdateService;
use App\Utils\VersionGatedModuleActivator;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use Modules\Auction\app\Providers\RouteServiceProvider as AuctionRouteServiceProvider;
use Modules\Builder\app\Providers\RouteServiceProvider as BuilderRouteServiceProvider;
use Modules\Wholesale\app\Providers\RouteServiceProvider as WholesaleRouteServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModuleRoutesDuringUpdateTest extends TestCase
{
    public static function moduleRouteProviders(): array
    {
        return [
            'Auction' => ['Auction', AuctionRouteServiceProvider::class],
            'Builder' => ['Builder', BuilderRouteServiceProvider::class],
            'Wholesale' => ['Wholesale', WholesaleRouteServiceProvider::class],
        ];
    }

    #[DataProvider('moduleRouteProviders')]
    public function test_module_routes_stay_unmapped_while_the_update_is_unfinished(string $moduleName, string $providerClass): void
    {
        $this->requireModule(moduleName: $moduleName, providerClass: $providerClass);

        $this->assertCount(0, $this->mapModuleRoutes(providerClass: $providerClass, isUpdateUnfinished: true)->getRoutes());
    }

    #[DataProvider('moduleRouteProviders')]
    public function test_module_routes_are_mapped_once_the_update_is_finished(string $moduleName, string $providerClass): void
    {
        $this->requireModule(moduleName: $moduleName, providerClass: $providerClass);

        $this->assertGreaterThan(0, count($this->mapModuleRoutes(providerClass: $providerClass, isUpdateUnfinished: false)->getRoutes()));
    }

    #[DataProvider('moduleRouteProviders')]
    public function test_an_unfinished_update_does_not_turn_the_module_off_so_its_migrations_still_run(string $moduleName, string $providerClass): void
    {
        $this->requireModule(moduleName: $moduleName, providerClass: $providerClass);
        $this->mockUpdateState(isUpdateUnfinished: true);

        $this->assertTrue(isSoftwareUpdateUnfinished());
        $this->assertTrue((new VersionGatedModuleActivator($this->app))->hasStatus($moduleName, true));
    }

    private function mapModuleRoutes(string $providerClass, bool $isUpdateUnfinished): Router
    {
        config(['app.host_domain' => null]);
        $this->mockUpdateState(isUpdateUnfinished: $isUpdateUnfinished);

        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        Route::clearResolvedInstance('router');

        (new $providerClass($this->app))->map();

        return $router;
    }

    private function mockUpdateState(bool $isUpdateUnfinished): void
    {
        $this->mock(SoftwareUpdateService::class, function (MockInterface $softwareUpdateService) use ($isUpdateUnfinished): void {
            $softwareUpdateService->shouldReceive('isUpdateUnfinished')->andReturn($isUpdateUnfinished);
        });
    }

    private function requireModule(string $moduleName, string $providerClass): void
    {
        if (! class_exists($providerClass) || ! (new VersionGatedModuleActivator($this->app))->hasStatus($moduleName, true)) {
            $this->markTestSkipped("{$moduleName} is not installed and enabled in this tree.");
        }
    }
}
