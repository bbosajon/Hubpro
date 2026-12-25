<?php

namespace Tests\Feature\Settings;

use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class SetupGuidePaymentStepTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const PANEL = 'admin';

    private const SETUP_GUIDE_SETTING = 'setup_guide_requirements_for_admin';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->pinBusinessSetting(type: self::SETUP_GUIDE_SETTING, value: [
            'digital_payment_setup' => 0,
            'offline_payment_setup' => 0,
        ]);
    }

    public function test_an_active_digital_gateway_ticks_the_step_even_when_the_stored_flag_is_off(): void
    {
        $this->setDigitalGatewaysActive(isActive: false);
        DB::table('addon_settings')->where('settings_type', 'payment_config')->where('key_name', 'stripe')->update(['is_active' => 1]);

        $this->assertTrue(checkSetupGuideCacheKey(key: 'digital_payment_setup', panel: self::PANEL));
    }

    public function test_no_active_digital_gateway_leaves_the_step_unticked(): void
    {
        $this->setDigitalGatewaysActive(isActive: false);

        $this->assertFalse(checkSetupGuideCacheKey(key: 'digital_payment_setup', panel: self::PANEL));
    }

    public function test_an_active_offline_method_ticks_the_step_even_when_the_stored_flag_is_off(): void
    {
        DB::table('offline_payment_methods')->update(['status' => 0]);
        DB::table('offline_payment_methods')->insert(['method_name' => 'Bank transfer', 'method_fields' => '[]', 'method_informations' => '[]', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertTrue(checkSetupGuideCacheKey(key: 'offline_payment_setup', panel: self::PANEL));
    }

    public function test_no_active_offline_method_leaves_the_step_unticked(): void
    {
        DB::table('offline_payment_methods')->update(['status' => 0]);

        $this->assertFalse(checkSetupGuideCacheKey(key: 'offline_payment_setup', panel: self::PANEL));
    }

    public function test_a_stored_completed_step_stays_ticked(): void
    {
        $this->setDigitalGatewaysActive(isActive: false);
        $this->pinBusinessSetting(type: self::SETUP_GUIDE_SETTING, value: ['digital_payment_setup' => true]);

        $this->assertTrue(checkSetupGuideCacheKey(key: 'digital_payment_setup', panel: self::PANEL));
    }

    private function setDigitalGatewaysActive(bool $isActive): void
    {
        DB::table('addon_settings')->where('settings_type', 'payment_config')->update(['is_active' => $isActive ? 1 : 0]);
        Cache::flush();
        RequestMemo::flush();
    }
}
