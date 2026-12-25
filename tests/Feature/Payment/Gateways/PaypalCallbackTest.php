<?php

namespace Tests\Feature\Payment\Gateways;

use App\Http\Controllers\Payment_Methods\PaypalPaymentController;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class PaypalCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    public const ORDER_ID = 'paypal-order-token';

    public const CAPTURE_ID = 'paypal-capture-replay';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\paypal_callback_test_success_hook';

    public const THROWING_SUCCESS_HOOK = __NAMESPACE__.'\\paypal_callback_test_throwing_success_hook';

    public static int $successHookCalls = 0;

    public static int $captureCalls = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paypal/success');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        self::$captureCalls = 0;
        $this->useGatewayConfig();
        $this->app->bind(PaypalPaymentController::class, fn ($app): PaypalPaymentController => new class($app->make(PaymentRequestService::class)) extends PaypalPaymentController
        {
            public function token(): bool|string
            {
                return json_encode(['access_token' => 'paypal-test-access-token']);
            }

            protected function captureOrder(string $accessToken, string $orderToken): mixed
            {
                PaypalCallbackTest::$captureCalls++;

                return (object) [
                    'status' => 'COMPLETED',
                    'id' => PaypalCallbackTest::CAPTURE_ID,
                    'purchase_units' => [(object) ['payments' => (object) ['captures' => [(object) ['status' => 'COMPLETED', 'amount' => (object) ['value' => '100.00', 'currency_code' => 'USD']]]]]],
                ];
            }
        });
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $successUrl = route('paypal.success', ['payment_id' => $paymentRequestId, 'token' => self::ORDER_ID]);

        $firstResponse = $this->get($successUrl);
        $replayedResponse = $this->get($successUrl);

        $firstResponse->assertRedirect();
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $this->assertSame(1, self::$captureCalls);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'paypal', 'transaction_id' => self::CAPTURE_ID]);
    }

    public function test_a_throwing_success_hook_leaves_the_payment_unpaid_so_a_retried_callback_settles_it(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(successHook: self::THROWING_SUCCESS_HOOK);
        $callbackUrl = route('paypal.success', ['payment_id' => $paymentRequestId, 'token' => self::ORDER_ID]);

        $this->get($callbackUrl)->assertServerError();

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'transaction_id' => null]);

        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['success_hook' => self::SUCCESS_HOOK]);
        $this->get($callbackUrl)->assertRedirect();

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'paypal', 'transaction_id' => self::CAPTURE_ID]);
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'paypal', 'mode' => 'test', 'status' => 1, 'client_id' => 'paypal-test-client', 'client_secret' => 'paypal-test-secret']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'paypal', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'paypal', 'settings_type' => 'payment_config', 'mode' => 'test',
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
            'payment_method' => 'paypal',
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'gateway_reference' => self::ORDER_ID,
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function paypal_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    PaypalCallbackTest::$successHookCalls++;
}

function paypal_callback_test_throwing_success_hook(PaymentRequest $paymentRequest): void
{
    throw new RuntimeException('Paypal success hook failed');
}
