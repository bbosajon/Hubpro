<?php

namespace Tests\Feature\Auth;

use App\Events\OtpSmsEvent;
use App\Exceptions\OtpDeliveryFailedException;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Listeners\OtpSmsListener;
use App\Models\BusinessSetting;
use App\Models\LoginSetup;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\PasswordReset;
use App\Models\PhoneOrEmailVerification;
use App\Models\Seller;
use App\Models\Setting;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\LoginSetupService;
use App\Services\New\SettingService;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OtpSmsDispatchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PHONE = '+8801900000077';

    private const VENDOR_PHONE = '+8801900000078';

    private const CAPTCHA_PHRASE = 'abcd';

    private const RESEND_WAIT_SECONDS = 300;

    private const SEND_FAILED_MESSAGE = "Couldn't send the code, try again";

    private const CAPTCHA_SESSION_KEYS = ['default_recaptcha_id_customer_auth', 'default_recaptcha_id_vendor_forgot_password'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->bootStorefrontViewData();
        $this->bootActiveTheme();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        config(['app.mode' => 'live']);

        BusinessSetting::query()->updateOrInsert(['type' => 'otp_resend_time'], ['value' => 0]);
        BusinessSetting::query()->where('type', 'firebase_otp_verification')->delete();
        BusinessSetting::query()->where('type', 'recaptcha')->update(['value' => json_encode(['status' => 0])]);
        forgetWebConfig();
        AppCache::forgetAll();
        $this->app['cache']->flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_api_otp_send_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->postJson('/api/v6/auth/otp/send', ['identity' => self::PHONE])->assertOk();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_api_otp_send_refuses_without_a_gateway_and_queues_nothing(): void
    {
        $this->smsGateway(active: false);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->postJson('/api/v6/auth/otp/send', ['identity' => self::PHONE])->assertStatus(503);

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_the_login_by_otp_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->loginSetup(phoneVerification: false);
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson('/customer/auth/login', ['login_type' => 'otp-login', 'phone' => self::PHONE])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_login_by_otp_refuses_without_a_gateway_and_queues_nothing(): void
    {
        $this->smsGateway(active: false);
        $this->loginSetup(phoneVerification: false);
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson('/customer/auth/login', ['login_type' => 'otp-login', 'phone' => self::PHONE])
            ->assertOk()
            ->assertJsonPath('status', 'error');

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_the_verify_page_resend_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->loginSetup(phoneVerification: true);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson(route('customer.auth.resend-otp-code'), ['identity' => base64_encode(self::PHONE)])->assertOk();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_verify_page_resend_refuses_without_a_gateway_and_queues_nothing(): void
    {
        $this->smsGateway(active: false);
        $this->loginSetup(phoneVerification: true);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson(route('customer.auth.resend-otp-code'), ['identity' => base64_encode(self::PHONE)])
            ->assertOk()
            ->assertJsonPath('status', 0);

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_the_registration_resend_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->loginSetup(phoneVerification: true);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->withSession($this->issuedCaptcha())->post(route('customer.auth.resend-otp'), [
            'identity' => base64_encode(self::PHONE),
            'type' => base64_encode('phone_verification'),
            'default_captcha_value' => self::CAPTCHA_PHRASE,
        ])->assertRedirect();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_registration_resend_refuses_without_a_gateway_and_queues_nothing(): void
    {
        $this->smsGateway(active: false);
        $this->loginSetup(phoneVerification: true);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->withSession($this->issuedCaptcha())->post(route('customer.auth.resend-otp'), [
            'identity' => base64_encode(self::PHONE),
            'type' => base64_encode('phone_verification'),
            'default_captcha_value' => self::CAPTCHA_PHRASE,
        ])->assertRedirect();

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_the_vendor_password_reset_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->vendor();
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson(route('vendor.auth.forgot-password.'), [
            'identity' => self::VENDOR_PHONE,
            'verification_by' => 'phone',
        ]);

        Event::assertDispatchedTimes(OtpSmsEvent::class, 1);
        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === self::VENDOR_PHONE
            && hash('sha256', $event->otp) === (string) PasswordReset::query()->where('identity', self::VENDOR_PHONE)->value('token'));
    }

    public function test_the_vendor_password_reset_refuses_without_a_gateway_and_queues_nothing(): void
    {
        $this->smsGateway(active: false);
        $this->vendor();
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson(route('vendor.auth.forgot-password.'), [
            'identity' => self::VENDOR_PHONE,
            'verification_by' => 'phone',
        ])->assertJsonStructure(['error']);

        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_the_storefront_digital_download_resend_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $orderDetailId = $this->digitalOrderDetail();
        Event::fake([OtpSmsEvent::class]);

        $this->postJson(route('digital-product-download-otp-reset'), ['order_details_id' => $orderDetailId])
            ->assertOk()
            ->assertJsonPath('sms_status', 1);

        Event::assertDispatchedTimes(OtpSmsEvent::class, 1);
        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === self::PHONE
            && $event->otp === (string) DB::table('digital_product_otp_verifications')->where('identity', self::PHONE)->value('token'));
    }

    public function test_the_storefront_digital_download_resend_reports_no_sms_without_a_gateway(): void
    {
        $this->smsGateway(active: false);
        $orderDetailId = $this->digitalOrderDetail();
        Event::fake([OtpSmsEvent::class]);

        $this->postJson(route('digital-product-download-otp-reset'), ['order_details_id' => $orderDetailId])
            ->assertOk()
            ->assertJsonPath('sms_status', 0);

        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_the_api_digital_download_otp_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $orderDetailId = $this->digitalOrderDetail();
        $this->actingAsCustomer(User::query()->where('phone', self::PHONE)->firstOrFail());
        Event::fake([OtpSmsEvent::class]);

        $this->postJson("/api/v6/customer/order-items/{$orderDetailId}/download/otp")->assertOk();

        Event::assertDispatchedTimes(OtpSmsEvent::class, 1);
        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === self::PHONE
            && $event->otp === (string) DB::table('digital_product_otp_verifications')->where('identity', self::PHONE)->value('token'));
    }

    public function test_the_api_digital_download_otp_queues_nothing_without_a_gateway(): void
    {
        $this->smsGateway(active: false);
        $orderDetailId = $this->digitalOrderDetail();
        $this->actingAsCustomer(User::query()->where('phone', self::PHONE)->firstOrFail());
        Event::fake([OtpSmsEvent::class]);

        $this->postJson("/api/v6/customer/order-items/{$orderDetailId}/download/otp");

        Event::assertNotDispatched(OtpSmsEvent::class);
    }

    public function test_the_unverified_manual_login_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->loginSetup(phoneVerification: true);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson('/customer/auth/login', $this->manualLoginPayload())->assertOk();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_unverified_manual_login_queues_nothing_without_a_gateway(): void
    {
        $this->smsGateway(active: false);
        $this->loginSetup(phoneVerification: true);
        $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson('/customer/auth/login', $this->manualLoginPayload())->assertOk();

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_the_registration_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->loginSetup(phoneVerification: true);
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson('/customer/auth/sign-up', $this->registrationPayload())->assertOk();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_registration_queues_nothing_without_a_gateway(): void
    {
        $this->smsGateway(active: false);
        $this->loginSetup(phoneVerification: true);
        Event::fake([OtpSmsEvent::class]);

        $this->ajaxJson('/customer/auth/sign-up', $this->registrationPayload())->assertOk();

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_the_social_approval_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->loginSetup(phoneVerification: true);
        $customer = $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->withSession(['social_login_new_customer' => ['email' => $customer->email, 'login_medium' => 'google', 'social_id' => '1'], 'social_login_email_verified' => true])
            ->get(route('customer.auth.social-login-confirmation', ['identity' => base64_encode($customer->email), 'status' => 'approve']))
            ->assertRedirect();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_social_approval_queues_nothing_without_a_gateway(): void
    {
        $this->smsGateway(active: false);
        $this->loginSetup(phoneVerification: true);
        $customer = $this->customer();
        Event::fake([OtpSmsEvent::class]);

        $this->withSession(['social_login_new_customer' => ['email' => $customer->email, 'login_medium' => 'google', 'social_id' => '1'], 'social_login_email_verified' => true])
            ->get(route('customer.auth.social-login-confirmation', ['identity' => base64_encode($customer->email), 'status' => 'approve']))
            ->assertRedirect();

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_the_social_phone_confirmation_queues_the_persisted_code_when_a_gateway_is_active(): void
    {
        $this->smsGateway(active: true);
        $this->loginSetup(phoneVerification: true);
        Event::fake([OtpSmsEvent::class]);

        $this->withSession(['social_login_new_customer' => $this->pendingSocialAccount()])
            ->post(route('customer.auth.social-login-confirmation.update'), $this->socialPhonePayload())
            ->assertRedirect();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_the_social_phone_confirmation_queues_nothing_without_a_gateway(): void
    {
        $this->smsGateway(active: false);
        $this->loginSetup(phoneVerification: true);
        Event::fake([OtpSmsEvent::class]);

        $this->withSession(['social_login_new_customer' => $this->pendingSocialAccount()])
            ->post(route('customer.auth.social-login-confirmation.update'), $this->socialPhonePayload())
            ->assertRedirect();

        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_a_failed_api_otp_send_answers_send_failed_and_lets_the_customer_resend_at_once(): void
    {
        $this->smsGateway(active: true);
        $this->resendWait(seconds: self::RESEND_WAIT_SECONDS);
        $this->customer();
        $this->failingSmsGateway();

        $this->postJson('/api/v6/auth/otp/send', ['identity' => self::PHONE])
            ->assertStatus(503)
            ->assertJsonPath('identical_code', 'otp_send_failed_503');

        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());

        Event::fake([OtpSmsEvent::class]);

        $this->postJson('/api/v6/auth/otp/send', ['identity' => self::PHONE])->assertOk();

        $this->assertOtpQueuedOnceWithStoredCode(phone: self::PHONE);
    }

    public function test_a_failed_login_by_otp_send_shows_the_retry_message_and_stores_no_code(): void
    {
        $this->smsGateway(active: true);
        $this->resendWait(seconds: self::RESEND_WAIT_SECONDS);
        $this->loginSetup(phoneVerification: false);
        $this->failingSmsGateway();

        $this->ajaxJson('/customer/auth/login', ['login_type' => 'otp-login', 'phone' => self::PHONE])
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', self::SEND_FAILED_MESSAGE);

        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_a_failed_verify_page_resend_shows_the_retry_message_and_keeps_the_resend_open(): void
    {
        $this->smsGateway(active: true);
        $this->resendWait(seconds: self::RESEND_WAIT_SECONDS);
        $this->loginSetup(phoneVerification: true);
        $this->customer();
        $this->failingSmsGateway();

        $this->ajaxJson(route('customer.auth.resend-otp-code'), ['identity' => base64_encode(self::PHONE)])
            ->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('message', self::SEND_FAILED_MESSAGE);

        $this->assertNull(PhoneOrEmailVerification::query()->where('phone_or_email', self::PHONE)->first());
    }

    public function test_a_failed_api_password_reset_send_answers_send_failed_and_stores_no_code(): void
    {
        $this->smsGateway(active: true);
        $this->resendWait(seconds: self::RESEND_WAIT_SECONDS);
        $this->customer();
        $this->failingSmsGateway();

        $this->postJson('/api/v6/auth/password/forgot', ['identity' => self::PHONE])
            ->assertStatus(503)
            ->assertJsonPath('identical_code', 'otp_send_failed_503');

        $this->assertNull(PasswordReset::query()->where('identity', self::PHONE)->first());
    }

    public function test_a_failed_vendor_password_reset_send_shows_the_retry_message_and_stores_no_code(): void
    {
        $this->smsGateway(active: true);
        $this->vendor();
        $this->failingSmsGateway();

        $this->ajaxJson(route('vendor.auth.forgot-password.'), [
            'identity' => self::VENDOR_PHONE,
            'verification_by' => 'phone',
        ])->assertJsonPath('error', self::SEND_FAILED_MESSAGE);

        $this->assertNull(PasswordReset::query()->where('identity', self::VENDOR_PHONE)->first());
    }

    public function test_a_failed_digital_download_resend_shows_the_retry_message_and_stores_no_code(): void
    {
        $this->smsGateway(active: true);
        $orderDetailId = $this->digitalOrderDetail();
        $this->failingSmsGateway();

        $this->withSession(['local' => 'en'])
            ->postJson(route('digital-product-download-otp-reset'), ['order_details_id' => $orderDetailId])
            ->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('sms_status', 0)
            ->assertJsonPath('message', self::SEND_FAILED_MESSAGE);

        $this->assertFalse(DB::table('digital_product_otp_verifications')->where('identity', self::PHONE)->exists());
    }

    private function failingSmsGateway(): void
    {
        $this->app->instance(OtpSmsListener::class, new class
        {
            public function handle(OtpSmsEvent $event): void
            {
                throw new OtpDeliveryFailedException('OTP SMS gateway reported a failure');
            }
        });
    }

    private function resendWait(int $seconds): void
    {
        BusinessSetting::query()->updateOrInsert(['type' => 'otp_resend_time'], ['value' => $seconds]);
        forgetWebConfig();
        AppCache::forgetAll();
    }

    private function pendingSocialAccount(): array
    {
        return ['email' => 'otp-sms-social@example.test', 'name' => 'Social', 'f_name' => 'Social', 'login_medium' => 'google', 'social_id' => 'social-1'];
    }

    private function socialPhonePayload(): array
    {
        return ['identity' => base64_encode('otp-sms-social@example.test'), 'phone' => self::PHONE, 'name' => 'Social'];
    }

    private function manualLoginPayload(): array
    {
        return ['login_type' => 'manual-login', 'user_identity' => self::PHONE, 'password' => 'old-password-1'];
    }

    private function registrationPayload(): array
    {
        return [
            'f_name' => 'Otp',
            'l_name' => 'Customer',
            'email' => 'otp-sms-new@example.test',
            'phone' => self::PHONE,
            'password' => 'new-password-1',
            'con_password' => 'new-password-1',
        ];
    }

    private function ajaxJson(string $uri, array $data): TestResponse
    {
        return $this->withSession([...$this->issuedCaptcha(), 'local' => 'en'])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson($uri, [...$data, 'default_captcha_value' => self::CAPTCHA_PHRASE]);
    }

    private function issuedCaptcha(): array
    {
        return array_fill_keys(self::CAPTCHA_SESSION_KEYS, self::CAPTCHA_PHRASE);
    }

    private function assertOtpQueuedOnceWithStoredCode(string $phone): void
    {
        $storedCode = (string) PhoneOrEmailVerification::query()->where('phone_or_email', $phone)->value('token');

        $this->assertNotSame('', $storedCode);

        Event::assertDispatchedTimes(OtpSmsEvent::class, 1);
        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === $phone && $event->otp === $storedCode);
    }

    private function smsGateway(bool $active): void
    {
        $service = Mockery::mock(SettingService::class, [new Setting])->makePartial();
        $service->shouldReceive('hasCachedActiveSmsGateway')->andReturn($active);

        $this->app->instance(SettingService::class, $service);
    }

    private function loginSetup(bool $phoneVerification): void
    {
        $service = Mockery::mock(LoginSetupService::class, [new LoginSetup])->makePartial();
        $service->shouldReceive('getLoginOptions')->andReturn([
            LoginSetupService::LOGIN_OPTION_OTP => 1,
            LoginSetupService::LOGIN_OPTION_MANUAL => 1,
        ]);
        $service->shouldReceive('requiredVerificationChannel')->andReturn($phoneVerification ? LoginSetupService::CHANNEL_PHONE : null);
        $service->shouldReceive('isVerificationRequired')->andReturnUsing(
            fn (string $channel): bool => $phoneVerification && $channel === LoginSetupService::CHANNEL_PHONE,
        );

        $this->app->instance(LoginSetupService::class, $service);
    }

    private function customer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Otp Customer',
            'f_name' => 'Otp',
            'l_name' => 'Customer',
            'email' => 'otp-sms-customer@example.test',
            'phone' => self::PHONE,
            'password' => Hash::make('old-password-1'),
            'is_active' => 1,
            'is_phone_verified' => 0,
        ]);
    }

    private function vendor(): Seller
    {
        return Seller::query()->forceCreate([
            'f_name' => 'Otp',
            'l_name' => 'Vendor',
            'phone' => self::VENDOR_PHONE,
            'email' => 'otp-sms-vendor@example.test',
            'password' => Hash::make('old-password-1'),
            'status' => 'approved',
        ]);
    }

    private function digitalOrderDetail(): int
    {
        $customer = User::query()->where('phone', self::PHONE)->first() ?? $this->customer();

        $order = Order::query()->forceCreate([
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'customer_type' => 'customer',
            'payment_status' => 'paid',
            'order_status' => 'delivered',
            'shipping_address_data' => ['contact_person_name' => 'Otp', 'email' => $customer->email, 'phone' => self::PHONE],
        ]);

        return (int) OrderDetail::query()->forceCreate([
            'order_id' => $order->id,
            'product_id' => 1,
            'qty' => 1,
            'price' => 1,
            'digital_file_after_sell' => 'file.pdf',
        ])->id;
    }

    private function bootStorefrontViewData(): void
    {
        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function bootActiveTheme(): void
    {
        $themePath = base_path('resources/themes/'.config('app.theme'));

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);
    }
}
