<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Enums\GlobalConstant;
use App\Models\AnalyticScript;
use App\Models\Currency;
use App\Models\LoginSetup;
use App\Models\Setting;
use App\Models\SocialMedia;
use App\Services\Cache\AppCache;
use App\Services\New\AnalyticScriptService;
use App\Services\New\CurrencyService;
use App\Services\New\LoginSetupService;
use App\Services\New\SettingService;
use App\Services\New\SocialMediaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StorefrontSettingsSourcesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetGroup(CacheGroup::SETTINGS);
    }

    public function test_active_currencies_are_cached_warm_and_reflect_a_save(): void
    {
        $service = app(CurrencyService::class);

        $active = Currency::create(['name' => $this->uniqueLabel('currency-active'), 'symbol' => '$', 'code' => $this->uniqueCode(), 'exchange_rate' => 1, 'status' => CurrencyService::STATUS_ACTIVE]);
        $inactive = Currency::create(['name' => $this->uniqueLabel('currency-inactive'), 'symbol' => '$', 'code' => $this->uniqueCode(), 'exchange_rate' => 1, 'status' => 0]);

        $codes = $service->getCachedActiveList()->pluck('code');
        $this->assertTrue($codes->contains($active->code));
        $this->assertFalse($codes->contains($inactive->code));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service->getCachedActiveList();

        $this->assertCount(0, DB::getQueryLog());

        $active->update(['status' => 0]);

        $this->assertFalse($service->getCachedActiveList()->pluck('code')->contains($active->code));
    }

    public function test_active_currencies_reflect_updatestatus_through_the_service(): void
    {
        $service = app(CurrencyService::class);

        $currency = Currency::create(['name' => $this->uniqueLabel('currency-status'), 'symbol' => '$', 'code' => $this->uniqueCode(), 'exchange_rate' => 1, 'status' => CurrencyService::STATUS_ACTIVE]);

        $this->assertTrue($service->getCachedActiveList()->pluck('code')->contains($currency->code));

        $service->updateStatus($currency->id, false);

        $this->assertFalse($service->getCachedActiveList()->pluck('code')->contains($currency->code), 'updateStatus() is a query-builder write that bypasses Eloquent events, so the service must forget its own cache.');
    }

    public function test_active_social_media_is_cached_warm_and_reflects_a_save(): void
    {
        $service = app(SocialMediaService::class);

        $active = SocialMedia::create(['name' => $this->uniqueLabel('social-active'), 'link' => 'https://example.test', 'active_status' => SocialMediaService::STATUS_ACTIVE, 'status' => 1]);
        $inactive = SocialMedia::create(['name' => $this->uniqueLabel('social-inactive'), 'link' => 'https://example.test', 'active_status' => 0, 'status' => 1]);

        $names = $service->getCachedActiveList()->pluck('name');
        $this->assertTrue($names->contains($active->name));
        $this->assertFalse($names->contains($inactive->name));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service->getCachedActiveList();

        $this->assertCount(0, DB::getQueryLog());

        $active->update(['active_status' => 0]);

        $this->assertFalse($service->getCachedActiveList()->pluck('name')->contains($active->name));
    }

    public function test_active_social_media_reflects_updatewhere_through_the_service(): void
    {
        $service = app(SocialMediaService::class);

        $entry = SocialMedia::create(['name' => $this->uniqueLabel('social-updatewhere'), 'link' => 'https://example.test', 'active_status' => SocialMediaService::STATUS_ACTIVE, 'status' => 1]);

        $this->assertTrue($service->getCachedActiveList()->pluck('name')->contains($entry->name));

        $service->updateWhere(['id' => $entry->id], ['active_status' => 0]);

        $this->assertFalse($service->getCachedActiveList()->pluck('name')->contains($entry->name), 'updateWhere() is a query-builder write that bypasses Eloquent events, so the service must forget its own cache.');
    }

    public function test_active_analytic_scripts_are_cached_warm_and_reflect_a_save(): void
    {
        $service = app(AnalyticScriptService::class);

        $active = AnalyticScript::create(['name' => $this->uniqueLabel('analytic-active'), 'type' => 'google', 'script_id' => 'GA-ACTIVE', 'script' => '<script></script>', 'is_active' => AnalyticScriptService::STATUS_ACTIVE]);
        $inactive = AnalyticScript::create(['name' => $this->uniqueLabel('analytic-inactive'), 'type' => 'google', 'script_id' => 'GA-INACTIVE', 'script' => '<script></script>', 'is_active' => 0]);

        $names = $service->getCachedActiveList()->pluck('name');
        $this->assertTrue($names->contains($active->name));
        $this->assertFalse($names->contains($inactive->name));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service->getCachedActiveList();

        $this->assertCount(0, DB::getQueryLog());

        $active->update(['is_active' => 0]);

        $this->assertFalse($service->getCachedActiveList()->pluck('name')->contains($active->name));
    }

    public function test_active_analytic_scripts_reflect_updateorinsert_through_the_service(): void
    {
        $service = app(AnalyticScriptService::class);

        $scriptId = 'GA-'.$this->uniqueCode();

        $service->updateOrInsert(
            ['script_id' => $scriptId],
            ['name' => $this->uniqueLabel('analytic-updateorinsert'), 'type' => 'google', 'script' => '<script></script>', 'is_active' => AnalyticScriptService::STATUS_ACTIVE],
        );

        $this->assertTrue($service->getCachedActiveList()->pluck('script_id')->contains($scriptId));

        $service->updateOrInsert(['script_id' => $scriptId], ['is_active' => 0]);

        $this->assertFalse($service->getCachedActiveList()->pluck('script_id')->contains($scriptId), 'updateOrInsert() is a query-builder write that bypasses Eloquent events, so the service must forget its own cache.');
    }

    public function test_active_payment_gateways_are_cached_warm_and_reflect_a_save(): void
    {
        config(['get_payment_publish_status' => 0]);

        $service = app(SettingService::class);
        $keyName = GlobalConstant::DEFAULT_PAYMENT_GATEWAYS[0];

        $gateway = Setting::updateOrCreate(
            ['key_name' => $keyName, 'settings_type' => SettingService::PAYMENT_CONFIG_TYPE],
            ['live_values' => ['status' => 1], 'test_values' => ['status' => 1], 'mode' => 'live', 'is_active' => 1],
        );

        $this->assertTrue($service->getCachedActivePaymentGateways()->pluck('key_name')->contains($keyName));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service->getCachedActivePaymentGateways();

        $this->assertCount(0, DB::getQueryLog());

        $gateway->update(['is_active' => 0]);

        $this->assertFalse($service->getCachedActivePaymentGateways()->pluck('key_name')->contains($keyName));
    }

    public function test_active_payment_gateways_reflect_updateorinsert_and_updatewhere_through_the_service(): void
    {
        config(['get_payment_publish_status' => 0]);

        $service = app(SettingService::class);
        $keyName = GlobalConstant::DEFAULT_PAYMENT_GATEWAYS[1];

        $service->updateOrInsert(
            ['key_name' => $keyName, 'settings_type' => SettingService::PAYMENT_CONFIG_TYPE],
            ['live_values' => ['status' => 1], 'test_values' => ['status' => 1], 'mode' => 'live', 'is_active' => 1],
        );

        $this->assertTrue($service->getCachedActivePaymentGateways()->pluck('key_name')->contains($keyName), 'PaymentMethodController::class saves a gateway through updateOrInsert() — the enabled gateway must be visible at checkout.');

        $service->updateWhere(['key_name' => $keyName, 'settings_type' => SettingService::PAYMENT_CONFIG_TYPE], ['is_active' => 0]);

        $this->assertFalse($service->getCachedActivePaymentGateways()->pluck('key_name')->contains($keyName), 'PaymentMethodController::class toggles status through updateWhere() — a disabled gateway must stop being offered at checkout, not stay cached for up to 24h.');
    }

    public function test_login_setup_configuration_is_read_once_for_the_three_consumers(): void
    {
        LoginSetup::query()->updateOrInsert(['key' => 'login_options'], ['value' => json_encode(['manual_login' => 1, 'otp_login' => 0, 'social_login' => 1])]);
        LoginSetup::query()->updateOrInsert(['key' => 'social_media_for_login'], ['value' => json_encode(['facebook' => 1])]);
        AppCache::forgetGroup(CacheGroup::SETTINGS);

        $service = app(LoginSetupService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $loginOptions = $service->getLoginOptions();
        $socialOptions = $service->getSocialLoginOptions();
        $hasEnabledSocialLogin = $service->hasEnabledSocialLogin();

        $loginSetupQueries = array_values(array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_contains($query['query'], 'login_setups'),
        ));

        $expectedFacebookOption = $service->getSocialMediumAvailability()['facebook'] ? 1 : 0;

        $this->assertCount(1, $loginSetupQueries);
        $this->assertSame(1, $loginOptions['manual_login']);
        $this->assertSame($expectedFacebookOption, $socialOptions['facebook']);
        $this->assertSame(in_array(1, $socialOptions, true), $hasEnabledSocialLogin);
    }

    public function test_login_setup_configuration_reflects_a_save(): void
    {
        $service = app(LoginSetupService::class);

        $service->updateOrInsert(['key' => 'login_options'], ['value' => json_encode(['manual_login' => 1, 'otp_login' => 0, 'social_login' => 0])]);

        $this->assertSame(0, $service->getLoginOptions()['social_login']);

        $service->updateOrInsert(['key' => 'login_options'], ['value' => json_encode(['manual_login' => 1, 'otp_login' => 0, 'social_login' => 1])]);

        $this->assertSame(1, $service->getLoginOptions()['social_login']);
    }

    private function uniqueLabel(string $prefix): string
    {
        return $prefix.'-'.str_replace('.', '', uniqid('', true));
    }

    private function uniqueCode(): string
    {
        return strtoupper(substr(md5(uniqid('', true)), 0, 8));
    }
}
