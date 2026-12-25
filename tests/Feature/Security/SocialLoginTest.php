<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Services\New\LoginSetupService;
use App\Services\New\SocialProfileService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery\MockInterface;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SocialLoginTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const GOOGLE_CLIENT_ID = 'google-web-client.apps.example.test';

    private const FACEBOOK_APP_ID = '1234567890';

    private const FACEBOOK_APP_SECRET = 'facebook-secret-for-tests';

    private const NATIVE_CLIENT_ID = 'google-android-client.apps.example.test';

    private const EMAIL = 'social-security@example.test';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Cache::forget('google_oauth_signing_keys');
        config(['services.google.allowed_audiences' => 'other-native.apps.example.test, '.self::NATIVE_CLIENT_ID]);
        $this->withoutMiddleware(ThrottleRequests::class);
        Passport::$validateKeyPermissions = false;

        $this->partialMock(LoginSetupService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isLoginOptionEnabled')->andReturn(true);
            $mock->shouldReceive('getValueByKey')->andReturn([
                SocialProfileService::MEDIUM_GOOGLE => 1,
                SocialProfileService::MEDIUM_FACEBOOK => 1,
                SocialProfileService::MEDIUM_APPLE => 1,
            ]);
            $mock->shouldReceive('requiredVerificationChannel')->andReturn(null);
        });

        $this->partialMock(BusinessSettingService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getValueByType')->andReturnUsing(fn (string $type, mixed $default = null) => match ($type) {
                'social_login' => [
                    ['login_medium' => 'google', 'client_id' => self::GOOGLE_CLIENT_ID, 'client_secret' => 'g-secret'],
                    ['login_medium' => 'facebook', 'client_id' => self::FACEBOOK_APP_ID, 'client_secret' => self::FACEBOOK_APP_SECRET],
                ],
                default => $default,
            });
        });
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;
        Cache::forget('google_oauth_signing_keys');
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_google_id_token_for_another_client_is_refused(): void
    {
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: 'someone-elses-client'));

        $this->login(medium: 'google', token: $token)
            ->assertUnauthorized()
            ->assertJsonMissingPath('content.token');

        $this->assertNull(User::query()->where('email', self::EMAIL)->first());
    }

    public function test_a_google_access_token_for_another_client_is_refused(): void
    {
        Http::fake(['oauth2.googleapis.com/tokeninfo*' => Http::response(['aud' => 'other', 'azp' => 'other', 'sub' => 'g-1'])]);

        $this->login(medium: 'google', token: 'ya29.opaque-access-token')->assertUnauthorized();
    }

    public function test_a_google_id_token_for_this_app_signs_in(): void
    {
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: self::GOOGLE_CLIENT_ID));

        $this->login(medium: 'google', token: $token)
            ->assertOk()
            ->assertJsonPath('content.phone_required', true);

        $this->assertSame('g-1', User::query()->where('email', self::EMAIL)->value('social_id'));
    }

    public function test_a_google_access_token_for_this_app_signs_in(): void
    {
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response(['aud' => self::GOOGLE_CLIENT_ID, 'sub' => 'g-1', 'email_verified' => 'true']),
            'www.googleapis.com/oauth2/v1/userinfo*' => Http::response(['id' => 'g-1', 'email' => self::EMAIL, 'name' => 'Goo Gle']),
        ]);

        $this->login(medium: 'google', token: 'ya29.opaque-access-token')->assertOk();

        $this->assertSame('g-1', User::query()->where('email', self::EMAIL)->value('social_id'));
    }

    public function test_a_facebook_token_issued_to_another_app_is_refused(): void
    {
        Http::fake(['graph.facebook.com/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '999', 'user_id' => 'fb-1']])]);

        $this->login(medium: 'facebook', token: 'fb-token')->assertUnauthorized();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/me'));
    }

    public function test_an_invalid_facebook_token_is_refused(): void
    {
        Http::fake(['graph.facebook.com/debug_token*' => Http::response(['data' => ['is_valid' => false, 'app_id' => self::FACEBOOK_APP_ID]])]);

        $this->login(medium: 'facebook', token: 'fb-token')->assertUnauthorized();
    }

    public function test_a_facebook_token_for_this_app_signs_in(): void
    {
        $this->fakeFacebook();

        $this->login(medium: 'facebook', token: 'fb-token')->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'debug_token')
            && $request['access_token'] === self::FACEBOOK_APP_ID.'|'.self::FACEBOOK_APP_SECRET);
        $this->assertSame('fb-1', User::query()->where('email', self::EMAIL)->value('social_id'));
    }

    public function test_an_unverified_google_email_does_not_link_to_an_existing_account(): void
    {
        $existing = $this->existingCustomer();
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: self::GOOGLE_CLIENT_ID, verified: false));

        $this->login(medium: 'google', token: $token)
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'social_email_unverified_403')
            ->assertJsonMissingPath('content.token');

        $this->assertNull($existing->refresh()->social_id);
    }

    public function test_a_verified_google_email_links_to_the_existing_account(): void
    {
        $existing = $this->existingCustomer();
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: self::GOOGLE_CLIENT_ID));

        $this->login(medium: 'google', token: $token)->assertOk();

        $this->assertSame('g-1', $existing->refresh()->social_id);
    }

    public function test_an_unverified_email_cannot_claim_an_account_through_existing_account(): void
    {
        $existing = $this->existingCustomer();
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: self::GOOGLE_CLIENT_ID, verified: false));

        $this->postJson('api/v6/auth/social/existing-account', [
            'token' => $token,
            'unique_id' => 'g-1',
            'medium' => 'google',
            'user_response' => 1,
        ])->assertUnauthorized();

        $this->assertNull($existing->refresh()->social_id);
    }

    public function test_an_unverified_email_is_not_stored_on_a_new_account(): void
    {
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: self::GOOGLE_CLIENT_ID, verified: false));

        $this->login(medium: 'google', token: $token)->assertOk();

        $this->assertNull(User::query()->where('email', self::EMAIL)->first());
        $this->assertNotNull(User::query()->where('social_id', 'g-1')->first());
    }

    public function test_a_native_app_audience_from_the_allowed_list_is_accepted(): void
    {
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: self::NATIVE_CLIENT_ID));

        $this->login(medium: 'google', token: $token)->assertOk();

        $this->assertSame('g-1', User::query()->where('email', self::EMAIL)->value('social_id'));
    }

    public function test_a_foreign_audience_is_refused_even_with_an_allowed_list(): void
    {
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: 'foreign.apps.example.test'));

        $this->login(medium: 'google', token: $token)->assertUnauthorized();
    }

    public function test_a_google_id_token_with_a_forged_signature_is_refused(): void
    {
        $token = $this->fakeGoogleIdToken(claims: $this->googleClaims(aud: self::GOOGLE_CLIENT_ID), signWithOtherKey: true);

        $this->login(medium: 'google', token: $token)->assertUnauthorized();
    }

    public function test_a_web_google_login_with_an_unverified_email_does_not_link_to_an_existing_account(): void
    {
        $existing = $this->existingCustomer();
        $this->fakeSocialiteUser(raw: ['id' => 'g-9', 'name' => 'Goo Gle', 'email' => self::EMAIL, 'email_verified' => false]);

        $this->get('customer/auth/login/google/callback')->assertRedirect(route('home'));

        $this->assertNull($existing->refresh()->social_id);
        $this->assertNull(session('social_login_new_customer'));
        $this->assertSame(1, User::query()->where('email', self::EMAIL)->count());
    }

    public function test_a_web_google_login_with_a_verified_email_goes_on_to_the_link_confirmation(): void
    {
        $this->existingCustomer();
        $this->fakeSocialiteUser(raw: ['id' => 'g-9', 'name' => 'Goo Gle', 'email' => self::EMAIL, 'email_verified' => true]);

        $this->get('customer/auth/login/google/callback')->assertRedirectContains('login/social/confirmation');

        $this->assertNotNull(session('social_login_new_customer'));
    }

    public function test_a_refused_approve_without_a_pending_account_redirects_instead_of_failing(): void
    {
        $this->existingCustomer();

        $this->get(route('customer.auth.social-login-confirmation', ['identity' => base64_encode(self::EMAIL), 'status' => 'approve']))
            ->assertRedirect(route('home'));
    }

    private function fakeSocialiteUser(array $raw): void
    {
        $user = (new SocialiteUser)->setRaw($raw)->map(['id' => $raw['id'], 'name' => $raw['name'], 'email' => $raw['email']]);

        Socialite::shouldReceive('driver->stateless->user')->andReturn($user);
    }

    private function fakeGoogleIdToken(array $claims, bool $signWithOtherKey = false): string
    {
        $signingKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $publishedKey = $signWithOtherKey ? openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]) : $signingKey;
        $details = openssl_pkey_get_details($publishedKey);
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        Http::fake(['www.googleapis.com/oauth2/v3/certs' => Http::response(['keys' => [[
            'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test-key',
            'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e']),
        ]]])]);

        openssl_pkey_export($signingKey, $privatePem);

        return JWT::encode($claims, $privatePem, 'RS256', 'test-key');
    }

    private function googleClaims(string $aud, bool $verified = true): array
    {
        return ['iss' => 'https://accounts.google.com', 'aud' => $aud, 'sub' => 'g-1', 'email' => self::EMAIL, 'email_verified' => $verified, 'name' => 'Goo Gle', 'exp' => time() + 600];
    }

    private function fakeFacebook(): void
    {
        Http::fake([
            'graph.facebook.com/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => self::FACEBOOK_APP_ID, 'user_id' => 'fb-1']]),
            'graph.facebook.com/me*' => Http::response(['id' => 'fb-1', 'name' => 'Face Book', 'email' => self::EMAIL]),
        ]);
    }

    private function existingCustomer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Existing Customer',
            'f_name' => 'Existing',
            'l_name' => 'Customer',
            'email' => self::EMAIL,
            'phone' => '+8801900000091',
            'password' => Hash::make('existing-password-1'),
            'is_active' => 1,
        ]);
    }

    private function login(string $medium, string $token): TestResponse
    {
        return $this->postJson('api/v6/auth/social/login', [
            'token' => $token,
            'unique_id' => 'client-supplied',
            'medium' => $medium,
        ]);
    }
}
