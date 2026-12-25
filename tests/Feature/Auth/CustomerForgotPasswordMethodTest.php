<?php

namespace Tests\Feature\Auth;

use App\Enums\EmailTemplateKey;
use App\Enums\UserType;
use App\Events\OtpSmsEvent;
use App\Events\PasswordResetEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\BusinessSetting;
use App\Models\PasswordReset;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerForgotPasswordMethodTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const API_ENDPOINT = 'api/v6/auth/password/forgot';

    private const CAPTCHA_SESSION_KEY = 'default_recaptcha_id_customer_auth';

    private const CAPTCHA_PHRASE = 'ab12';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['app.mode' => 'live']);
        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class, ThrottleRequests::class]);

        $this->putSetting(type: 'otp_resend_time', value: 0);
        $this->putSetting(type: 'recaptcha', value: json_encode(['status' => 0, 'site_key' => '', 'secret_key' => '']));
        $this->putSetting(type: 'firebase_otp_verification', value: json_encode(['status' => 0]));
        $this->putSetting(type: 'mail_config', value: json_encode(['status' => 1]));
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_admin_saves_the_customer_forgot_password_method(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.settings.business-settings.customer-settings'), [BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD => 'email'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('email', $this->storedMethod());
    }

    public function test_the_admin_cannot_save_an_unknown_forgot_password_method(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'phone');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.settings.business-settings.customer-settings'), [BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD => 'pigeon'])
            ->assertSessionHasErrors(BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD);

        $this->assertSame('phone', $this->storedMethod());
    }

    public function test_saving_other_customer_settings_keeps_the_forgot_password_method(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'email');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.settings.business-settings.customer-settings'), ['customer_wallet' => 1])
            ->assertRedirect();

        $this->assertSame('email', $this->storedMethod());
    }

    public function test_the_web_email_method_mails_a_reset_link_that_resets_the_password(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'email');
        $customer = $this->customer();
        Event::fake([PasswordResetEvent::class, OtpSmsEvent::class]);

        $this->sendWebResetRequest(identity: $customer->email)->assertRedirect();

        $resetUrl = null;
        Event::assertDispatched(PasswordResetEvent::class, function (PasswordResetEvent $event) use ($customer, &$resetUrl): bool {
            $resetUrl = $event->data['passwordResetURL'];

            return $event->email === $customer->email
                && $event->data['userType'] === 'customer'
                && $event->data['templateName'] === EmailTemplateKey::FORGET_PASSWORD;
        });
        Event::assertNotDispatched(OtpSmsEvent::class);

        parse_str((string) parse_url($resetUrl, PHP_URL_QUERY), $query);
        $this->assertSame($customer->email, base64_decode($query['identity']));

        $this->post(route('customer.auth.password-recovery'), [
            'identity' => $query['identity'],
            'reset_token' => $query['token'],
            'password' => 'New@pass12345',
            'confirm_password' => 'New@pass12345',
        ])->assertRedirect('/');

        $this->assertTrue(Hash::check('New@pass12345', $customer->refresh()->password));
        $this->assertFalse(PasswordReset::query()->where(['identity' => $customer->email, 'user_type' => UserType::CUSTOMER])->exists());
    }

    public function test_the_web_email_method_sends_nothing_for_an_unknown_email(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'email');
        Event::fake([PasswordResetEvent::class, OtpSmsEvent::class]);

        $this->sendWebResetRequest(identity: 'nobody-'.Str::random(6).'@example.test')->assertRedirect();

        Event::assertNotDispatched(PasswordResetEvent::class);
    }

    public function test_the_web_phone_method_still_sends_an_sms_code(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'phone');
        $customer = $this->customer();
        Event::fake([PasswordResetEvent::class, OtpSmsEvent::class]);

        $this->sendWebResetRequest(identity: $customer->phone)->assertRedirect();

        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === $customer->phone);
        Event::assertNotDispatched(PasswordResetEvent::class);
    }

    public function test_the_api_email_method_mails_a_reset_link_and_sends_no_sms(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'email');
        $customer = $this->customer();
        Event::fake([PasswordResetEvent::class, OtpSmsEvent::class]);

        $this->postJson(self::API_ENDPOINT, ['identity' => $customer->email])
            ->assertOk()
            ->assertJsonPath('identical_code', 'password_reset_link_sent_200')
            ->assertJsonPath('content.channel', 'email');

        Event::assertDispatched(PasswordResetEvent::class, fn (PasswordResetEvent $event): bool => $event->email === $customer->email
            && str_contains($event->data['passwordResetURL'], 'identity='.urlencode(base64_encode($customer->email))));
        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertTrue(PasswordReset::query()->where(['identity' => $customer->email, 'user_type' => UserType::CUSTOMER])->whereNotNull('expires_at')->exists());
    }

    public function test_the_api_email_method_answers_503_when_no_mail_service_is_active(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'email');
        $this->putSetting(type: 'mail_config', value: json_encode(['status' => 0]));
        $this->putSetting(type: 'mail_config_sendgrid', value: json_encode(['status' => 0]));
        $customer = $this->customer();

        $this->postJson(self::API_ENDPOINT, ['identity' => $customer->email])
            ->assertStatus(503)
            ->assertJsonPath('identical_code', 'otp_send_failed_503');

        $this->assertFalse(PasswordReset::query()->where(['identity' => $customer->email, 'user_type' => UserType::CUSTOMER])->exists());
    }

    public function test_the_api_email_method_answers_503_for_a_customer_without_an_email(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'email');
        $customer = $this->customer();
        $customer->forceFill(['email' => null])->save();

        $this->postJson(self::API_ENDPOINT, ['identity' => $customer->phone])
            ->assertStatus(503)
            ->assertJsonPath('identical_code', 'account_email_missing_503');
    }

    public function test_the_api_phone_method_still_sends_an_sms_code(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'phone');
        $customer = $this->customer();
        Event::fake([PasswordResetEvent::class, OtpSmsEvent::class]);

        $this->postJson(self::API_ENDPOINT, ['identity' => $customer->phone])
            ->assertOk()
            ->assertJsonPath('identical_code', 'otp_sent_200')
            ->assertJsonPath('content.channel', 'phone');

        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === $customer->phone);
        Event::assertNotDispatched(PasswordResetEvent::class);
    }

    public function test_the_config_endpoint_reports_the_customer_forgot_password_method(): void
    {
        $this->putSetting(type: BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD, value: 'email');

        $this->getJson('api/v6/config')
            ->assertOk()
            ->assertJsonPath('content.authentication.customer.forgot_password_method', 'email')
            ->assertJsonPath('content.authentication.customer.forgot_password_sms_method', 'sms');
    }

    private function sendWebResetRequest(string $identity): TestResponse
    {
        return $this->withSession([self::CAPTCHA_SESSION_KEY => self::CAPTCHA_PHRASE])
            ->post(route('customer.auth.forgot-password'), [
                'identity' => $identity,
                'default_captcha_value' => self::CAPTCHA_PHRASE,
            ]);
    }

    private function putSetting(string $type, mixed $value): void
    {
        BusinessSetting::query()->updateOrInsert(['type' => $type], ['value' => $value]);
        forgetWebConfig();
        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    private function storedMethod(): ?string
    {
        return BusinessSetting::query()->where('type', BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD)->value('value');
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function customer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Reset Customer',
            'f_name' => 'Reset',
            'l_name' => 'Customer',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('Old@pass12345'),
            'is_active' => 1,
        ]);
    }
}
