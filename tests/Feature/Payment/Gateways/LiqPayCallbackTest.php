<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class LiqPayCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const SUCCESS_HOOK = __NAMESPACE__.'\\recordLiqPaySuccessHook';

    private const GATEWAY_TRANSACTION_ID = 'liqpay-replay-001';

    private const PRIVATE_KEY = 'liqpay-test-private-key';

    public static array $successHookCalls = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/liqpay/callback');

        self::$successHookCalls = [];
        $this->storeGatewayCredentials('liqpay', ['public_key' => 'pub_test', 'private_key' => self::PRIVATE_KEY]);
    }

    public function test_a_replayed_callback_runs_the_success_hook_once_inside_the_claim_transaction(): void
    {
        $paymentRequest = $this->unpaidPaymentRequest();
        $outerTransactionLevel = DB::transactionLevel();

        $first = $this->signedCallback($paymentRequest, 'success', self::GATEWAY_TRANSACTION_ID);
        $second = $this->signedCallback($paymentRequest, 'success', 'liqpay-replay-002');

        $this->post(route('liqpay.callback'), $first)->assertRedirectContains('payment-success');
        $this->post(route('liqpay.callback'), $second)->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertSame($paymentRequest->id, self::$successHookCalls[0]['id']);
        $this->assertSame($outerTransactionLevel + 1, self::$successHookCalls[0]['transaction_level']);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1, 'payment_method' => 'liqpay', 'transaction_id' => self::GATEWAY_TRANSACTION_ID]);
    }

    public function test_a_failed_callback_leaves_the_payment_unpaid(): void
    {
        $paymentRequest = $this->unpaidPaymentRequest();

        $this->get(route('liqpay.callback', ['payment_id' => $paymentRequest->id, 'status' => 'failure']))->assertRedirectContains('payment-fail');

        $this->assertCount(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 0]);
    }

    private function signedCallback(PaymentRequest $paymentRequest, string $status, string $transactionId): array
    {
        $data = base64_encode(json_encode(['status' => $status, 'order_id' => $paymentRequest->id, 'amount' => 100, 'currency' => 'USD', 'transaction_id' => $transactionId]));

        return ['data' => $data, 'signature' => base64_encode(sha1(self::PRIVATE_KEY.$data.self::PRIVATE_KEY, true))];
    }

    private function storeGatewayCredentials(string $key, array $credentials): void
    {
        $values = json_encode($credentials);
        $row = ['mode' => 'test', 'test_values' => $values, 'live_values' => $values, 'is_active' => 1];
        $query = DB::table('addon_settings')->where('key_name', $key)->where('settings_type', 'payment_config');

        $query->exists()
            ? $query->update($row)
            : DB::table('addon_settings')->insert([...$row, 'id' => (string) Str::uuid(), 'key_name' => $key, 'settings_type' => 'payment_config', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function unpaidPaymentRequest(): PaymentRequest
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => 'liqpay_callback_test_failure_hook_not_defined',
            'currency_code' => 'USD',
            'payment_method' => 'liqpay',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'payment_platform' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($paymentRequestId);
    }
}

function recordLiqPaySuccessHook(PaymentRequest $paymentRequest): void
{
    LiqPayCallbackTest::$successHookCalls[] = ['id' => $paymentRequest->id, 'transaction_level' => DB::transactionLevel()];
}
