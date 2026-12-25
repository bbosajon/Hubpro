<?php

namespace App\Utils\LoadTest;

use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

class RouteSweep
{
    public const AUDIENCE_ADMIN = 'admin';

    public const AUDIENCE_SELLER = 'seller';

    public const AUDIENCE_CUSTOMER = 'customer';

    public const AUDIENCE_GUEST = 'guest';

    public const AUDIENCE_API = 'api';

    public const TOKEN_CUSTOMER = 'customer';

    public const TOKEN_VENDOR = 'vendor';

    public const TOKEN_DELIVERYMAN = 'deliveryman';

    public const FATAL_STATUS = 'fatal (process died: memory or timeout)';

    public const CURRENT_ROUTE_SUFFIX = '.current';

    public const METRIC_KEYS = ['ms', 'status', 'queries', 'peak_mb', 'slowest_ms', 'slowest_sql'];

    private const AUDIENCE_SKIPPED = 'skip';

    private const API_PREFIX = 'api/';

    private const LIVE_API_PREFIX = 'api/v6';

    private const WARM_REQUESTS = 2;

    private const PROGRESS_INTERVAL = 50;

    private const BYTES_PER_MEGABYTE = 1048576;

    private const SLOWEST_SQL_LENGTH = 600;

    private const EXCEPTION_MESSAGE_LENGTH = 120;

    private const PARAMETER_SEGMENT_PATTERN = '/^\{(\w+)\??\}$/';

    private const PARAMETER_PATTERN = '/\{\w+\??\}/';

    private const PATTERN_SEPARATOR = ',';

    private const UNFILLED_PARAMETERS = ['tab', 'section', 'page', 'theme', 'key', 'module', 'view', 'task', 'name', 'zoneid', 'cityid', 'consignmentid'];

    private const TOKEN_MIDDLEWARE = [
        self::TOKEN_VENDOR => ['v6_seller_auth', 'seller_api_auth'],
        self::TOKEN_DELIVERYMAN => ['v6_delivery_man_auth', 'delivery_man_auth'],
        self::TOKEN_CUSTOMER => ['auth:api', 'apiGuestCheck'],
    ];

    private const SKIPPED_MIDDLEWARE = 'erp_token';

    private readonly string $defaultGuard;

    private int $queryCount = 0;

    private array $slowestQuery = ['sql' => null, 'ms' => 0.0];

    public function __construct(
        private readonly Router $router,
        private readonly Kernel $kernel,
    ) {
        $this->defaultGuard = (string) config('auth.defaults.guard');

        DB::listen(function (QueryExecuted $query): void {
            $this->queryCount++;

            if ($query->time > $this->slowestQuery['ms']) {
                $this->slowestQuery = ['sql' => $query->sql, 'ms' => (float) $query->time];
            }
        });
    }

    public function splitPatterns(array $values): array
    {
        $patterns = [];

        foreach ($values as $value) {
            foreach (explode(self::PATTERN_SEPARATOR, (string) $value) as $pattern) {
                if (trim($pattern) !== '') {
                    $patterns[] = trim($pattern);
                }
            }
        }

        return $patterns;
    }

    public function discoverRoutes(array $subjects, array $onlyPatterns = []): array
    {
        $routes = [];

        foreach ($this->router->getRoutes() as $route) {
            $sweptRoute = $this->describeRoute(route: $route, subjects: $subjects, onlyPatterns: $onlyPatterns);

            if ($sweptRoute !== null) {
                $routes[] = $sweptRoute;
            }
        }

        return $routes;
    }

