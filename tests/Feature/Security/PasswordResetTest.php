<?php

namespace Tests\Feature\Security;

use App\Enums\SessionKey;
use App\Enums\UserType;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\DeliveryMan;
use App\Models\PasswordReset;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Auth\PasswordResetService;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OTP = '482913';

    private const NEW_PASSWORD = 'Newpass@123';

    private const MAX_ATTEMPTS = 5;

    private PasswordResetService $resets;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->useFreshPassportKeys();
        $this->setUpAjax();
        $this->resets = app(PasswordResetService::class);

        $settings = app(BusinessSettingService::class);
        $settings->updateOrInsert(params: ['type' => 'maximum_otp_hit'], data: ['value' => self::MAX_ATTEMPTS]);
        $settings->updateOrInsert(params: ['type' => 'temporary_block_time'], data: ['value' => 600]);
        $settings->updateOrInsert(params: ['type' => 'firebase_otp_verification'], data: ['value' => json_encode(['status' => 0])]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_otp_is_not_accepted_as_a_vendor_reset_token(): void
    {
        $seller = $this->seller();
        $this->resets->issueOtp(identity: $seller->phone, userType: UserType::SELLER, token: self::OTP);

        $this->postJson(route('vendor.auth.forgot-password.reset-password'), $this->resetPayload(token: self::OTP))
            ->assertJson(['error' => translate('Invalid URL')]);

        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $seller->refresh()->password));
    }

    public function test_the_vendor_reset_works_end_to_end_and_the_reset_token_expires(): void
    {
        $seller = $this->seller();
        $this->resets->issueOtp(identity: $seller->phone, userType: UserType::SELLER, token: self::OTP);

        $redirect = $this->withSession([SessionKey::FORGOT_PASSWORD_IDENTIFY => $seller->phone])
            ->postJson(route('vendor.auth.forgot-password.otp-verification'), ['token' => str_split(self::OTP)])
            ->json('redirectRoute');

        $this->assertNotNull($redirect);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame(64, strlen($query['token']));

        $this->travel(2)->hours();
        $this->postJson(route('vendor.auth.forgot-password.reset-password'), $this->resetPayload(token: $query['token']))
            ->assertJson(['error' => translate('Invalid URL')]);
        $this->travelBack();

        $this->postJson(route('vendor.auth.forgot-password.reset-password'), $this->resetPayload(token: $query['token']))
            ->assertJson(['passwordUpdate' => 1]);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $seller->refresh()->password));
    }

    public function test_the_vendor_lockout_survives_a_cache_flush(): void
    {
        $seller = $this->seller();
        $this->resets->issueOtp(identity: $seller->phone, userType: UserType::SELLER, token: self::OTP);

        foreach (range(1, self::MAX_ATTEMPTS) as $attempt) {
            $this->withSession([SessionKey::FORGOT_PASSWORD_IDENTIFY => $seller->phone])
                ->postJson(route('vendor.auth.forgot-password.otp-verification'), ['token' => str_split('000000')]);
        }

        Cache::flush();

        $response = $this->withSession([SessionKey::FORGOT_PASSWORD_IDENTIFY => $seller->phone])
            ->postJson(route('vendor.auth.forgot-password.otp-verification'), ['token' => str_split(self::OTP)]);

        $response->assertJsonMissing(['redirectRoute']);
        $this->assertStringContainsString(translate('Please try again after'), $response->json('error'));
    }

    public function test_the_otp_is_not_accepted_as_a_customer_web_reset_token(): void
    {
        $customer = $this->customer();
        $this->resets->issueOtp(identity: $customer->phone, userType: UserType::CUSTOMER, token: self::OTP);

        $this->post(route('customer.auth.password-recovery'), $this->customerWebPayload($customer, token: self::OTP))
            ->assertRedirect();

        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $customer->refresh()->password));
    }

    public function test_the_customer_web_reset_works_and_revokes_old_passport_tokens(): void
    {
        $customer = $this->customer();
        $accessToken = $customer->createToken('LaravelAuthApp')->accessToken;
        $this->withToken($accessToken)->getJson('api/v6/customer/profile')->assertOk();

        $this->resets->issueOtp(identity: $customer->phone, userType: UserType::CUSTOMER, token: self::OTP);

        $location = $this->post(route('customer.auth.otp-verification'), ['identity' => $customer->phone, 'otp' => self::OTP])
            ->assertRedirect()
            ->headers->get('Location');

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(64, strlen($query['token']));
        $this->assertSame(base64_encode($customer->phone), $query['identity']);

        $this->post(route('customer.auth.password-recovery'), $this->resetPayload(token: $query['token']) + ['identity' => $query['identity']])
            ->assertRedirect('/');

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $customer->refresh()->password));
        $this->app['auth']->forgetGuards();
        $this->withToken($accessToken)->getJson('api/v6/customer/profile')->assertUnauthorized();
    }

    public function test_the_customer_api_reset_works_and_revokes_old_passport_tokens(): void
    {
        $customer = $this->customer();
        $accessToken = $customer->createToken('LaravelAuthApp')->accessToken;
        $this->resets->issueOtp(identity: $customer->phone, userType: UserType::CUSTOMER, token: self::OTP);

        $this->putJson('api/v6/auth/password/reset', [
            'identity' => $customer->phone,
            'otp' => self::OTP,
            'password' => self::NEW_PASSWORD,
            'confirm_password' => self::NEW_PASSWORD,
        ])->assertOk();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $customer->refresh()->password));
        $this->app['auth']->forgetGuards();
        $this->withToken($accessToken)->getJson('api/v6/customer/profile')->assertUnauthorized();
    }

    public function test_the_sixth_wrong_attempt_is_refused_with_429_and_survives_a_cache_flush(): void
    {
        $customer = $this->customer();
        $this->resets->issueOtp(identity: $customer->phone, userType: UserType::CUSTOMER, token: self::OTP);

        foreach (range(1, self::MAX_ATTEMPTS) as $attempt) {
            $this->postJson('api/v6/auth/password/verify-otp', ['identity' => $customer->phone, 'reset_token' => '000000'])
                ->assertStatus(422);
        }

        Cache::flush();

        $this->postJson('api/v6/auth/password/verify-otp', ['identity' => $customer->phone, 'reset_token' => self::OTP])
            ->assertStatus(429);
    }

    public function test_the_delivery_man_reset_works_and_is_refused_during_a_block(): void
    {
        $deliveryMan = $this->deliveryMan();
        $resetKey = 'delivery_man:'.$deliveryMan->id;
        $this->resets->issueOtp(identity: $resetKey, userType: UserType::DELIVERY_MAN, token: self::OTP);

        PasswordReset::query()->where('identity', $resetKey)->update(['is_temp_blocked' => 1, 'temp_block_time' => now()]);

        $this->postJson('api/v6/delivery-man/auth/password/verify-otp', ['identity' => $deliveryMan->phone, 'otp' => self::OTP])
            ->assertStatus(429);
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $deliveryMan->refresh()->password));

        PasswordReset::query()->where('identity', $resetKey)->update(['is_temp_blocked' => 0, 'temp_block_time' => null]);

        $resetToken = $this->postJson('api/v6/delivery-man/auth/password/verify-otp', ['identity' => $deliveryMan->phone, 'otp' => self::OTP])
            ->assertOk()
            ->json('content.reset_token');

        $this->putJson('api/v6/delivery-man/auth/password/reset', $this->deliveryManPayload(deliveryMan: $deliveryMan, resetToken: $resetToken))
            ->assertOk();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $deliveryMan->refresh()->password));
    }

    public function test_resending_the_vendor_otp_does_not_lift_the_lockout(): void
    {
        $seller = $this->seller();
        $this->resets->issueOtp(identity: $seller->phone, userType: UserType::SELLER, token: self::OTP);

        foreach (range(1, self::MAX_ATTEMPTS) as $attempt) {
            $this->withSession([SessionKey::FORGOT_PASSWORD_IDENTIFY => $seller->phone])
                ->postJson(route('vendor.auth.forgot-password.otp-verification'), ['token' => str_split('000000')]);
        }

        $this->resets->issueOtp(identity: $seller->phone, userType: UserType::SELLER, token: self::OTP);

        $response = $this->withSession([SessionKey::FORGOT_PASSWORD_IDENTIFY => $seller->phone])
            ->postJson(route('vendor.auth.forgot-password.otp-verification'), ['token' => str_split(self::OTP)]);

        $response->assertJsonMissing(['redirectRoute']);
        $this->assertStringContainsString(translate('Please try again after'), $response->json('error'));
        $this->assertGreaterThan(0, $this->resets->secondsUntilUnblocked(identity: $seller->phone, userType: UserType::SELLER, blockSeconds: 600));
    }

    public function test_resending_the_customer_web_otp_does_not_lift_the_lockout(): void
    {
        $customer = $this->customer();
        $this->resets->issueOtp(identity: $customer->phone, userType: UserType::CUSTOMER, token: self::OTP);

        foreach (range(1, self::MAX_ATTEMPTS) as $attempt) {
            $this->post(route('customer.auth.otp-verification'), ['identity' => $customer->phone, 'otp' => '000000']);
        }

        $this->resets->issueOtp(identity: $customer->phone, userType: UserType::CUSTOMER, token: self::OTP);

        $this->post(route('customer.auth.otp-verification'), ['identity' => $customer->phone, 'otp' => self::OTP])
            ->assertRedirect();

        $this->assertGreaterThan(0, $this->resets->secondsUntilUnblocked(identity: $customer->phone, userType: UserType::CUSTOMER, blockSeconds: 600));
        $this->assertSame(0, PasswordReset::query()->where('identity', $customer->phone)->whereNotNull('expires_at')->count());
    }

    public function test_the_fixed_dev_code_is_rejected_outside_local_and_testing(): void
    {
        config(['app.mode' => 'live']);
        $this->assertFalse($this->resets->usesDevOtp());

        config(['app.mode' => 'dev']);
        $this->assertSame('123456', $this->resets->generateOtp());

        $this->app['env'] = 'production';
        $this->assertFalse($this->resets->usesDevOtp());
        $this->assertNotSame('123456', $this->resets->generateOtp());
        $this->assertMatchesRegularExpression('/^\d{6}$/', $this->resets->generateOtp());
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

    protected function setUpAjax(): void
    {
        $this->withHeader('X-Requested-With', 'XMLHttpRequest');
    }

    private function seller(): Seller
    {
        return Seller::query()->forceCreate([
            'f_name' => 'Reset',
            'l_name' => 'Seller',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => Str::random(8).'@example.test',
            'password' => Hash::make('Old@pass123'),
            'status' => 'approved',
        ]);
    }

    private function customer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Reset Customer',
            'f_name' => 'Reset',
            'l_name' => 'Customer',
            'email' => Str::random(8).'@example.test',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'password' => Hash::make('old-password-1'),
            'is_active' => 1,
        ]);
    }

    private function deliveryMan(): DeliveryMan
    {
        return DeliveryMan::query()->forceCreate([
            'f_name' => 'Reset',
            'l_name' => 'Rider',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => Str::random(8).'@example.test',
            'password' => Hash::make('old-password-1'),
            'is_active' => 1,
            'identity_number' => '1',
            'identity_type' => 'nid',
            'identity_image' => '[]',
            'image' => 'def.png',
        ]);
    }

    private function resetPayload(string $token): array
    {
        return ['reset_token' => $token, 'password' => self::NEW_PASSWORD, 'confirm_password' => self::NEW_PASSWORD];
    }

    private function customerWebPayload(User $customer, string $token): array
    {
        return $this->resetPayload($token) + ['identity' => base64_encode($customer->phone)];
    }

    private function deliveryManPayload(DeliveryMan $deliveryMan, string $resetToken): array
    {
        return [
            'identity' => $deliveryMan->phone,
            'reset_token' => $resetToken,
            'password' => self::NEW_PASSWORD,
            'confirm_password' => self::NEW_PASSWORD,
        ];
    }
}
