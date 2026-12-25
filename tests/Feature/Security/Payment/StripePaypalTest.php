<?php

namespace Tests\Feature\Security\Payment;

use App\Http\Controllers\Payment_Methods\PaypalPaymentController;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class StripePaypalTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    public const HOOK = __NAMESPACE__.'\\stripe_paypal_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\stripe_paypal_test_failure_hook';

    public static int $hookCalls = 0;

    public static int $failureHookCalls = 0;

    public static array $paypalOrders = [];

    public static array $paypalCreatedPayloads = [];

    public static array $paypalCapture = [];

    public static int $paypalCaptureCalls = 0;

    private object $stripeClient;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/stripe/success', 'payment/paypal/success');
        RequestMemo::flush();
        self::$hookCalls = 0;
        self::$failureHookCalls = 0;
        self::$paypalCaptureCalls = 0;
        self::$paypalCapture = [];
        self::$paypalOrders = [];
        self::$paypalCreatedPayloads = [];
        $this->useGatewayConfig(key: 'stripe', values: ['api_key' => 'sk_test_'.Str::random(12), 'published_key' => 'pk_test_'.Str::random(12)]);
        $this->useGatewayConfig(key: 'paypal', values: ['client_id' => Str::random(8), 'client_secret' => Str::random(8)]);

        $this->stripeClient = new class implements ClientInterface
        {
            public array $sessions = [];

            public array $created = [];

            public function request($method, $absUrl, $headers, $params, $hasFile): array
            {
                if (strtolower((string) $method) === 'post') {
                    $this->created[] = $params;

                    return [json_encode(['id' => 'cs_new', 'object' => 'checkout.session']), 200, []];
                }

                $id = basename($absUrl);

                return [json_encode($this->sessions[$id] ?? ['error' => ['message' => 'missing']]), isset($this->sessions[$id]) ? 200 : 404, []];
            }
        };
        ApiRequestor::setHttpClient($this->stripeClient);

        $this->app->bind(PaypalPaymentController::class, fn ($app): PaypalPaymentController => new class($app->make(PaymentRequestService::class)) extends PaypalPaymentController
        {
            public function token(): bool|string
            {
                return json_encode(['access_token' => 'paypal-test-access-token']);
            }

            protected function captureOrder(string $accessToken, string $orderToken): mixed
            {
                StripePaypalTest::$paypalCaptureCalls++;

                $result = array_key_exists($orderToken, StripePaypalTest::$paypalCapture) ? StripePaypalTest::$paypalCapture[$orderToken] : ['status' => 'FAILED'];

                return $result === null ? null : json_decode(json_encode($result));
            }

            protected function fetchOrder(string $accessToken, string $orderId): mixed
            {
                $order = StripePaypalTest::$paypalOrders[$orderId] ?? null;

                return $order === null ? null : json_decode(json_encode($order));
            }

            protected function createOrder(string $accessToken, array $payload): mixed
            {
                StripePaypalTest::$paypalCreatedPayloads[] = $payload;

                return json_decode(json_encode(['id' => 'ORDER_NEW', 'links' => [['rel' => 'approve', 'href' => 'https://paypal.example.test/approve']]]));
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_stripe_session_a_replayed_with_payment_id_b_does_not_settle_b(): void
    {
        $requestA = $this->paymentRequest(method: 'stripe', reference: 'cs_a');
        $requestB = $this->paymentRequest(method: 'stripe', reference: 'cs_b');
        $this->stripeClient->sessions['cs_a'] = $this->stripeSession(id: 'cs_a', paymentRequestId: $requestA);

        $this->get(route('stripe.success', ['payment_session_id' => 'cs_a', 'payment_id' => $requestB]))->assertRedirect();

        $this->assertDatabaseHas('payment_requests', ['id' => $requestB, 'is_paid' => 0]);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestA, 'is_paid' => 1]);
        $this->assertSame(1, self::$hookCalls);
    }

    public function test_stripe_session_unknown_to_the_store_settles_nothing(): void
    {
        $requestId = $this->paymentRequest(method: 'stripe', reference: 'cs_known');
        $this->stripeClient->sessions['cs_foreign'] = $this->stripeSession(id: 'cs_foreign', paymentRequestId: $requestId);

        $this->get(route('stripe.success', ['payment_session_id' => 'cs_foreign', 'payment_id' => $requestId]))->assertRedirect(route('payment-fail'));

        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 0]);
        $this->assertSame(0, self::$hookCalls);
    }

    public function test_stripe_rejects_a_session_with_wrong_amount_currency_client_reference_or_unpaid_status(): void
    {
        $cases = [
            'amount' => ['amount_total' => 100],
            'currency' => ['currency' => 'eur'],
            'client_reference_id' => ['client_reference_id' => (string) Str::uuid()],
            'unpaid' => ['payment_status' => 'unpaid'],
        ];

        foreach ($cases as $name => $override) {
            $sessionId = 'cs_bad_'.$name;
            $requestId = $this->paymentRequest(method: 'stripe', reference: $sessionId);
            $this->stripeClient->sessions[$sessionId] = [...$this->stripeSession(id: $sessionId, paymentRequestId: $requestId), ...$override];

            $this->get(route('stripe.success', ['payment_session_id' => $sessionId, 'payment_id' => $requestId]))->assertRedirect();

            $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 0]);
        }
        $this->assertSame(0, self::$hookCalls);
    }

    public function test_stripe_valid_session_settles_once_and_replay_runs_the_hook_once(): void
    {
        $requestId = $this->paymentRequest(method: 'stripe', reference: 'cs_ok');
        $this->stripeClient->sessions['cs_ok'] = $this->stripeSession(id: 'cs_ok', paymentRequestId: $requestId);
        $url = route('stripe.success', ['payment_session_id' => 'cs_ok', 'payment_id' => $requestId]);

        $first = $this->get($url);
        $second = $this->get($url);

        $first->assertRedirect();
        $this->assertStringContainsString(route('payment-success'), (string) $first->headers->get('Location'));
        $second->assertRedirect($first->headers->get('Location'));
        $this->assertSame(1, self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 1, 'payment_method' => 'stripe', 'transaction_id' => 'pi_cs_ok']);
    }

    public function test_stripe_minor_units_follow_the_currency_with_the_huf_and_isk_override(): void
    {
        $service = app(PaymentRequestService::class);

        $this->assertSame(10000, $service->getMinorUnitsFromAmount(amount: '100', currency: 'USD'));
        $this->assertSame(100, $service->getMinorUnitsFromAmount(amount: '100', currency: 'JPY'));
        $this->assertSame(10000, $service->getMinorUnitsFromAmount(amount: '100', currency: 'HUF', exponent: 2));
        $this->assertSame(10000, $service->getMinorUnitsFromAmount(amount: '100', currency: 'ISK', exponent: 2));
    }

    public function test_paypal_token_from_request_a_cannot_settle_request_b(): void
    {
        $requestA = $this->paymentRequest(method: 'paypal', reference: 'ORDER_A');
        $requestB = $this->paymentRequest(method: 'paypal', reference: 'ORDER_B');
        self::$paypalCapture = ['ORDER_A' => $this->paypalCapture(amount: '100.00')];

        $this->get(route('paypal.success', ['payment_id' => $requestB, 'token' => 'ORDER_A']))->assertRedirect();

        $this->assertDatabaseHas('payment_requests', ['id' => $requestB, 'is_paid' => 0]);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestA, 'is_paid' => 1]);
        $this->assertSame(1, self::$hookCalls);
    }

    public function test_paypal_unknown_order_token_is_never_captured(): void
    {
        $requestId = $this->paymentRequest(method: 'paypal', reference: 'ORDER_REAL');

        $this->get(route('paypal.success', ['payment_id' => $requestId, 'token' => 'ORDER_FORGED']))->assertRedirect(route('payment-fail'));

        $this->assertSame(0, self::$paypalCaptureCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 0]);
    }

    public function test_paypal_captured_amount_or_currency_mismatch_is_rejected(): void
    {
        $lowAmount = $this->paymentRequest(method: 'paypal', reference: 'ORDER_LOW');
        $otherCurrency = $this->paymentRequest(method: 'paypal', reference: 'ORDER_CUR');
        self::$paypalCapture = [
            'ORDER_LOW' => $this->paypalCapture(amount: '1.00'),
            'ORDER_CUR' => $this->paypalCapture(amount: '100.00', currency: 'EUR'),
        ];

        $this->get(route('paypal.success', ['payment_id' => $lowAmount, 'token' => 'ORDER_LOW']))->assertRedirect();
        $this->get(route('paypal.success', ['payment_id' => $otherCurrency, 'token' => 'ORDER_CUR']))->assertRedirect();

        $this->assertDatabaseHas('payment_requests', ['id' => $lowAmount, 'is_paid' => 0]);
        $this->assertDatabaseHas('payment_requests', ['id' => $otherCurrency, 'is_paid' => 0]);
        $this->assertSame(0, self::$hookCalls);
    }

    public function test_paypal_valid_capture_settles_once(): void
    {
        $requestId = $this->paymentRequest(method: 'paypal', reference: 'ORDER_OK');
        self::$paypalCapture = ['ORDER_OK' => $this->paypalCapture(amount: '100.00')];
        $url = route('paypal.success', ['payment_id' => $requestId, 'token' => 'ORDER_OK']);

        $first = $this->get($url);
        $this->get($url)->assertRedirect($first->headers->get('Location'));

        $this->assertStringContainsString(route('payment-success'), (string) $first->headers->get('Location'));
        $this->assertSame(1, self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 1, 'payment_method' => 'paypal', 'transaction_id' => 'CAPTURE_ORDER_OK']);
    }

    public function test_stripe_isk_is_sent_and_compared_at_two_decimals(): void
    {
        $requestId = $this->paymentRequest(method: 'stripe', reference: '', currency: 'ISK');
        DB::table('payment_requests')->where('id', $requestId)->update(['gateway_reference' => null]);

        $this->get(route('stripe.token', ['payment_id' => $requestId]))->assertOk()->assertJson(['id' => 'cs_new']);

        $this->assertSame(10000, $this->stripeClient->created[0]['line_items'][0]['price_data']['unit_amount']);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'gateway_reference' => 'cs_new']);

        $this->stripeClient->sessions['cs_new'] = [...$this->stripeSession(id: 'cs_new', paymentRequestId: $requestId), 'currency' => 'isk', 'amount_total' => 100];
        $this->get(route('stripe.success', ['payment_session_id' => 'cs_new', 'payment_id' => $requestId]))->assertRedirect();
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 0]);

        $this->stripeClient->sessions['cs_new']['amount_total'] = 10000;
        $this->get(route('stripe.success', ['payment_session_id' => 'cs_new', 'payment_id' => $requestId]))->assertRedirect();

        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 1]);
        $this->assertSame(1, self::$hookCalls);
    }

    public function test_stripe_complete_paid_session_on_a_stored_reference_settles_instead_of_failing(): void
    {
        $requestId = $this->paymentRequest(method: 'stripe', reference: 'cs_done');
        $this->stripeClient->sessions['cs_done'] = $this->stripeSession(id: 'cs_done', paymentRequestId: $requestId);

        $response = $this->get(route('stripe.token', ['payment_id' => $requestId]));

        $this->assertStringContainsString(route('payment-success'), (string) $response->headers->get('Location'));
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 1]);
        $this->assertSame(1, self::$hookCalls);
    }

    public function test_stripe_expired_stored_session_is_replaced_by_a_new_one_without_the_failure_hook(): void
    {
        $requestId = $this->paymentRequest(method: 'stripe', reference: 'cs_expired');
        $this->stripeClient->sessions['cs_expired'] = [...$this->stripeSession(id: 'cs_expired', paymentRequestId: $requestId), 'status' => 'expired', 'payment_status' => 'unpaid'];

        $this->get(route('stripe.token', ['payment_id' => $requestId]))->assertOk()->assertJson(['id' => 'cs_new']);

        $this->assertCount(1, $this->stripeClient->created);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 0, 'gateway_reference' => 'cs_new']);
        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_stripe_unreachable_gateway_does_not_run_the_failure_hook_but_an_unpaid_session_does(): void
    {
        $unreachable = $this->paymentRequest(method: 'stripe', reference: 'cs_unreachable');

        $this->get(route('stripe.success', ['payment_session_id' => 'cs_unreachable', 'payment_id' => $unreachable]))->assertRedirect();

        $this->assertSame(0, self::$failureHookCalls);

        $unpaid = $this->paymentRequest(method: 'stripe', reference: 'cs_unpaid');
        $this->stripeClient->sessions['cs_unpaid'] = [...$this->stripeSession(id: 'cs_unpaid', paymentRequestId: $unpaid), 'payment_status' => 'unpaid'];
        $this->get(route('stripe.success', ['payment_session_id' => 'cs_unpaid', 'payment_id' => $unpaid]))->assertRedirect();

        $this->assertSame(1, self::$failureHookCalls);
    }

    public function test_paypal_already_captured_response_on_a_paid_request_redirects_to_success_without_the_failure_hook(): void
    {
        $requestId = $this->paymentRequest(method: 'paypal', reference: 'ORDER_PAID');
        DB::table('payment_requests')->where('id', $requestId)->update(['is_paid' => 1]);
        self::$paypalCapture = ['ORDER_PAID' => ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]]];

        $response = $this->get(route('paypal.success', ['payment_id' => $requestId, 'token' => 'ORDER_PAID']));

        $this->assertStringContainsString(route('payment-success'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_paypal_already_captured_response_settles_when_the_order_is_completed_with_a_matching_capture(): void
    {
        $requestId = $this->paymentRequest(method: 'paypal', reference: 'ORDER_RACE');
        self::$paypalCapture = ['ORDER_RACE' => ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]]];
        self::$paypalOrders = ['ORDER_RACE' => $this->paypalCapture(amount: '100.00')];

        $response = $this->get(route('paypal.success', ['payment_id' => $requestId, 'token' => 'ORDER_RACE']));

        $this->assertStringContainsString(route('payment-success'), (string) $response->headers->get('Location'));
        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 1]);
        $this->assertSame(1, self::$hookCalls);
        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_paypal_network_error_does_not_run_the_failure_hook_and_a_declined_capture_does(): void
    {
        $unreachable = $this->paymentRequest(method: 'paypal', reference: 'ORDER_NET');
        self::$paypalCapture = ['ORDER_NET' => null];

        $response = $this->get(route('paypal.success', ['payment_id' => $unreachable, 'token' => 'ORDER_NET']));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $unreachable, 'is_paid' => 0]);

        $declined = $this->paymentRequest(method: 'paypal', reference: 'ORDER_DECLINED');
        self::$paypalOrders = ['ORDER_DECLINED' => ['status' => 'APPROVED', 'id' => 'ORDER_DECLINED']];
        $this->get(route('paypal.success', ['payment_id' => $declined, 'token' => 'ORDER_DECLINED']));

        $this->assertSame(1, self::$failureHookCalls);
    }

    public function test_paypal_whole_unit_currencies_are_sent_and_compared_without_decimals(): void
    {
        $requestId = $this->paymentRequest(method: 'paypal', reference: '', currency: 'JPY', amount: 1500.5);
        DB::table('payment_requests')->where('id', $requestId)->update(['gateway_reference' => null]);

        $this->get('/payment/paypal/pay?payment_id='.$requestId)->assertRedirect('https://paypal.example.test/approve');

        $this->assertSame('1501', self::$paypalCreatedPayloads[0]['purchase_units'][0]['amount']['value']);

        self::$paypalCapture = ['ORDER_NEW' => $this->paypalCapture(amount: '1501', currency: 'JPY')];
        $this->get(route('paypal.success', ['payment_id' => $requestId, 'token' => 'ORDER_NEW']))->assertRedirect();

        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 1]);
        $this->assertSame(1, self::$hookCalls);
    }

    public function test_paypal_invalid_capture_amount_is_a_verification_failure(): void
    {
        $requestId = $this->paymentRequest(method: 'paypal', reference: 'ORDER_BAD');
        self::$paypalCapture = ['ORDER_BAD' => $this->paypalCapture(amount: '1234567890123456.00')];

        $this->get(route('paypal.success', ['payment_id' => $requestId, 'token' => 'ORDER_BAD']))->assertRedirect();

        $this->assertDatabaseHas('payment_requests', ['id' => $requestId, 'is_paid' => 0]);
        $this->assertSame(0, self::$hookCalls);
    }

    private function stripeSession(string $id, string $paymentRequestId): array
    {
        return [
            'id' => $id, 'object' => 'checkout.session', 'payment_status' => 'paid', 'status' => 'complete',
            'payment_intent' => 'pi_'.$id, 'client_reference_id' => $paymentRequestId, 'amount_total' => 10000, 'currency' => 'usd',
        ];
    }

    private function paypalCapture(string $amount, string $currency = 'USD'): array
    {
        return [
            'status' => 'COMPLETED', 'id' => 'CAPTURE_ORDER_OK',
            'purchase_units' => [['payments' => ['captures' => [['status' => 'COMPLETED', 'amount' => ['value' => $amount, 'currency_code' => $currency]]]]]],
        ];
    }

    private function paymentRequest(string $method, string $reference, string $currency = 'USD', float|int $amount = 100): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id, 'payer_id' => '1', 'receiver_id' => '100', 'payment_amount' => $amount,
            'success_hook' => self::HOOK, 'failure_hook' => self::FAILURE_HOOK, 'currency_code' => $currency,
            'payment_method' => $method, 'payment_platform' => 'web', 'additional_data' => json_encode(['payment_mode' => 'web']),
            'gateway_reference' => $reference, 'is_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function useGatewayConfig(string $key, array $values): void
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
}

function stripe_paypal_test_success_hook(PaymentRequest $paymentRequest): void
{
    StripePaypalTest::$hookCalls++;
}

function stripe_paypal_test_failure_hook(PaymentRequest $paymentRequest): void
{
    StripePaypalTest::$failureHookCalls++;
}
