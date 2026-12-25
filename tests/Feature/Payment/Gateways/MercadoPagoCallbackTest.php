<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MercadoPago\MercadoPagoConfig;
use MercadoPago\Net\MPHttpClient;
use MercadoPago\Net\MPRequest;
use MercadoPago\Net\MPResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class MercadoPagoCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const FIRST_GATEWAY_PAYMENT_ID = 900001;

    private const SECOND_GATEWAY_PAYMENT_ID = 900002;

    public const SUCCESS_HOOK = __NAMESPACE__.'\\mercado_pago_callback_test_success_hook';

    public static int $successHookCalls = 0;

    private MPHttpClient $previousHttpClient;

    private MPHttpClient $mercadoPagoClient;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        self::$successHookCalls = 0;
        $this->useGatewayConfig();
        $this->previousHttpClient = MercadoPagoConfig::getHttpClient();
        $this->mercadoPagoClient = new class(gatewayPaymentIds: [self::FIRST_GATEWAY_PAYMENT_ID, self::SECOND_GATEWAY_PAYMENT_ID]) implements MPHttpClient
        {
            public array $requestedPaths = [];

            public array $idempotencyKeys = [];

            public array $paymentStatuses = [];

            public function __construct(private array $gatewayPaymentIds) {}

            public function send(MPRequest $request): MPResponse
            {
                $this->requestedPaths[] = $request->getUri();
                $this->idempotencyKeys[] = $this->getHeaderValue(headers: $request->getHeaders() ?? [], name: 'x-idempotency-key');
                $charge = json_decode((string) $request->getPayload(), true);

                return new MPResponse(201, [
                    'id' => array_shift($this->gatewayPaymentIds),
                    'status' => array_shift($this->paymentStatuses) ?? 'approved',
                    'external_reference' => $charge['external_reference'] ?? null,
                    'transaction_amount' => $charge['transaction_amount'] ?? null,
                    'currency_id' => 'BRL',
                ]);
            }

            private function getHeaderValue(array $headers, string $name): ?string
            {
                foreach ($headers as $header) {
                    [$headerName, $headerValue] = array_pad(explode(':', (string) $header, 2), 2, null);

                    if (strtolower(trim((string) $headerName)) === $name) {
                        return trim((string) $headerValue);
                    }
                }

                return null;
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

    public function test_a_resubmitted_paid_request_is_refused_without_charging_the_gateway_again(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $paymentFields = [
            'payment_id' => $paymentRequestId,
            'token' => 'mp-card-token',
            'payment_method_id' => 'visa',
            'transaction_amount' => 100,
            'installments' => 1,
            'payer' => ['email' => 'payer@example.com', 'identification' => ['type' => 'CPF', 'number' => '12345678909']],
        ];

        $firstResponse = $this->post(route('mercadopago.make_payment'), $paymentFields);
        $replayedResponse = $this->post(route('mercadopago.make_payment'), $paymentFields);

        $firstResponse->assertOk()->assertExactJson(['status' => 'success']);
        $replayedResponse->assertOk()->assertExactJson(['status' => 'fail']);
        $this->assertCount(1, $this->mercadoPagoClient->requestedPaths);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'mercadopago', 'transaction_id' => (string) self::FIRST_GATEWAY_PAYMENT_ID]);
    }

    public function test_a_retried_charge_for_the_same_payment_request_reuses_the_idempotency_key(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->mercadoPagoClient->paymentStatuses = ['in_process', 'approved'];

        $firstResponse = $this->post(route('mercadopago.make_payment'), $this->paymentFields(paymentRequestId: $paymentRequestId, cardToken: 'mp-first-card-token'));
        $retriedResponse = $this->post(route('mercadopago.make_payment'), $this->paymentFields(paymentRequestId: $paymentRequestId, cardToken: 'mp-second-card-token'));

        $firstResponse->assertOk()->assertExactJson(['status' => 'fail']);
        $retriedResponse->assertOk()->assertExactJson(['status' => 'success']);
        $this->assertCount(2, $this->mercadoPagoClient->idempotencyKeys);
        $this->assertNotNull($this->mercadoPagoClient->idempotencyKeys[0]);
        $this->assertSame($this->mercadoPagoClient->idempotencyKeys[0], $this->mercadoPagoClient->idempotencyKeys[1]);
        $this->assertStringContainsString($paymentRequestId, $this->mercadoPagoClient->idempotencyKeys[0]);
    }

    public function test_a_concurrent_charge_for_the_same_payment_request_is_refused_without_calling_the_gateway(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $heldLock = Cache::lock(AppCache::PREFIX.'mercadopago:payment:'.$paymentRequestId, 60);
        $heldLock->get();

        try {
            $response = $this->post(route('mercadopago.make_payment'), $this->paymentFields(paymentRequestId: $paymentRequestId, cardToken: 'mp-card-token'));
        } finally {
            $heldLock->release();
        }

        $response->assertStatus(409)->assertExactJson(['status' => 'fail']);
        $this->assertSame([], $this->mercadoPagoClient->requestedPaths);
        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    private function paymentFields(string $paymentRequestId, string $cardToken): array
    {
        return [
            'payment_id' => $paymentRequestId,
            'token' => $cardToken,
            'payment_method_id' => 'visa',
            'transaction_amount' => 100,
            'installments' => 1,
            'payer' => ['email' => 'payer@example.com', 'identification' => ['type' => 'CPF', 'number' => '12345678909']],
        ];
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'mercadopago', 'mode' => 'test', 'status' => 1, 'access_token' => 'TEST-mercado-pago-callback', 'public_key' => 'TEST-mercado-pago-public']);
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

    private function unpaidPaymentRequest(): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => 'add_fund_to_wallet_fail',
            'currency_code' => 'BRL',
            'payment_method' => 'mercadopago',
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function mercado_pago_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    MercadoPagoCallbackTest::$successHookCalls++;
}
