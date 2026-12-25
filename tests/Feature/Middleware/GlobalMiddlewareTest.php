<?php

namespace Tests\Feature\Middleware;

use App\Http\Controllers\Admin\Settings\BusinessSettingsController;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Http\Middleware\DatabaseRefreshMiddleware;
use App\Http\Middleware\MaintenanceModeMiddleware;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Models\Admin;
use App\Services\New\MaintenanceModeService;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class GlobalMiddlewareTest extends TestCase
{
    use DatabaseTransactions;

    public function test_session_lottery_leaves_collection_to_the_scheduler(): void
    {
        $this->assertSame([0, 100], config('session.lottery'));
    }

    public function test_deferred_callbacks_run_after_a_real_response_is_sent(): void
    {
        $kernel = app(Kernel::class);
        $middlewareProperty = (new ReflectionClass($kernel))->getProperty('middleware');
        $middlewareProperty->setAccessible(true);

        $this->assertContains(
            InvokeDeferredCallbacks::class,
            $middlewareProperty->getValue($kernel),
            'The global middleware stack must include InvokeDeferredCallbacks, or Cache::flexible() never refreshes on a web request.',
        );

        $ran = false;

        Route::get('/__deferred-callback-probe', function () use (&$ran) {
            defer(function () use (&$ran): void {
                $ran = true;
            });

            return 'ok';
        });

        $this->get('/__deferred-callback-probe')->assertOk();

        $this->assertTrue($ran, 'A deferred callback registered during the request must run once the response is sent.');
    }

    public function test_every_response_carries_the_security_headers(): void
    {
        Route::get('/__security-headers-probe', fn () => 'ok');

        $response = $this->get('/__security-headers-probe');

        $response->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', SecurityHeadersMiddleware::DEFAULT_HEADERS['Permissions-Policy']);
    }

    public function test_security_headers_keep_a_value_the_response_already_set(): void
    {
        $next = fn () => new Response('ok', 200, ['X-Frame-Options' => 'DENY']);

        $response = (new SecurityHeadersMiddleware)->handle(Request::create('/'), $next);

        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_api_error_responses_carry_the_security_headers(): void
    {
        $this->getJson('api/v6/erp/ping')
            ->assertStatus(401)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_session_cookie_keeps_same_site_unset_by_default_and_follows_the_app_url_scheme(): void
    {
        $httpsConfig = $this->sessionConfigFor(environment: ['APP_URL' => 'https://shop.example.com']);
        $httpConfig = $this->sessionConfigFor(environment: ['APP_URL' => 'http://localhost']);
        $overriddenConfig = $this->sessionConfigFor(environment: ['APP_URL' => 'https://shop.example.com', 'SESSION_SECURE_COOKIE' => 'false', 'SESSION_SAME_SITE' => 'strict']);

        $this->assertTrue($httpsConfig['secure']);
        $this->assertNull($httpsConfig['same_site']);
        $this->assertFalse($httpConfig['secure']);
        $this->assertFalse($overriddenConfig['secure']);
        $this->assertSame('strict', $overriddenConfig['same_site']);
    }

    public function test_database_refresh_skips_cache_read_outside_demo_mode(): void
    {
        config(['app.mode' => 'live']);
        Cache::put('demo_database_refresh', true, 60);
        Cache::spy();

        $response = (new DatabaseRefreshMiddleware)->handle(Request::create('/api/v6/x'), fn () => new Response('ok'));

        $this->assertSame(200, $response->getStatusCode());
        Cache::shouldNotHaveReceived('get');
    }

    public function test_database_refresh_answers_503_in_demo_mode_while_refreshing(): void
    {
        config(['app.mode' => 'demo']);
        Cache::put('demo_database_refresh', true, 60);

        $request = Request::create('/api/v6/x', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = (new DatabaseRefreshMiddleware)->handle($request, fn () => new Response('ok'));

        $this->assertSame(503, $response->getStatusCode());
    }

    public function test_compression_follows_the_flag(): void
    {
        $body = str_repeat('<p>hello world</p>', 200);
        $next = fn () => new Response($body, 200, ['Content-Type' => 'text/html']);
        $request = Request::create('/', server: ['HTTP_ACCEPT_ENCODING' => 'gzip']);

        config(['app.response_compression' => false]);
        $plain = (new CompressResponseMiddleware)->handle($request, $next);
        $this->assertNull($plain->headers->get('Content-Encoding'));

        config(['app.response_compression' => true]);
        $compressed = (new CompressResponseMiddleware)->handle($request, $next);
        $this->assertSame('gzip', $compressed->headers->get('Content-Encoding'));
    }

    public function test_whitespace_collapse_runs_only_when_compression_is_off(): void
    {
        $body = str_repeat("<div>\n    <p>x</p>\n</div>\n", 100);
        $next = fn () => new Response($body, 200, ['Content-Type' => 'text/html']);
        $request = Request::create('/');

        config(['app.response_compression' => true]);
        $untouched = (new CollapseResponseWhitespaceMiddleware)->handle($request, $next);
        $this->assertSame($body, $untouched->getContent());

        config(['app.response_compression' => false]);
        $collapsed = (new CollapseResponseWhitespaceMiddleware)->handle($request, $next);
        $this->assertLessThan(strlen($body), strlen($collapsed->getContent()));
    }

    public function test_maintenance_off_runs_no_admin_query(): void
    {
        Cache::forget('system_maintenance_mode');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $response = (new MaintenanceModeMiddleware)->handle(Request::create('/'), fn () => new Response('ok'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $queries);
    }

    public function test_maintenance_on_blocks_storefront_and_lets_admin_paths_through(): void
    {
        $this->turnMaintenanceOn(['maintenance_duration' => 'until_change']);

        $storefront = $this->app->make(MaintenanceModeMiddleware::class);
        $this->app->instance('request', Request::create('/'));
        $this->assertTrue($storefront->checkMaintenanceMode());

        $this->app->instance('request', Request::create('/admin/dashboard'));
        $this->assertFalse($storefront->checkMaintenanceMode());
    }

    public function test_signed_in_admin_passes_storefront_during_maintenance_and_guest_is_blocked(): void
    {
        $this->turnMaintenanceOn(['maintenance_duration' => 'until_change']);

        $middleware = new MaintenanceModeMiddleware;
        $next = fn () => new Response('ok');

        $guest = $middleware->handle(Request::create('/'), $next);
        $this->assertSame(302, $guest->getStatusCode());

        $this->app->instance('request', Request::create('/'));
        auth()->guard('admin')->setUser(new Admin);
        $admin = $middleware->handle(Request::create('/'), $next);
        $this->assertSame(200, $admin->getStatusCode());
    }

    public function test_maintenance_page_answers_503_with_retry_after_and_admin_is_sent_home(): void
    {
        $this->seedMaintenanceState(duration: ['maintenance_duration' => 'customize', 'start_date' => now()->subHour()->toDateTimeString(), 'end_date' => now()->addHour()->toDateTimeString()]);

        $this->partialMock(MaintenanceModeService::class, function ($mock) {
            $mock->shouldReceive('getEndsAt')->andReturn(now()->addHour());
        });

        $this->get('/')->assertRedirect(route('maintenance-mode'));

        $page = $this->get(route('maintenance-mode'));
        $page->assertStatus(503);
        $this->assertGreaterThan(0, (int) $page->headers->get('Retry-After'));

        $this->actingAs(new Admin, 'admin')
            ->get(route('maintenance-mode'))
            ->assertRedirect(route('home'));
    }

    public function test_maintenance_page_omits_retry_after_when_duration_is_until_change(): void
    {
        $this->seedMaintenanceState(duration: ['maintenance_duration' => 'until_change']);

        $page = $this->get(route('maintenance-mode'));

        $page->assertStatus(503);
        $this->assertNull($page->headers->get('Retry-After'));
    }

    public function test_maintenance_page_redirects_home_when_maintenance_is_off(): void
    {
        Cache::forget('system_maintenance_mode');

        $this->get(route('maintenance-mode'))->assertRedirect(route('home'));
    }

    private function sessionConfigFor(array $environment): array
    {
        $keys = ['APP_URL', 'SESSION_SECURE_COOKIE', 'SESSION_SAME_SITE'];
        $original = [];

        foreach ($keys as $key) {
            $original[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $this->setEnvironmentValue(key: $key, value: $environment[$key] ?? null);
        }

        $config = include config_path('session.php');

        foreach ($keys as $key) {
            [$server, $env, $putenv] = $original[$key];
            $this->setEnvironmentValue(key: $key, value: $server ?? $env ?? ($putenv === false ? null : $putenv));
        }

        return $config;
    }

    private function setEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);

            return;
        }

        $_SERVER[$key] = $_ENV[$key] = $value;
        putenv($key.'='.$value);
    }

    private function seedMaintenanceState(array $duration): void
    {
        $themePath = base_path('resources/themes/'.config('app.theme'));

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);
        $this->app['view']->share('web_config', [
            'fav_icon' => ['path' => ''],
            'primary_color' => '#000000',
            'secondary_color' => '#000000',
        ]);

        $this->turnMaintenanceOn($duration);
    }

    private function turnMaintenanceOn(array $duration): void
    {
        $request = Request::create(
            uri: '/admin/settings/business-settings/maintenance-mode',
            method: 'POST',
            parameters: [
                'maintenance_mode' => 1,
                'user_website' => 1,
                'maintenance_duration' => $duration['maintenance_duration'] ?? null,
                'start_date' => $duration['start_date'] ?? null,
                'end_date' => $duration['end_date'] ?? null,
            ],
            server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );

        app(BusinessSettingsController::class)->updateSystemMode($request);

        RequestMemo::forgetPrefixed(prefix: 'web-config:');
    }
}
