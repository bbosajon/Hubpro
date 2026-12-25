<?php

namespace Tests\Feature\Admin;

use App\Enums\ConnectionTestOutcome;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\Concerns\InteractsWithConnectionTests;
use Tests\TestCase;

class GatewayAndLoginConnectionCheckTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithConnectionTests;

    private const SECRET = 'gateway-secret-value-456';

    private const PAYMENT_ROUTE = 'admin.settings.third-party.payment-method.connection-test';

    private const SMS_ROUTE = 'admin.settings.third-party.sms-module.connection-test';

    private const SOCIAL_ROUTE = 'admin.settings.third-party.social-login.connection-test';

    private const FIREBASE_OTP_ROUTE = 'admin.settings.third-party.firebase-configuration.otp-connection-test';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.mode' => 'live', 'get_payment_publish_status' => 0]);
    }

    #[Test]
    public function a_stripe_secret_key_stripe_accepts_passes_every_check(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['object' => 'balance'])]);

        $response = $this->postTest(self::PAYMENT_ROUTE, $this->stripeInput());

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_PASSED);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.stripe.com/v1/balance'
            && $request->hasHeader('Authorization', 'Bearer sk_test_'.self::SECRET));
    }

    #[Test]
    public function a_live_stripe_key_in_test_mode_fails_on_the_mode_check_without_calling_stripe(): void
    {
        Http::fake();

        $response = $this->postTest(self::PAYMENT_ROUTE, ['api_key' => 'sk_live_'.self::SECRET] + $this->stripeInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('These keys belong to the other mode. Use test keys with Test mode and live keys with Live mode.'))
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_stripe_publishable_key_in_the_wrong_format_fails_without_calling_stripe(): void
    {
        Http::fake();

        $response = $this->postTest(self::PAYMENT_ROUTE, ['published_key' => 'not-a-publishable-key'] + $this->stripeInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_FAILED);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_stripe_key_stripe_rejects_fails_on_the_credentials_check_without_echoing_it(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'Invalid API Key provided: sk_test_'.self::SECRET]], 401)]);

        $response = $this->postTest(self::PAYMENT_ROUTE, $this->stripeInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials were rejected. Check them and try again.'))
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_FAILED);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    #[Test]
    #[DataProvider('readOnlyGatewayCalls')]
    public function every_gateway_with_a_read_only_check_calls_its_provider_and_passes(string $gateway, string $mode, array $credentials, string $urlPattern, array $body): void
    {
        Http::fake([$urlPattern => Http::response($body)]);

        $response = $this->postTest(self::PAYMENT_ROUTE, ['gateway' => $gateway, 'mode' => $mode] + $credentials);

        $response->assertOk()->assertJsonPath('status', 'success');
        Http::assertSentCount(1);
    }

    public static function readOnlyGatewayCalls(): array
    {
        return [
            'paypal sandbox' => ['paypal', 'test', ['client_id' => 'client', 'client_secret' => 'secret'], 'api-m.sandbox.paypal.com/v1/oauth2/token', ['access_token' => 'token']],
            'razorpay' => ['razor_pay', 'test', ['api_key' => 'rzp_test_key', 'api_secret' => 'secret'], 'api.razorpay.com/v1/payments*', ['items' => []]],
            'paystack' => ['paystack', 'test', ['public_key' => 'pk_test_key', 'secret_key' => 'sk_test_key'], 'api.paystack.co/balance', ['status' => true]],
            'flutterwave' => ['flutterwave', 'live', ['public_key' => 'FLWPUBK-key', 'secret_key' => 'FLWSECK-key'], 'api.flutterwave.com/v3/balances', ['status' => 'success']],
            'mercadopago' => ['mercadopago', 'live', ['access_token' => 'APP_USR-token', 'public_key' => 'APP_USR-public'], 'api.mercadopago.com/users/me', ['id' => 1]],
            'bkash sandbox' => ['bkash', 'test', ['app_key' => 'app', 'app_secret' => 'secret', 'username' => 'user', 'password' => 'pass'], 'tokenized.sandbox.bka.sh/*', ['statusCode' => '0000', 'id_token' => 'token']],
        ];
    }

    #[Test]
    public function a_bkash_grant_without_a_token_fails_on_the_credentials_check(): void
    {
        Http::fake(['tokenized.pay.bka.sh/*' => Http::response(['statusCode' => '2079', 'statusMessage' => 'Invalid username and password'])]);

        $response = $this->postTest(self::PAYMENT_ROUTE, [
            'gateway' => 'bkash', 'mode' => 'live', 'app_key' => 'app', 'app_secret' => 'secret', 'username' => 'user', 'password' => self::SECRET,
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_FAILED);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    #[Test]
    public function a_gateway_without_a_safe_check_reports_a_warning_without_calling_it(): void
    {
        Http::fake();

        $response = $this->postTest(self::PAYMENT_ROUTE, ['gateway' => 'ssl_commerz', 'mode' => 'test', 'store_id' => 'store', 'store_password' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('message', translate('The fields look complete. This gateway can only be checked by making a test payment.'))
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_WARNING);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_payment_test_with_an_empty_credential_or_an_addon_gateway_is_refused_by_validation(): void
    {
        Http::fake();

        $this->postTest(self::PAYMENT_ROUTE, ['api_key' => ''] + $this->stripeInput())
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'api_key');
        $this->postTest(self::PAYMENT_ROUTE, ['gateway' => 'sixcash', 'mode' => 'test'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'gateway');
        Http::assertNothingSent();
    }

    #[Test]
    public function a_twilio_account_and_messaging_service_that_exist_pass(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['status' => 'active']),
            'messaging.twilio.com/*' => Http::response(['sid' => 'MG1']),
        ]);

        $response = $this->postTest(self::SMS_ROUTE, $this->twilioInput());

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', translate('The SMS gateway accepted these credentials. No message was sent.'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'Accounts/AC123.json')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('AC123:'.self::SECRET)));
    }

    #[Test]
    public function a_twilio_messaging_service_that_does_not_exist_fails_on_that_check(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['status' => 'active']),
            'messaging.twilio.com/*' => Http::response(['code' => 20404], 404),
        ]);

        $response = $this->postTest(self::SMS_ROUTE, $this->twilioInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function a_suspended_twilio_account_fails_on_the_credentials_check(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['status' => 'suspended'])]);

        $response = $this->postTest(self::SMS_ROUTE, $this->twilioInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_nexmo_account_with_no_balance_passes_with_a_warning(): void
    {
        Http::fake(['rest.nexmo.com/*' => Http::response(['value' => 0, 'autoReload' => false])]);

        $response = $this->postTest(self::SMS_ROUTE, ['gateway' => 'nexmo', 'api_key' => 'key', 'api_secret' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_WARNING);
    }

    #[Test]
    public function an_alphanet_key_the_provider_rejects_fails(): void
    {
        Http::fake(['api.sms.net.bd/*' => Http::response(['error' => 405, 'msg' => 'Authorization Failed'])]);

        $response = $this->postTest(self::SMS_ROUTE, ['gateway' => 'alphanet_sms', 'api_key' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function an_sms_gateway_without_a_safe_check_reports_a_warning_without_calling_it(): void
    {
        Http::fake();

        $response = $this->postTest(self::SMS_ROUTE, ['gateway' => 'msg91', 'auth_key' => self::SECRET, 'template_id' => 'template']);

        $response->assertOk()->assertJsonPath('status', 'warning');
        Http::assertNothingSent();
    }

    #[Test]
    public function a_google_client_google_accepts_passes_and_uses_the_store_callback_url(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $response = $this->postTest(self::SOCIAL_ROUTE, ['client_id' => 'client', 'client_secret' => self::SECRET], ['service' => 'google']);

        $response->assertOk()->assertJsonPath('status', 'success');
        Http::assertSent(fn ($request): bool => $request['redirect_uri'] === route('customer.auth.service-callback', ['service' => 'google'])
            && $request['code'] === 'connection-test');
    }

    #[Test]
    public function a_google_client_google_does_not_know_fails(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_client', 'error_description' => 'The OAuth client was not found.'], 401)]);

        $response = $this->postTest(self::SOCIAL_ROUTE, ['client_id' => 'client', 'client_secret' => self::SECRET], ['service' => 'google']);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials were rejected. Check them and try again.'));
    }

    #[Test]
    public function a_facebook_app_id_and_secret_pass_when_facebook_issues_an_app_token(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['access_token' => 'app|token'])]);

        $this->postTest(self::SOCIAL_ROUTE, ['client_id' => 'app', 'client_secret' => self::SECRET], ['service' => 'facebook'])
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function an_apple_key_file_uploaded_with_the_test_signs_the_request_apple_accepts(): void
    {
        Http::fake(['appleid.apple.com/auth/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $response = $this->postTest(self::SOCIAL_ROUTE, $this->appleInput() + [
            'service_file' => UploadedFile::fake()->createWithContent('AuthKey_ABC.p8', $this->appleKey()),
        ], ['service' => 'apple']);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED);
        Http::assertSent(function ($request): bool {
            $header = json_decode(base64_decode(strtr(explode('.', (string) $request['client_secret'])[0], '-_', '+/')), true);

            return ($header['alg'] ?? null) === 'ES256' && ($header['kid'] ?? null) === 'KEY123';
        });
    }

    #[Test]
    public function an_apple_test_without_a_key_file_asks_for_one(): void
    {
        Http::fake();

        $response = $this->postTest(self::SOCIAL_ROUTE, $this->appleInput(), ['service' => 'apple']);

        $response->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'service_file')
            ->assertJsonPath('errors.0.message', translate('Upload the key file to test the connection.'));
        Http::assertNothingSent();
    }

    #[Test]
    public function an_apple_key_file_that_is_not_a_private_key_fails_on_the_key_file_check(): void
    {
        Http::fake();

        $response = $this->postTest(self::SOCIAL_ROUTE, $this->appleInput() + [
            'service_file' => UploadedFile::fake()->createWithContent('AuthKey_ABC.p8', 'not a key'),
        ], ['service' => 'apple']);

        $response->assertOk()->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_firebase_web_api_key_firebase_accepts_passes_without_sending_an_sms(): void
    {
        Http::fake(['identitytoolkit.googleapis.com/v1/projects*' => Http::response(['projectId' => 'demo-project', 'authorizedDomains' => []])]);

        $this->postTest(self::FIREBASE_OTP_ROUTE, ['web_api_key' => self::SECRET])
            ->assertOk()
            ->assertJsonPath('status', 'success');
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'sendVerificationCode'));
    }

    #[Test]
    public function a_firebase_web_api_key_limited_to_websites_is_reported_as_restricted(): void
    {
        Http::fake(['identitytoolkit.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'Requests from referer <empty> are blocked.', 'details' => [['reason' => 'API_KEY_HTTP_REFERRER_BLOCKED']]]], 403)]);

        $this->postTest(self::FIREBASE_OTP_ROUTE, ['web_api_key' => self::SECRET])
            ->assertOk()
            ->assertJsonPath('message', translate('This key is limited to websites, so the server cannot use it. Use a key without website restrictions.'));
    }

    #[Test]
    public function an_employee_without_third_party_settings_permission_cannot_run_these_tests(): void
    {
        Http::fake();

        $this->assertEveryRouteRefusesAnEmployeeWithoutThePermission(routes: [
            self::PAYMENT_ROUTE => [],
            self::SMS_ROUTE => [],
            self::SOCIAL_ROUTE => ['service' => 'google'],
            self::FIREBASE_OTP_ROUTE => [],
        ]);

        Http::assertNothingSent();
    }

    #[Test]
    public function demo_mode_refuses_the_gateway_test(): void
    {
        Http::fake();
        config(['app.mode' => 'demo']);

        $this->postTest(self::PAYMENT_ROUTE, $this->stripeInput())
            ->assertOk()
            ->assertJsonPath('message', translate('This option is disabled for demo'));
        Http::assertNothingSent();
    }

    #[Test]
    public function the_settings_pages_show_the_test_button_only_while_the_gateways_addon_is_off(): void
    {
        $this->stubAdminLayout();
        $pages = [
            'admin.settings.third-party.payment-method.index' => route(self::PAYMENT_ROUTE),
            'admin.settings.third-party.sms-module' => route(self::SMS_ROUTE),
            'admin.settings.third-party.social-login.view' => route(self::SOCIAL_ROUTE, ['service' => 'google']),
            'admin.settings.third-party.firebase-configuration.authentication' => route(self::FIREBASE_OTP_ROUTE),
        ];

        foreach ($pages as $page => $testRoute) {
            $this->actingAs($this->masterAdmin(), 'admin')->withSession(['local' => 'en'])->get(route($page))
                ->assertOk()
                ->assertSee('data-route="'.$testRoute.'"', false);
        }

        config(['get_payment_publish_status' => 1]);

        foreach (['admin.settings.third-party.payment-method.index' => self::PAYMENT_ROUTE, 'admin.settings.third-party.sms-module' => self::SMS_ROUTE] as $page => $testRoute) {
            $this->actingAs($this->masterAdmin(), 'admin')->withSession(['local' => 'en'])->get(route($page))
                ->assertOk()
                ->assertDontSee('data-route="'.route($testRoute).'"', false);
        }
    }

    private function stripeInput(): array
    {
        return ['gateway' => 'stripe', 'mode' => 'test', 'api_key' => 'sk_test_'.self::SECRET, 'published_key' => 'pk_test_public'];
    }

    private function twilioInput(): array
    {
        return ['gateway' => 'twilio', 'sid' => 'AC123', 'token' => self::SECRET, 'messaging_service_sid' => 'MG1'];
    }

    private function appleInput(): array
    {
        return ['client_id' => 'com.example.web', 'team_id' => 'TEAM123', 'key_id' => 'KEY123', 'redirect_url' => 'https://shop.example.test/apple/callback'];
    }

    private function appleKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $privateKey);

        return $privateKey;
    }
}
