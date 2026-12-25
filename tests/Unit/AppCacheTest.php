<?php

namespace Tests\Unit;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Tests\TestCase;

class AppCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
    }

    public function test_remember_computes_once_then_serves_cached_value(): void
    {
        $calls = 0;
        $compute = function () use (&$calls): string {
            $calls++;

            return 'value-'.$calls;
        };

        $first = AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.alpha', build: $compute);
        $second = AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.alpha', build: $compute);

        $this->assertSame('value-1', $first);
        $this->assertSame('value-1', $second, 'Second remember() must return the cached value.');
        $this->assertSame(1, $calls, 'Callback must run only once.');
    }

    public function test_remember_namespaces_key_under_prefix_and_group(): void
    {
        $writtenKeys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$writtenKeys): void {
            $writtenKeys[] = $event->key;
        });

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.beta', build: fn (): string => 'x');

        $valueKeys = array_values(array_filter($writtenKeys, fn (string $key): bool => str_ends_with($key, ':probes.beta')));

        $this->assertCount(1, $valueKeys);
        $this->assertStringStartsWith('6v:categories:', $valueKeys[0], 'Key must be stored under the 6v: prefix and its group.');
        $this->assertSame('x', Cache::get($valueKeys[0]));
    }

    public function test_forget_removes_a_single_key(): void
    {
        $calls = 0;
        $compute = function () use (&$calls): string {
            $calls++;

            return 'v-'.$calls;
        };

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.gamma', build: $compute);
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.delta', build: fn (): string => 'kept');

        AppCache::forget(group: CacheGroup::CATEGORIES, key: 'probes.gamma');

        $this->assertSame('v-2', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.gamma', build: $compute));
        $this->assertSame('kept', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.delta', build: fn (): string => 'rebuilt'));
    }

    public function test_forget_group_invalidates_every_member_in_the_group_only(): void
    {
        $calls = ['k1' => 0, 'k2' => 0, 'k3' => 0, 'other' => 0];
        $compute = function (string $key) use (&$calls): string {
            $calls[$key]++;

            return $key.'-'.$calls[$key];
        };
        $rememberAll = function () use ($compute): void {
            AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.k1', build: fn (): string => $compute('k1'));
            AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.k2', build: fn (): string => $compute('k2'));
            AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.k3', build: fn (): string => $compute('k3'));
            AppCache::remember(group: CacheGroup::SETTINGS, key: 'probes.other', build: fn (): string => $compute('other'));
        };

        $rememberAll();
        AppCache::forgetGroup(CacheGroup::CATEGORIES);
        $rememberAll();

        $this->assertSame(2, $calls['k1'], 'k1 must recompute after its group was forgotten.');
        $this->assertSame(2, $calls['k2'], 'k2 must recompute after its group was forgotten.');
        $this->assertSame(2, $calls['k3'], 'k3 must recompute after its group was forgotten.');
        $this->assertSame(1, $calls['other'], 'Keys in other groups must be untouched.');
    }

    public function test_forget_group_leaves_no_registry_key_for_a_re_remembered_entry(): void
    {
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.dup', build: fn (): string => '1');
        AppCache::forget(group: CacheGroup::CATEGORIES, key: 'probes.dup');
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.dup', build: fn (): string => '2');

        $this->assertFalse(Cache::has('6v:registry:'.CacheGroup::CATEGORIES), 'remember() must never create a legacy registry key.');
    }

    public function test_forget_group_rejects_an_unknown_group(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppCache::forgetGroup('never-used');
    }

    public function test_lock_runs_callback_and_blocks_a_second_holder_until_released(): void
    {
        $nested = AppCache::lock(key: 'task', seconds: 5, callback: fn () => AppCache::lock(key: 'task', seconds: 5, callback: fn () => 'inner'));
        $outer = AppCache::lock(key: 'task', seconds: 5, callback: fn () => 'outer');

        $this->assertFalse($nested);
        $this->assertSame('outer', $outer);
    }

    public function test_lock_uses_the_prefixed_key(): void
    {
        $observed = AppCache::lock(key: 'task', seconds: 5, callback: fn () => Cache::lock('6v:task', 5)->get());

        $this->assertFalse($observed);
    }
}
