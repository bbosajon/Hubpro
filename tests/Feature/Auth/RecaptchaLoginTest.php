<?php

namespace Tests\Feature\Auth;

use App\Enums\SessionKey;
use App\Enums\UserRole;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Services\New\BusinessSettingService;
use App\Services\New\RecaptchaService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class RecaptchaLoginTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SITEVERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    private const SITE_KEY = 'recaptcha-test-site';

    private const SECRET_KEY = 'recaptcha-test-secret';

    private const FALLBACK_MESSAGE = 'ReCAPTCHA is not available right now. Please type the captcha shown';

    private const TOKEN = 'recaptcha-test-token';

    private const CUSTOMER_SESSION_KEY = 'default_recaptcha_id_customer_auth';

    private const CUSTOMER_ACTION = 'customer_auth';

    private const ADMIN_EMAIL = 'recaptcha-login-admin@example.test';

    private const ADMIN_PASSWORD = 'recaptcha-pass-1';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $businessSettingService = app(BusinessSettingService::class);
        $businessSettingService->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => 1, 'site_key' => self::SITE_KEY, 'secret_key' => self::SECRET_KEY])],
        );
        $businessSettingService->updateOrInsert(
            params: ['type' => 'firebase_otp_verification'],
            data: ['value' => json_encode(['status' => 0, 'web_api_key' => ''])],
        );

        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    public function test_a_customer_login_with_an_accepted_token_passes_the_captcha(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.9, 'action' => self::CUSTOMER_ACTION])]);

        $response = $this->withSession([self::CUSTOMER_SESSION_KEY => 'abcd'])
            ->post('/customer/auth/login', ['g-recaptcha-response' => self::TOKEN]);

        $response->assertRedirect();
        $response->assertSessionMissing(self::CUSTOMER_SESSION_KEY);
        $response->assertSessionMissing(SessionKey::DEFAULT_CAPTCHA_REQUIRED);

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::SITEVERIFY_URL
            && $request['secret'] === self::SECRET_KEY
            && $request['response'] === self::TOKEN);
    }

    public function test_a_customer_login_with_a_token_google_cannot_verify_is_refused_and_offers_the_image_captcha(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->customerAjaxLogin(data: ['g-recaptcha-response' => self::TOKEN])
            ->assertOk()
            ->assertExactJson(['error' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);
    }

    public function test_a_customer_with_wrong_keys_signs_in_with_the_image_captcha_on_the_next_submit(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->withSession([self::CUSTOMER_SESSION_KEY => 'abcd'])
            ->customerAjaxLogin(data: ['g-recaptcha-response' => self::TOKEN])
            ->assertExactJson(['error' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true]);

        $response = $this->post('/customer/auth/login', ['default_captcha_value' => 'ABCD']);

        $response->assertRedirect();
        $response->assertSessionMissing(self::CUSTOMER_SESSION_KEY);
        $response->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);
        Http::assertSentCount(1);
    }

    public function test_a_customer_login_with_a_low_score_is_refused(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.1, 'action' => self::CUSTOMER_ACTION])]);

        $this->customerAjaxLogin(data: ['g-recaptcha-response' => self::TOKEN])
            ->assertExactJson(['error' => translate('ReCAPTCHA verification failed'), 'default_captcha_required' => false]);
    }

    public function test_a_customer_login_without_a_token_is_refused_without_calling_google_and_offers_the_image_captcha(): void
    {
        Http::fake();

        $this->customerAjaxLogin(data: [])
            ->assertExactJson(['error' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true]);

        Http::assertNothingSent();
    }

    public function test_a_customer_login_fails_closed_when_google_is_unreachable(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::failedConnection('cURL error 28: Operation timed out')]);

        $this->customerAjaxLogin(data: ['g-recaptcha-response' => self::TOKEN])
            ->assertOk()
            ->assertExactJson(['error' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);
    }

    public function test_a_customer_login_with_a_rejected_secret_key_switches_to_the_image_captcha(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-secret']])]);

        $this->customerAjaxLogin(data: ['g-recaptcha-response' => self::TOKEN])
            ->assertOk()
            ->assertExactJson(['error' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);

        $this->assertTrue(app(RecaptchaService::class)->isCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY));
        RequestMemo::flush();
        $this->assertSame(0, getWebConfig(name: 'recaptcha')['status']);
    }

    public function test_a_customer_login_with_rejected_keys_accepts_the_image_captcha_without_calling_google(): void
    {
        Http::fake();
        app(RecaptchaService::class)->markCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY);
        RequestMemo::flush();

        $response = $this->withSession([self::CUSTOMER_SESSION_KEY => 'abcd'])
            ->post('/customer/auth/login', ['default_captcha_value' => 'ABCD']);

        $response->assertRedirect();
        $response->assertSessionMissing(self::CUSTOMER_SESSION_KEY);
        Http::assertNothingSent();
    }

    public function test_new_keys_bring_recaptcha_back_after_the_old_keys_were_rejected(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);
        app(RecaptchaService::class)->markCredentialsRejected(siteKey: self::SITE_KEY, secretKey: 'an-old-wrong-secret');
        RequestMemo::flush();

        $this->assertSame(1, getWebConfig(name: 'recaptcha')['status']);

        $this->withSession([self::CUSTOMER_SESSION_KEY => 'abcd'])
            ->customerAjaxLogin(data: ['default_captcha_value' => 'abcd'])
            ->assertExactJson(['error' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true]);
    }

    public function test_a_forged_token_only_moves_that_session_to_the_image_captcha(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->customerAjaxLogin(data: ['g-recaptcha-response' => 'forged-token'])
            ->assertExactJson(['error' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true]);

        $this->assertFalse(app(RecaptchaService::class)->isCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY));
        RequestMemo::flush();
        $this->assertSame(1, getWebConfig(name: 'recaptcha')['status']);
    }

    public function test_a_low_score_never_offers_the_image_captcha(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.1, 'action' => self::CUSTOMER_ACTION])]);

        $this->withSession([self::CUSTOMER_SESSION_KEY => 'abcd'])
            ->customerAjaxLogin(data: ['g-recaptcha-response' => self::TOKEN, 'default_captcha_value' => 'abcd'])
            ->assertExactJson(['error' => translate('ReCAPTCHA verification failed'), 'default_captcha_required' => false])
            ->assertSessionMissing(SessionKey::DEFAULT_CAPTCHA_REQUIRED);
    }

    public function test_a_customer_login_accepts_the_matching_image_captcha_case_insensitively(): void
    {
        Http::fake();

        $response = $this->withSession([self::CUSTOMER_SESSION_KEY => 'AbCd', SessionKey::DEFAULT_CAPTCHA_REQUIRED => true])
            ->post('/customer/auth/login', ['default_captcha_value' => 'aBcD']);

        $response->assertRedirect();
        $response->assertSessionMissing(self::CUSTOMER_SESSION_KEY);

        Http::assertNothingSent();
    }

    public function test_a_customer_login_refuses_a_wrong_image_captcha(): void
    {
        Http::fake();

        $this->withSession([self::CUSTOMER_SESSION_KEY => 'abcd', SessionKey::DEFAULT_CAPTCHA_REQUIRED => true])
            ->customerAjaxLogin(data: ['default_captcha_value' => 'wxyz'])
            ->assertExactJson(['error' => translate('ReCAPTCHA failed'), 'default_captcha_required' => false])
            ->assertSessionHas(self::CUSTOMER_SESSION_KEY, 'abcd');
    }

    public function test_an_admin_login_with_an_accepted_token_signs_the_admin_in(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.9, 'action' => 'login'])]);
        $admin = $this->createAdmin();

        $this->withSession([SessionKey::ADMIN_RECAPTCHA_KEY => 'abcd'])
            ->postJson('/login', $this->adminCredentials(extra: ['g-recaptcha-response' => self::TOKEN]))
            ->assertOk()
            ->assertJsonStructure(['redirect_url'])
            ->assertSessionMissing(SessionKey::ADMIN_RECAPTCHA_KEY);

        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_an_admin_login_with_a_token_google_cannot_verify_offers_the_image_captcha_and_then_signs_in(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);
        $admin = $this->createAdmin();

        $this->postJson('/login', $this->adminCredentials(extra: ['g-recaptcha-response' => self::TOKEN]))
            ->assertStatus(422)
            ->assertExactJson(['message' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);

        $this->assertGuest('admin');

        $this->withSession([SessionKey::ADMIN_RECAPTCHA_KEY => 'abcd', SessionKey::DEFAULT_CAPTCHA_REQUIRED => true])
            ->postJson('/login', $this->adminCredentials(extra: ['default_captcha_value' => 'ABCD']))
            ->assertOk()
            ->assertJsonStructure(['redirect_url']);

        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_an_admin_login_with_a_mismatched_action_is_refused(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.9, 'action' => 'register'])]);
        $this->createAdmin();

        $this->postJson('/login', $this->adminCredentials(extra: ['g-recaptcha-response' => self::TOKEN]))
            ->assertStatus(422)
            ->assertExactJson(['message' => translate('ReCAPTCHA verification failed')]);

        $this->assertGuest('admin');
    }

    public function test_an_admin_login_fails_closed_when_google_is_unreachable(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::failedConnection('cURL error 28: Operation timed out')]);
        $this->createAdmin();

        $this->postJson('/login', $this->adminCredentials(extra: ['g-recaptcha-response' => self::TOKEN]))
            ->assertStatus(422)
            ->assertExactJson(['message' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);

        $this->assertGuest('admin');
    }

    public function test_an_admin_login_with_a_rejected_secret_key_switches_to_the_image_captcha_and_then_signs_in(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-secret']])]);
        $admin = $this->createAdmin();

        $this->postJson('/login', $this->adminCredentials(extra: ['g-recaptcha-response' => self::TOKEN]))
            ->assertStatus(422)
            ->assertExactJson(['message' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true]);

        $this->assertGuest('admin');
        RequestMemo::flush();

        $this->withSession([SessionKey::ADMIN_RECAPTCHA_KEY => 'abcd'])
            ->postJson('/login', $this->adminCredentials(extra: ['default_captcha_value' => 'ABCD']))
            ->assertOk()
            ->assertJsonStructure(['redirect_url']);

        $this->assertAuthenticatedAs($admin, 'admin');
        Http::assertSentCount(1);
    }

    public function test_the_admin_login_page_shows_the_default_captcha_when_the_keys_are_rejected(): void
    {
        $this->applyHttpViewSettings();
        app(RecaptchaService::class)->markCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY);
        RequestMemo::flush();

        $this->get('/login/'.getWebConfig(name: 'admin_login_url'))
            ->assertOk()
            ->assertDontSee('recaptcha/api.js', false)
            ->assertDontSee('render-grecaptcha-response', false)
            ->assertSee('default-captcha-container', false);
    }

    public function test_the_vendor_login_page_shows_the_default_captcha_when_the_keys_are_rejected(): void
    {
        $this->applyHttpViewSettings();
        app(RecaptchaService::class)->markCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY);
        RequestMemo::flush();

        $this->get('/vendor/auth/login')
            ->assertOk()
            ->assertDontSee('recaptcha/api.js', false)
            ->assertDontSee('render-grecaptcha-response', false)
            ->assertSee('default-captcha-container', false);
    }

    public function test_a_vendor_login_with_a_rejected_secret_key_offers_the_image_captcha(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-secret']])]);

        $this->postJson('/vendor/auth/login', [
            'email' => 'recaptcha-missing-vendor@example.test',
            'password' => 'wrong-password-1',
            'g-recaptcha-response' => self::TOKEN,
        ])
            ->assertStatus(422)
            ->assertExactJson(['message' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true])
            ->assertSessionHas(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);
    }

    public function test_an_admin_login_falls_back_to_the_image_captcha(): void
    {
        Http::fake();
        $admin = $this->createAdmin();

        $this->withSession([SessionKey::ADMIN_RECAPTCHA_KEY => 'abcd', SessionKey::DEFAULT_CAPTCHA_REQUIRED => true])
            ->postJson('/login', $this->adminCredentials(extra: ['default_captcha_value' => 'ABCD']))
            ->assertOk()
            ->assertJsonStructure(['redirect_url']);

        $this->assertAuthenticatedAs($admin, 'admin');
        Http::assertNothingSent();
    }

    public function test_an_unissued_image_captcha_never_matches_an_empty_answer(): void
    {
        $verification = app(RecaptchaService::class)->verifyChallenge(
            recaptchaSettings: ['status' => 0],
            isFirebaseTokenAccepted: false,
            token: null,
            typedCaptcha: '',
            expectedCaptcha: null,
        );

        $this->assertFalse($verification['verified']);
        $this->assertSame(RecaptchaService::REASON_CAPTCHA_MISMATCH, $verification['reason']);
        $this->assertSame(RecaptchaService::CHALLENGE_IMAGE, $verification['challenge']);
    }

    public function test_an_empty_expected_captcha_never_matches_an_empty_typed_one(): void
    {
        $verification = app(RecaptchaService::class)->verifyChallenge(
            recaptchaSettings: null,
            isFirebaseTokenAccepted: false,
            token: null,
            typedCaptcha: '',
            expectedCaptcha: '',
        );

        $this->assertFalse($verification['verified']);
    }

    public function test_a_matching_image_captcha_pair_is_verified(): void
    {
        $verification = app(RecaptchaService::class)->verifyChallenge(
            recaptchaSettings: ['status' => 0],
            isFirebaseTokenAccepted: false,
            token: null,
            typedCaptcha: 'aBcD',
            expectedCaptcha: 'AbCd',
        );

        $this->assertTrue($verification['verified']);
        $this->assertNull($verification['reason']);
    }

    public function test_an_admin_login_without_an_issued_image_captcha_is_refused(): void
    {
        Http::fake();
        $this->disableRecaptcha();
        $this->createAdmin();

        $this->postJson('/login', $this->adminCredentials(extra: []))
            ->assertStatus(422)
            ->assertExactJson(['message' => translate('ReCAPTCHA failed')]);

        $this->assertGuest('admin');
        Http::assertNothingSent();
    }

    public function test_a_vendor_login_with_an_accepted_token_reaches_the_credentials_check(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.9, 'action' => 'login'])]);

        $this->postJson('/vendor/auth/login', [
            'email' => 'recaptcha-missing-vendor@example.test',
            'password' => 'wrong-password-1',
            'g-recaptcha-response' => self::TOKEN,
        ])
            ->assertStatus(422)
            ->assertExactJson(['message' => translate('Your login details are not correct').'!']);
    }

    public function test_a_vendor_login_with_a_token_google_cannot_verify_offers_the_image_captcha(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false])]);

        $this->postJson('/vendor/auth/login', [
            'email' => 'recaptcha-missing-vendor@example.test',
            'password' => 'wrong-password-1',
            'g-recaptcha-response' => self::TOKEN,
        ])
            ->assertStatus(422)
            ->assertExactJson(['message' => translate(self::FALLBACK_MESSAGE), 'default_captcha_required' => true]);
    }

    private function disableRecaptcha(): void
    {
        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => 0, 'site_key' => 'recaptcha-test-site', 'secret_key' => self::SECRET_KEY])],
        );

        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    private function customerAjaxLogin(array $data): TestResponse
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')->post('/customer/auth/login', $data);
    }

    private function adminCredentials(array $extra): array
    {
        return [
            'email' => self::ADMIN_EMAIL,
            'password' => self::ADMIN_PASSWORD,
            'role' => UserRole::ADMIN,
            ...$extra,
        ];
    }

    private function createAdmin(): Admin
    {
        Admin::query()->where('email', self::ADMIN_EMAIL)->delete();

        return Admin::query()->forceCreate([
            'name' => 'Recaptcha Admin',
            'phone' => '+8801900000123',
            'email' => self::ADMIN_EMAIL,
            'password' => Hash::make(self::ADMIN_PASSWORD),
            'admin_role_id' => UserRole::SUPER_ADMIN_ROLE_ID,
            'status' => 1,
        ]);
    }
}
