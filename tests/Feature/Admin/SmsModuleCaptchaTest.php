<?php

namespace Tests\Feature\Admin;

use App\Enums\SessionKey;
use App\Enums\UserRole;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SmsModuleCaptchaTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SEND_SMS_URI = '/admin/settings/third-party/send-test-sms';

    private const SITEVERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    private const SMS_SESSION_KEY = 'adminSMSRecaptchaSessionKey';

    private const PHONE = '+8801900000456';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        config(['app.mode' => 'dev']);
    }

    public function test_an_image_captcha_never_issued_refuses_an_empty_answer(): void
    {
        $this->configureChallenges(recaptchaStatus: 0, firebaseStatus: 0);
        Http::fake();

        $this->sendSms(data: ['default_captcha_value' => ''])
            ->assertRedirect();

        $this->assertToast(type: 'error', message: translate('ReCAPTCHA failed'));
        Http::assertNothingSent();
    }

    public function test_a_wrong_image_captcha_is_refused_and_keeps_the_issued_phrase(): void
    {
        $this->configureChallenges(recaptchaStatus: 0, firebaseStatus: 0);
        Http::fake();

        $this->sendSms(data: ['default_captcha_value' => 'wxyz'], session: [self::SMS_SESSION_KEY => 'abcd'])
            ->assertRedirect()
            ->assertSessionHas(self::SMS_SESSION_KEY, 'abcd');

        $this->assertToast(type: 'error', message: translate('ReCAPTCHA failed'));
    }

    public function test_a_recaptcha_token_google_cannot_verify_offers_the_image_captcha(): void
    {
        $this->configureChallenges(recaptchaStatus: 1, firebaseStatus: 0);
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false])]);

        $this->sendSms(data: ['g-recaptcha-response' => 'recaptcha-test-token'])
            ->assertRedirect()
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);

        $this->assertToast(type: 'error', message: translate('ReCAPTCHA is not available right now. Please type the captcha shown'));
    }

    public function test_a_low_recaptcha_score_keeps_its_own_message(): void
    {
        $this->configureChallenges(recaptchaStatus: 1, firebaseStatus: 0);
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.1, 'action' => 'login'])]);

        $this->sendSms(data: ['g-recaptcha-response' => 'recaptcha-test-token'])
            ->assertRedirect();

        $this->assertToast(type: 'error', message: translate('ReCAPTCHA score too low. Please try again'));
    }

    public function test_a_firebase_challenge_without_a_token_is_refused(): void
    {
        $this->configureChallenges(recaptchaStatus: 0, firebaseStatus: 1);
        Http::fake();

        $this->sendSms(data: [])
            ->assertRedirect();

        $this->assertToast(type: 'error', message: translate('ReCAPTCHA failed'));
        Http::assertNothingSent();
    }

    public function test_a_firebase_challenge_with_a_token_sends_the_sms(): void
    {
        $this->configureChallenges(recaptchaStatus: 0, firebaseStatus: 1);
        Http::fake(['*' => Http::response(['sessionInfo' => 'firebase-session'])]);

        $this->sendSms(data: ['g-recaptcha-response' => 'firebase-test-token'])
            ->assertRedirect();

        $this->assertToast(type: 'success', message: translate('SMS sent successfully'));
    }

    private function configureChallenges(int $recaptchaStatus, int $firebaseStatus): void
    {
        $businessSettingService = app(BusinessSettingService::class);
        $businessSettingService->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => $recaptchaStatus, 'site_key' => 'recaptcha-test-site', 'secret_key' => 'recaptcha-test-secret'])],
        );
        $businessSettingService->updateOrInsert(
            params: ['type' => 'firebase_otp_verification'],
            data: ['value' => json_encode(['status' => $firebaseStatus, 'web_api_key' => ''])],
        );
        $businessSettingService->updateOrInsert(
            params: ['type' => 'fcm_credentials'],
            data: ['value' => json_encode(['apiKey' => 'firebase-test-key'])],
        );

        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    private function sendSms(array $data, array $session = []): TestResponse
    {
        return $this->actingAs($this->superAdmin(), 'admin')
            ->withSession($session)
            ->post(self::SEND_SMS_URI, ['phone' => self::PHONE, ...$data]);
    }

    private function assertToast(string $type, string $message): void
    {
        $toasts = collect(session(ToastMagic::SESSION_KEY, []));

        $this->assertSame([[$type, $message]], $toasts->map(fn (array $toast): array => [$toast['type'], $toast['message']])->all());
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(
            Admin::query()->where('admin_role_id', UserRole::SUPER_ADMIN_ROLE_ID)->orderBy('id')->first(),
            'super admin',
        );
    }
}
