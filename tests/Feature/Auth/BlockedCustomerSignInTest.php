<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\User;
use App\Services\New\Auth\VerificationService;
use App\Services\New\BusinessSettingService;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BlockedCustomerSignInTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PHONE = '+8801900000177';

    private const CODE = '552211';

    private const CAPTCHA_SESSION_KEY = 'default_recaptcha_id_customer_auth';

    private const CAPTCHA_PHRASE = 'ab12';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->bootStorefrontViewData();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => 0, 'site_key' => '', 'secret_key' => ''])],
        );
        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => 'firebase_otp_verification'],
            data: ['value' => json_encode(['status' => 0])],
        );
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_blocked_customer_is_not_signed_in_by_a_login_otp(): void
    {
        $this->customerWithPhone(isActive: 0);
        app(VerificationService::class)->updateOrCreateToken(identity: self::PHONE, token: self::CODE);

        $this->withSession([self::CAPTCHA_SESSION_KEY => self::CAPTCHA_PHRASE])
            ->post(route('customer.auth.login.verify-account.submit'), [
                'identity' => base64_encode(self::PHONE),
                'token' => self::CODE,
                'default_captcha_value' => self::CAPTCHA_PHRASE,
            ])
            ->assertRedirect();

        $this->assertGuest('customer');
    }

    public function test_an_active_customer_is_signed_in_by_a_login_otp(): void
    {
        $customer = $this->customerWithPhone(isActive: 1);
        app(VerificationService::class)->updateOrCreateToken(identity: self::PHONE, token: self::CODE);

        $this->withSession([self::CAPTCHA_SESSION_KEY => self::CAPTCHA_PHRASE])
            ->post(route('customer.auth.login.verify-account.submit'), [
                'identity' => base64_encode(self::PHONE),
                'token' => self::CODE,
                'default_captcha_value' => self::CAPTCHA_PHRASE,
            ])
            ->assertRedirect();

        $this->assertAuthenticatedAs($customer, 'customer');
    }

    public function test_the_update_info_step_does_not_sign_in_an_existing_customer_without_a_verified_code(): void
    {
        $customer = $this->customerWithPhone(isActive: 1);

        $this->withSession([self::CAPTCHA_SESSION_KEY => self::CAPTCHA_PHRASE])
            ->post(route('customer.auth.login.update-info'), [
                'identity' => base64_encode(self::PHONE),
                'name' => 'Someone Else',
                'default_captcha_value' => self::CAPTCHA_PHRASE,
            ])
            ->assertRedirect();

        $this->assertGuest('customer');
        $this->assertSame('Blocked', $customer->refresh()->l_name);
    }

    public function test_the_update_info_step_completes_the_profile_after_a_verified_code(): void
    {
        $customer = $this->customerWithPhone(isActive: 1);
        $customer->forceFill(['name' => null])->save();
        app(VerificationService::class)->updateOrCreateToken(identity: self::PHONE, token: self::CODE);
        $updateInfoUrl = route('customer.auth.login.update-info', ['identity' => base64_encode(self::PHONE)]);

        $this->withSession([self::CAPTCHA_SESSION_KEY => self::CAPTCHA_PHRASE])
            ->post(route('customer.auth.login.verify-account.submit'), [
                'identity' => base64_encode(self::PHONE),
                'token' => self::CODE,
                'default_captcha_value' => self::CAPTCHA_PHRASE,
            ])
            ->assertRedirect($updateInfoUrl);

        $this->withSession([self::CAPTCHA_SESSION_KEY => self::CAPTCHA_PHRASE])
            ->post(route('customer.auth.login.update-info'), [
                'identity' => base64_encode(self::PHONE),
                'name' => 'Otp Completed',
                'default_captcha_value' => self::CAPTCHA_PHRASE,
            ])
            ->assertRedirect();

        $this->assertAuthenticatedAs($customer, 'customer');
        $this->assertSame('Completed', $customer->refresh()->l_name);
    }

    public function test_the_update_info_page_is_refused_without_a_verified_code(): void
    {
        $this->customerWithPhone(isActive: 1);

        $this->get(route('customer.auth.login.update-info', ['identity' => base64_encode(self::PHONE)]))
            ->assertRedirect(route('customer.auth.login'));
    }

    public function test_the_admin_status_toggle_blocks_a_customer_and_revokes_their_api_tokens(): void
    {
        Event::fake();
        $customer = $this->customerWithPhone(isActive: 1);
        DB::table('oauth_access_tokens')->insert([
            'id' => 'blocked-customer-test-token',
            'user_id' => $customer->id,
            'client_id' => DB::table('oauth_clients')->value('id') ?? 1,
            'name' => 'test',
            'scopes' => '[]',
            'revoked' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->post(route('admin.people.customer.status-update'), ['id' => $customer->id])
            ->assertOk()
            ->assertJsonStructure(['message']);

        $this->assertSame(0, (int) $customer->refresh()->is_active);
        $this->assertFalse(DB::table('oauth_access_tokens')->where('user_id', $customer->id)->exists());

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->post(route('admin.people.customer.status-update'), ['id' => $customer->id, 'is_active' => 1])
            ->assertOk();

        $this->assertSame(1, (int) $customer->refresh()->is_active);
    }

    private function customerWithPhone(int $isActive): User
    {
        return User::query()->forceCreate([
            'name' => 'Otp Blocked',
            'f_name' => 'Otp',
            'l_name' => 'Blocked',
            'email' => 'otp-blocked-customer@example.test',
            'phone' => self::PHONE,
            'password' => Hash::make('old-password-1'),
            'is_active' => $isActive,
            'is_phone_verified' => 1,
        ]);
    }

    private function bootStorefrontViewData(): void
    {
        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }
}
