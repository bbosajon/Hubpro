<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class StripeCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const CHECKOUT_SESSION_ID = 'cs_test_replay';

    private const PAYMENT_INTENT_ID = 'pi_test_replay';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\stripe_callback_test_success_hook';

    public const THROWING_SUCCESS_HOOK = __NAMESPACE__.'\\stripe_callback_test_throwing_success_hook';

    public static int $successHookCalls = 0;

    private ClientInterface $stripeClient;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/stripe/success');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        $this->useGatewayConfig();
        $this->stripeClient = new class(sessionId: self::CHECKOUT_SESSION_ID, paymentIntentId: self::PAYMENT_INTENT_ID) implements ClientInterface
        {
            public array $requestedUrls = [];

            public ?string $clientReferenceId = null;

            public function __construct(private readonly string $sessionId, private readonly string $paymentIntentId) {}

            public function request($method, $absUrl, $headers, $params, $hasFile): array
            {
                $this->requestedUrls[] = $absUrl;

                return [json_encode([
                    'id' => $this->sessionId,
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'status' => 'complete',
                    'payment_intent' => $this->paymentIntentId,
                    'client_reference_id' => $this->clientReferenceId,
                    'amount_total' => 10000,
                    'currency' => 'usd',
                ]), 200, []];
            }
        };
        ApiRequestor::setHttpClient($this->stripeClient);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $successUrl = route('stripe.success', ['payment_session_id' => self::CHECKOUT_SESSION_ID, 'payment_id' => $paymentRequestId]);

        $firstResponse = $this->get($successUrl);
        $replayedResponse = $this->get($successUrl);

        $firstResponse->assertRedirect();
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $this->assertCount(1, $this->stripeClient->requestedUrls);
        $this->assertStringEndsWith('/v1/checkout/sessions/'.self::CHECKOUT_SESSION_ID, $this->stripeClient->requestedUrls[0]);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'stripe', 'transaction_id' => self::PAYMENT_INTENT_ID]);
    }

    public function test_a_throwing_success_hook_rolls_the_claim_back_so_the_verifiable_callback_can_be_retried(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(successHook: self::THROWING_SUCCESS_HOOK);

        $this->get(route('stripe.success', ['payment_session_id' => self::CHECKOUT_SESSION_ID, 'payment_id' => $paymentRequestId]))->assertServerError();

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'transaction_id' => null]);
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'stripe', 'mode' => 'test', 'status' => 1, 'api_key' => 'sk_test_gateway_callback', 'published_key' => 'pk_test_gateway_callback']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'stripe', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'stripe', 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $values, 'test_values' => $values, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidPaymentRequest(string $successHook = self::SUCCESS_HOOK): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => $successHook,
            'failure_hook' => 'add_fund_to_wallet_fail',
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'gateway_reference' => self::CHECKOUT_SESSION_ID,
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->stripeClient->clientReferenceId = $paymentRequestId;

        return $paymentRequestId;
    }
}

function stripe_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    StripeCallbackTest::$successHookCalls++;
}

function stripe_callback_test_throwing_success_hook(PaymentRequest $paymentRequest): void
{
    throw new RuntimeException('Stripe success hook failed');
}
