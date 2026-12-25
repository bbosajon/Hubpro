<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Models\BusinessSetting;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Services\New\BusinessSettingService as AuctionBusinessSettingService;
use RuntimeException;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class InvalidateAfterCommitTest extends TestCase
{
    use CountsGroupRotations, DatabaseTransactions;

    private const FIXTURE_PREFIX = 'ca_t04_fixture_';

    protected function tearDown(): void
    {
        BusinessSetting::where('type', 'like', self::FIXTURE_PREFIX.'%')->delete();

        parent::tearDown();
    }

    public function test_setting_update_defers_cache_clear_until_commit(): void
    {
        $service = app(BusinessSettingService::class);
        $type = self::FIXTURE_PREFIX.'deferred';

        $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'before']);
        $this->assertSame('before', $service->getValueByType(type: $type));

        $this->startCountingGroupRotations();

        DB::transaction(function () use ($service, $type): void {
            $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'after']);

            $this->assertSame(0, $this->groupRotationCounts()[CacheGroup::SETTINGS]);
        });

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::SETTINGS]);
        $this->assertSame('after', $service->getValueByType(type: $type));
    }

    public function test_rolled_back_transaction_leaves_cache_untouched(): void
    {
        $service = app(BusinessSettingService::class);
        $type = self::FIXTURE_PREFIX.'rollback';

        $this->startCountingGroupRotations();

        try {
            DB::transaction(function () use ($service, $type): void {
                $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'rolled-back']);

                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->groupRotationCounts()[CacheGroup::SETTINGS]);
        $this->assertDatabaseMissing('business_settings', ['type' => $type]);
    }

    public function test_dedupe_flag_resets_after_a_rollback_so_the_next_save_still_clears(): void
    {
        $service = app(BusinessSettingService::class);
        $type = self::FIXTURE_PREFIX.'rollback-dedupe';

        $this->startCountingGroupRotations();

        try {
            DB::transaction(function () use ($service, $type): void {
                $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'first']);

                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->groupRotationCounts()[CacheGroup::SETTINGS]);

        $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'second']);

        $this->assertSame(1, $this->groupRotationCounts()[CacheGroup::SETTINGS], 'A save after a rolled-back transaction must still rotate the settings group; the dedupe flag must not stay stuck true.');
        $this->assertSame('second', $service->getValueByType(type: $type));
    }

    public function test_auction_general_settings_save_clears_settings_group_exactly_once(): void
    {
        AppCache::remember(group: CacheGroup::SETTINGS, key: 'probes.version', build: fn (): string => 'warm');

        $versionKey = AppCache::PREFIX.'ver:'.CacheGroup::SETTINGS;

        $before = Cache::get($versionKey);
        $versionWrites = 0;

        Event::listen(KeyWritten::class, function (KeyWritten $event) use ($versionKey, &$versionWrites): void {
            if ($event->key === $versionKey) {
                $versionWrites++;
            }
        });

        app(AuctionBusinessSettingService::class)->updateGeneralConfig([
            'auction_feature_status' => 1,
            'auction_commission_percentage' => 5,
            'auction_vendor_wise_commission_status' => 0,
            'auction_entry_fee_amount_status' => 1,
            'auction_entry_fee_amount_value' => 10,
        ]);

        $this->assertSame(1, $versionWrites);
        $this->assertNotSame($before, Cache::get($versionKey));
    }
}
