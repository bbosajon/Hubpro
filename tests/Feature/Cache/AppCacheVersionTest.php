<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Cache\Concerns\CountingArrayStore;
use Tests\TestCase;

class AppCacheVersionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
    }

    public function test_forget_group_invalidates_every_key_in_the_group(): void
    {
        $group = CacheGroup::CATEGORIES;
        $calls = array_fill(1, 20, 0);

        for ($i = 1; $i <= 20; $i++) {
            AppCache::remember(group: $group, key: 'probes.item-'.$i, build: function () use (&$calls, $i): string {
                $calls[$i]++;

                return 'value-'.$i;
            });
        }

        AppCache::forgetGroup($group);

        for ($i = 1; $i <= 20; $i++) {
            AppCache::remember(group: $group, key: 'probes.item-'.$i, build: function () use (&$calls, $i): string {
                $calls[$i]++;

                return 'value-'.$i;
            });
        }

        foreach ($calls as $count) {
            $this->assertSame(2, $count);
        }
    }

    public function test_hit_reads_version_once_and_value_once_with_no_registry_read(): void
    {
        $group = CacheGroup::CONTENT;
        $key = 'probes.warm-item';

        $countingStore = new CountingArrayStore;
        Cache::swap(new Repository($countingStore));

        AppCache::remember(group: $group, key: $key, build: fn (): string => 'warm-value');

        RequestMemo::flush();
        $countingStore->calls = [];

        $value = AppCache::remember(group: $group, key: $key, build: function (): void {
            $this->fail('Callback must not run on a hit.');
        });

        $this->assertSame('warm-value', $value);
        $this->assertSame(['get' => 2], $countingStore->calls);
    }

    public function test_concurrent_registrations_cannot_lose_a_key(): void
    {
        $group = CacheGroup::SHIPPING;
        $firstCalls = 0;
        $secondCalls = 0;

        $rememberFirst = function () use (&$firstCalls, $group) {
            AppCache::remember(group: $group, key: 'probes.first', build: function () use (&$firstCalls): string {
                $firstCalls++;

                return 'first-value';
            });
        };

        $rememberSecond = function () use (&$secondCalls, $group) {
            AppCache::remember(group: $group, key: 'probes.second', build: function () use (&$secondCalls): string {
                $secondCalls++;

                return 'second-value';
            });
        };

        $rememberFirst();
        $rememberSecond();

        $this->assertFalse(Cache::has('6v:registry:'.$group));

        AppCache::forgetGroup($group);

        $rememberFirst();
        $rememberSecond();

        $this->assertSame(2, $firstCalls);
        $this->assertSame(2, $secondCalls);
    }

    public function test_forget_all_rotates_every_group(): void
    {
        foreach (CacheGroup::ALL as $group) {
            Cache::forever('6v:ver:'.$group, 'seeded');
        }

        AppCache::forgetAll();

        foreach (CacheGroup::ALL as $group) {
            $this->assertNotSame('seeded', Cache::get('6v:ver:'.$group), "Group [{$group}] must rotate.");
        }
    }

    public function test_forget_group_still_invalidates_after_a_full_cache_flush_wiped_the_version_key(): void
    {
        $group = CacheGroup::CATEGORIES;
        $calls = 0;
        $compute = function () use (&$calls): string {
            $calls++;

            return 'value-'.$calls;
        };

        AppCache::remember(group: $group, key: 'probes.survivor', build: $compute);

        Cache::flush();

        AppCache::remember(group: $group, key: 'probes.survivor', build: $compute);

        AppCache::forgetGroup($group);

        AppCache::remember(group: $group, key: 'probes.survivor', build: $compute);

        $this->assertSame(3, $calls, 'forgetGroup() recreating a version key that Cache::flush() wiped must not reproduce the version number already in use, or the invalidation silently misses.');
    }
}
