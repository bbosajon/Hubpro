<?php

namespace Tests\Feature\Security;

use App\Enums\SessionKey;
use App\Http\Controllers\SharedController;
use App\Http\Middleware\ShippedAppKeyGuardMiddleware;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\RecaptchaService;
use App\Services\New\VendorService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CaptchaSessionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SITEVERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    private const SECRET_KEY = 'captcha-session-test-secret';

    private const STORE_URI = '/g-recaptcha-session-store';

    private const CODE_URI = '/get-session-recaptcha-code';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_an_unknown_session_key_is_refused_and_nothing_is_written(): void
    {
        $this->getJson(self::STORE_URI.'?sessionKey=current_user')
            ->assertStatus(422);

        $this->assertNull(session('current_user'));
        $this->assertNull(session('auth_admin'));
    }

    public function test_an_identity_shaped_session_key_is_refused(): void
    {
        $this->getJson(self::STORE_URI.'?sessionKey=login_admin_59ba36addc2b2f9401580f014c7f58ea4e30989d')
            ->assertStatus(422);

        $this->getJson(self::STORE_URI)->assertStatus(422);
        $this->getJson(self::STORE_URI.'?sessionKey[]=vendorRecaptchaSessionKey')->assertStatus(422);
    }

    public function test_every_allowlisted_session_key_still_issues_an_image(): void
    {
        foreach (RecaptchaService::CAPTCHA_SESSION_KEYS as $sessionKey) {
            $this->get(self::STORE_URI.'?sessionKey='.$sessionKey)
                ->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg')
                ->assertSessionHas($sessionKey);
        }
    }

    public function test_the_phrase_lookup_refuses_an_unknown_key(): void
    {
        $this->withSession(['current_user' => 'secret'])
            ->postJson(self::CODE_URI, ['sessionKey' => 'current_user'])
            ->assertStatus(422)
            ->assertJsonMissing(['code' => 'secret']);
    }

    public function test_the_phrase_lookup_answers_in_the_testing_environment(): void
    {
        $this->withSession([SessionKey::VENDOR_RECAPTCHA_KEY => 'abcd'])
            ->postJson(self::CODE_URI, ['sessionKey' => SessionKey::VENDOR_RECAPTCHA_KEY])
            ->assertOk()
            ->assertExactJson(['code' => 'abcd']);
    }

    public function test_the_phrase_lookup_stays_silent_outside_local_and_testing(): void
    {
        $this->app['env'] = 'staging';
        $this->withoutMiddleware(ShippedAppKeyGuardMiddleware::class);
        config(['app.mode' => 'dev']);

        $this->withSession([SessionKey::VENDOR_RECAPTCHA_KEY => 'abcd', '_token' => 'csrf-probe'])
            ->withHeader('X-CSRF-TOKEN', 'csrf-probe')
            ->postJson(self::CODE_URI, ['sessionKey' => SessionKey::VENDOR_RECAPTCHA_KEY])
            ->assertOk()
            ->assertExactJson(['code' => '']);
    }

    public function test_an_empty_captcha_with_no_session_phrase_is_refused(): void
    {
        $service = app(RecaptchaService::class);

        foreach (['', null, '0'] as $typed) {
            $verification = $service->verifyChallenge(
                recaptchaSettings: ['status' => 0],
                isFirebaseTokenAccepted: false,
                token: null,
                typedCaptcha: $typed,
                expectedCaptcha: null,
            );

            $this->assertFalse($verification['verified']);
        }
    }

    public function test_a_client_supplied_typed_captcha_does_not_switch_off_the_recaptcha_challenge(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false])]);

        $verification = app(RecaptchaService::class)->verifyChallenge(
            recaptchaSettings: ['status' => 1, 'secret_key' => self::SECRET_KEY],
            isFirebaseTokenAccepted: false,
            token: null,
            typedCaptcha: 'abcd',
            expectedCaptcha: 'abcd',
        );

        $this->assertFalse($verification['verified']);
        $this->assertSame(RecaptchaService::CHALLENGE_RECAPTCHA, $verification['challenge']);
    }

    public function test_a_typed_captcha_without_a_token_is_refused_on_that_submit(): void
    {
        $this->enableRecaptcha();
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false])]);

        $this->withSession([RecaptchaService::CUSTOMER_AUTH_SESSION_KEY => 'abcd'])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/customer/auth/login', ['default_captcha_value' => 'abcd'])
            ->assertExactJson(['error' => translate('ReCAPTCHA is not available right now. Please type the captcha shown'), 'default_captcha_required' => true])
            ->assertSessionHas(RecaptchaService::CUSTOMER_AUTH_SESSION_KEY, 'abcd');
    }

    public function test_an_empty_token_offers_the_image_fallback_without_calling_google(): void
    {
        $this->enableRecaptcha();
        Http::fake();

        $this->withSession([RecaptchaService::CUSTOMER_AUTH_SESSION_KEY => 'abcd'])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/customer/auth/login', ['g-recaptcha-response' => ''])
            ->assertExactJson(['error' => translate('ReCAPTCHA is not available right now. Please type the captcha shown'), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);

        Http::assertNothingSent();
    }

    public function test_a_google_outage_moves_the_session_to_the_image_captcha_for_the_rest_of_the_session(): void
    {
        $this->enableRecaptcha();
        Http::fake([self::SITEVERIFY_URL => Http::failedConnection('cURL error 28: Operation timed out')]);

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/customer/auth/login', ['g-recaptcha-response' => 'token'])
            ->assertExactJson(['error' => translate('ReCAPTCHA is not available right now. Please type the captcha shown'), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);

        $this->withSession([RecaptchaService::CUSTOMER_AUTH_SESSION_KEY => 'abcd', SessionKey::DEFAULT_CAPTCHA_REQUIRED => true])
            ->post('/customer/auth/login', ['default_captcha_value' => 'abcd'])
            ->assertSessionMissing(RecaptchaService::CUSTOMER_AUTH_SESSION_KEY)
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);
    }

    public function test_a_firebase_flow_token_is_not_sent_to_google_and_passes_to_firebase(): void
    {
        Http::fake();

        $verification = app(RecaptchaService::class)->verifyChallenge(
            recaptchaSettings: ['status' => 1, 'secret_key' => self::SECRET_KEY],
            isFirebaseTokenAccepted: true,
            token: 'firebase-token',
            typedCaptcha: null,
            expectedCaptcha: null,
        );

        $this->assertTrue($verification['verified']);
        $this->assertSame(RecaptchaService::CHALLENGE_FIREBASE, $verification['challenge']);
        Http::assertNothingSent();
    }

    public function test_an_empty_firebase_flow_token_is_refused_and_never_falls_through_to_the_image_captcha(): void
    {
        Http::fake();

        foreach ([null, ''] as $token) {
            $verification = app(RecaptchaService::class)->verifyChallenge(
                recaptchaSettings: ['status' => 0],
                isFirebaseTokenAccepted: true,
                token: $token,
                typedCaptcha: 'abcd',
                expectedCaptcha: 'abcd',
            );

            $this->assertFalse($verification['verified']);
            $this->assertSame(RecaptchaService::REASON_TOKEN_MISSING, $verification['reason']);
            $this->assertSame(RecaptchaService::CHALLENGE_FIREBASE, $verification['challenge']);
        }

        Http::assertNothingSent();
    }

    public function test_the_contact_form_accepts_the_issued_phrase_and_refuses_a_wrong_one(): void
    {
        $this->enableRecaptcha(status: 0);
        $this->get('/contact/captcha/1')->assertOk();
        $phrase = session(RecaptchaService::CONTACT_SESSION_KEY);
        $this->assertNotEmpty($phrase);

        $this->post('/contact', $this->contactForm(extra: ['default_captcha_value' => 'not-'.$phrase]))
            ->assertRedirect();
        $this->assertSame($phrase, session(RecaptchaService::CONTACT_SESSION_KEY));
        $this->assertDatabaseMissing('contacts', ['subject' => 'captcha-session-subject']);

        $this->post('/contact', $this->contactForm(extra: ['default_captcha_value' => $phrase]))
            ->assertRedirect();
        $this->assertDatabaseHas('contacts', ['subject' => 'captcha-session-subject']);
    }

    public function test_a_failed_activation_response_does_not_change_the_addons_config(): void
    {
        $configPath = base_path('config/system-addons.php');
        $before = file_exists($configPath) ? file_get_contents($configPath) : null;

        $controller = new class(app(VendorService::class), app(CustomerService::class)) extends SharedController
        {
            public function getRequestConfig(?string $username = null, ?string $purchaseKey = null, ?string $softwareId = null, ?string $softwareType = null, ?string $name = null, ?string $identifier = null): array
            {
                return ['active' => 0, 'errors' => ['Invalid purchase key']];
            }
        };

        $request = Request::create('/activation-check', 'POST', ['username' => 'x', 'purchase_key' => 'y', 'email' => 'a@b.test']);
        $request->setLaravelSession(app('session.store'));
        $controller->activationCheck($request);

        $after = file_exists($configPath) ? file_get_contents($configPath) : null;
        $this->assertSame($before, $after);
    }

    public function test_an_unknown_language_code_is_refused_and_the_throttle_counter_survives(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.'.random_int(1, 254)];
        $limit = 30;

        for ($call = 1; $call < $limit; $call++) {
            $this->withServerVariables($server)->get(self::STORE_URI.'?sessionKey='.SessionKey::VENDOR_RECAPTCHA_KEY)->assertOk();
        }

        $this->withServerVariables($server)
            ->postJson('/change-language', ['language_code' => 'zz-not-a-language'])
            ->assertStatus(422);
        $this->withServerVariables($server)->postJson('/change-language', ['language_code' => 'en']);

        $this->withServerVariables($server)->get(self::STORE_URI.'?sessionKey='.SessionKey::VENDOR_RECAPTCHA_KEY)->assertOk();
        $this->withServerVariables($server)->get(self::STORE_URI.'?sessionKey='.SessionKey::VENDOR_RECAPTCHA_KEY)->assertStatus(429);
    }

    /** @return array<string, string> */
    private function contactForm(array $extra): array
    {
        return [
            'name' => 'Captcha Tester',
            'email' => 'captcha-tester@example.test',
            'mobile_number' => '01700000000',
            'subject' => 'captcha-session-subject',
            'message' => 'captcha-session-message',
            ...$extra,
        ];
    }

    private function enableRecaptcha(int $status = 1): void
    {
        $service = app(BusinessSettingService::class);
        $service->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => $status, 'site_key' => 'captcha-session-site', 'secret_key' => self::SECRET_KEY])],
        );
        $service->updateOrInsert(
            params: ['type' => 'firebase_otp_verification'],
            data: ['value' => json_encode(['status' => 0, 'web_api_key' => ''])],
        );
        $this->app['cache']->flush();
        RequestMemo::flush();
    }
}
