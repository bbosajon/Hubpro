<?php

namespace Tests\Unit;

use App\Enums\CacheGroup;
use App\Models\Setting;
use App\Services\Cache\AppCache;
use App\Services\New\SettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingServiceSmsGatewayTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('addon_settings')->where('settings_type', SettingService::SMS_CONFIG_TYPE)->update(['is_active' => 0]);
        AppCache::forgetGroup(CacheGroup::SETTINGS);
    }

    protected function tearDown(): void
    {
        AppCache::forgetGroup(CacheGroup::SETTINGS);

        parent::tearDown();
    }

    public function test_no_sms_gateway_is_active_when_every_gateway_is_off(): void
    {
        $this->assertFalse(app(SettingService::class)->hasCachedActiveSmsGateway());
    }

    public function test_an_active_sms_gateway_is_reported_after_the_settings_change(): void
    {
        config(['get_payment_publish_status' => 1]);
        $settingService = app(SettingService::class);

        $this->assertFalse($settingService->hasCachedActiveSmsGateway());

        Setting::query()->create([
            'key_name' => 'twilio_bg_t05',
            'live_values' => ['status' => 1],
            'test_values' => ['status' => 1],
            'settings_type' => SettingService::SMS_CONFIG_TYPE,
            'mode' => 'live',
            'is_active' => 1,
        ]);

        $this->assertTrue($settingService->hasCachedActiveSmsGateway());
    }

    public function test_two_calls_run_one_query(): void
    {
        $settingService = app(SettingService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $settingService->hasCachedActiveSmsGateway();
        $settingService->hasCachedActiveSmsGateway();

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_a_non_default_gateway_does_not_count_while_the_gateways_addon_is_unpublished(): void
    {
        config(['get_payment_publish_status' => 0]);
        $this->createActiveGateway(keyName: 'custom_bg_fix');

        $this->assertFalse(app(SettingService::class)->hasCachedActiveSmsGateway());
    }

    public function test_a_default_gateway_counts_while_the_gateways_addon_is_unpublished(): void
    {
        config(['get_payment_publish_status' => 0]);
        $this->createActiveGateway(keyName: 'twilio');

        $this->assertTrue(app(SettingService::class)->hasCachedActiveSmsGateway());
    }

    public function test_publishing_the_addon_changes_the_cached_answer(): void
    {
        $settingService = app(SettingService::class);
        $this->createActiveGateway(keyName: 'custom_bg_fix');

        config(['get_payment_publish_status' => 0]);
        $this->assertFalse($settingService->hasCachedActiveSmsGateway());

        config(['get_payment_publish_status' => 1]);
        $this->assertTrue($settingService->hasCachedActiveSmsGateway());
    }

    private function createActiveGateway(string $keyName): void
    {
        Setting::query()->updateOrCreate(
            ['key_name' => $keyName, 'settings_type' => SettingService::SMS_CONFIG_TYPE],
            ['live_values' => ['status' => 1], 'test_values' => ['status' => 1], 'mode' => 'live', 'is_active' => 1],
        );
        AppCache::forgetGroup(CacheGroup::SETTINGS);
    }
}
