<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Tests\TestCase;

class AppCacheRememberTest extends TestCase
{
    private string $catalogVersion;

    private string $settingsVersion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->catalogVersion = bin2hex(random_bytes(8));
        $this->settingsVersion = bin2hex(random_bytes(8));

        Cache::forever('6v:ver:'.CacheGroup::CATEGORIES, $this->catalogVersion);
        Cache::forever('6v:ver:'.CacheGroup::SETTINGS, $this->settingsVersion);
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);

        parent::tearDown();
    }

    public function test_a_miss_builds_once_and_a_hit_never_builds(): void
    {
        $builds = 0;
        $build = function () use (&$builds): string {
            $builds++;

            return 'built-'.$builds;
        };

        $this->assertSame('built-1', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: $build));
        $this->assertSame('built-1', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: $build));
        $this->assertSame('built-1', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: $build));
        $this->assertSame(1, $builds);
    }

    public function test_a_single_group_key_carries_the_group_and_its_version(): void
    {
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: fn (): string => 'value');

        $this->assertSame('value', Cache::get('6v:categories:'.$this->catalogVersion.':brands.active'));
    }

    public function test_null_false_zero_and_empty_results_are_cached(): void
    {
        $builds = 0;

        foreach (['null' => null, 'false' => false, 'zero' => 0, 'empty' => []] as $name => $result) {
            foreach (range(1, 2) as $attempt) {
                $value = AppCache::remember(group: CacheGroup::CATEGORIES, key: 'probes.'.$name, build: function () use (&$builds, $result): mixed {
                    $builds++;

                    return $result;
                });

                $this->assertSame($result, $value);
            }
        }

        $this->assertSame(4, $builds);
    }

    public function test_a_multi_group_key_rebuilds_when_either_group_rotates(): void
    {
        $builds = 0;
        $build = function () use (&$builds): int {
            return ++$builds;
        };
        $groups = [CacheGroup::CATEGORIES, CacheGroup::SETTINGS];

        AppCache::remember(group: $groups, key: 'categories.tree', build: $build);
        AppCache::remember(group: $groups, key: 'categories.tree', build: $build);
        $this->assertSame(1, $builds);

        AppCache::forgetGroup(CacheGroup::SETTINGS);
        AppCache::remember(group: $groups, key: 'categories.tree', build: $build);
        $this->assertSame(2, $builds);

        AppCache::forgetGroup(CacheGroup::CATEGORIES);
        AppCache::remember(group: $groups, key: 'categories.tree', build: $build);
        $this->assertSame(3, $builds);

        AppCache::remember(group: $groups, key: 'categories.tree', build: $build);
        $this->assertSame(3, $builds);
    }

    public function test_a_multi_group_key_joins_the_groups_and_hashes_their_versions(): void
    {
        AppCache::remember(group: [CacheGroup::CATEGORIES, CacheGroup::SETTINGS], key: 'categories.tree', build: fn (): string => 'value');

        $combinedVersion = substr(hash('xxh128', $this->catalogVersion.'.'.$this->settingsVersion), 0, 12);

        $this->assertSame('value', Cache::get('6v:categories.settings:'.$combinedVersion.':categories.tree'));
    }

    public function test_the_ttl_is_the_shortest_ttl_among_the_groups(): void
    {
        AppCache::remember(group: [CacheGroup::CATEGORIES, CacheGroup::PANEL, CacheGroup::SETTINGS], key: 'badges.count', build: fn (): string => 'fresh');

        $this->travel(CacheGroup::ttl(CacheGroup::PANEL) - 1)->seconds();
        $this->assertSame('fresh', AppCache::remember(group: [CacheGroup::CATEGORIES, CacheGroup::PANEL, CacheGroup::SETTINGS], key: 'badges.count', build: fn (): string => 'rebuilt'));

        $this->travel(2)->seconds();
        $this->assertSame('rebuilt', AppCache::remember(group: [CacheGroup::CATEGORIES, CacheGroup::PANEL, CacheGroup::SETTINGS], key: 'badges.count', build: fn (): string => 'rebuilt'));
    }

    public function test_params_are_order_independent_and_rendered_readably(): void
    {
        $builds = 0;
        $build = function () use (&$builds): int {
            return ++$builds;
        };

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.list', build: $build, params: ['module' => 'retail', 'limit' => 10, 'featured' => true, 'locale' => null]);
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.list', build: $build, params: ['locale' => null, 'featured' => true, 'limit' => 10, 'module' => 'retail']);

        $this->assertSame(1, $builds);
        $this->assertSame(1, Cache::get('6v:categories:'.$this->catalogVersion.':brands.list:featured=1,limit=10,locale=,module=retail'));
    }

    public function test_different_params_build_different_entries(): void
    {
        $builds = 0;
        $build = function () use (&$builds): int {
            return ++$builds;
        };

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.list', build: $build, params: ['page' => 1]);
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.list', build: $build, params: ['page' => 2]);
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.list', build: $build, params: ['page' => '1', 'sort' => 'name']);

        $this->assertSame(3, $builds);
    }

    public function test_long_or_array_params_are_hashed_with_nested_keys_sorted(): void
    {
        $builds = 0;
        $build = function () use (&$builds): int {
            return ++$builds;
        };

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'products.list', build: $build, params: ['filters' => ['brand_id' => [3, 1], 'category_id' => 7], 'page' => 1]);
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'products.list', build: $build, params: ['page' => 1, 'filters' => ['category_id' => 7, 'brand_id' => [3, 1]]]);
        $this->assertSame(1, $builds);

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'products.list', build: $build, params: ['page' => 1, 'filters' => ['category_id' => 7, 'brand_id' => [1, 3]]]);
        $this->assertSame(2, $builds, 'A list keeps its order, so a reordered list is a different entry.');

        $hashedParams = substr(hash('xxh128', json_encode(['filters' => ['brand_id' => [3, 1], 'category_id' => 7], 'page' => 1])), 0, 16);
        $this->assertSame(1, Cache::get('6v:categories:'.$this->catalogVersion.':products.list:h='.$hashedParams));

        $longValue = str_repeat('a', 130);
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'products.search', build: fn (): string => 'long', params: ['search' => $longValue]);

        $hashedLongParams = substr(hash('xxh128', json_encode(['search' => $longValue])), 0, 16);
        $this->assertSame('long', Cache::get('6v:categories:'.$this->catalogVersion.':products.search:h='.$hashedLongParams));
    }

    public function test_params_holding_separators_cannot_collide_with_other_params(): void
    {
        $builds = 0;
        $build = function () use (&$builds): int {
            return ++$builds;
        };

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'products.search', build: $build, params: ['a' => 'x,b=y']);
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'products.search', build: $build, params: ['a' => 'x', 'b' => 'y']);

        $this->assertSame(2, $builds);
    }

    public function test_an_unknown_group_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppCache::remember(group: 'not-a-group', key: 'brands.active', build: fn (): string => 'value');
    }

    public function test_the_retired_locale_group_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppCache::remember(group: [CacheGroup::CATEGORIES, 'locale'], key: 'brands.active', build: fn (): string => 'value');
    }

    public function test_a_rebuild_that_cannot_get_the_lock_builds_without_writing(): void
    {
        Sleep::fake(syncWithCarbon: true);

        $physicalKey = '6v:categories:'.$this->catalogVersion.':brands.locked';
        $lock = Cache::lock('6v:rebuild:'.$physicalKey, 30);
        $this->assertTrue($lock->acquire());

        $builds = 0;
        $startedAt = now();

        $value = AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.locked', build: function () use (&$builds): string {
            $builds++;

            return 'unlocked-build';
        });

        $this->assertSame('unlocked-build', $value);
        $this->assertSame(1, $builds);
        $this->assertGreaterThanOrEqual(4, (int) $startedAt->diffInSeconds(now()), 'The caller must wait for the lock before giving up.');
        $this->assertNull(Cache::get($physicalKey), 'A build made without the lock must not be cached.');

        $lock->release();
    }

    public function test_a_rebuild_waiting_on_the_lock_serves_what_the_holder_cached(): void
    {
        Sleep::fake();

        $physicalKey = '6v:categories:'.$this->catalogVersion.':brands.contended';
        $lock = Cache::lock('6v:rebuild:'.$physicalKey, 30);
        $this->assertTrue($lock->acquire());

        Sleep::whenFakingSleep(function () use ($lock, $physicalKey): void {
            Cache::put($physicalKey, 'holder-value', 60);
            $lock->release();
        });

        $value = AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.contended', build: function (): string {
            $this->fail('The waiting caller must serve the entry the lock holder cached.');
        });

        $this->assertSame('holder-value', $value);
    }
}
