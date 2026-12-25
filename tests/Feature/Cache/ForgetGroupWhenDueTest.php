<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Enums\DealType;
use App\Models\FlashDeal;
use App\Services\Cache\AppCache;
use App\Services\New\Deal\FlashDealService;
use App\Utils\RequestMemo;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class ForgetGroupWhenDueTest extends TestCase
{
    use CountsGroupRotations;
    use DatabaseTransactions;

    private const DUE_KEY = '6v:due:'.CacheGroup::PROMOTIONS;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        Cache::forget(self::DUE_KEY);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_an_unset_due_time_stores_the_next_change_without_rotating(): void
    {
        $nextChange = now()->addMinutes(30);
        $before = $this->groupRotationCounts();

        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: fn (): ?CarbonInterface => $nextChange);

        $this->assertSame($before[CacheGroup::PROMOTIONS], $this->groupRotationCounts()[CacheGroup::PROMOTIONS]);
        $this->assertSame($nextChange->getTimestamp(), Cache::get(self::DUE_KEY));
    }

    public function test_a_due_time_still_ahead_neither_rotates_nor_asks_for_the_next_change(): void
    {
        $dueAt = now()->addMinutes(5)->getTimestamp();
        Cache::forever(self::DUE_KEY, $dueAt);
        $before = $this->groupRotationCounts();

        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: function (): ?CarbonInterface {
            $this->fail('The next change must not be read before the stored one is due.');
        });

        $this->assertSame($before[CacheGroup::PROMOTIONS], $this->groupRotationCounts()[CacheGroup::PROMOTIONS]);
        $this->assertSame($dueAt, Cache::get(self::DUE_KEY));
    }

    public function test_a_passed_due_time_rotates_the_group_and_stores_the_next_change(): void
    {
        Cache::forever(self::DUE_KEY, now()->subMinute()->getTimestamp());
        $nextChange = now()->addHour();
        $before = $this->groupRotationCounts();

        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: fn (): ?CarbonInterface => $nextChange);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::PROMOTIONS] - $before[CacheGroup::PROMOTIONS]);
        $this->assertSame(array_intersect_key($before, array_flip(CacheGroup::CATALOG_GROUPS)), array_intersect_key($after, array_flip(CacheGroup::CATALOG_GROUPS)));
        $this->assertSame($nextChange->getTimestamp(), Cache::get(self::DUE_KEY));
    }

    public function test_a_due_time_reached_exactly_now_rotates_the_group(): void
    {
        $this->freezeSecond();
        Cache::forever(self::DUE_KEY, now()->getTimestamp());
        $before = $this->groupRotationCounts();

        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: fn (): ?CarbonInterface => now()->addDay());

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::PROMOTIONS] - $before[CacheGroup::PROMOTIONS]);
    }

    public function test_no_next_change_clears_the_due_key_after_rotating(): void
    {
        Cache::forever(self::DUE_KEY, now()->subMinute()->getTimestamp());
        $before = $this->groupRotationCounts();

        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: fn (): ?CarbonInterface => null);

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::PROMOTIONS] - $before[CacheGroup::PROMOTIONS]);
        $this->assertFalse(Cache::has(self::DUE_KEY));
    }

    public function test_saving_a_deal_that_ends_before_the_stored_due_time_is_picked_up_by_the_next_run(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 9, 0, 0));
        FlashDeal::query()->withoutGlobalScopes()->update(['status' => 0]);
        $nextChangeAt = fn (): ?CarbonInterface => $this->app->make(FlashDealService::class)->getNextScheduleChangeAt();
        Cache::forever(self::DUE_KEY, Carbon::create(2026, 3, 20)->endOfDay()->getTimestamp());

        FlashDeal::create([
            'title' => 'Ends before the stored due time',
            'start_date' => '2026-03-10',
            'end_date' => '2026-03-10',
            'status' => 1,
            'deal_type' => DealType::FLASH,
        ]);

        $this->assertFalse(Cache::has(self::DUE_KEY), 'Rotating the group must drop the stored due time.');

        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: $nextChangeAt);

        $this->assertSame(Carbon::create(2026, 3, 10)->endOfDay()->getTimestamp(), Cache::get(self::DUE_KEY));

        $before = $this->groupRotationCounts();

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 23, 0, 0));
        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: $nextChangeAt);

        $this->assertSame($before[CacheGroup::PROMOTIONS], $this->groupRotationCounts()[CacheGroup::PROMOTIONS]);

        Carbon::setTestNow(Carbon::create(2026, 3, 11, 0, 0, 30));
        AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: $nextChangeAt);

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::PROMOTIONS] - $before[CacheGroup::PROMOTIONS]);
        $this->assertFalse(Cache::has(self::DUE_KEY));
    }

    public function test_an_unknown_group_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppCache::forgetGroupWhenDue(group: 'not-a-group', nextChangeAt: fn (): ?CarbonInterface => null);
    }
}
