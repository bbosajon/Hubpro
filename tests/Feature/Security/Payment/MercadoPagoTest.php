<?php

namespace Tests\Feature\Security\Payment;

use App\Models\PaymentRequest;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use MercadoPago\MercadoPagoConfig;
use MercadoPago\Net\MPHttpClient;
use MercadoPago\Net\MPRequest;
use MercadoPago\Net\MPResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class MercadoPagoTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const FIRST_GATEWAY_PAYMENT_ID = 900001;

    public const SUCCESS_HOOK = __NAMESPACE__.'\\mercado_pago_security_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\mercado_pago_security_test_failure_hook';

    public static int $successHookCalls = 0;

    public static int $failureHookCalls = 0;

    private MPHttpClient $previousHttpClient;

    private MPHttpClient $mercadoPagoClient;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        self::$successHookCalls = 0;
        self::$failureHookCalls = 0;
        $this->useGatewayConfig();
        $this->previousHttpClient = MercadoPagoConfig::getHttpClient();
        $this->mercadoPagoClient = new class(gatewayPaymentIds: [900001, 900002, 900003, 900004]) implements MPHttpClient
        {
            public array $requestedPaths = [];

            public array $charges = [];

            public array $overrides = [];

            public bool $throw = false;

            public function __construct(private array $gatewayPaymentIds) {}

            public function send(MPRequest $request): MPResponse
            {
                $this->requestedPaths[] = $request->getUri();
                $charge = json_decode((string) $request->getPayload(), true);
                $this->charges[] = $charge;

                if ($this->throw) {
                    throw new \RuntimeException('secret-gateway-detail');
                }

                return new MPResponse(201, [
                    'id' => array_shift($this->gatewayPaymentIds),
                    'status' => 'approved',
                    'external_reference' => $charge['external_reference'] ?? null,
                    'transaction_amount' => $charge['transaction_amount'] ?? null,
                    'currency_id' => 'BRL',
                    ...$this->overrides,
                ]);
            }
        };
        MercadoPagoConfig::setHttpClient($this->mercadoPagoClient);

        $this->requireCorePaymentRoutes('payment/mercadopago/make-payment');
    }

    protected function tearDown(): void
    {
        MercadoPagoConfig::setHttpClient($this->previousHttpClient);

        parent::tearDown();
    }

    public function test_the_server_amount_is_charged_not_the_client_amount(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(amount: '250.75');

        $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 1))->assertOk()->assertExactJson(['status' => 'success']);

        $this->assertEqualsWithDelta(250.75, $this->mercadoPagoClient->charges[0]['transaction_amount'], 0.0001);
        $this->assertSame($paymentRequestId, $this->mercadoPagoClient->charges[0]['external_reference']);
    }

    public function test_an_already_paid_request_is_refused(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(isPaid: 1);

        $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 100))->assertOk()->assertExactJson(['status' => 'fail']);

        $this->assertCount(0, $this->mercadoPagoClient->requestedPaths);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_an_unknown_request_is_refused(): void
    {
        $this->post(route('mercadopago.make_payment'), $this->fields((string) Str::uuid(), 100))->assertOk()->assertExactJson(['status' => 'fail']);

        $this->assertCount(0, $this->mercadoPagoClient->requestedPaths);
    }

    public function test_an_approved_response_for_a_different_reference_does_not_settle(): void
    {
        $this->mercadoPagoClient->overrides = ['external_reference' => (string) Str::uuid()];
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 100))->assertOk()->assertExactJson(['status' => 'fail']);

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_an_approved_response_for_a_different_amount_or_currency_does_not_settle(): void
    {
        foreach ([['transaction_amount' => 1], ['currency_id' => 'ARS']] as $override) {
            $this->mercadoPagoClient->overrides = $override;
            $paymentRequestId = $this->unpaidPaymentRequest();

            $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 100))->assertExactJson(['status' => 'fail']);

            $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
        }
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_a_gateway_failure_leaks_no_exception_data(): void
    {
        $this->mercadoPagoClient->throw = true;
        $paymentRequestId = $this->unpaidPaymentRequest();

        $response = $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 100));

        $response->assertStatus(500);
        $this->assertSame(['status', 'message'], array_keys($response->json()));
        $this->assertStringNotContainsString('secret-gateway-detail', $response->getContent());
    }

    public function test_an_approved_payment_settles_once(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $fields = $this->fields($paymentRequestId, 100);

        $this->post(route('mercadopago.make_payment'), $fields)->assertExactJson(['status' => 'success']);
        $this->post(route('mercadopago.make_payment'), $fields)->assertExactJson(['status' => 'fail']);

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'mercadopago']);
    }

    public function test_a_request_in_another_currency_than_the_account_is_refused_before_charging(): void
    {
        $this->useGatewayConfig(country: 'argentina');
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 100))->assertOk()->assertExactJson(['status' => 'fail']);

        $this->assertCount(0, $this->mercadoPagoClient->requestedPaths);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    public function test_an_approved_charge_that_cannot_be_verified_is_logged_at_error_level_with_both_ids(): void
    {
        Log::spy();
        $this->mercadoPagoClient->overrides = ['currency_id' => 'ARS'];
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 100))->assertExactJson(['status' => 'fail']);

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $message === 'payment_verification_failed'
            && $context['gateway_payment_id'] === self::FIRST_GATEWAY_PAYMENT_ID
            && $context['payment_request_id'] === $paymentRequestId);
    }

    public function test_a_gateway_reported_amount_that_is_not_a_plain_decimal_fails_verification_without_a_server_error(): void
    {
        $this->mercadoPagoClient->overrides = ['transaction_amount' => 1.0e20];
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->post(route('mercadopago.make_payment'), $this->fields($paymentRequestId, 100))->assertOk()->assertExactJson(['status' => 'fail']);

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    public function test_a_forged_success_redirect_for_an_unpaid_request_goes_to_the_fail_page(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->get(route('mercadopago.callback', ['status' => 'success', 'payment_id' => $paymentRequestId]))->assertRedirectContains('payment-fail');

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    public function test_the_success_redirect_for_a_paid_request_goes_to_the_success_page(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(isPaid: 1);

        $this->get(route('mercadopago.callback', ['status' => 'success', 'payment_id' => $paymentRequestId]))->assertRedirectContains('payment-success');
    }

    public function test_a_forged_fail_redirect_does_not_run_the_failure_hook_but_the_payers_own_session_does(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->get(route('mercadopago.callback', ['status' => 'fail', 'payment_id' => $paymentRequestId]))->assertRedirectContains('payment-fail');
        $this->assertSame(0, self::$failureHookCalls);

        $this->withSession(['mercadopago_payment_id' => $paymentRequestId])->get(route('mercadopago.callback', ['status' => 'fail', 'payment_id' => $paymentRequestId]));
        $this->assertSame(1, self::$failureHookCalls);

        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1]);
        $this->withSession(['mercadopago_payment_id' => $paymentRequestId])->get(route('mercadopago.callback', ['status' => 'fail', 'payment_id' => $paymentRequestId]));
        $this->assertSame(1, self::$failureHookCalls);
    }

    private function fields(string $paymentRequestId, mixed $clientAmount): array
    {
        return [
            'payment_id' => $paymentRequestId,
            'token' => 'mp-card-token',
            'payment_method_id' => 'visa',
            'transaction_amount' => $clientAmount,
            'installments' => 1,
            'payer' => ['email' => 'payer@example.com', 'identification' => ['type' => 'CPF', 'number' => '12345678909']],
        ];
    }

    private function useGatewayConfig(string $country = 'brasil'): void
    {
        $values = json_encode(['gateway' => 'mercadopago', 'mode' => 'test', 'status' => 1, 'supported_country' => $country, 'access_token' => 'TEST-fake-'.Str::random(12), 'public_key' => 'TEST-mercado-pago-public']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'mercadopago', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'mercadopago', 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $values, 'test_values' => $values, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidPaymentRequest(string $amount = '100', int $isPaid = 0): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => $amount,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => 'BRL',
            'payment_method' => 'mercadopago',
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => $isPaid,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function mercado_pago_security_test_success_hook(PaymentRequest $paymentRequest): void
{
    MercadoPagoTest::$successHookCalls++;
}

function mercado_pago_security_test_failure_hook(PaymentRequest $paymentRequest): void
{
    MercadoPagoTest::$failureHookCalls++;
}
