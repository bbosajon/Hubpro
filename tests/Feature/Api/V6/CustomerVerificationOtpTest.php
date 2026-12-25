<?php

namespace Tests\Feature\Api\V6;

use App\Events\EmailVerificationEvent;
use App\Events\OtpSmsEvent;
use App\Models\LoginSetup;
use App\Models\PhoneOrEmailVerification;
use App\Models\Setting;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\LoginSetupService;
use App\Services\New\SettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class CustomerVerificationOtpTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const EMAIL = 'verification-otp-customer@example.test';

    private const PHONE = '+8801900000091';

    private const PASSWORD = 'secret-pass-1';

    private const RESEND_SECONDS = 60;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        config(['app.mode' => 'live']);

        $this->pinBusinessSettings(settings: [
            'otp_resend_time' => self::RESEND_SECONDS,
            'mail_config' => ['status' => 1],
            'mail_config_sendgrid' => ['status' => 0],
            'firebase_otp_verification' => ['status' => 0],
        ]);
        $this->smsGateway(active: true);
        $this->forgetSettingCaches();

        Event::fake([EmailVerificationEvent::class, OtpSmsEvent::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_registration_sends_the_email_code_when_email_verification_is_required(): void
    {
        $this->requireVerification(channel: LoginSetupService::CHANNEL_EMAIL);

        $this->register()
            ->assertStatus(201)
            ->assertJsonPath('identical_code', 'registration_verification_required_201')
            ->assertJsonPath('content.verification_required', LoginSetupService::CHANNEL_EMAIL)
            ->assertJsonPath('content.otp_sent', true)
            ->assertJsonPath('content.resend_after', self::RESEND_SECONDS);

        Event::assertDispatchedTimes(EmailVerificationEvent::class, 1);
        Event::assertDispatched(EmailVerificationEvent::class, fn (EmailVerificationEvent $event): bool => $event->email === self::EMAIL
            && $event->data['verificationCode'] === $this->storedCode(identity: self::EMAIL));
        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_registration_sends_the_sms_code_when_phone_verification_is_required(): void
    {
        $this->requireVerification(channel: LoginSetupService::CHANNEL_PHONE);

        $this->register()
            ->assertStatus(201)
            ->assertJsonPath('content.verification_required', LoginSetupService::CHANNEL_PHONE)
            ->assertJsonPath('content.otp_sent', true);

        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === self::PHONE
            && $event->otp === $this->storedCode(identity: self::PHONE));
        Event::assertNotDispatched(EmailVerificationEvent::class);
    }

    public function test_registration_reports_the_code_unsent_when_mail_is_not_configured(): void
    {
        $this->pinBusinessSetting(type: 'mail_config', value: ['status' => 0]);
        $this->forgetSettingCaches();
        $this->requireVerification(channel: LoginSetupService::CHANNEL_EMAIL);

        $this->register()
            ->assertStatus(201)
            ->assertJsonPath('content.otp_sent', false)
            ->assertJsonPath('content.resend_after', 0);

        Event::assertNotDispatched(EmailVerificationEvent::class);
        $this->assertNull($this->storedCode(identity: self::EMAIL));
    }

    public function test_registration_leaves_the_sms_to_the_app_when_firebase_otp_is_on(): void
    {
        $this->pinBusinessSetting(type: 'firebase_otp_verification', value: ['status' => 1]);
        $this->forgetSettingCaches();
        $this->requireVerification(channel: LoginSetupService::CHANNEL_PHONE);

        $this->register()
            ->assertStatus(201)
            ->assertJsonPath('content.otp_sent', false);

        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_registration_without_required_verification_sends_nothing(): void
    {
        $this->requireVerification(channel: null);
        $this->useFreshPassportKeys();

        $this->register()
            ->assertStatus(201)
            ->assertJsonPath('identical_code', 'registration_success_201')
            ->assertJsonMissingPath('content.otp_sent');

        Event::assertNotDispatched(EmailVerificationEvent::class);
        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_an_otp_send_right_after_registration_reports_the_code_already_sent(): void
    {
        $this->requireVerification(channel: LoginSetupService::CHANNEL_EMAIL);
        $this->register()->assertStatus(201);
        $code = $this->storedCode(identity: self::EMAIL);

        $response = $this->postJson('/api/v6/auth/otp/send', ['identity' => self::EMAIL]);

        $response->assertOk()
            ->assertJsonPath('identical_code', 'otp_sent_200')
            ->assertJsonPath('content.channel', LoginSetupService::CHANNEL_EMAIL);
        $this->assertGreaterThan(0, $response->json('content.resend_after'));
        $this->assertSame($code, $this->storedCode(identity: self::EMAIL));
        Event::assertDispatchedTimes(EmailVerificationEvent::class, 1);
    }

    public function test_an_otp_login_send_inside_the_resend_window_is_still_refused(): void
    {
        $this->requireVerification(channel: null);
        $this->customer();
        PhoneOrEmailVerification::query()->create(['phone_or_email' => self::PHONE, 'token' => '123456', 'created_at' => now()]);

        $this->postJson('/api/v6/auth/otp/send', ['identity' => self::PHONE, 'purpose' => 'login'])
            ->assertStatus(429);

        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_an_unverified_login_sends_the_email_code(): void
    {
        $this->requireVerification(channel: LoginSetupService::CHANNEL_EMAIL);
        $this->customer();

        $this->postJson('/api/v6/auth/login', ['email_or_phone' => self::EMAIL, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('identical_code', 'verification_required_200')
            ->assertJsonPath('content.otp_sent', true);

        Event::assertDispatched(EmailVerificationEvent::class, fn (EmailVerificationEvent $event): bool => $event->email === self::EMAIL
            && $event->data['verificationCode'] === $this->storedCode(identity: self::EMAIL));
    }

    private function register(): TestResponse
    {
        return $this->postJson('/api/v6/auth/register', [
            'f_name' => 'Verify',
            'l_name' => 'Customer',
            'email' => self::EMAIL,
            'phone' => self::PHONE,
            'password' => self::PASSWORD,
        ]);
    }

    private function customer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Verify Customer',
            'f_name' => 'Verify',
            'l_name' => 'Customer',
            'email' => self::EMAIL,
            'phone' => self::PHONE,
            'password' => Hash::make(self::PASSWORD),
            'is_active' => 1,
            'is_email_verified' => 0,
            'is_phone_verified' => 0,
        ]);
    }

    private function storedCode(string $identity): ?string
    {
        $token = PhoneOrEmailVerification::query()->where('phone_or_email', $identity)->value('token');

        return $token === null ? null : (string) $token;
    }

    private function requireVerification(?string $channel): void
    {
        $service = Mockery::mock(LoginSetupService::class, [new LoginSetup])->makePartial();
        $service->shouldReceive('isLoginOptionEnabled')->andReturn(true);
        $service->shouldReceive('requiredVerificationChannel')->andReturn($channel);
        $service->shouldReceive('isVerificationRequired')->andReturnUsing(
            fn (string $requested): bool => $requested === $channel,
        );

        $this->app->instance(LoginSetupService::class, $service);
    }

    private function smsGateway(bool $active): void
    {
        $service = Mockery::mock(SettingService::class, [new Setting])->makePartial();
        $service->shouldReceive('hasCachedActiveSmsGateway')->andReturn($active);

        $this->app->instance(SettingService::class, $service);
    }

    private function useFreshPassportKeys(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);

        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);
    }

    private function forgetSettingCaches(): void
    {
        AppCache::forgetAll();
        $this->app['cache']->flush();
    }
}
