<?php

namespace Tests\Feature\LoadTest;

use App\Utils\LoadTest\RouteSweep;
use App\Utils\LoadTest\SweepReport;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RouteSweepTest extends TestCase
{
    private const SUBJECTS = [
        'customer_id' => 7,
        'seller_id' => 14,
        'delivery_man_id' => 3,
        'admin_id' => 1,
        'entities' => ['product' => 42, 'order' => 900, 'orders' => 900, 'category' => 5],
        'slugs' => ['product' => 'busy-product', 'shop' => 'busy-shop', 'category' => 'busy-category'],
        'tokens' => [RouteSweep::TOKEN_CUSTOMER => 'customer-token', RouteSweep::TOKEN_VENDOR => 'vendor-token'],
    ];

    private string $outputPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputPath = storage_path('framework/testing/route-sweep-'.uniqid().'.jsonl');
        File::ensureDirectoryExists(dirname($this->outputPath));
    }

    protected function tearDown(): void
    {
        File::delete([$this->outputPath, $this->outputPath.RouteSweep::CURRENT_ROUTE_SUFFIX]);

        parent::tearDown();
    }

    public function test_the_sweep_and_the_probe_refuse_a_database_without_the_load_test_marker(): void
    {
        config(['database.connections.'.config('database.default').'.database' => '6valley']);

        $this->artisan('loadtest:sweep', ['--only' => ['best-sell']])
            ->expectsOutputToContain('is not a load-test copy')
            ->assertFailed();
        $this->artisan('loadtest:probe', ['uri' => 'best-sell'])
            ->expectsOutputToContain('is not a load-test copy')
            ->assertFailed();
    }

    public function test_the_sweep_refuses_production_even_on_a_load_test_database(): void
    {
        config(['database.connections.'.config('database.default').'.database' => '6valley_load_test']);
        $this->app['env'] = 'production';

        $this->artisan('loadtest:sweep', ['--only' => ['best-sell']])
            ->expectsOutputToContain('never run on production')
            ->assertFailed();
    }

    public function test_route_discovery_keeps_safe_get_routes_and_resolves_their_audience_and_parameters(): void
    {
        $router = new Router($this->app['events'], $this->app);
        $action = static fn (): string => 'ok';
        $router->get('best-sell', $action);
        $router->get('product/{slug}', $action);
        $router->get('admin/retail/dashboard', $action);
        $router->get('admin/orders/details/{id}', $action);
        $router->get('vendor/products/list/{type}', $action);
        $router->get('account-wishlist', $action)->middleware('customer');
        $router->get('api/v6/products/latest', $action);
        $router->get('api/v6/seller/profile', $action)->middleware('v6_seller_auth');
        $router->get('api/v6/delivery-man/profile', $action)->middleware('v6_delivery_man_auth');
        $router->get('api/v6/erp/products', $action)->middleware('erp_token');
        $router->get('api/v1/products/latest', $action);
        $router->get('admin/products/delete/{id}', $action);
        $router->get('customer/auth/logout', $action);
        $router->get('admin/settings/{tab}', $action);
        $router->post('cart/add', $action);

        $routes = (new RouteSweep(router: $router, kernel: $this->app->make(Kernel::class)))->discoverRoutes(subjects: self::SUBJECTS);
        $byUri = array_column($routes, null, 'uri');

        $this->assertSame([
            'best-sell' => ['best-sell', RouteSweep::AUDIENCE_GUEST, null],
            'product/{slug}' => ['product/busy-product', RouteSweep::AUDIENCE_GUEST, null],
            'admin/retail/dashboard' => ['admin/retail/dashboard', RouteSweep::AUDIENCE_ADMIN, null],
            'admin/orders/details/{id}' => ['admin/orders/details/900', RouteSweep::AUDIENCE_ADMIN, null],
            'vendor/products/list/{type}' => ['vendor/products/list/in-house', RouteSweep::AUDIENCE_SELLER, null],
            'account-wishlist' => ['account-wishlist', RouteSweep::AUDIENCE_CUSTOMER, null],
            'api/v6/products/latest' => ['api/v6/products/latest', RouteSweep::AUDIENCE_GUEST, null],
            'api/v6/seller/profile' => ['api/v6/seller/profile', RouteSweep::AUDIENCE_API, RouteSweep::TOKEN_VENDOR],
        ], array_map(static fn (array $route): array => [$route['url'], $route['audience'], $route['token']], $byUri));
    }

    public function test_only_patterns_split_on_commas_and_match_route_uris_with_fnmatch(): void
    {
        $routeSweep = $this->app->make(RouteSweep::class);
        $patterns = $routeSweep->splitPatterns(values: ['best-sel?, api/v6/products/latest', 'admin/retail/dashboard', '']);
        $uris = array_column($routeSweep->discoverRoutes(subjects: self::SUBJECTS, onlyPatterns: $patterns), 'uri');
        sort($uris);

        $this->assertSame(['best-sel?', 'api/v6/products/latest', 'admin/retail/dashboard'], $patterns);
        $this->assertSame(['admin/retail/dashboard', 'api/v6/products/latest', 'best-sell'], $uris);
    }

    public function test_a_tiny_sweep_writes_one_json_line_per_route_with_a_cold_and_a_warm_sample(): void
    {
        $routeSweep = $this->app->make(RouteSweep::class);
        $routes = $routeSweep->discoverRoutes(subjects: self::SUBJECTS, onlyPatterns: ['api/v6/products/latest']);

        $swept = $routeSweep->sweep(routes: $routes, sessionUsers: [], tokens: self::SUBJECTS['tokens'], outputPath: $this->outputPath);
        $lines = file($this->outputPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $row = json_decode($lines[0], true);

        $this->assertSame(1, $swept);
        $this->assertCount(1, $lines);
        $this->assertSame(['uri', 'url', 'audience', 'cold', 'warm'], array_keys($row));
        $this->assertSame(['api/v6/products/latest', 'api/v6/products/latest', RouteSweep::AUDIENCE_GUEST], [$row['uri'], $row['url'], $row['audience']]);

        foreach (['cold', 'warm'] as $sample) {
            $this->assertSame(RouteSweep::METRIC_KEYS, array_keys($row[$sample]));
            $this->assertSame(200, $row[$sample]['status']);
            $this->assertGreaterThan(0, $row[$sample]['queries']);
        }

        $this->assertFileDoesNotExist($this->outputPath.RouteSweep::CURRENT_ROUTE_SUFFIX);
        $this->assertSame(0, $routeSweep->sweep(routes: $routes, sessionUsers: [], tokens: [], outputPath: $this->outputPath));
    }

    public function test_a_resumed_sweep_records_the_route_that_killed_the_process_and_skips_it(): void
    {
        File::put($this->outputPath.RouteSweep::CURRENT_ROUTE_SUFFIX, 'admin/retail/dashboard');
        $routeSweep = $this->app->make(RouteSweep::class);
        $routes = $routeSweep->discoverRoutes(subjects: self::SUBJECTS, onlyPatterns: ['admin/retail/dashboard']);

        $this->assertSame(0, $routeSweep->sweep(routes: $routes, sessionUsers: [], tokens: [], outputPath: $this->outputPath));

        $row = json_decode((string) File::get($this->outputPath), true);
        $this->assertSame(['admin/retail/dashboard', '?', RouteSweep::FATAL_STATUS], [$row['uri'], $row['audience'], $row['warm']['status']]);
    }

    public function test_the_report_counts_statuses_per_audience_and_lists_errors(): void
    {
        $sample = static fn (int|string $status, float $ms): array => ['ms' => $ms, 'status' => $status, 'queries' => 3, 'peak_mb' => 1.5, 'slowest_ms' => 0.4, 'slowest_sql' => null];
        File::put($this->outputPath, implode("\n", [
            json_encode(['uri' => 'best-sell', 'url' => 'best-sell', 'audience' => 'guest', 'cold' => $sample(200, 900.0), 'warm' => $sample(200, 1200.0)]),
            json_encode(['uri' => 'admin/broken', 'url' => 'admin/broken', 'audience' => 'admin', 'cold' => $sample(500, 10.0), 'warm' => $sample(500, 10.0)]),
            json_encode(['uri' => 'admin/dead', 'url' => 'admin/dead', 'audience' => '?', 'cold' => $sample(RouteSweep::FATAL_STATUS, 0.0), 'warm' => $sample(RouteSweep::FATAL_STATUS, 0.0)]),
        ])."\n");
        $report = $this->app->make(SweepReport::class);

        $markdown = $report->render(rows: $report->readRows(path: $this->outputPath), limit: 5);

        $this->assertStringContainsString('## Routes swept: 3', $markdown);
        $this->assertStringContainsString('| guest | 1 | 0 | 0 | 0 | 0 |', $markdown);
        $this->assertStringContainsString('| admin | 0 | 0 | 0 | 1 | 0 |', $markdown);
        $this->assertStringContainsString('| ? | 0 | 0 | 0 | 0 | 1 |', $markdown);
        $this->assertStringContainsString('## Errors (5xx / exception): 2', $markdown);
        $this->assertStringContainsString('- over 1 s warm: 1', $markdown);
        $this->artisan('loadtest:sweep-report', ['file' => $this->outputPath])->assertSuccessful();
    }
}
