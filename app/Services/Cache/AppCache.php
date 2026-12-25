<?php

namespace App\Services\Cache;

use App\Enums\CacheGroup;
use App\Utils\RequestMemo;
use ArrayObject;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

use function Illuminate\Support\defer;

class AppCache
{
    public const PREFIX = '6v:';

    private const CACHED_NULL = self::PREFIX.'null';

    private const VERSION_PREFIX = 'ver:';

    private const STALE_VERSION_PREFIX = 'stale-ver:';

    private const STALE_KEY_PREFIX = 'stale:';

    private const LATEST_VERSION_PREFIX = 'latest-ver:';

    private const LATEST_KEY_PREFIX = 'latest:';

    private const REBUILD_LOCK_SECONDS = 10;

    private const REBUILD_WAIT_SECONDS = 5;

    private const REFRESH_LOCK_SECONDS = 120;

    private const WARMED_VERSIONS_KEY = 'warmed-versions';

    private static bool $isWarming = false;

    private static ?string $refreshingGroup = null;

    private static bool $isKeepingCatalogCopies = false;

    public static function remember(string|array $group, string $key, Closure $build, array $params = []): mixed
    {
        $groups = array_values((array) $group);
        $physicalKey = self::physicalKey(groups: $groups, key: $key, params: $params);
        $stored = self::isRefreshing(groups: $groups) ? null : Cache::get($physicalKey);

        if ($stored !== null) {
            return self::unwrap(stored: $stored);
        }

        return self::buildUnderLock(groups: $groups, physicalKey: $physicalKey, copyKeys: [], build: $build);
    }

    public static function keepCatalogCopiesAcrossWrites(bool $isKept): void
    {
        self::$isKeepingCatalogCopies = $isKept;
    }

    public static function rememberStale(string|array $group, string $key, Closure $build, array $params = []): mixed
    {
        $groups = array_values((array) $group);

        $staleKey = self::staleKey(groups: $groups, key: $key, params: $params);
        $catalogStaleKey = self::catalogStaleKey(groups: $groups, key: $key, params: $params);

        return self::rememberWithLastCopy(
            groups: $groups,
            key: $key,
            build: $build,
            params: $params,
            readCopyKey: self::$isKeepingCatalogCopies && $catalogStaleKey !== null ? $catalogStaleKey : $staleKey,
            copyKeys: array_values(array_filter([$staleKey, $catalogStaleKey])),
        );
    }

    public static function rememberLatest(string|array $group, string $key, Closure $build, array $params = []): mixed
    {
        $groups = array_values((array) $group);

        $latestKey = self::latestKey(groups: $groups, key: $key, params: $params);

        return self::rememberWithLastCopy(groups: $groups, key: $key, build: $build, params: $params, readCopyKey: $latestKey, copyKeys: [$latestKey]);
    }

    private static function rememberWithLastCopy(array $groups, string $key, Closure $build, array $params, string $readCopyKey, array $copyKeys): mixed
    {
        $physicalKey = self::physicalKey(groups: $groups, key: $key, params: $params);
        $stored = self::isRefreshing(groups: $groups) ? null : Cache::get($physicalKey);

        if ($stored !== null) {
            return self::unwrap(stored: $stored);
        }

        $lastCopy = self::$isWarming ? null : Cache::get($readCopyKey);

        if ($lastCopy === null || ! app()->bound(DeferredCallbackCollection::class)) {
            return self::buildUnderLock(groups: $groups, physicalKey: $physicalKey, copyKeys: $copyKeys, build: $build);
        }

        defer(
            callback: fn () => self::refreshLastCopy(groups: $groups, key: $key, build: $build, params: $params, readCopyKey: $readCopyKey, copyKeys: $copyKeys),
            name: self::PREFIX.'refresh:'.$readCopyKey,
            always: true,
        );

        return self::unwrap(stored: $lastCopy);
    }

    public static function get(string|array $group, string $key, array $params = []): mixed
    {
        $stored = Cache::get(self::physicalKey(groups: array_values((array) $group), key: $key, params: $params));

        return $stored === null ? null : self::unwrap(stored: $stored);
    }

    public static function put(string|array $group, string $key, mixed $value, array $params = []): void
    {
        $groups = array_values((array) $group);

        self::store(groups: $groups, physicalKey: self::physicalKey(groups: $groups, key: $key, params: $params), copyKeys: [], value: $value);
    }

    public static function forget(string|array $group, string $key, array $params = []): void
    {
        $groups = array_values((array) $group);
        $physicalKey = self::physicalKey(groups: $groups, key: $key, params: $params);
        $copyKeys = array_values(array_filter([self::staleKey(groups: $groups, key: $key, params: $params), self::catalogStaleKey(groups: $groups, key: $key, params: $params)]));

        DB::afterCommit(function () use ($physicalKey, $copyKeys): void {
            Cache::forget($physicalKey);

            foreach ($copyKeys as $copyKey) {
                Cache::forget($copyKey);
            }
        });
    }

