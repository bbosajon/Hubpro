<?php

namespace Tests\Feature\Auth;

use App\Events\EmailVerificationEvent;
use App\Events\OtpSmsEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
use App\Services\New\Auth\CustomerAuthService;
use App\Services\New\BusinessSettingService;
use App\Services\New\LoginSetupService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Contracts\CustomerAuthProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerWebLoginOrderTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const EMAIL = 'web-login-order@example.test';

    private const UNKNOWN_EMAIL = 'web-login-order-nobody@example.test';

    private const PASSWORD = 'right-password-1';

    private const CAPTCHA_SESSION_KEY = 'default_recaptcha_id_customer_auth';

    private const CAPTCHA_PHRASE = 'ab12';

    private const MAX_LOGIN_HIT = 3;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class, ThrottleRequests::class]);

        $businessSettingService = app(BusinessSettingService::class);
        $businessSettingService->updateOrInsert(params: ['type' => 'recaptcha'], data: ['value' => json_encode(['status' => 0, 'site_key' => '', 'secret_key' => ''])]);
        $businessSettingService->updateOrInsert(params: ['type' => 'firebase_otp_verification'], data: ['value' => json_encode(['status' => 0])]);
        $businessSettingService->updateOrInsert(params: ['type' => 'maximum_login_hit'], data: ['value' => (string) self::MAX_LOGIN_HIT]);
        $businessSettingService->updateOrInsert(params: ['type' => 'temporary_login_block_time'], data: ['value' => '600']);

        $loginSetupService = app(LoginSetupService::class);
        $loginSetupService->updateOrInsert(params: ['key' => 'login_options'], data: ['value' => json_encode(['manual_login' => 1, 'otp_login' => 0, 'social_login' => 0])]);
        $loginSetupService->updateOrInsert(params: ['key' => 'email_verification'], data: ['value' => '0']);
        $loginSetupService->updateOrInsert(params: ['key' => 'phone_verification'], data: ['value' => '0']);

        $this->app['cache']->flush();
        RequestMemo::flush();
        app(CustomerAuthService::class)->clearLoginFailures(identity: self::UNKNOWN_EMAIL, account: null);
    }

    public function test_failures_for_an_unknown_identity_lock_the_login_too(): void
    {
        for ($attempt = 1; $attempt <= self::MAX_LOGIN_HIT; $attempt++) {
            $this->login(identity: self::UNKNOWN_EMAIL, password: 'wrong-password')
                ->assertJson(['status' => 'error', 'message' => 'Incorrect email or password. Please try again']);
        }

        $message = (string) $this->login(identity: self::UNKNOWN_EMAIL, password: 'wrong-password')->json('message');

        $this->assertStringStartsWith('Too many attempts. Please try again after', $message);
    }

    public function test_an_unknown_identity_keeps_its_failures_like_an_account_and_is_blocked_from_the_last_one(): void
    {
        for ($attempt = 1; $attempt < self::MAX_LOGIN_HIT; $attempt++) {
            $this->login(identity: self::UNKNOWN_EMAIL, password: 'wrong-password');
        }

        $this->travel(2)->hours();
        $this->login(identity: self::UNKNOWN_EMAIL, password: 'wrong-password');
        $this->travel(9)->minutes();

        $this->assertStringStartsWith('Too many attempts. Please try again after', (string) $this->login(identity: self::UNKNOWN_EMAIL, password: 'wrong-password')->json('message'));

        $this->travel(2)->minutes();

        $this->login(identity: self::UNKNOWN_EMAIL, password: 'wrong-password')
            ->assertJson(['message' => 'Incorrect email or password. Please try again']);
    }

    public function test_an_unknown_identity_still_runs_a_password_hash_check(): void
    {
        Hash::shouldReceive('check')->once()->andReturnFalse();

        $this->assertFalse(app(CustomerAuthService::class)->verifyPassword(account: null, password: 'any-password'));
    }

    public function test_a_blocked_account_is_refused_before_the_password_is_checked(): void
    {
        $customer = $this->customer(isActive: 1, attributes: ['login_hit_count' => self::MAX_LOGIN_HIT, 'is_temp_blocked' => 1, 'temp_block_time' => now()->subMinute()]);

        $message = (string) $this->login(identity: self::EMAIL, password: 'wrong-password')->json('message');

        $this->assertStringStartsWith('Too many attempts. Please try again after', $message);
        $this->assertSame(self::MAX_LOGIN_HIT, (int) $customer->refresh()->login_hit_count);
        $this->assertGuest('customer');
    }

    public function test_the_block_lasts_ten_minutes_when_no_block_time_is_configured(): void
    {
        DB::table('business_settings')->where('type', 'temporary_login_block_time')->delete();
        $this->app['cache']->flush();
        RequestMemo::flush();
        $this->customer(isActive: 1, attributes: ['login_hit_count' => self::MAX_LOGIN_HIT, 'is_temp_blocked' => 1, 'temp_block_time' => now()->subSeconds(30)]);

        $message = (string) $this->login(identity: self::EMAIL, password: self::PASSWORD)->json('message');

        $this->assertStringStartsWith('Too many attempts. Please try again after', $message);
        $this->assertGuest('customer');
    }

    public function test_a_suspended_unverified_customer_is_told_the_account_is_suspended_and_sent_no_code(): void
    {
        Event::fake([EmailVerificationEvent::class, OtpSmsEvent::class]);
        app(LoginSetupService::class)->updateOrInsert(params: ['key' => 'email_verification'], data: ['value' => '1']);
        $this->app['cache']->flush();
        RequestMemo::flush();
        $this->customer(isActive: 0, attributes: ['is_email_verified' => 0]);

        $this->login(identity: self::EMAIL, password: self::PASSWORD)
            ->assertJson(['status' => 'error', 'message' => 'Your account is suspended']);

        $this->assertGuest('customer');
        Event::assertNotDispatched(EmailVerificationEvent::class);
        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_an_active_customer_signs_in_and_the_failures_are_cleared(): void
    {
        $customer = $this->customer(isActive: 1, attributes: ['login_hit_count' => 2]);

        $this->login(identity: self::EMAIL, password: self::PASSWORD)->assertJson(['status' => 'success']);

        $this->assertAuthenticatedAs($customer, 'customer');
        $this->assertSame(0, (int) $customer->refresh()->login_hit_count);
    }

    public function test_the_builder_storefront_does_not_sign_in_a_suspended_customer(): void
    {
        $this->customer(isActive: 0);
        session(['local' => 'en']);

        try {
            app(CustomerAuthProvider::class)->loginWithPassword(emailOrPhone: self::EMAIL, password: self::PASSWORD, fieldType: 'email');
            $this->fail('A suspended customer was signed in through the Builder storefront.');
        } catch (ValidationException $exception) {
            $this->assertSame('Your account is suspended', $exception->errors()['email_or_phone'][0] ?? null);
        }

        $this->assertGuest('customer');
    }

    private function login(string $identity, string $password): TestResponse
    {
        return $this->withSession([self::CAPTCHA_SESSION_KEY => self::CAPTCHA_PHRASE, 'local' => 'en'])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('customer.auth.login'), [
                'login_type' => 'manual-login',
                'user_identity' => $identity,
                'password' => $password,
                'default_captcha_value' => self::CAPTCHA_PHRASE,
            ]);
    }

    private function customer(int $isActive, array $attributes = []): User
    {
        return User::query()->forceCreate([
            'name' => 'Login Order',
            'f_name' => 'Login',
            'l_name' => 'Order',
            'email' => self::EMAIL,
            'phone' => '+8801900000188',
            'password' => Hash::make(self::PASSWORD),
            'is_active' => $isActive,
            'is_email_verified' => 1,
            'is_phone_verified' => 1,
            ...$attributes,
        ]);
    }
}
