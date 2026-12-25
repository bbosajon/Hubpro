<?php

namespace Tests\Feature\Payment\Gateways;

use App\Http\Controllers\Payment_Methods\FlutterwaveV3Controller;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class FlutterwaveV3CallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const TRANSACTION_ID = '4815162342';

    public const PAYMENT_AMOUNT = 100;

    public const TX_REF = 'flutterwave-callback-test-reference';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\flutterwave_v3_callback_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\flutterwave_v3_callback_test_failure_hook';

    public static int $successHookCalls = 0;

    public static int $failureHookCalls = 0;

    public static bool $isGatewayUnreachable = false;

    public static array $verifiedTransactionIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/flutterwave-v3/callback');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        self::$failureHookCalls = 0;
        self::$isGatewayUnreachable = false;
        self::$verifiedTransactionIds = [];
        $this->useGatewayConfig();
        $this->app->instance(FlutterwaveV3Controller::class, new class(paymentRequestService: app(PaymentRequestService::class)) extends FlutterwaveV3Controller
        {
            protected function getVerifiedTransaction(string $transactionId): ?object
            {
                FlutterwaveV3CallbackTest::$verifiedTransactionIds[] = $transactionId;

                if (FlutterwaveV3CallbackTest::$isGatewayUnreachable) {
                    return null;
                }

                return json_decode(json_encode([
                    'status' => 'success',
                    'data' => ['id' => $transactionId, 'status' => 'successful', 'tx_ref' => FlutterwaveV3CallbackTest::TX_REF, 'amount' => FlutterwaveV3CallbackTest::PAYMENT_AMOUNT, 'currency' => 'USD'],
                ]));
            }
        });
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $callbackUrl = route('flutterwave-v3.callback', ['payment_id' => $paymentRequestId, 'status' => 'successful', 'transaction_id' => self::TRANSACTION_ID]);

        $firstResponse = $this->get($callbackUrl);
        $replayedResponse = $this->get($callbackUrl);

        $firstResponse->assertRedirect();
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $this->assertSame([self::TRANSACTION_ID, self::TRANSACTION_ID], self::$verifiedTransactionIds);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'flutterwave', 'transaction_id' => self::TRANSACTION_ID]);
    }

    public function test_an_unreachable_gateway_takes_the_failed_payment_path(): void
    {
        self::$isGatewayUnreachable = true;
        $paymentRequestId = $this->unpaidPaymentRequest();

        $response = $this->get(route('flutterwave-v3.callback', ['payment_id' => $paymentRequestId, 'status' => 'successful', 'transaction_id' => self::TRANSACTION_ID, 'tx_ref' => self::TX_REF]));

        $response->assertRedirect();
        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(1, self::$failureHookCalls);
        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'flutterwave', 'mode' => 'test', 'status' => 1, 'secret_key' => 'FLWSECK_TEST-gateway-callback', 'public_key' => 'FLWPUBK_TEST-gateway-callback', 'hash' => 'gateway-callback']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'flutterwave', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'flutterwave', 'settings_type' => 'payment_config', 'mode' => 'test',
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
            'payment_amount' => self::PAYMENT_AMOUNT,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => 'USD',
            'payment_method' => 'flutterwave',
            'gateway_reference' => self::TX_REF,
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function flutterwave_v3_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    FlutterwaveV3CallbackTest::$successHookCalls++;
}

function flutterwave_v3_callback_test_failure_hook(PaymentRequest $paymentRequest): void
{
    FlutterwaveV3CallbackTest::$failureHookCalls++;
}
