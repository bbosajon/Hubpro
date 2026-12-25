<?php

namespace Tests\Feature\Security\Payment;

use App\Http\Controllers\Payment_Methods\FlutterwaveV3Controller;
use App\Http\Controllers\Payment_Methods\PaytmController;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class RegionalGatewaysTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    public const SUCCESS_HOOK = __NAMESPACE__.'\\regional_gateways_security_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\regional_gateways_security_test_failure_hook';

    public static int $successHookCalls = 0;

    public static int $failureHookCalls = 0;

    public static array $flutterwaveTransaction = [];

    private array $sslValidationResponse = [];

    private string $sslPassword;

    private string $paymobHmacSecret;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/flutterwave-v3/callback', 'payment/paytm/response', 'payment/sslcommerz/success', 'payment/paymob/callback');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        self::$failureHookCalls = 0;
        self::$flutterwaveTransaction = [];
        $this->sslPassword = Str::random(16);
        Http::fake(['*validationserverAPI.php*' => fn () => Http::response($this->sslValidationResponse)]);
        $this->paymobHmacSecret = Str::random(24);
        $this->configureGateway('flutterwave', ['secret_key' => 'FLWSECK_TEST-'.Str::random(12), 'public_key' => 'FLWPUBK_TEST-'.Str::random(12), 'hash' => Str::random(8)]);
        $this->configureGateway('paytm', ['merchant_key' => Str::random(16), 'merchant_id' => 'MID'.Str::random(10), 'merchant_website_link' => 'WEBSTAGING']);
        $this->configureGateway('ssl_commerz', ['store_id' => Str::random(10), 'store_password' => $this->sslPassword]);
        $this->configureGateway('paymob_accept', ['supported_country' => 'egypt', 'public_key' => Str::random(12), 'secret_key' => Str::random(12), 'integration_id' => '111', 'hmac' => $this->paymobHmacSecret]);
        $this->app->instance(FlutterwaveV3Controller::class, new class(paymentRequestService: app(PaymentRequestService::class)) extends FlutterwaveV3Controller
        {
            protected function getVerifiedTransaction(string $transactionId): ?object
            {
                return json_decode(json_encode(['status' => 'success', 'data' => RegionalGatewaysTest::$flutterwaveTransaction]));
            }
        });
    }

    public function test_no_regional_gateway_file_disables_tls_verification(): void
    {
        $files = [
            app_path('Http/Controllers/Payment_Methods/FlutterwaveV3Controller.php'),
            app_path('Http/Controllers/Payment_Methods/PaytmController.php'),
            app_path('Http/Controllers/Payment_Methods/SslCommerzPaymentController.php'),
            app_path('Http/Controllers/Payment_Methods/PaymobController.php'),
            app_path('Library/sslcommerz/AbstractSslCommerz.php'),
            app_path('Library/sslcommerz/SslCommerzNotification.php'),
        ];

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/SSL_VERIFY(PEER|HOST)/', (string) file_get_contents($file), $file);
        }
    }

    public function test_flutterwave_settles_the_request_owning_the_verified_tx_ref_and_a_replay_runs_the_hook_once(): void
    {
        $own = $this->unpaidRequest(method: 'flutterwave', reference: 'fw-own', amount: 100, currency: 'USD');
        $other = $this->unpaidRequest(method: 'flutterwave', reference: 'fw-other', amount: 100, currency: 'USD');
        self::$flutterwaveTransaction = $this->flutterwaveData(txRef: 'fw-own');

        $url = route('flutterwave-v3.callback', ['payment_id' => $other, 'status' => 'successful', 'transaction_id' => '9001']);
        $first = $this->get($url);
        $this->get($url);

        $this->assertStringContainsString(route('payment-success'), (string) $first->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $own, 'is_paid' => 1]);
        $this->assertDatabaseHas('payment_requests', ['id' => $other, 'is_paid' => 0]);
    }

    public function test_flutterwave_rejects_a_lower_amount_a_wrong_currency_an_unsuccessful_status_and_an_unknown_tx_ref(): void
    {
        $id = $this->unpaidRequest(method: 'flutterwave', reference: 'fw-ref', amount: 100, currency: 'USD');

        foreach ([['amount' => 1], ['currency' => 'NGN'], ['status' => 'failed'], ['tx_ref' => 'fw-unknown']] as $override) {
            self::$flutterwaveTransaction = [...$this->flutterwaveData(txRef: 'fw-ref'), ...$override];
            $response = $this->get(route('flutterwave-v3.callback', ['payment_id' => $id, 'status' => 'successful', 'transaction_id' => '9002']));
            $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        }

        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
    }

    public function test_paytm_settles_the_request_owning_the_checksummed_order_id_and_a_replay_runs_the_hook_once(): void
    {
        $own = $this->unpaidRequest(method: 'paytm', reference: 'ORDER-OWN', amount: 100, currency: 'INR');
        $other = $this->unpaidRequest(method: 'paytm', reference: 'ORDER-OTHER', amount: 100, currency: 'INR');
        $parameters = $this->signedPaytmParameters(orderId: 'ORDER-OWN', amount: '100.00');

        $first = $this->post(route('paytm.response', ['payment_id' => $other]), $parameters);
        $this->post(route('paytm.response', ['payment_id' => $other]), $parameters);

        $this->assertStringContainsString(route('payment-success'), (string) $first->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $own, 'is_paid' => 1]);
        $this->assertDatabaseHas('payment_requests', ['id' => $other, 'is_paid' => 0]);
    }

    public function test_paytm_rejects_a_lower_signed_amount_and_an_unknown_order_id(): void
    {
        $id = $this->unpaidRequest(method: 'paytm', reference: 'ORDER-REF', amount: 100, currency: 'INR');

        foreach ([['ORDER-REF', '1.00'], ['ORDER-UNKNOWN', '100.00']] as [$orderId, $amount]) {
            $response = $this->post(route('paytm.response', ['payment_id' => $id]), $this->signedPaytmParameters(orderId: $orderId, amount: $amount));
            $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        }

        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
    }

    public function test_sslcommerz_settles_by_stored_tran_id_and_rejects_amount_currency_and_reference_mismatches(): void
    {
        $id = $this->unpaidRequest(method: 'ssl_commerz', reference: 'ssl-tran-1', amount: 100, currency: 'BDT');
        $other = $this->unpaidRequest(method: 'ssl_commerz', reference: 'ssl-tran-2', amount: 100, currency: 'BDT');

        foreach ([['amount' => '1.00'], ['currency_type' => 'USD', 'currency_amount' => '100.00'], ['tran_id' => 'ssl-tran-2'], ['status' => 'FAILED']] as $override) {
            $this->sslValidationResponse = [...$this->sslValidation(tranId: 'ssl-tran-1'), ...$override];
            $response = $this->post(url('/payment/sslcommerz/success').'?payment_id='.$id, $this->signedSslFields(tranId: 'ssl-tran-1'));
            $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        }
        $this->assertSame(0, self::$successHookCalls);

        $this->sslValidationResponse = $this->sslValidation(tranId: 'ssl-tran-1');
        $url = url('/payment/sslcommerz/success').'?payment_id='.$other;
        $first = $this->post($url, $this->signedSslFields(tranId: 'ssl-tran-1'));
        $this->post($url, $this->signedSslFields(tranId: 'ssl-tran-1'));

        $this->assertStringContainsString(route('payment-success'), (string) $first->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1]);
        $this->assertDatabaseHas('payment_requests', ['id' => $other, 'is_paid' => 0]);
    }

    public function test_sslcommerz_rejects_a_forged_signature_without_calling_the_gateway(): void
    {
        $id = $this->unpaidRequest(method: 'ssl_commerz', reference: 'ssl-tran-3', amount: 100, currency: 'BDT');
        $response = $this->post(url('/payment/sslcommerz/success').'?payment_id='.$id, [...$this->signedSslFields(tranId: 'ssl-tran-3'), 'verify_sign' => md5(Str::random(8))]);

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        Http::assertNothingSent();
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
    }

    public function test_paymob_ignores_a_session_payment_id_and_settles_only_the_signed_order(): void
    {
        $own = $this->unpaidRequest(method: 'paymob_accept', reference: '710001', amount: 125.5, currency: 'EGP');
        $other = $this->unpaidRequest(method: 'paymob_accept', reference: '710002', amount: 125.5, currency: 'EGP');

        $first = $this->withSession(['payment_id' => $other])->get(route('paymob.callback', $this->signedPaymobQuery(order: '710001', merchantOrderId: $other.'-1')));
        $this->withSession(['payment_id' => $other])->get(route('paymob.callback', $this->signedPaymobQuery(order: '710001', merchantOrderId: $other.'-1')));

        $this->assertStringContainsString(route('payment-success'), (string) $first->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $own, 'is_paid' => 1]);
        $this->assertDatabaseHas('payment_requests', ['id' => $other, 'is_paid' => 0]);
    }

    public function test_paymob_rejects_a_lower_amount_a_wrong_currency_and_a_session_only_request(): void
    {
        $id = $this->unpaidRequest(method: 'paymob_accept', reference: '710003', amount: 125.5, currency: 'EGP');

        foreach ([['amount_cents' => '100'], ['currency' => 'USD']] as $override) {
            $response = $this->get(route('paymob.callback', $this->signedPaymobQuery(order: '710003', merchantOrderId: $id.'-1', override: $override)));
            $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        }

        $response = $this->withSession(['payment_id' => $id])->get(route('paymob.callback', $this->signedPaymobQuery(order: '999999', merchantOrderId: $id.'-1')));
        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
    }

    public function test_flutterwave_forged_callback_by_payment_id_does_not_run_the_failure_hook(): void
    {
        $victim = $this->unpaidRequest(method: 'flutterwave', reference: 'fw-victim', amount: 100, currency: 'USD');

        $response = $this->get(route('flutterwave-v3.callback', ['payment_id' => $victim, 'status' => 'cancelled']));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$failureHookCalls);

        $this->get(route('flutterwave-v3.callback', ['payment_id' => $victim, 'status' => 'cancelled', 'tx_ref' => 'fw-victim']));

        $this->assertSame(1, self::$failureHookCalls);
    }

    public function test_flutterwave_rejects_an_invalid_gateway_amount_and_an_unsupported_request_currency(): void
    {
        $id = $this->unpaidRequest(method: 'flutterwave', reference: 'fw-bad-amount', amount: 100, currency: 'USD');
        self::$flutterwaveTransaction = [...$this->flutterwaveData(txRef: 'fw-bad-amount'), 'amount' => '1e5'];

        $this->get(route('flutterwave-v3.callback', ['payment_id' => $id, 'status' => 'successful', 'transaction_id' => '9003']));

        $unsupported = $this->unpaidRequest(method: 'flutterwave', reference: 'fw-bdt', amount: 100, currency: 'BDT');
        self::$flutterwaveTransaction = [...$this->flutterwaveData(txRef: 'fw-bdt'), 'currency' => 'NGN'];
        $this->get(route('flutterwave-v3.callback', ['payment_id' => $unsupported, 'status' => 'successful', 'transaction_id' => '9004']));
        $initialize = $this->get(route('flutterwave-v3.pay', ['payment_id' => $unsupported]));

        $this->assertSame(0, self::$successHookCalls);
        $this->assertStringContainsString('We can not process your payment', $initialize->getContent());
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertDatabaseHas('payment_requests', ['id' => $unsupported, 'is_paid' => 0]);
    }

    public function test_paytm_forged_unsigned_callback_does_not_run_the_failure_hook_but_a_signed_failure_does(): void
    {
        $victim = $this->unpaidRequest(method: 'paytm', reference: 'ORDER-VICTIM', amount: 100, currency: 'INR');

        $this->post(route('paytm.response', ['payment_id' => $victim]), ['ORDERID' => 'ORDER-VICTIM', 'STATUS' => 'TXN_FAILURE', 'CHECKSUMHASH' => 'forged']);

        $this->assertSame(0, self::$failureHookCalls);

        $this->post(route('paytm.response', ['payment_id' => $victim]), $this->signedPaytmParameters(orderId: 'ORDER-VICTIM', amount: '100.00', status: 'TXN_FAILURE'));

        $this->assertSame(1, self::$failureHookCalls);
    }

    public function test_paytm_rejects_a_scientific_notation_amount_even_when_signed(): void
    {
        $id = $this->unpaidRequest(method: 'paytm', reference: 'ORDER-SCI', amount: 100, currency: 'INR');

        $this->post(route('paytm.response', ['payment_id' => $id]), $this->signedPaytmParameters(orderId: 'ORDER-SCI', amount: '1e2'));

        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
    }

    public function test_sslcommerz_forged_calls_by_payment_id_do_not_run_the_failure_hook(): void
    {
        $victim = $this->unpaidRequest(method: 'ssl_commerz', reference: 'ssl-victim', amount: 100, currency: 'BDT');

        $this->post(url('/payment/sslcommerz/success').'?payment_id='.$victim, [...$this->signedSslFields(tranId: 'ssl-victim'), 'verify_sign' => md5(Str::random(8))]);
        $this->post(url('/payment/sslcommerz/failed').'?payment_id='.$victim);
        $this->post(url('/payment/sslcommerz/canceled').'?payment_id='.$victim);

        $this->assertSame(0, self::$failureHookCalls);

        $this->post(url('/payment/sslcommerz/failed').'?payment_id='.$victim, ['tran_id' => 'ssl-victim']);
        $this->post(url('/payment/sslcommerz/canceled').'?payment_id='.$victim, ['tran_id' => 'ssl-victim']);

        $this->assertSame(2, self::$failureHookCalls);
    }

    public function test_sslcommerz_rejects_an_invalid_validated_amount(): void
    {
        $id = $this->unpaidRequest(method: 'ssl_commerz', reference: 'ssl-bad-amount', amount: 100, currency: 'BDT');
        $this->sslValidationResponse = [...$this->sslValidation(tranId: 'ssl-bad-amount'), 'amount' => '1e2'];

        $this->post(url('/payment/sslcommerz/success').'?payment_id='.$id, $this->signedSslFields(tranId: 'ssl-bad-amount'));

        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
    }

    public function test_paymob_sends_and_compares_every_currency_at_two_decimals_including_omr(): void
    {
        Http::fake(['oman.paymob.com/*' => Http::response(['client_secret' => 'om_csk_test', 'intention_order_id' => 820001], 201)]);
        $this->configureGateway('paymob_accept', ['supported_country' => 'oman', 'public_key' => Str::random(12), 'secret_key' => Str::random(12), 'integration_id' => '111', 'hmac' => $this->paymobHmacSecret]);
        $id = $this->unpaidRequest(method: 'paymob_accept', reference: '', amount: 12.345, currency: 'OMR');
        DB::table('payment_requests')->where('id', $id)->update(['gateway_reference' => null]);

        $this->get(route('paymob.pay', ['payment_id' => $id]));

        Http::assertSent(fn ($request): bool => $request['amount'] === 1235 && $request['currency'] === 'OMR');
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'gateway_reference' => '820001']);

        $query = $this->signedPaymobQuery(order: '820001', merchantOrderId: $id.'-1', override: ['amount_cents' => '1235', 'currency' => 'OMR']);
        $this->get(route('paymob.callback', $query));

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1]);
    }

    public function test_paymob_does_not_create_a_second_intention_when_one_is_already_stored(): void
    {
        Http::fake(['*paymob.com/*' => Http::response(['client_secret' => 'csk', 'intention_order_id' => 830002], 201)]);
        $id = $this->unpaidRequest(method: 'paymob_accept', reference: '830001', amount: 125.5, currency: 'EGP');

        $response = $this->get(route('paymob.pay', ['payment_id' => $id]));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        Http::assertNothingSent();
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'gateway_reference' => '830001']);
    }

    private function flutterwaveData(string $txRef): array
    {
        return ['id' => 9001, 'status' => 'successful', 'tx_ref' => $txRef, 'amount' => 100, 'currency' => 'USD'];
    }

    private function signedPaytmParameters(string $orderId, string $amount, string $status = 'TXN_SUCCESS'): array
    {
        $controller = app(PaytmController::class);
        $parameters = [
            'ORDERID' => $orderId,
            'MID' => (string) Config::get('paytm_config.PAYTM_MERCHANT_MID'),
            'TXNID' => 'paytm-txn-'.Str::random(6),
            'TXNAMOUNT' => $amount,
            'CURRENCY' => 'INR',
            'STATUS' => $status,
            'RESPCODE' => '01',
        ];

        return [...$parameters, 'CHECKSUMHASH' => $controller->getChecksumFromArray($parameters, Config::get('paytm_config.PAYTM_MERCHANT_KEY'))];
    }

    private function sslValidation(string $tranId): array
    {
        return ['status' => 'VALID', 'tran_id' => $tranId, 'amount' => '100.00', 'currency_type' => 'BDT', 'currency_amount' => '100.00'];
    }

    private function signedSslFields(string $tranId): array
    {
        $fields = ['status' => 'VALID', 'tran_id' => $tranId, 'val_id' => 'val-'.$tranId, 'verify_key' => 'status,tran_id,val_id'];
        $signed = ['status' => $fields['status'], 'tran_id' => $tranId, 'val_id' => $fields['val_id'], 'store_passwd' => md5($this->sslPassword)];
        ksort($signed);

        return [...$fields, 'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value): string => $key.'='.$value, array_keys($signed), $signed)))];
    }

    private function signedPaymobQuery(string $order, string $merchantOrderId, array $override = []): array
    {
        $fields = ['amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id', 'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment', 'is_voided', 'order', 'owner', 'pending', 'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success'];
        $values = [...[
            'amount_cents' => '12550', 'created_at' => '2026-10-27T10:00:00.000000', 'currency' => 'EGP', 'error_occured' => 'false',
            'has_parent_transaction' => 'false', 'id' => '910001', 'integration_id' => '111', 'is_3d_secure' => 'true', 'is_auth' => 'false',
            'is_capture' => 'false', 'is_refunded' => 'false', 'is_standalone_payment' => 'true', 'is_voided' => 'false', 'order' => $order,
            'owner' => '42', 'pending' => 'false', 'source_data.pan' => '2346', 'source_data.sub_type' => 'MasterCard', 'source_data.type' => 'card', 'success' => 'true',
        ], ...$override];
        $signature = hash_hmac('sha512', implode('', array_map(fn (string $field): string => $values[$field], $fields)), $this->paymobHmacSecret);
        $query = ['merchant_order_id' => $merchantOrderId, 'hmac' => $signature];
        foreach ($values as $key => $value) {
            $query[str_replace('.', '_', $key)] = $value;
        }

        return $query;
    }

    private function configureGateway(string $key, array $values): void
    {
        $encoded = json_encode(['gateway' => $key, 'mode' => 'test', 'status' => 1, ...$values]);
        $query = DB::table('addon_settings')->where(['key_name' => $key, 'settings_type' => 'payment_config']);

        if ($query->exists()) {
            $query->update(['mode' => 'test', 'test_values' => $encoded]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => $key, 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $encoded, 'test_values' => $encoded, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidRequest(string $method, string $reference, float|int $amount, string $currency): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => $amount,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => $currency,
            'payment_method' => $method,
            'gateway_reference' => $reference,
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'payer_information' => json_encode(['name' => 'Jane', 'email' => 'jane@example.com', 'phone' => '01000000000']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}

function regional_gateways_security_test_success_hook(PaymentRequest $paymentRequest): void
{
    RegionalGatewaysTest::$successHookCalls++;
}

function regional_gateways_security_test_failure_hook(PaymentRequest $paymentRequest): void
{
    RegionalGatewaysTest::$failureHookCalls++;
}