    public static function forgetGroup(string ...$groups): void
    {
        $pendingGroups = RequestMemo::remember(self::PREFIX.'pending-rotations', fn (): ArrayObject => new ArrayObject);

        foreach ($groups as $group) {
            CacheGroup::assertKnown(group: $group);

            $pendingGroups[$group] = true;
        }

        DB::afterCommit(function () use ($pendingGroups): void {
            $groupsToRotate = array_keys($pendingGroups->getArrayCopy());

            $pendingGroups->exchangeArray([]);

            foreach ($groupsToRotate as $group) {
                foreach ([self::VERSION_PREFIX, self::STALE_VERSION_PREFIX] as $versionPrefix) {
                    $versionKey = self::PREFIX.$versionPrefix.$group;

                    Cache::forever($versionKey, bin2hex(random_bytes(8)));
                    RequestMemo::forget($versionKey);
                }

                Cache::forget(self::PREFIX.'due:'.$group);
            }
        });
    }

    public static function forgetAll(): void
    {
        self::forgetGroup(...CacheGroup::ALL);
    }

    public static function forgetLatest(string ...$groups): void
    {
        foreach ($groups as $group) {
            CacheGroup::assertKnown(group: $group);

            $versionKey = self::PREFIX.self::LATEST_VERSION_PREFIX.$group;

            Cache::forever($versionKey, bin2hex(random_bytes(8)));
            RequestMemo::forget($versionKey);
        }
    }

    public static function forgetGroupWhenDue(string $group, Closure $nextChangeAt): void
    {
        CacheGroup::assertKnown(group: $group);

        $dueKey = self::PREFIX.'due:'.$group;
        $dueAt = Cache::get($dueKey);

        if ($dueAt !== null && (int) $dueAt > now()->getTimestamp()) {
            return;
        }

        if ($dueAt !== null) {
            self::forgetGroup($group);
        }

        $nextChange = $nextChangeAt();

        if ($nextChange instanceof CarbonInterface) {
            Cache::forever($dueKey, $nextChange->getTimestamp());

            return;
        }

        Cache::forget($dueKey);
    }

    public static function lock(string $key, int $seconds, callable $callback): mixed
    {
        return Cache::lock(self::PREFIX.$key, $seconds)->get($callback);
    }

    public static function warm(Closure $callback): mixed
    {
        $wasWarming = self::$isWarming;
        self::$isWarming = true;

        try {
            return $callback();
        } finally {
            self::$isWarming = $wasWarming;
        }
    }

    public static function refresh(string $group, Closure $callback): mixed
    {
        CacheGroup::assertKnown(group: $group);

        $previousGroup = self::$refreshingGroup;
        self::$refreshingGroup = $group;

        try {
            return self::warm(callback: $callback);
        } finally {
            self::$refreshingGroup = $previousGroup;
        }
    }

    /** @return array<string, string> */
    public static function groupVersions(string ...$groups): array
    {
        $versions = [];

        foreach ($groups as $group) {
            CacheGroup::assertKnown(group: $group);

            $versionKey = self::PREFIX.self::VERSION_PREFIX.$group;

            RequestMemo::forget($versionKey);
            $versions[$group] = self::readOrCreateVersion(versionKey: $versionKey);
        }

        return $versions;
    }

    /** @return array<string, string> */
    public static function warmedVersions(): array
    {
        return (array) Cache::get(self::PREFIX.self::WARMED_VERSIONS_KEY, []);
    }

    public static function recordWarmedVersions(array $versions): void
    {
        Cache::forever(self::PREFIX.self::WARMED_VERSIONS_KEY, $versions);
    }

    private static function buildUnderLock(array $groups, string $physicalKey, array $copyKeys, Closure $build): mixed
    {
        try {
            return Cache::lock(name: self::PREFIX.'rebuild:'.$physicalKey, seconds: self::REBUILD_LOCK_SECONDS)->block(seconds: self::REBUILD_WAIT_SECONDS, callback: function () use ($groups, $physicalKey, $copyKeys, $build): mixed {
                $stored = self::isRefreshing(groups: $groups) ? null : Cache::get($physicalKey);

                if ($stored !== null) {
                    return self::unwrap(stored: $stored);
                }

                $value = $build();

                self::store(groups: $groups, physicalKey: $physicalKey, copyKeys: $copyKeys, value: $value);

                return $value;
            });
        } catch (LockTimeoutException) {
            return $build();
        }
    }

    private static function isRefreshing(array $groups): bool
    {
        return self::$refreshingGroup !== null && in_array(self::$refreshingGroup, $groups, true);
    }

    private static function refreshLastCopy(array $groups, string $key, Closure $build, array $params, string $readCopyKey, array $copyKeys): void
    {
        Cache::lock(name: self::PREFIX.'refresh:'.$readCopyKey, seconds: self::REFRESH_LOCK_SECONDS)->get(function () use ($groups, $key, $build, $params, $copyKeys): void {
            $physicalKey = self::physicalKey(groups: $groups, key: $key, params: $params);

            if (Cache::get($physicalKey) !== null) {
                return;
            }

            self::extendTimeLimitForRefresh();

            self::store(groups: $groups, physicalKey: $physicalKey, copyKeys: $copyKeys, value: $build());
        });
    }

