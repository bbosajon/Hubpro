<?php

namespace Tests\Feature\Providers;

use App\Providers\RouteServiceProvider;
use App\Services\New\SoftwareUpdateService;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use Tests\TestCase;

class UpdateScreenRoutingTest extends TestCase
{
    private const HOST_DOMAIN = 'shop.test';

    private const UPDATE_SCREEN_ROUTE = 'index';

    private const STOREFRONT_HOME_ROUTE = 'storefront.home.index';

    public function test_the_update_screen_survives_a_storefront_home_registered_after_it(): void
    {
        $router = $this->mapRoutesWhileUpdateIsUnfinished(hostDomain: self::HOST_DOMAIN);

        $this->assertSame(self::UPDATE_SCREEN_ROUTE, $this->routeNameFor(router: $router, url: 'http://'.self::HOST_DOMAIN.'/'));
    }

    public function test_an_unknown_path_on_the_host_domain_reaches_the_update_fallback(): void
    {
        $router = $this->mapRoutesWhileUpdateIsUnfinished(hostDomain: self::HOST_DOMAIN);

        $route = $router->getRoutes()->match(Request::create('http://'.self::HOST_DOMAIN.'/admin'));

        $this->assertTrue($route->isFallback);
        $this->assertSame(self::HOST_DOMAIN, $route->getDomain());
    }

    public function test_a_tenant_domain_keeps_its_storefront_home_during_an_update(): void
    {
        $router = $this->mapRoutesWhileUpdateIsUnfinished(hostDomain: self::HOST_DOMAIN);

        $this->assertSame(self::STOREFRONT_HOME_ROUTE, $this->routeNameFor(router: $router, url: 'http://tenant.example/'));
    }

    public function test_the_update_screen_answers_on_any_host_without_a_host_domain(): void
    {
        $router = $this->mapRoutesWhileUpdateIsUnfinished(hostDomain: null, registerStorefront: false);

        $this->assertSame(self::UPDATE_SCREEN_ROUTE, $this->routeNameFor(router: $router, url: 'http://anything.test/'));
    }

    private function mapRoutesWhileUpdateIsUnfinished(?string $hostDomain, bool $registerStorefront = true): Router
    {
        config(['app.host_domain' => $hostDomain]);

        $this->mock(SoftwareUpdateService::class, function (MockInterface $softwareUpdateService): void {
            $softwareUpdateService->shouldReceive('isUpdateUnfinished')->andReturn(true);
        });

        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        Route::clearResolvedInstance('router');

        (new RouteServiceProvider($this->app))->map();

        if ($registerStorefront) {
            Route::get('/', fn () => 'storefront')->name(self::STOREFRONT_HOME_ROUTE);
        }

        return $router;
    }

    private function routeNameFor(Router $router, string $url): ?string
    {
        return $router->getRoutes()->match(Request::create($url))->getName();
    }
}
