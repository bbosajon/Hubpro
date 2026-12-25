<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class AppCacheForgetGroupTest extends TestCase
{
    use CountsGroupRotations;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public function test_a_group_rotates_only_after_the_transaction_commits(): void
    {
        $before = $this->groupRotationCounts();

        DB::transaction(function () use ($before): void {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);

            $this->assertSame($before[CacheGroup::PRODUCTS], $this->groupRotationCounts()[CacheGroup::PRODUCTS], 'The group must not rotate before the commit.');
        });

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::PRODUCTS] - $before[CacheGroup::PRODUCTS]);
    }

    public function test_a_rolled_back_transaction_leaves_the_version_in_place(): void
    {
        $versionBefore = Cache::get('6v:ver:'.CacheGroup::PRODUCTS);

        try {
            DB::transaction(function (): void {
                AppCache::forgetGroup(CacheGroup::PRODUCTS);

                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame($versionBefore, Cache::get('6v:ver:'.CacheGroup::PRODUCTS));
    }

    public function test_a_rolled_back_rotation_does_not_stall_the_next_one(): void
    {
        try {
            DB::transaction(function (): void {
                AppCache::forgetGroup(CacheGroup::PRODUCTS);

                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
        }

        $versionBefore = Cache::get('6v:ver:'.CacheGroup::PRODUCTS);

        DB::transaction(function (): void {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
        });

        $this->assertNotSame($versionBefore, Cache::get('6v:ver:'.CacheGroup::PRODUCTS));
    }

    public function test_several_calls_in_one_transaction_rotate_each_group_once(): void
    {
        $before = $this->groupRotationCounts();

        DB::transaction(function (): void {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
            AppCache::forgetGroup(CacheGroup::PRODUCTS, CacheGroup::SHOPS);
            AppCache::forgetGroup(CacheGroup::SHOPS);

            foreach (range(1, 10) as $call) {
                AppCache::forgetGroup(CacheGroup::PRODUCTS);
            }
        });

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::PRODUCTS] - $before[CacheGroup::PRODUCTS]);
        $this->assertSame(1, $after[CacheGroup::SHOPS] - $before[CacheGroup::SHOPS]);
        $this->assertSame($before[CacheGroup::CATEGORIES], $after[CacheGroup::CATEGORIES]);
        $this->assertSame($before[CacheGroup::AI], $after[CacheGroup::AI]);
    }

    public static function cacheGroups(): array
    {
        return array_combine(CacheGroup::ALL, array_map(fn (string $group): array => [$group], CacheGroup::ALL));
    }

    #[DataProvider('cacheGroups')]
    public function test_forgetting_a_group_rotates_that_group_and_no_other(string $group): void
    {
        $before = $this->groupRotationCounts();

        AppCache::forgetGroup($group);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[$group] - $before[$group], "Forgetting [{$group}] must rotate it once.");

        foreach (array_diff(CacheGroup::ALL, [$group]) as $untouchedGroup) {
            $this->assertSame($before[$untouchedGroup], $after[$untouchedGroup], "Forgetting [{$group}] must not rotate [{$untouchedGroup}].");
        }
    }

    public function test_forgetting_several_groups_rotates_exactly_those_groups(): void
    {
        $before = $this->groupRotationCounts();

        AppCache::forgetGroup(CacheGroup::CATEGORIES, CacheGroup::PANEL);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::CATEGORIES] - $before[CacheGroup::CATEGORIES]);
        $this->assertSame(1, $after[CacheGroup::PANEL] - $before[CacheGroup::PANEL]);

        foreach (array_diff(CacheGroup::ALL, [CacheGroup::CATEGORIES, CacheGroup::PANEL]) as $untouchedGroup) {
            $this->assertSame($before[$untouchedGroup], $after[$untouchedGroup], "[{$untouchedGroup}] must not rotate.");
        }
    }

    public function test_calls_outside_a_transaction_rotate_immediately_every_time(): void
    {
        $before = $this->groupRotationCounts();

        AppCache::forgetGroup(CacheGroup::PRODUCTS);
        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->assertSame(2, $this->groupRotationCounts()[CacheGroup::PRODUCTS] - $before[CacheGroup::PRODUCTS]);
    }

    public function test_forget_all_rotates_every_group_and_leaves_unrelated_keys_alone(): void
    {
        Cache::forever('unrelated:raw-key', 'kept');
        Cache::forever('6v:ver:locale', 'retired-locale-version');
        $before = $this->groupRotationCounts();

        AppCache::forgetAll();

        $after = $this->groupRotationCounts();

        foreach (CacheGroup::ALL as $group) {
            $this->assertSame(1, $after[$group] - $before[$group], "Group [{$group}] must rotate once.");
        }

        $this->assertSame('kept', Cache::get('unrelated:raw-key'));
        $this->assertSame('retired-locale-version', Cache::get('6v:ver:locale'), 'The retired locale group is no longer a group.');
    }

    public function test_forget_removes_only_the_one_entry(): void
    {
        $builds = ['active' => 0, 'list' => 0];

        foreach (range(1, 2) as $attempt) {
            AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: function () use (&$builds): int {
                return ++$builds['active'];
            });
            AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.list', build: function () use (&$builds): int {
                return ++$builds['list'];
            }, params: ['page' => 1]);
        }

        AppCache::forget(group: CacheGroup::CATEGORIES, key: 'brands.list', params: ['page' => 1]);

        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: function () use (&$builds): int {
            return ++$builds['active'];
        });
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.list', build: function () use (&$builds): int {
            return ++$builds['list'];
        }, params: ['page' => 1]);

        $this->assertSame(['active' => 1, 'list' => 2], $builds);
    }

    public function test_forget_inside_a_transaction_waits_for_the_commit(): void
    {
        AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: fn (): string => 'cached');

        DB::transaction(function (): void {
            AppCache::forget(group: CacheGroup::CATEGORIES, key: 'brands.active');

            $this->assertSame('cached', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: fn (): string => 'rebuilt'));
        });

        $this->assertSame('rebuilt', AppCache::remember(group: CacheGroup::CATEGORIES, key: 'brands.active', build: fn (): string => 'rebuilt'));
    }

    public function test_forget_group_rejects_the_retired_locale_group(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppCache::forgetGroup('locale');
    }

    public function test_forget_group_rejects_an_unknown_group(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppCache::forgetGroup(CacheGroup::PRODUCTS, 'not-a-group');
    }
}
