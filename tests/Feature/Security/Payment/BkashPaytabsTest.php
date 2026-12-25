<?php

namespace Tests\Feature\Security\Payment;

use App\Http\Controllers\Payment_Methods\BkashPaymentController;
use App\Http\Controllers\Payment_Methods\Paytabs;
use App\Http\Controllers\Payment_Methods\PaytabsController;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class BkashPaytabsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    public const SUCCESS_HOOK = __NAMESPACE__.'\\bkash_paytabs_security_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\bkash_paytabs_security_test_failure_hook';

    public static int $successHookCalls = 0;

    public static int $failureHookCalls = 0;

    public static ?array $bkashStatusResult = null;

    public static array $paytabsSentData = [];

    public static ?array $bkashExecuteResult = [];

    public static array $paytabsQueryResult = [];

    private string $serverKey;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/bkash/callback');

        self::$successHookCalls = 0;
        self::$failureHookCalls = 0;
        self::$bkashStatusResult = null;
        self::$paytabsSentData = [];
        self::$bkashExecuteResult = ['statusCode' => '0000', 'transactionStatus' => 'Completed', 'amount' => '100.00', 'currency' => 'BDT', 'trxID' => 'TRX-1'];
        self::$paytabsQueryResult = [];
        $this->serverKey = Str::random(32);
        $this->useGatewayConfig(key: 'bkash', values: ['app_key' => Str::random(8), 'app_secret' => Str::random(8), 'username' => 'u', 'password' => Str::random(8)]);
        $this->useGatewayConfig(key: 'paytabs', values: ['profile_id' => '1', 'server_key' => $this->serverKey, 'base_url' => 'https://paytabs.example.test']);

        $this->app->bind(BkashPaymentController::class, fn ($app): BkashPaymentController => new class($app->make(PaymentRequestService::class)) extends BkashPaymentController
        {
            public function getToken()
            {
                return ['id_token' => 'server-side-token'];
            }

            protected function executePayment(string $paymentId, string $auth): mixed
            {
                return BkashPaytabsTest::$bkashExecuteResult === null ? null : (object) BkashPaytabsTest::$bkashExecuteResult;
            }

            protected function queryPaymentStatus(string $paymentId, string $auth): mixed
            {
                return BkashPaytabsTest::$bkashStatusResult === null ? null : (object) BkashPaytabsTest::$bkashStatusResult;
            }
        });

        class_exists(PaytabsController::class);
        $this->app->instance(Paytabs::class, new class extends Paytabs
        {
            public function send_api_request($request_url, $data, $request_method = null)
            {
                BkashPaytabsTest::$paytabsSentData = $data;

                return BkashPaytabsTest::$paytabsQueryResult;
            }
        });
    }

    public function test_bkash_callback_settles_once_and_a_replay_runs_the_hook_once(): void
    {
        $id = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');
        $url = route('bkash.callback', ['paymentID' => 'PAY-A', 'status' => 'success']);

        $this->get($url);
        $this->get($url);

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1, 'transaction_id' => 'TRX-1']);
    }

    public function test_bkash_payment_id_of_request_a_cannot_settle_request_b(): void
    {
        $a = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');
        $b = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-B');

        $this->get(route('bkash.callback', ['payment_id' => $b, 'paymentID' => 'PAY-A', 'status' => 'success']));

        $this->assertDatabaseHas('payment_requests', ['id' => $a, 'is_paid' => 1]);
        $this->assertDatabaseHas('payment_requests', ['id' => $b, 'is_paid' => 0]);
        $this->assertSame(1, self::$successHookCalls);
    }

    public function test_bkash_unknown_payment_id_settles_nothing(): void
    {
        $id = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');

        $this->get(route('bkash.callback', ['payment_id' => $id, 'paymentID' => 'PAY-FORGED', 'status' => 'success']));

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_bkash_amount_mismatch_or_incomplete_status_is_rejected(): void
    {
        $id = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');

        foreach ([['amount' => '1.00'], ['currency' => 'USD'], ['transactionStatus' => 'Initiated'], ['statusCode' => '2062']] as $override) {
            self::$bkashExecuteResult = [...self::$bkashExecuteResult, ...$override];
            $this->get(route('bkash.callback', ['paymentID' => 'PAY-A', 'status' => 'success']));
            self::$bkashExecuteResult = ['statusCode' => '0000', 'transactionStatus' => 'Completed', 'amount' => '100.00', 'currency' => 'BDT', 'trxID' => 'TRX-1'];
        }

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_bkash_callback_url_carries_no_token(): void
    {
        $url = route('bkash.callback', ['payment_id' => (string) Str::uuid()]);

        $this->assertStringNotContainsString('token', $url);
    }

    public function test_paytabs_valid_flow_settles_once_and_a_replay_runs_the_hook_once(): void
    {
        $id = $this->unpaidRequest(method: 'paytabs', currency: 'SAR');
        self::$paytabsQueryResult = $this->approvedQuery(cartId: $id);

        $this->post(route('paytabs.callback'), $this->signed(cartId: $id));
        $this->post(route('paytabs.callback'), $this->signed(cartId: $id));

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1, 'transaction_id' => 'TRAN-1']);
    }

    public function test_paytabs_signed_payload_for_cart_a_with_payment_id_b_settles_nothing_for_b(): void
    {
        $a = $this->unpaidRequest(method: 'paytabs', currency: 'SAR');
        $b = $this->unpaidRequest(method: 'paytabs', currency: 'SAR');
        self::$paytabsQueryResult = $this->approvedQuery(cartId: $a);

        $this->post(route('paytabs.callback', ['payment_id' => $b]), $this->signed(cartId: $a));

        $this->assertDatabaseHas('payment_requests', ['id' => $a, 'is_paid' => 1]);
        $this->assertDatabaseHas('payment_requests', ['id' => $b, 'is_paid' => 0]);
    }

    public function test_paytabs_amount_or_currency_mismatch_and_forged_signature_are_rejected(): void
    {
        $id = $this->unpaidRequest(method: 'paytabs', currency: 'SAR');

        foreach ([['cart_amount' => '1.00'], ['cart_currency' => 'USD'], ['cart_id' => (string) Str::uuid()]] as $override) {
            self::$paytabsQueryResult = [...$this->approvedQuery(cartId: $id), ...$override];
            $this->post(route('paytabs.callback'), $this->signed(cartId: $id));
        }

        self::$paytabsQueryResult = $this->approvedQuery(cartId: $id);
        $forged = [...$this->signed(cartId: $id), 'signature' => 'forged'];
        $this->post(route('paytabs.callback'), $forged);

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_bkash_execute_failure_on_an_already_paid_request_redirects_to_success_without_the_failure_hook(): void
    {
        $id = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');
        DB::table('payment_requests')->where('id', $id)->update(['is_paid' => 1]);
        self::$bkashExecuteResult = ['statusCode' => '2062', 'statusMessage' => 'already executed'];

        $response = $this->get(route('bkash.callback', ['paymentID' => 'PAY-A', 'status' => 'success']));

        $this->assertStringContainsString(route('payment-success'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_bkash_failed_execute_settles_when_the_status_query_reports_completed(): void
    {
        $id = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');
        self::$bkashExecuteResult = ['statusCode' => '2062', 'statusMessage' => 'already executed'];
        self::$bkashStatusResult = ['statusCode' => '0000', 'transactionStatus' => 'Completed', 'amount' => '100', 'currency' => 'BDT', 'trxID' => 'TRX-STATUS'];

        $response = $this->get(route('bkash.callback', ['paymentID' => 'PAY-A', 'status' => 'success']));

        $this->assertStringContainsString(route('payment-success'), (string) $response->headers->get('Location'));
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1, 'transaction_id' => 'TRX-STATUS']);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_bkash_network_error_does_not_run_the_failure_hook_and_a_declined_payment_does(): void
    {
        $id = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');
        self::$bkashExecuteResult = null;

        $response = $this->get(route('bkash.callback', ['paymentID' => 'PAY-A', 'status' => 'success']));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);

        self::$bkashExecuteResult = ['statusCode' => '2029', 'statusMessage' => 'declined'];
        self::$bkashStatusResult = ['statusCode' => '0000', 'transactionStatus' => 'Initiated'];
        $this->get(route('bkash.callback', ['paymentID' => 'PAY-A', 'status' => 'success']));

        $this->assertSame(1, self::$failureHookCalls);
    }

    public function test_bkash_invalid_reported_amount_is_a_verification_failure(): void
    {
        $id = $this->unpaidRequest(method: 'bkash', currency: 'BDT', reference: 'PAY-A');
        self::$bkashExecuteResult = [...self::$bkashExecuteResult, 'amount' => '1e2'];
        self::$bkashStatusResult = [...self::$bkashExecuteResult];

        $this->get(route('bkash.callback', ['paymentID' => 'PAY-A', 'status' => 'success']));

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_paytabs_three_decimal_currency_is_sent_and_compared_at_three_decimals(): void
    {
        $id = $this->unpaidRequest(method: 'paytabs', currency: 'KWD', amount: 12.345);

        $this->get(route('paytabs.pay', ['payment_id' => $id]));

        $this->assertSame(12.345, self::$paytabsSentData['cart_amount']);

        self::$paytabsQueryResult = [...$this->approvedQuery(cartId: $id), 'cart_amount' => '12.345', 'cart_currency' => 'KWD'];
        $this->post(route('paytabs.callback'), $this->signed(cartId: $id));

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1]);
        $this->assertSame(1, self::$successHookCalls);
    }

    public function test_paytabs_kwd_amount_reported_at_two_decimals_is_rejected_and_invalid_amount_is_a_failure(): void
    {
        $id = $this->unpaidRequest(method: 'paytabs', currency: 'KWD', amount: 12.345);

        foreach (['12.34', '1e2'] as $reported) {
            self::$paytabsQueryResult = [...$this->approvedQuery(cartId: $id), 'cart_amount' => $reported, 'cart_currency' => 'KWD'];
            $this->post(route('paytabs.callback'), $this->signed(cartId: $id));
        }

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    private function approvedQuery(string $cartId): array
    {
        return ['tran_ref' => 'TRAN-1', 'cart_id' => $cartId, 'cart_amount' => '100.00', 'cart_currency' => 'SAR', 'payment_result' => ['response_status' => 'A']];
    }

    private function signed(string $cartId): array
    {
        $fields = ['cartId' => $cartId, 'respStatus' => 'A', 'tranRef' => 'TRAN-1'];
        ksort($fields);

        return [...$fields, 'signature' => hash_hmac('sha256', http_build_query($fields), $this->serverKey)];
    }

    private function useGatewayConfig(string $key, array $values): void
    {
        $json = json_encode(['gateway' => $key, 'mode' => 'test', 'status' => 1, ...$values]);
        $query = DB::table('addon_settings')->where(['key_name' => $key, 'settings_type' => 'payment_config']);

        if ($query->exists()) {
            $query->update(['mode' => 'test', 'test_values' => $json]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => $key, 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $json, 'test_values' => $json, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidRequest(string $method, string $currency, ?string $reference = null, float|int $amount = 100): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id, 'payer_id' => '1', 'receiver_id' => '100', 'payment_amount' => $amount,
            'success_hook' => self::SUCCESS_HOOK, 'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => $currency, 'payment_method' => $method, 'gateway_reference' => $reference,
            'payment_platform' => 'web', 'additional_data' => json_encode(['payment_mode' => 'web']),
            'payer_information' => json_encode(['name' => 'Jane', 'email' => 'jane@example.com', 'phone' => '01000000000']),
            'is_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}

function bkash_paytabs_security_test_success_hook(PaymentRequest $paymentRequest): void
{
    BkashPaytabsTest::$successHookCalls++;
}

function bkash_paytabs_security_test_failure_hook(PaymentRequest $paymentRequest): void
{
    BkashPaytabsTest::$failureHookCalls++;
}