    private static function extendTimeLimitForRefresh(): void
    {
        if (function_exists('set_time_limit') && (int) ini_get('max_execution_time') > 0) {
            set_time_limit(self::REFRESH_LOCK_SECONDS);
        }
    }

    private static function store(array $groups, string $physicalKey, array $copyKeys, mixed $value): void
    {
        $storedValue = $value ?? self::CACHED_NULL;

        Cache::put($physicalKey, $storedValue, min(array_map(CacheGroup::ttl(...), $groups)));

        foreach ($copyKeys as $copyKey) {
            Cache::put($copyKey, $storedValue, min(array_map(CacheGroup::staleTtl(...), $groups)));
        }
    }

    private static function unwrap(mixed $stored): mixed
    {
        return $stored === self::CACHED_NULL ? null : $stored;
    }

    private static function physicalKey(array $groups, string $key, array $params): string
    {
        $version = self::combinedVersion(groups: $groups, versionPrefix: self::VERSION_PREFIX);

        return self::PREFIX.implode('.', $groups).':'.$version.':'.$key.self::paramsSuffix(params: $params);
    }

    private static function staleKey(array $groups, string $key, array $params): string
    {
        $staleVersion = self::combinedVersion(groups: $groups, versionPrefix: self::STALE_VERSION_PREFIX);

        return self::PREFIX.self::STALE_KEY_PREFIX.implode('.', $groups).':'.$staleVersion.':'.$key.self::paramsSuffix(params: $params);
    }

    private static function catalogStaleKey(array $groups, string $key, array $params): ?string
    {
        $exactGroups = array_values(array_diff($groups, CacheGroup::LAST_COPY_KEPT_ACROSS_WRITES));

        if (count($exactGroups) === count($groups)) {
            return null;
        }

        $versions = $exactGroups === [] ? [] : [self::combinedVersion(groups: $exactGroups, versionPrefix: self::STALE_VERSION_PREFIX)];
        $versions[] = self::combinedVersion(groups: $groups, versionPrefix: self::LATEST_VERSION_PREFIX);

        return self::PREFIX.self::STALE_KEY_PREFIX.self::LATEST_KEY_PREFIX.implode('.', $groups).':'.implode('-', $versions).':'.$key.self::paramsSuffix(params: $params);
    }

    private static function latestKey(array $groups, string $key, array $params): string
    {
        $latestVersion = self::combinedVersion(groups: $groups, versionPrefix: self::LATEST_VERSION_PREFIX);

        return self::PREFIX.self::LATEST_KEY_PREFIX.implode('.', $groups).':'.$latestVersion.':'.$key.self::paramsSuffix(params: $params);
    }

    private static function combinedVersion(array $groups, string $versionPrefix): string
    {
        if ($groups === []) {
            throw new InvalidArgumentException('At least one cache group is required.');
        }

        $versions = [];

        foreach ($groups as $group) {
            CacheGroup::assertKnown(group: $group);

            $versionedGroups = CacheGroup::isScoped(group: $group) ? [CacheGroup::family(group: $group), $group] : [$group];

            foreach ($versionedGroups as $versionedGroup) {
                $versionKey = self::PREFIX.$versionPrefix.$versionedGroup;

                $versions[] = RequestMemo::remember($versionKey, fn (): string => self::readOrCreateVersion(versionKey: $versionKey));
            }
        }

        return count($versions) === 1 ? $versions[0] : substr(hash('xxh128', implode('.', $versions)), 0, 12);
    }

    private static function readOrCreateVersion(string $versionKey): string
    {
        $version = Cache::get($versionKey);

        if ($version === null) {
            Cache::add($versionKey, bin2hex(random_bytes(8)));
            $version = Cache::get($versionKey);
        }

        return (string) $version;
    }

    private static function paramsSuffix(array $params): string
    {
        if ($params === []) {
            return '';
        }

        ksort($params);

        $readablePairs = [];

        foreach ($params as $name => $value) {
            $isReadable = ($value === null || is_scalar($value)) && strpbrk($name.(is_string($value) ? $value : ''), ',=') === false;

            if (! $isReadable) {
                $readablePairs = null;

                break;
            }

            $readablePairs[] = $name.'='.(is_bool($value) ? (int) $value : $value);
        }

        $readableParams = $readablePairs === null ? null : implode(',', $readablePairs);

        if ($readableParams !== null && strlen($readableParams) <= 120) {
            return ':'.$readableParams;
        }

        return ':h='.substr(hash('xxh128', json_encode(self::keySortedRecursively(value: $params), JSON_THROW_ON_ERROR)), 0, 16);
    }

    private static function keySortedRecursively(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => self::keySortedRecursively(value: $item), $value);
    }
}
