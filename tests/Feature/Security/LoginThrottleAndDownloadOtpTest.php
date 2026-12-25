<?php

namespace Tests\Feature\Security;

use App\Builder\OrderActionsProvider;
use App\Events\DigitalProductOtpVerificationEvent;
use App\Events\OtpSmsEvent;
use App\Models\DigitalProductOtpVerification;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Auth\VendorAuthService;
use App\Services\New\BusinessSettingService;
use App\Services\New\DigitalProductOtpVerificationService;
use App\Services\New\RecaptchaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LoginThrottleAndDownloadOtpTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IDENTITY = 'otp-lock-test@example.com';

    private const AUTH_BACKSTOP_MARGIN = 10;

    private OrderDetail $orderDetail;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->orderDetail = $this->requireFixture(
            OrderDetail::query()->whereIn('order_id', Order::query()->where('is_guest', 0)->select('id'))->orderBy('id')->first(),
            'order line of a registered customer',
        );
    }

    private function service(): DigitalProductOtpVerificationService
    {
        return app(DigitalProductOtpVerificationService::class);
    }

    private function storeCode(int $code = 123456): void
    {
        $this->service()->storeTokenForIdentities(orderDetailId: $this->orderDetail->id, identities: [self::IDENTITY], token: $code);
    }

    private function setPaymentStatus(string $status): void
    {
        Order::query()->whereKey($this->orderDetail->order_id)->update(['payment_status' => $status]);
    }

    private function verifyOnWeb(string $otp)
    {
        return $this->postJson('digital-product-download-otp-verify', [
            'order_details_id' => $this->orderDetail->id,
            'otp' => $otp,
        ]);
    }

    public function test_generated_codes_are_six_digits(): void
    {
        foreach (range(1, 50) as $ignored) {
            $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $this->service()->generateCode());
        }
    }

    public function test_a_stored_code_expires(): void
    {
        $this->storeCode();

        DigitalProductOtpVerification::query()->where('order_details_id', $this->orderDetail->id)->update(['expires_at' => now()->subSecond()]);

        $this->assertSame(DigitalProductOtpVerificationService::REASON_INCORRECT, $this->service()->verifyCode($this->orderDetail->id, '123456'));
    }

    public function test_verification_locks_after_the_configured_failures_and_survives_a_cache_flush(): void
    {
        $this->storeCode();

        foreach (range(1, 5) as $ignored) {
            $this->assertSame(DigitalProductOtpVerificationService::REASON_INCORRECT, $this->service()->verifyCode($this->orderDetail->id, '000000'));
        }

        Cache::flush();

        $this->assertSame(DigitalProductOtpVerificationService::REASON_LOCKED, $this->service()->verifyCode($this->orderDetail->id, '123456'));
        $this->assertGreaterThan(0, $this->service()->getBlockedSeconds($this->orderDetail->id));
    }

    public function test_a_lock_is_released_after_the_block_time(): void
    {
        $this->storeCode();

        foreach (range(1, 5) as $ignored) {
            $this->service()->verifyCode($this->orderDetail->id, '000000');
        }

        DigitalProductOtpVerification::query()->where('order_details_id', $this->orderDetail->id)->update(['temp_block_time' => now()->subDay()]);

        $this->assertNull($this->service()->verifyCode($this->orderDetail->id, '123456'));
    }

    public function test_web_verification_is_refused_for_an_unpaid_order(): void
    {
        $this->setPaymentStatus('unpaid');
        $this->storeCode();

        $this->verifyOnWeb('123456')->assertOk()->assertJson(['status' => 0]);

        $this->assertDatabaseHas('digital_product_otp_verifications', ['order_details_id' => $this->orderDetail->id, 'token' => '123456']);
    }

    private function sendOtpOnApi(?User $customer = null)
    {
        if ($customer !== null) {
            Passport::actingAs($customer, [], 'api');
        }

        return $this->postJson('api/v6/customer/order-items/'.$this->orderDetail->id.'/download/otp');
    }

    private function orderOwner(): User
    {
        return User::query()->findOrFail($this->orderDetail->order->customer_id);
    }

    public function test_api_send_otp_is_refused_for_an_unpaid_order_and_writes_no_code(): void
    {
        $this->setPaymentStatus('unpaid');

        $this->sendOtpOnApi($this->orderOwner())->assertStatus(403)->assertJsonPath('identical_code', 'digital_download_payment_unconfirmed_403');

        $this->assertDatabaseMissing('digital_product_otp_verifications', ['order_details_id' => $this->orderDetail->id]);
    }

    public function test_api_send_otp_passes_the_payment_check_for_a_paid_order(): void
    {
        $this->setPaymentStatus('paid');
        Event::fake([DigitalProductOtpVerificationEvent::class, OtpSmsEvent::class]);

        $response = $this->sendOtpOnApi($this->orderOwner());

        $this->assertNotSame('digital_download_payment_unconfirmed_403', $response->json('identical_code'));
        $this->assertNotSame('order_not_found_404', $response->json('identical_code'));
    }

    public function test_api_send_otp_is_refused_for_a_customer_who_does_not_own_the_order(): void
    {
        $this->setPaymentStatus('paid');
        $stranger = User::query()->where('id', '!=', $this->orderDetail->order->customer_id)->firstOrFail();

        $this->sendOtpOnApi($stranger)->assertNotFound();

        $this->assertDatabaseMissing('digital_product_otp_verifications', ['order_details_id' => $this->orderDetail->id]);
    }

    public function test_web_resend_is_refused_for_an_unpaid_order_and_writes_no_code(): void
    {
        $this->setPaymentStatus('unpaid');

        $this->postJson('digital-product-download-otp-reset', ['order_details_id' => $this->orderDetail->id])
            ->assertOk()->assertJson(['status' => 0]);

        $this->assertDatabaseMissing('digital_product_otp_verifications', ['order_details_id' => $this->orderDetail->id]);
    }

    public function test_web_verification_locks_after_wrong_codes(): void
    {
        $this->setPaymentStatus('paid');
        $this->storeCode();

        foreach (range(1, 5) as $ignored) {
            $this->verifyOnWeb('000000')->assertOk()->assertJson(['status' => 0]);
        }

        $this->verifyOnWeb('123456')->assertStatus(429)->assertJson(['status' => 0]);
    }

    public function test_web_verification_with_the_right_code_consumes_it_for_a_paid_order(): void
    {
        $this->setPaymentStatus('paid');
        $this->storeCode();

        $this->verifyOnWeb('123456')->assertOk();

        $this->assertDatabaseMissing('digital_product_otp_verifications', ['order_details_id' => $this->orderDetail->id]);
    }

    public function test_a_verified_download_returns_a_short_lived_signed_link_and_not_a_storage_url(): void
    {
        $fileName = $this->attachDigitalFile();
        $this->setPaymentStatus('paid');
        $this->storeCode();

        try {
            $filePath = $this->verifyOnWeb('123456')->assertOk()->assertJson(['status' => 1, 'file_name' => $fileName])->json('file_path');

            $this->assertStringContainsString('digital-product-download-file/'.$this->orderDetail->id, $filePath);
            $this->assertStringContainsString('signature=', $filePath);
            $this->assertStringNotContainsString('storage/product/digital-product', $filePath);
            $this->get($filePath)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename='.$fileName);
        } finally {
            Storage::disk('public')->delete('product/digital-product/'.$fileName);
        }
    }

    public function test_the_digital_file_route_refuses_an_unsigned_or_tampered_link(): void
    {
        $fileName = $this->attachDigitalFile();
        $this->setPaymentStatus('paid');

        try {
            $this->get(route('digital-product-download-file', ['id' => $this->orderDetail->id]))->assertForbidden();

            $signed = URL::temporarySignedRoute('digital-product-download-file', now()->addMinutes(5), ['id' => $this->orderDetail->id]);
            $this->get($signed.'x')->assertForbidden();
        } finally {
            Storage::disk('public')->delete('product/digital-product/'.$fileName);
        }
    }

    public function test_the_digital_file_route_refuses_an_expired_link_and_an_unpaid_order(): void
    {
        $fileName = $this->attachDigitalFile();

        try {
            $this->setPaymentStatus('paid');
            $expired = URL::temporarySignedRoute('digital-product-download-file', now()->subMinute(), ['id' => $this->orderDetail->id]);
            $this->get($expired)->assertForbidden();

            $this->setPaymentStatus('unpaid');
            $valid = URL::temporarySignedRoute('digital-product-download-file', now()->addMinutes(5), ['id' => $this->orderDetail->id]);
            $this->get($valid)->assertForbidden();
        } finally {
            Storage::disk('public')->delete('product/digital-product/'.$fileName);
        }
    }

    public function test_the_builder_digital_download_returns_a_signed_link_and_not_a_storage_url(): void
    {
        $fileName = $this->attachDigitalFile();
        $this->setPaymentStatus('paid');
        $customerId = 900941;
        Order::query()->whereKey($this->orderDetail->order_id)->update(['customer_id' => $customerId, 'is_guest' => 0]);

        try {
            $result = app(OrderActionsProvider::class)->downloadDigitalProduct(
                scope: null,
                orderDetailId: $this->orderDetail->id,
                customerId: $customerId,
                guestPhone: null,
            );

            $this->assertTrue($result['success'], json_encode($result));
            $this->assertSame($fileName, $result['file_name']);
            $this->assertStringContainsString('digital-product-download-file/'.$this->orderDetail->id, $result['file_path']);
            $this->assertStringContainsString('signature=', $result['file_path']);
            $this->assertStringContainsString('expires=', $result['file_path']);
            $this->assertStringNotContainsString('storage/product/digital-product', $result['file_path']);
            $this->get($result['file_path'])->assertOk();
            $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $result['file_path']))->assertForbidden();
        } finally {
            Storage::disk('public')->delete('product/digital-product/'.$fileName);
        }
    }

    private function attachDigitalFile(): string
    {
        $fileName = 'otp-test-'.Str::lower(Str::random(8)).'.txt';
        Storage::disk('public')->put('product/digital-product/'.$fileName, 'digital content');
        OrderDetail::query()->whereKey($this->orderDetail->id)->update([
            'digital_file_after_sell' => $fileName,
            'product_details' => json_encode(['digital_product_type' => 'ready_after_sell']),
        ]);

        return $fileName;
    }

    public function test_the_login_and_download_routes_are_throttled(): void
    {
        $expected = [
            'vendor/auth/login' => 'throttle:v6-auth-login',
            'customer/auth/login' => 'throttle:v6-auth-login',
            'customer/auth/sign-up' => 'throttle:v6-auth-write',
            'digital-product-download-otp-verify' => 'throttle:v6-auth-otp-verify',
            'digital-product-download-otp-reset' => 'throttle:v6-auth-otp-send',
            'api/v6/customer/order-items/{orderDetailId}/download/verify' => 'throttle:v6-auth-otp-verify',
            'api/v6/customer/order-items/{orderDetailId}/download/otp' => 'throttle:v6-auth-otp-send',
        ];

        foreach ($expected as $uri => $middleware) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($candidate) => $candidate->uri() === $uri && in_array('POST', $candidate->methods(), true));

            $this->assertNotNull($route, $uri);
            $this->assertContains($middleware, $route->gatherMiddleware(), $uri);
        }
    }

    public function test_the_customer_web_login_reaches_the_configured_lockout_before_the_route_backstop(): void
    {
        $this->pinLoginLockout(maxLoginHit: 3, blockSeconds: 120);
        $identity = 'lockout-'.uniqid().'@example.com';

        foreach (range(1, 3) as $ignored) {
            $this->manualWebLogin(identity: $identity)->assertOk()->assertJsonPath('status', 'error');
        }

        $lockout = $this->manualWebLogin(identity: $identity)->assertOk();
        $this->assertStringStartsWith('Too many attempts. Please try again after', (string) $lockout->json('message'));

        $backstop = 3 + self::AUTH_BACKSTOP_MARGIN;

        foreach (range(5, $backstop) as $ignored) {
            $this->assertStringStartsWith('Too many attempts. Please try again after', (string) $this->manualWebLogin(identity: $identity)->assertOk()->json('message'));
        }

        $this->manualWebLogin(identity: $identity)->assertStatus(429);
    }

    public function test_the_login_backstop_never_fires_before_a_higher_configured_lockout(): void
    {
        $this->pinLoginLockout(maxLoginHit: 10, blockSeconds: 120);
        $identity = 'lockout-high-'.uniqid().'@example.com';

        foreach (range(1, 10) as $ignored) {
            $this->manualWebLogin(identity: $identity)->assertOk()->assertJsonPath('status', 'error');
        }

        $this->assertStringStartsWith('Too many attempts. Please try again after', (string) $this->manualWebLogin(identity: $identity)->assertOk()->json('message'));
    }

    public function test_the_rendered_download_otp_partials_have_six_inputs(): void
    {
        $partials = [
            resource_path('themes/default/layouts/front-end/partials/_digital-product-order-otp-verify.blade.php'),
            resource_path('themes/theme_aster/theme-views/layouts/partials/modal/_digital-product-order-otp-verify.blade.php'),
        ];

        foreach ($partials as $partial) {
            $html = view()->file($partial, ['time_count' => 60, 'orderDetailID' => $this->orderDetail->id])->render();

            $this->assertSame(6, substr_count($html, 'name="opt-field[]"'), $partial);
        }

        $this->assertStringContainsString('otp_value.length === 6', file_get_contents(resource_path('themes/theme_aster/public/assets/js/tracking-page.js')));
        $this->assertStringContainsString('otp_value.length === 6', file_get_contents(public_path('assets/front-end/js/tracking.js')));
    }

    public function test_web_login_limits_are_separate_per_user_identity_from_the_same_ip(): void
    {
        $this->pinLoginLockout(maxLoginHit: 3, blockSeconds: 120);
        $first = 'limit-a-'.uniqid().'@example.com';
        $second = 'limit-b-'.uniqid().'@example.com';

        foreach (range(1, 3 + self::AUTH_BACKSTOP_MARGIN + 1) as $ignored) {
            $response = $this->manualWebLogin(identity: $first);
        }

        $response->assertStatus(429);

        $this->manualWebLogin(identity: $second)->assertOk()->assertJsonPath('status', 'error');
    }

    private function pinLoginLockout(int $maxLoginHit, int $blockSeconds): void
    {
        $settings = app(BusinessSettingService::class);
        $settings->updateOrInsert(params: ['type' => BusinessSettingService::MAXIMUM_LOGIN_HIT], data: ['value' => $maxLoginHit]);
        $settings->updateOrInsert(params: ['type' => BusinessSettingService::TEMPORARY_LOGIN_BLOCK_TIME], data: ['value' => $blockSeconds]);
        Cache::flush();
        $this->mock(RecaptchaService::class, fn ($mock) => $mock->shouldReceive('usableSettings')->andReturnArg(0)->getMock()->shouldReceive('verifyChallenge')->andReturn([
            'verified' => true,
            'reason' => null,
            'challenge' => RecaptchaService::CHALLENGE_IMAGE,
        ]));
    }

    private function manualWebLogin(string $identity)
    {
        return $this->withSession(['local' => 'en'])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('customer/auth/login', ['login_type' => 'manual-login', 'user_identity' => $identity, 'password' => 'wrong-password']);
    }

    public function test_the_vendor_web_login_is_blocked_after_failures(): void
    {
        $email = 'no-such-vendor@example.com';
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(RecaptchaService::class, fn ($mock) => $mock->shouldReceive('usableSettings')->andReturnArg(0)->getMock()->shouldReceive('verifyChallenge')->andReturn([
            'verified' => true,
            'reason' => null,
            'challenge' => RecaptchaService::CHALLENGE_IMAGE,
        ]));

        $maxAttempts = (int) app(BusinessSettingService::class)->getValueByType(type: 'maximum_login_hit', default: 5);
        $blockSeconds = (int) app(BusinessSettingService::class)->getValueByType(type: 'temporary_login_block_time', default: 600);

        foreach (range(1, $maxAttempts) as $ignored) {
            $this->post('vendor/auth/login', ['email' => $email, 'password' => 'wrong-password']);
        }

        $this->assertGreaterThan(0, app(VendorAuthService::class)->secondsUntilLoginAllowed($email, null, $maxAttempts, $blockSeconds));
    }

    private function approvedVendor(string $email, string $password = 'Right-pass-123'): Seller
    {
        return Seller::query()->create([
            'f_name' => 'Lock',
            'l_name' => 'Test',
            'phone' => '+1555'.random_int(1000000, 9999999),
            'email' => $email,
            'password' => bcrypt($password),
            'status' => 'approved',
        ]);
    }

    private function prepareVendorLogin(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(RecaptchaService::class, fn ($mock) => $mock->shouldReceive('usableSettings')->andReturnArg(0)->getMock()->shouldReceive('verifyChallenge')->andReturn([
            'verified' => true,
            'reason' => null,
            'challenge' => RecaptchaService::CHALLENGE_IMAGE,
        ]));
    }

    public function test_the_vendor_block_survives_a_cache_flush_and_variants_share_one_counter(): void
    {
        $this->prepareVendorLogin();
        $email = 'lock-'.Str::random(8).'@example.com';
        $this->approvedVendor($email);
        $maxAttempts = (int) app(BusinessSettingService::class)->getValueByType(type: 'maximum_login_hit', default: 5);
        $variants = array_map(fn (int $attempt): string => [$email, Str::upper($email), ' '.$email, $email.' '][$attempt % 4], range(1, $maxAttempts));

        foreach ($variants as $variant) {
            $this->post('vendor/auth/login', ['email' => $variant, 'password' => 'wrong-password']);
        }

        $vendor = Seller::query()->where('email', $email)->firstOrFail();
        $this->assertSame(1, (int) $vendor->is_temp_blocked);

        Cache::flush();

        $this->assertGreaterThan(0, app(VendorAuthService::class)->secondsUntilLoginAllowed($email, $vendor, $maxAttempts, 600));
        $this->post('vendor/auth/login', ['email' => $email, 'password' => 'Right-pass-123']);
        $this->assertGuest('seller');
    }

    public function test_the_unknown_identity_cache_counter_ignores_case_and_whitespace(): void
    {
        $service = app(VendorAuthService::class);

        foreach (['Ghost@x.com', 'ghost@x.com', ' ghost@x.com', 'GHOST@X.COM ', 'ghost@x.com'] as $variant) {
            $service->registerLoginFailure($variant, null, 5, 600);
        }

        $this->assertGreaterThan(0, $service->secondsUntilLoginAllowed(' Ghost@X.com', null, 5, 600));
        $service->clearLoginFailures('ghost@x.com', null);
    }

    public function test_a_correct_vendor_login_works_after_the_block_expires(): void
    {
        $this->prepareVendorLogin();
        $email = 'expire-'.Str::random(8).'@example.com';
        $vendor = $this->approvedVendor($email);
        $service = app(VendorAuthService::class);
        $settings = app(BusinessSettingService::class);
        $maxAttempts = (int) $settings->getValueByType(type: 'maximum_login_hit', default: 5);
        $blockSeconds = (int) $settings->getValueByType(type: 'temporary_login_block_time', default: 600);

        foreach (range(1, $maxAttempts) as $ignored) {
            $service->registerLoginFailure($email, $vendor->fresh(), $maxAttempts, $blockSeconds);
        }

        $this->assertGreaterThan(0, $service->secondsUntilLoginAllowed($email, $vendor->fresh(), $maxAttempts, $blockSeconds));

        Seller::query()->whereKey($vendor->id)->update(['temp_block_time' => now()->subSeconds($blockSeconds + 1)]);

        $this->post('vendor/auth/login', ['email' => $email, 'password' => 'Right-pass-123']);

        $this->assertAuthenticatedAs($vendor->fresh(), 'seller');
        $this->assertSame(0, (int) $vendor->fresh()->login_hit_count);
        $this->assertSame(0, (int) $vendor->fresh()->is_temp_blocked);
    }
}
