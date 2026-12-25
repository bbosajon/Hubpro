<?php

namespace Tests\Feature\Payment\Gateways;

use App\Http\Controllers\Payment_Methods\PaystackController;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class PaystackCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const GATEWAY_REFERENCE = 'paystack-gateway-ref';

    private const FIRST_TRANSACTION_REFERENCE = 'paystack-first-trxref';

    private const REPLAYED_TRANSACTION_REFERENCE = 'paystack-replayed-trxref';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\paystack_callback_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\paystack_callback_test_failure_hook';

    public static int $successHookCalls = 0;

    public static int $failureHookCalls = 0;

    public static bool $isGatewayUnreachable = false;

    public static array $verifiedReferences = [];

    public static mixed $verifiedMetadata = null;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paystack/callback');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        self::$failureHookCalls = 0;
        self::$isGatewayUnreachable = false;
        self::$verifiedReferences = [];
        self::$verifiedMetadata = null;
        $this->useGatewayConfig();
        $this->app->instance(PaystackController::class, new class(paymentRequestService: app(PaymentRequestService::class)) extends PaystackController
        {
            protected function getPayStackPaymentData(string $reference): ?array
            {
                PaystackCallbackTest::$verifiedReferences[] = $reference;

                if (PaystackCallbackTest::$isGatewayUnreachable) {
                    return null;
                }

                return ['status' => true, 'data' => ['status' => 'success', 'reference' => $reference, 'amount' => 10000, 'currency' => 'USD', 'metadata' => PaystackCallbackTest::$verifiedMetadata]];
            }
        });
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();

        $firstResponse = $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => self::GATEWAY_REFERENCE, 'trxref' => self::FIRST_TRANSACTION_REFERENCE]));
        $replayedResponse = $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => self::GATEWAY_REFERENCE, 'trxref' => self::REPLAYED_TRANSACTION_REFERENCE]));

        $firstResponse->assertRedirect();
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $this->assertSame([self::GATEWAY_REFERENCE, self::GATEWAY_REFERENCE], self::$verifiedReferences);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'paystack', 'transaction_id' => self::GATEWAY_REFERENCE]);
    }

    public function test_an_unreachable_gateway_takes_the_failed_payment_path(): void
    {
        self::$isGatewayUnreachable = true;
        $paymentRequestId = $this->unpaidPaymentRequest();

        $response = $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => self::GATEWAY_REFERENCE, 'trxref' => self::FIRST_TRANSACTION_REFERENCE]));

        $response->assertRedirect();
        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(1, self::$failureHookCalls);
        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    public function test_a_callback_for_a_reference_issued_before_the_pay_page_was_reopened_still_settles(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/test-access-code']])]);

        $this->get(route('paystack.pay', ['payment_id' => $paymentRequestId]))->assertRedirect('https://checkout.paystack.com/test-access-code');
        $this->get(route('paystack.pay', ['payment_id' => $paymentRequestId]))->assertRedirect('https://checkout.paystack.com/test-access-code');

        $initializedRequests = Http::recorded()->map(fn (array $exchange) => $exchange[0]->data())->values();
        $firstReference = $initializedRequests[0]['reference'];
        $this->assertCount(2, $initializedRequests);
        $this->assertNotSame($firstReference, $initializedRequests[1]['reference']);
        $this->assertSame(['payment_id' => $paymentRequestId], json_decode($initializedRequests[0]['metadata'], true));

        self::$verifiedMetadata = json_decode($initializedRequests[0]['metadata'], true);
        $response = $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => $firstReference, 'trxref' => $firstReference]));

        $this->assertStringContainsString(route('payment-success'), (string) $response->headers->get('Location'));
        $this->assertSame([$firstReference], self::$verifiedReferences);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'transaction_id' => $firstReference, 'gateway_reference' => $initializedRequests[1]['reference']]);
    }

    public function test_an_earlier_reference_issued_for_another_payment_request_settles_nothing(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $otherPaymentRequestId = $this->unpaidPaymentRequest(gatewayReference: 'paystack-other-gateway-ref');
        $otherReference = $this->issuedReferences(paymentRequestId: $otherPaymentRequestId, visits: 1)[0];
        self::$verifiedMetadata = ['payment_id' => $paymentRequestId];

        $response = $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => 'paystack-forged-ref']));
        $crossedResponse = $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => $otherReference.'x']));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertStringContainsString(route('payment-fail'), (string) $crossedResponse->headers->get('Location'));
        $this->assertSame([], self::$verifiedReferences);
        $this->assertSame(0, self::$successHookCalls);
        $this->assertSame(0, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'transaction_id' => null]);
    }

    public function test_an_earlier_reference_verified_with_another_requests_metadata_settles_nothing(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        [$firstReference] = $this->issuedReferences(paymentRequestId: $paymentRequestId, visits: 2);
        self::$verifiedMetadata = ['payment_id' => (string) Str::uuid()];

        $response = $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => $firstReference]));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$successHookCalls);
        $this->assertSame(0, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'transaction_id' => null]);
    }

    public function test_a_second_paid_reference_for_a_paid_request_is_flagged_as_unapplied(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        [$firstReference, $secondReference] = $this->issuedReferences(paymentRequestId: $paymentRequestId, visits: 2);
        self::$verifiedMetadata = ['payment_id' => $paymentRequestId];

        $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => $secondReference]));
        $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => $secondReference]));

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'unapplied_reason' => null]);

        $this->get(route('paystack.callback', ['payment_id' => $paymentRequestId, 'reference' => $firstReference]));

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', [
            'id' => $paymentRequestId,
            'is_paid' => 1,
            'transaction_id' => $secondReference,
            'unapplied_reason' => PaymentRequestService::UNAPPLIED_DUPLICATE_CAPTURE,
        ]);
    }

    private function issuedReferences(string $paymentRequestId, int $visits): array
    {
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/test-access-code']])]);
        $alreadyRecorded = Http::recorded()->count();

        for ($visit = 0; $visit < $visits; $visit++) {
            $this->get(route('paystack.pay', ['payment_id' => $paymentRequestId]))->assertRedirect();
        }

        return Http::recorded()->slice($alreadyRecorded)->map(fn (array $exchange) => $exchange[0]->data()['reference'])->values()->all();
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'paystack', 'mode' => 'test', 'status' => 1, 'public_key' => 'pk_test_gateway_callback', 'secret_key' => 'sk_test_gateway_callback', 'merchant_email' => 'merchant@example.com']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'paystack', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'paystack', 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $values, 'test_values' => $values, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidPaymentRequest(string $gatewayReference = self::GATEWAY_REFERENCE): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => 'USD',
            'payment_method' => 'paystack',
            'gateway_reference' => $gatewayReference,
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function paystack_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    PaystackCallbackTest::$successHookCalls++;
}

function paystack_callback_test_failure_hook(PaymentRequest $paymentRequest): void
{
    PaystackCallbackTest::$failureHookCalls++;
}