    public function sweep(array $routes, array $sessionUsers, array $tokens, string $outputPath, ?Closure $onProgress = null): int
    {
        $sweptUris = $this->getSweptUris(outputPath: $outputPath);
        $currentRoutePath = $outputPath.self::CURRENT_ROUTE_SUFFIX;
        $handle = fopen($outputPath, 'a');
        $crashedUri = is_file($currentRoutePath) ? trim((string) file_get_contents($currentRoutePath)) : '';

        if ($crashedUri !== '' && ! isset($sweptUris[$crashedUri])) {
            $fatal = array_combine(self::METRIC_KEYS, [0, self::FATAL_STATUS, 0, 0, 0, null]);
            fwrite($handle, json_encode(['uri' => $crashedUri, 'url' => $crashedUri, 'audience' => '?', 'cold' => $fatal, 'warm' => $fatal])."\n");
            $sweptUris[$crashedUri] = true;
        }

        if ($sweptUris === []) {
            AppCache::forgetAll();
        }

        $sweptCount = 0;

        foreach ($routes as $index => $route) {
            if (isset($sweptUris[$route['uri']])) {
                continue;
            }

            file_put_contents($currentRoutePath, $route['uri']);
            $cold = $this->send(route: $route, sessionUsers: $sessionUsers, tokens: $tokens);
            $warm = [];

            for ($request = 0; $request < self::WARM_REQUESTS; $request++) {
                $warm[] = $this->send(route: $route, sessionUsers: $sessionUsers, tokens: $tokens);
            }

            usort($warm, static fn (array $first, array $second): int => $first['ms'] <=> $second['ms']);
            fwrite($handle, json_encode(['uri' => $route['uri'], 'url' => $route['url'], 'audience' => $route['audience'], 'cold' => $cold, 'warm' => end($warm)])."\n");
            $sweptUris[$route['uri']] = true;
            $sweptCount++;

            if ($onProgress !== null && $index % self::PROGRESS_INTERVAL === 0) {
                $onProgress($index, count($routes), $route['uri']);
            }
        }

        fclose($handle);

        if (is_file($currentRoutePath)) {
            unlink($currentRoutePath);
        }

        return $sweptCount;
    }

