<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Observers\Cache\CacheGroupObserver;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Cache\Concerns\CacheGroupObserverProbe;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class CacheGroupObserverTest extends TestCase
{
    use CountsGroupRotations;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
    }

    public function test_creating_a_watched_model_always_rotates_its_groups(): void
    {
        CacheGroupObserver::watch(model: CacheGroupObserverProbe::class, groups: [CacheGroup::PANEL, CacheGroup::AI]);
        $before = $this->groupRotationCounts();

        CacheGroupObserverProbe::query()->create(['tag' => 'cache-observer-probe']);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::PANEL] - $before[CacheGroup::PANEL]);
        $this->assertSame(1, $after[CacheGroup::AI] - $before[CacheGroup::AI]);
        $this->assertSame(array_intersect_key($before, array_flip(CacheGroup::CATALOG_GROUPS)), array_intersect_key($after, array_flip(CacheGroup::CATALOG_GROUPS)));
    }

    public function test_deleting_a_watched_model_always_rotates_its_groups(): void
    {
        CacheGroupObserver::watch(model: CacheGroupObserverProbe::class, groups: [CacheGroup::PANEL], ignoring: ['visit_count']);
        $probe = CacheGroupObserverProbe::query()->create(['tag' => 'cache-observer-probe']);
        $before = $this->groupRotationCounts();

        $probe->delete();

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::PANEL] - $before[CacheGroup::PANEL]);
    }

    public function test_an_update_of_only_ignored_columns_does_not_rotate(): void
    {
        CacheGroupObserver::watch(model: CacheGroupObserverProbe::class, groups: [CacheGroup::PANEL], ignoring: ['visit_count', 'updated_at']);
        $probe = CacheGroupObserverProbe::query()->create(['tag' => 'cache-observer-probe']);
        $before = $this->groupRotationCounts();

        $probe->update(['visit_count' => $probe->visit_count + 1]);

        $this->assertSame($before[CacheGroup::PANEL], $this->groupRotationCounts()[CacheGroup::PANEL]);

        $probe->update(['tag' => 'cache-observer-probe-renamed']);

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::PANEL] - $before[CacheGroup::PANEL]);
    }

    public function test_a_save_without_changes_does_not_rotate(): void
    {
        CacheGroupObserver::watch(model: CacheGroupObserverProbe::class, groups: [CacheGroup::PANEL]);
        $probe = CacheGroupObserverProbe::query()->create(['tag' => 'cache-observer-probe']);
        $before = $this->groupRotationCounts();

        $probe->save();

        $this->assertSame($before[CacheGroup::PANEL], $this->groupRotationCounts()[CacheGroup::PANEL]);
    }

    public function test_watching_a_model_twice_merges_groups_and_intersects_ignored_columns(): void
    {
        CacheGroupObserver::watch(model: CacheGroupObserverProbe::class, groups: [CacheGroup::PANEL], ignoring: ['visit_count', 'updated_at']);
        CacheGroupObserver::watch(model: CacheGroupObserverProbe::class, groups: [CacheGroup::AI, CacheGroup::PANEL], ignoring: ['updated_at']);
        $before = $this->groupRotationCounts();

        $probe = CacheGroupObserverProbe::query()->create(['tag' => 'cache-observer-probe']);

        $afterCreate = $this->groupRotationCounts();

        $this->assertSame(1, $afterCreate[CacheGroup::PANEL] - $before[CacheGroup::PANEL], 'A model watched twice must still rotate each group once per event.');
        $this->assertSame(1, $afterCreate[CacheGroup::AI] - $before[CacheGroup::AI]);

        $probe->update(['visit_count' => $probe->visit_count + 1]);

        $afterUpdate = $this->groupRotationCounts();

        $this->assertSame(1, $afterUpdate[CacheGroup::PANEL] - $afterCreate[CacheGroup::PANEL], 'A column only one watch ignores must still rotate.');
        $this->assertSame(1, $afterUpdate[CacheGroup::AI] - $afterCreate[CacheGroup::AI]);
    }
}
