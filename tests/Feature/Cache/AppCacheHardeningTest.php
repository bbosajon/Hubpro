<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Feature\Cache\Concerns\CountingArrayStore;
use Tests\TestCase;

class AppCacheHardeningTest extends TestCase
{
    private ?string $fileCacheDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        if ($this->fileCacheDirectory !== null) {
            File::deleteDirectory($this->fileCacheDirectory);
        }

        parent::tearDown();
    }

    public function test_a_null_result_is_cached_by_remember(): void
    {
        $calls = 0;
        $findsNothing = function () use (&$calls): mixed {
            $calls++;

            return null;
        };

        foreach (range(1, 2) as $attempt) {
            $this->assertNull(AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.null-single', build: $findsNothing));
            $this->assertNull(AppCache::remember(group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS], key: 'probes.null-combined', build: $findsNothing));
            $this->assertNull(AppCache::remember(group: CacheGroup::SETTINGS, key: 'probes.null-params', build: $findsNothing, params: ['locale' => 'en']));
        }

        $this->assertSame(3, $calls, 'Each entry must run its build once and then serve the cached null.');
    }

    public function test_a_cached_null_is_told_apart_from_a_missing_key(): void
    {
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-null', build: fn (): mixed => null);

        $this->assertNull(AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-null', build: fn (): string => 'fallback'));
        $this->assertSame('fallback', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.never-stored', build: fn (): string => 'fallback'));
    }

    public function test_false_and_empty_values_round_trip_unchanged(): void
    {
        $this->assertFalse(AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-false', build: fn (): bool => false));
        $this->assertSame([], AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-empty', build: fn (): array => []));
        $this->assertSame(0, AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-zero', build: fn (): int => 0));

        $this->assertFalse(AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-false', build: fn (): string => 'recomputed'));
        $this->assertSame([], AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-empty', build: fn (): string => 'recomputed'));
        $this->assertSame(0, AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.stored-zero', build: fn (): string => 'recomputed'));
    }

    public function test_forget_group_inside_a_transaction_waits_for_the_commit(): void
    {
        $calls = 0;
        $compute = function () use (&$calls): string {
            $calls++;

            return 'value-'.$calls;
        };

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.commit', build: $compute);

        DB::transaction(function () use ($compute): void {
            AppCache::forgetGroup(CacheGroup::CATEGORIES);

            $this->assertSame('value-1', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.commit', build: $compute), 'Inside the transaction the committed cache must still be served.');
        });

        $this->assertSame('value-2', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.commit', build: $compute));
    }

    public function test_forget_group_inside_a_rolled_back_transaction_keeps_the_cache(): void
    {
        $calls = 0;
        $compute = function () use (&$calls): string {
            $calls++;

            return 'value-'.$calls;
        };

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.rollback', build: $compute);

        try {
            DB::transaction(function (): void {
                AppCache::forgetGroup(CacheGroup::CATEGORIES);

                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('value-1', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.rollback', build: $compute));
        $this->assertSame(1, $calls);
    }

    public function test_forget_inside_a_transaction_waits_for_the_commit(): void
    {
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.single', build: fn (): string => 'cached');

        DB::transaction(function (): void {
            AppCache::forget(group: CacheGroup::CATEGORIES, key: 'probes.single');

            $this->assertSame('cached', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.single', build: fn (): string => 'rebuilt'));
        });

        $this->assertSame('rebuilt', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.single', build: fn (): string => 'rebuilt'));
    }

    public function test_forget_outside_a_transaction_is_immediate(): void
    {
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.immediate', build: fn (): string => 'cached');

        AppCache::forget(group: CacheGroup::CATEGORIES, key: 'probes.immediate');

        $this->assertSame('rebuilt', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.immediate', build: fn (): string => 'rebuilt'));
    }

    public function test_rotating_a_group_writes_a_new_version_instead_of_incrementing(): void
    {
        $countingStore = new CountingArrayStore;
        Cache::swap(new Repository($countingStore));
        $versionKey = '6v:ver:'.CacheGroup::SHIPPING;

        AppCache::remember(group: CacheGroup::SHIPPING, key: 'probes.rotation', build: fn (): string => 'warm');
        $first = Cache::get($versionKey);
        $countingStore->calls = [];

        AppCache::forgetGroup(CacheGroup::SHIPPING);
        $second = Cache::get($versionKey);

        AppCache::forgetGroup(CacheGroup::SHIPPING);
        $third = Cache::get($versionKey);

        $this->assertNotSame($first, $second);
        $this->assertNotSame($second, $third);
        $this->assertNotSame($first, $third);
        $this->assertArrayNotHasKey('increment', $countingStore->calls);
        $this->assertSame(4, $countingStore->calls['forever'] ?? 0, 'Each rotation writes the current and the stale version.');
    }

    public function test_entries_cached_under_a_numeric_version_are_still_served(): void
    {
        Cache::forever('6v:ver:'.CacheGroup::CATEGORIES, 1729000000123456);
        Cache::put('6v:'.CacheGroup::CATEGORIES.':1729000000123456:probes.numeric-version', 'cached-under-numeric-version', 60);

        $value = AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.numeric-version', build: function (): string {
            $this->fail('An entry cached under a numeric version must still be a hit.');
        });

        $this->assertSame('cached-under-numeric-version', $value);
    }

    public function test_prune_deletes_only_expired_file_cache_entries(): void
    {
        $store = $this->useFileCacheStore();

        Cache::put('prune-expired', 'old', 60);
        Cache::put('prune-fresh', 'new', 3600);
        Cache::forever('prune-forever', 'kept');

        $this->travel(120)->seconds();

        $this->artisan('appcache:prune')
            ->expectsOutput('Deleted 1 expired cache entries.')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->storedPath($store, 'prune-expired'));
        $this->assertFileExists($this->storedPath($store, 'prune-fresh'));
        $this->assertFileExists($this->storedPath($store, 'prune-forever'));
        $this->assertSame('new', Cache::get('prune-fresh'));
        $this->assertSame('kept', Cache::get('prune-forever'));
    }

    public function test_prune_is_a_no_op_on_a_store_that_expires_entries_itself(): void
    {
        config(['cache.default' => 'array']);
        app('cache')->setDefaultDriver('array');
        Cache::clearResolvedInstances();

        $this->artisan('appcache:prune')
            ->expectsOutput('The array cache store expires entries itself; nothing to prune.')
            ->assertSuccessful();
    }

    private function useFileCacheStore(): FileStore
    {
        $this->fileCacheDirectory = storage_path('framework/testing/appcache-prune-'.uniqid());

        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => $this->fileCacheDirectory,
        ]);

        $manager = app('cache');
        $manager->forgetDriver('file');
        $manager->setDefaultDriver('file');
        Cache::clearResolvedInstances();

        return Cache::getStore();
    }

    private function storedPath(FileStore $store, string $key): string
    {
        $hash = sha1($store->getPrefix().$key);

        return $store->getDirectory().'/'.implode('/', array_slice(str_split($hash, 2), 0, 2)).'/'.$hash;
    }
}
