<?php

namespace Tests\Feature\Vendor;

use App\Enums\AuthErrorCode;
use App\Enums\SessionKey;
use App\Enums\VendorStatus;
use App\Events\VendorRegistrationEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class VendorRegistrationGateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const API_REGISTER_URI = 'api/v6/seller/auth/register';

    private const CAPTCHA = 'AB12C';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Event::fake([VendorRegistrationEvent::class]);
        Storage::fake('public');
        config(['filesystems.storage_default' => 'public']);
        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        RateLimiter::clear('v6-auth-write');

        $this->pinBusinessSetting(type: 'recaptcha', value: ['status' => 0, 'site_key' => '', 'secret_key' => '']);
        $this->openRegistration(businessMode: 'multi', sellerRegistration: 1);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_api_registration_is_refused_when_vendor_registration_is_turned_off(): void
    {
        $this->openRegistration(businessMode: 'multi', sellerRegistration: 0);
        $payload = $this->payload();

        $this->postJson(self::API_REGISTER_URI, $payload, ['lang' => 'en'])
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'vendor_registration_disabled_403')
            ->assertJsonPath('errors.0.error_code', AuthErrorCode::REGISTRATION_DISABLED)
            ->assertJsonPath('content', null);

        $this->assertDatabaseMissing('sellers', ['email' => $payload['email']]);
        Event::assertNotDispatched(VendorRegistrationEvent::class);
    }

    public function test_api_registration_is_refused_in_single_vendor_mode(): void
    {
        $this->openRegistration(businessMode: 'single', sellerRegistration: 1);
        $payload = $this->payload();

        $this->postJson(self::API_REGISTER_URI, $payload, ['lang' => 'en'])
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'vendor_registration_disabled_403');

        $this->assertDatabaseMissing('sellers', ['email' => $payload['email']]);
    }

    public function test_api_registration_is_refused_before_validation_runs(): void
    {
        $this->openRegistration(businessMode: 'multi', sellerRegistration: 0);

        $this->postJson(self::API_REGISTER_URI, [], ['lang' => 'en'])
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'vendor_registration_disabled_403');
    }

    public function test_api_registration_when_open_creates_a_pending_vendor_even_if_approved_is_requested(): void
    {
        $payload = $this->payload() + ['status' => VendorStatus::APPROVED];

        $this->postJson(self::API_REGISTER_URI, $payload, ['lang' => 'en'])
            ->assertSuccessful()
            ->assertJsonPath('content.status', VendorStatus::PENDING);

        $this->assertDatabaseHas('sellers', ['email' => $payload['email'], 'status' => VendorStatus::PENDING]);
        Event::assertDispatched(VendorRegistrationEvent::class);
    }

    public function test_api_registration_route_keeps_its_rate_limiter(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($candidate) => $candidate->uri() === self::API_REGISTER_URI && in_array('POST', $candidate->methods(), true));

        $this->assertNotNull($route);
        $this->assertContains('throttle:v6-auth-write', $route->gatherMiddleware());
    }

    public function test_web_form_post_is_refused_when_vendor_registration_is_turned_off(): void
    {
        $this->openRegistration(businessMode: 'multi', sellerRegistration: 0);
        $payload = $this->payload(withCaptcha: true);

        $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::CAPTCHA])
            ->post(route('vendor.auth.registration.add'), $payload)
            ->assertRedirect('/');

        $this->assertContains('warning', collect(session(ToastMagic::SESSION_KEY, []))->pluck('type')->all());
        $this->assertDatabaseMissing('sellers', ['email' => $payload['email']]);
        Event::assertNotDispatched(VendorRegistrationEvent::class);
    }

    public function test_web_ajax_post_is_refused_in_single_vendor_mode(): void
    {
        $this->openRegistration(businessMode: 'single', sellerRegistration: 1);
        $payload = $this->payload(withCaptcha: true);

        $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::CAPTCHA])
            ->post(route('vendor.auth.registration.add'), $payload, ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertForbidden()
            ->assertJson(['error' => translate('Vendor registration is turned off')]);

        $this->assertDatabaseMissing('sellers', ['email' => $payload['email']]);
    }

    public function test_web_post_when_open_registers_a_pending_vendor(): void
    {
        $payload = $this->payload(withCaptcha: true) + ['status' => VendorStatus::APPROVED];

        $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::CAPTCHA])
            ->post(route('vendor.auth.registration.add'), $payload, ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJson(['status' => 1]);

        $this->assertDatabaseHas('sellers', ['email' => $payload['email'], 'status' => VendorStatus::PENDING]);
    }

    public function test_web_registration_page_redirects_home_when_vendor_registration_is_turned_off(): void
    {
        $this->openRegistration(businessMode: 'multi', sellerRegistration: 0);

        $this->withSession(['local' => 'en'])
            ->get(route('vendor.auth.registration.index'))
            ->assertRedirect('/');
    }

    private function openRegistration(string $businessMode, int $sellerRegistration): void
    {
        $this->pinBusinessSettings(settings: [
            BusinessSettingService::BUSINESS_MODE => $businessMode,
            BusinessSettingService::SELLER_REGISTRATION => $sellerRegistration,
        ]);
        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    private function payload(bool $withCaptcha = false): array
    {
        $suffix = Str::lower(Str::random(8));

        return [
            'f_name' => 'Gate',
            'l_name' => 'Vendor',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => 'gate-vendor-'.$suffix.'@example.test',
            'password' => 'Secret#123',
            'confirm_password' => 'Secret#123',
            'shop_name' => 'Gate store '.$suffix,
            'shop_address' => 'Street 1',
            'image' => UploadedFile::fake()->image('avatar.png'),
            'logo' => UploadedFile::fake()->image('logo.png'),
            'banner' => UploadedFile::fake()->image('banner.png'),
        ] + ($withCaptcha ? ['default_captcha_value' => self::CAPTCHA] : []);
    }
}