    public function getSweptUris(string $outputPath): array
    {
        $sweptUris = [];

        foreach (is_file($outputPath) ? file($outputPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $row = json_decode($line, true);

            if (isset($row['uri'])) {
                $sweptUris[$row['uri']] = true;
            }
        }

        return $sweptUris;
    }

    private function describeRoute(Route $route, array $subjects, array $onlyPatterns): ?array
    {
        $uri = $route->uri();

        if (! in_array('GET', $route->methods(), true) || $this->isSkippedUri(uri: $uri) || ! $this->matchesAnyPattern(uri: $uri, patterns: $onlyPatterns)) {
            return null;
        }

        $isApi = str_starts_with($uri, self::API_PREFIX);
        [$audience, $token] = $this->resolveAudience(route: $route, uri: $uri);

        if ($audience === self::AUDIENCE_SKIPPED || ($isApi && ! str_starts_with($uri, self::LIVE_API_PREFIX))) {
            return null;
        }

        if ($token !== null && ! isset($subjects['tokens'][$token])) {
            return null;
        }

        $url = $this->fillParameters(uri: $uri, subjects: $subjects);

        if ($url === null) {
            return null;
        }

        return ['uri' => $uri, 'url' => $url, 'name' => $route->getName(), 'audience' => $audience, 'token' => $token, 'is_api' => $isApi];
    }

    private function isSkippedUri(string $uri): bool
    {
        return preg_match((string) config('load_test.sweep.skipped_uri_pattern'), (string) preg_replace(self::PARAMETER_PATTERN, '', $uri)) === 1;
    }

    private function matchesAnyPattern(string $uri, array $patterns): bool
    {
        if ($patterns === []) {
            return true;
        }

        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $uri)) {
                return true;
            }
        }

        return false;
    }

    private function resolveAudience(Route $route, string $uri): array
    {
        $middleware = implode(',', array_filter($route->gatherMiddleware(), 'is_string'));

        foreach (self::TOKEN_MIDDLEWARE as $token => $aliases) {
            foreach ($aliases as $alias) {
                if (str_contains($middleware, $alias)) {
                    return [self::AUDIENCE_API, $token];
                }
            }
        }

        return match (true) {
            str_contains($middleware, self::SKIPPED_MIDDLEWARE) => [self::AUDIENCE_SKIPPED, null],
            str_starts_with($uri, 'admin') => [self::AUDIENCE_ADMIN, null],
            str_starts_with($uri, 'vendor') || str_starts_with($uri, 'seller') => [self::AUDIENCE_SELLER, null],
            str_contains($middleware, self::AUDIENCE_CUSTOMER) => [self::AUDIENCE_CUSTOMER, null],
            default => [self::AUDIENCE_GUEST, null],
        };
    }

    private function fillParameters(string $uri, array $subjects): ?string
    {
        $segments = explode('/', $uri);

        foreach ($segments as $index => $segment) {
            if (preg_match(self::PARAMETER_SEGMENT_PATTERN, $segment, $match) !== 1) {
                continue;
            }

            $name = strtolower($match[1]);
            $leadingPath = strtolower(implode('/', array_slice($segments, 0, $index)));
            $value = str_contains($name, 'slug')
                ? (string) ($subjects['slugs'][$this->resolveSlugKind(leadingPath: $leadingPath)] ?? '')
                : $this->resolveParameterValue(name: $name, leadingPath: $leadingPath, segments: $segments, index: $index, subjects: $subjects);

            if ($value === null) {
                return null;
            }

            $segments[$index] = (string) $value;
        }

        return implode('/', $segments);
    }

    private function resolveSlugKind(string $leadingPath): string
    {
        return match (true) {
            str_contains($leadingPath, 'auction') => 'auction',
            str_contains($leadingPath, 'wholesale') && str_contains($leadingPath, 'product') => 'wholesale-product',
            str_contains($leadingPath, 'categor') => 'category',
            str_contains($leadingPath, 'brand') => 'brand',
            str_contains($leadingPath, 'shop') || str_contains($leadingPath, 'vendor') => 'shop',
            str_contains($leadingPath, 'blog') => 'blog',
            str_contains($leadingPath, 'campaign') => 'campaign',
            str_contains($leadingPath, 'deal') => 'deal',
            default => 'product',
        };
    }

    private function resolveParameterValue(string $name, string $leadingPath, array $segments, int $index, array $subjects): int|string|null
    {
        return match (true) {
            in_array($name, ['status', 'auction_status'], true) => 'all',
            $name === 'type' && str_contains($leadingPath, 'product') && ! str_contains($leadingPath, 'auction') => 'in-house',
            $name === 'type' && str_contains($leadingPath, 'message') => 'customer',
            $name === 'type' => 'all',
            $name === 'business_module' => 'retail',
            in_array($name, ['lang', 'locale'], true) => 'en',
            $name === 'method' => 'offline',
            in_array($name, self::UNFILLED_PARAMETERS, true) => null,
            str_contains($name, 'product') => $subjects['entities']['product'] ?? null,
            str_contains($name, 'seller') || str_contains($name, 'vendor') => $subjects['seller_id'] ?? null,
            default => $this->resolveIdFromLeadingSegments(segments: $segments, index: $index, entities: $subjects['entities'] ?? []),
        };
    }

    private function resolveIdFromLeadingSegments(array $segments, int $index, array $entities): ?int
    {
        for ($position = $index - 1; $position >= 0; $position--) {
            $word = strtolower($segments[$position]);

            foreach ([$word, rtrim($word, 's')] as $candidate) {
                if (isset($entities[$candidate])) {
                    return (int) $entities[$candidate];
                }
            }

            foreach ($entities as $key => $value) {
                if ($value !== null && str_contains($word, $key)) {
                    return (int) $value;
                }
            }
        }

        return null;
    }

    private function send(array $route, array $sessionUsers, array $tokens): array
    {
        config(['auth.defaults.guard' => $this->defaultGuard]);
        Auth::forgetGuards();
        RequestMemo::flush();
        $server = ['HTTP_ACCEPT' => $route['is_api'] ? 'application/json' : 'text/html'];
        $sessionUser = $sessionUsers[$route['audience']] ?? null;

        if ($sessionUser instanceof Authenticatable) {
            Auth::guard($route['audience'])->setUser($sessionUser);
        }

        if ($route['token'] !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens[$route['token']];
        }

        $this->queryCount = 0;
        $this->slowestQuery = ['sql' => null, 'ms' => 0.0];
        gc_collect_cycles();
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();
        $startedAt = hrtime(true);

        try {
            $request = Request::create(uri: config('load_test.sweep.base_url').$route['url'], server: $server);
            $response = $this->kernel->handle($request);
            $this->kernel->terminate($request, $response);
            $status = $response->getStatusCode();
        } catch (Throwable $exception) {
            $status = 'EXC '.substr($exception->getMessage(), 0, self::EXCEPTION_MESSAGE_LENGTH);
        }

        return array_combine(self::METRIC_KEYS, [
            round((hrtime(true) - $startedAt) / 1e6, 1),
            $status,
            $this->queryCount,
            round((memory_get_peak_usage() - $memoryBefore) / self::BYTES_PER_MEGABYTE, 1),
            round($this->slowestQuery['ms'], 1),
            $this->slowestQuery['sql'] === null ? null : substr($this->slowestQuery['sql'], 0, self::SLOWEST_SQL_LENGTH),
        ]);
    }
}
