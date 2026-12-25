<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Models\BusinessSetting;
use App\Models\Currency;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Services\New\CurrencyService;
use App\Services\New\LoginSetupService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsReadPathTest extends TestCase
{
    use DatabaseTransactions;

    private const FIXTURE_PREFIX = 'ca_t09_fixture_';

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetGroup(CacheGroup::SETTINGS);
    }

    protected function tearDown(): void
    {
        BusinessSetting::where('type', 'like', self::FIXTURE_PREFIX.'%')->delete();
        AppCache::forgetGroup(CacheGroup::SETTINGS);

        parent::tearDown();
    }

    public function test_a_warm_read_of_ten_settings_runs_no_queries(): void
    {
        $service = app(BusinessSettingService::class);
        $types = [];

        for ($i = 1; $i <= 10; $i++) {
            $type = self::FIXTURE_PREFIX.$i;
            $types[] = $type;
            $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'value-'.$i]);
        }

        $service->getValueByType(type: $types[0]);

        DB::enableQueryLog();

        foreach ($types as $type) {
            $service->getValueByType(type: $type);
        }

        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();
    }

    public function test_an_update_is_visible_on_the_next_read_after_commit(): void
    {
        $service = app(BusinessSettingService::class);
        $type = self::FIXTURE_PREFIX.'raw_value';

        $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'before']);

        $this->assertSame('before', $service->getValueByType(type: $type));

        DB::transaction(function () use ($service, $type): void {
            $service->updateOrInsert(params: ['type' => $type], data: ['value' => 'after']);
        });

        $this->assertSame('after', $service->getValueByType(type: $type));
    }

    public function test_values_by_types_reads_the_same_cached_table(): void
    {
        $service = app(BusinessSettingService::class);
        $firstType = self::FIXTURE_PREFIX.'multi_1';
        $secondType = self::FIXTURE_PREFIX.'multi_2';

        $service->updateOrInsert(params: ['type' => $firstType], data: ['value' => 'one']);
        $service->updateOrInsert(params: ['type' => $secondType], data: ['value' => 'two']);

        $values = $service->getValuesByTypes(types: [$firstType, $secondType]);

        $this->assertSame('one', $values[$firstType]);
        $this->assertSame('two', $values[$secondType]);
    }

    public function test_the_in_house_shop_is_served_warm_and_rebuilt_after_a_shop_save(): void
    {
        $shop = getInHouseShopConfig();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertSame((string) $shop->id, getInHouseShopConfig(key: 'id'));
        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        Shop::query()->findOrFail($shop->id)->update(['contact' => self::FIXTURE_PREFIX.'contact']);

        $this->assertSame(self::FIXTURE_PREFIX.'contact', getInHouseShopConfig(key: 'contact'));
    }

    public function test_a_currency_lookup_is_served_warm_and_rebuilt_after_a_currency_save(): void
    {
        $service = app(CurrencyService::class);
        $currency = Currency::query()->create(['name' => self::FIXTURE_PREFIX.'currency', 'symbol' => '¤', 'code' => 'CAT09', 'exchange_rate' => 1, 'status' => 1]);

        $this->assertSame($currency->id, $service->findCachedBy(params: ['code' => 'CAT09'])->id);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertSame($currency->id, $service->findCachedBy(params: ['code' => 'CAT09'])->id);
        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        $currency->update(['exchange_rate' => 2.5]);

        $this->assertSame(2.5, $service->findCachedBy(params: ['code' => 'CAT09'])->exchange_rate);
    }

    public function test_the_login_config_helper_reads_the_login_setup_service_configuration(): void
    {
        app(LoginSetupService::class)->updateOrInsert(params: ['key' => 'phone_verification'], data: ['value' => '1']);

        $this->assertSame('1', getLoginConfig(key: 'phone_verification'));

        DB::flushQueryLog();
        DB::enableQueryLog();

        getLoginConfig(key: 'phone_verification');
        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        app(LoginSetupService::class)->updateOrInsert(params: ['key' => 'phone_verification'], data: ['value' => '0']);

        $this->assertSame('0', getLoginConfig(key: 'phone_verification'));
    }
}
