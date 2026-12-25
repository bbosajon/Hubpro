<?php

namespace Tests\Feature\Payment\Gateways;

use App\Http\Controllers\Payment_Methods\BkashPaymentController;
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

class BkashCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    public const TRANSACTION_ID = 'BKASH-TRX-REPLAY';

    public const GATEWAY_PAYMENT_ID = 'TR0011bkashReplay';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\bkash_callback_test_success_hook';

    public const THROWING_SUCCESS_HOOK = __NAMESPACE__.'\\bkash_callback_test_throwing_success_hook';

    public static int $successHookCalls = 0;

    public static array $executedPaymentIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/bkash/callback');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        self::$executedPaymentIds = [];
        $this->useGatewayConfig();
        $this->app->bind(BkashPaymentController::class, fn ($app): BkashPaymentController => new class($app->make(PaymentRequestService::class)) extends BkashPaymentController
        {
            public function getToken()
            {
                return ['id_token' => 'bkash-id-token'];
            }

            protected function executePayment(string $paymentId, string $auth): mixed
            {
                BkashCallbackTest::$executedPaymentIds[] = $paymentId;

                return (object) ['statusCode' => '0000', 'transactionStatus' => 'Completed', 'amount' => '100.00', 'currency' => 'BDT', 'trxID' => BkashCallbackTest::TRANSACTION_ID];
            }
        });
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $callbackUrl = route('bkash.callback', ['payment_id' => $paymentRequestId, 'paymentID' => self::GATEWAY_PAYMENT_ID, 'status' => 'success']);

        $firstResponse = $this->get($callbackUrl);
        $replayedResponse = $this->get($callbackUrl);

        $firstResponse->assertRedirect();
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $this->assertSame([self::GATEWAY_PAYMENT_ID], self::$executedPaymentIds);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'bkash', 'transaction_id' => self::TRANSACTION_ID]);
    }

    public function test_a_throwing_success_hook_leaves_the_payment_unpaid_so_a_retried_callback_settles_it(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(successHook: self::THROWING_SUCCESS_HOOK);
        $callbackUrl = route('bkash.callback', ['payment_id' => $paymentRequestId, 'paymentID' => self::GATEWAY_PAYMENT_ID, 'status' => 'success']);

        $this->get($callbackUrl)->assertServerError();

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'transaction_id' => null]);

        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['success_hook' => self::SUCCESS_HOOK]);
        $this->get($callbackUrl)->assertRedirect();

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'bkash', 'transaction_id' => self::TRANSACTION_ID]);
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'bkash', 'mode' => 'test', 'status' => 1, 'app_key' => 'bkash-app-key', 'app_secret' => 'bkash-app-secret', 'username' => 'bkash-user', 'password' => 'bkash-password']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'bkash', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'bkash', 'settings_type' => 'payment_config', 'mode' => 'test',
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
            'currency_code' => 'BDT',
            'payment_method' => 'bkash',
            'gateway_reference' => self::GATEWAY_PAYMENT_ID,
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function bkash_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    BkashCallbackTest::$successHookCalls++;
}

function bkash_callback_test_throwing_success_hook(PaymentRequest $paymentRequest): void
{
    throw new RuntimeException('Bkash success hook failed');
}
