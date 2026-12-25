<?php

namespace App\Utils\LoadTest;

use App\Utils\RequestMemo;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EndpointBenchmark
{
    private const BYTES_PER_MEGABYTE = 1048576;

    private readonly string $defaultGuard;

    public const AUDIENCE_PUBLIC = 'public';

    public const AUDIENCE_GUEST = 'guest';

    public const AUDIENCE_ERP = 'erp';

    private const API_PREFIX = 'api/v6';

    private int $queryCount = 0;

    private array $slowestQuery = ['sql' => null, 'bindings' => [], 'ms' => 0.0];

    public function __construct(
        private readonly Router $router,
        private readonly Kernel $kernel,
    ) {
        $this->defaultGuard = (string) config('auth.defaults.guard');

        DB::listen(function (QueryExecuted $query): void {
            $this->queryCount++;

            if ($query->time > $this->slowestQuery['ms']) {
                $this->slowestQuery = ['sql' => $query->sql, 'bindings' => $query->bindings, 'ms' => (float) $query->time];
            }
        });
    }

    public function discoverEndpoints(array $tokens): array
    {
        $endpoints = [];

        foreach ($this->router->getRoutes() as $route) {
            $endpoint = $this->describeEndpoint(route: $route, tokens: $tokens);

            if ($endpoint !== null) {
                $endpoints[$endpoint['uri']] = $endpoint;
            }
        }

        ksort($endpoints);

        return array_values($endpoints);
    }

    public function measure(array $endpoint, int $iterations): array
    {
        $this->send($endpoint);

        $timings = [];
        $queries = [];
        $statuses = [];
        $slowest = ['sql' => null, 'bindings' => [], 'ms' => 0.0];
        $peakBytes = 0;

        for ($run = 0; $run < $iterations; $run++) {
            $this->queryCount = 0;
            $this->slowestQuery = ['sql' => null, 'bindings' => [], 'ms' => 0.0];

            memory_reset_peak_usage();
            $baselineBytes = memory_get_usage();
            $startedAt = hrtime(true);
            $status = $this->send($endpoint);
            $timings[] = (hrtime(true) - $startedAt) / 1e6;
            $peakBytes = max($peakBytes, memory_get_peak_usage() - $baselineBytes);

            $queries[] = $this->queryCount;
            $statuses[] = $status;

            if ($this->slowestQuery['ms'] > $slowest['ms']) {
                $slowest = $this->slowestQuery;
            }
        }

        sort($timings);

        return [
            ...$endpoint,
            'status' => max($statuses),
            'p50_ms' => $this->percentile($timings, 50),
            'p95_ms' => $this->percentile($timings, 95),
            'max_ms' => end($timings),
            'queries' => max($queries),
            'peak_mb' => round($peakBytes / self::BYTES_PER_MEGABYTE, 1),
            'slowest_query' => $slowest,
        ];
    }

    private function describeEndpoint(Route $route, array $tokens): ?array
    {
        $uri = $route->uri();

        if (! in_array('GET', $route->methods(), true) || ! str_starts_with($uri, self::API_PREFIX) || str_contains($uri, '{')) {
            return null;
        }

        if (Str::is(config('load_test.benchmark.excluded_uri_patterns'), $uri)) {
            return null;
        }

        $middleware = $route->gatherMiddleware();
        $audience = self::AUDIENCE_PUBLIC;

        foreach (config('load_test.benchmark.token_middleware') as $alias => $tokenAudience) {
            if (in_array($alias, $middleware, true)) {
                if (! isset($tokens[$tokenAudience])) {
                    return null;
                }

                $audience = $tokenAudience;
            }
        }

        if ($audience === self::AUDIENCE_PUBLIC && array_intersect(config('load_test.benchmark.guest_middleware'), $middleware) !== []) {
            $audience = isset($tokens['customer']) ? 'customer' : self::AUDIENCE_GUEST;
        }

        return [
            'uri' => $uri,
            'url' => $this->baseUrl($route).'/'.$uri,
            'name' => $route->getName(),
            'audience' => $audience,
            'headers' => $this->headersFor(audience: $audience, tokens: $tokens),
            'query' => [
                ...($audience === self::AUDIENCE_GUEST ? config('load_test.benchmark.guest_query') : []),
                ...(config('load_test.benchmark.endpoint_query')[$uri] ?? []),
            ],
        ];
    }

    private function headersFor(string $audience, array $tokens): array
    {
        $headers = ['HTTP_ACCEPT' => 'application/json'];

        if ($audience === self::AUDIENCE_ERP) {
            [$key, $secret] = array_pad(explode(':', $tokens[self::AUDIENCE_ERP], 2), 2, '');

            return [...$headers, 'HTTP_X_API_KEY' => $key, 'HTTP_X_API_SECRET' => $secret];
        }

        if (isset($tokens[$audience])) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens[$audience];
        }

        return $headers;
    }

    private function baseUrl(Route $route): string
    {
        $appUrl = rtrim((string) config('app.url'), '/');

        if ($route->getDomain() === null) {
            return $appUrl;
        }

        return (parse_url($appUrl, PHP_URL_SCHEME) ?: 'http').'://'.$route->getDomain();
    }

    private function send(array $endpoint): int
    {
        config(['auth.defaults.guard' => $this->defaultGuard]);
        Auth::forgetGuards();
        RequestMemo::flush();

        $request = Request::create(uri: $endpoint['url'], parameters: $endpoint['query'], server: $endpoint['headers']);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response->getStatusCode();
    }

    private function percentile(array $sortedTimings, int $percentile): float
    {
        $index = (int) ceil($percentile / 100 * count($sortedTimings)) - 1;

        return round($sortedTimings[max($index, 0)], 1);
    }
}
