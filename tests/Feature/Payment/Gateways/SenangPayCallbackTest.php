<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class SenangPayCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const SUCCESS_HOOK = __NAMESPACE__.'\\recordSenangPaySuccessHook';

    private const CALLBACK_PATH = 'payment/senang-pay/callback';

    private const GATEWAY_TRANSACTION_ID = 'senang-replay-001';

    private const SECRET = 'senang-test-secret';

    public static array $successHookCalls = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/senang-pay/callback');

        self::$successHookCalls = [];
        $this->storeGatewayCredentials('senang_pay', ['merchant_id' => '123', 'secret_key' => self::SECRET]);
    }

    public function test_a_replayed_return_runs_the_success_hook_once_inside_the_claim_transaction(): void
    {
        $paymentRequest = $this->unpaidPaymentRequest();
        $outerTransactionLevel = DB::transactionLevel();

        $this->get($this->signedReturnUrl($paymentRequest, 1, self::GATEWAY_TRANSACTION_ID))->assertRedirectContains('payment-success');
        $this->get($this->signedReturnUrl($paymentRequest, 1, 'senang-replay-002'))->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertSame($paymentRequest->id, self::$successHookCalls[0]['id']);
        $this->assertSame($outerTransactionLevel + 1, self::$successHookCalls[0]['transaction_level']);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1, 'payment_method' => 'senang_pay', 'transaction_id' => self::GATEWAY_TRANSACTION_ID]);
    }

    public function test_a_failed_return_leaves_the_payment_unpaid(): void
    {
        $paymentRequest = $this->unpaidPaymentRequest();

        $this->withSession(['payment_id' => $paymentRequest->id])
            ->get(url(self::CALLBACK_PATH).'?'.http_build_query(['status_id' => 0, 'transaction_id' => self::GATEWAY_TRANSACTION_ID]))
            ->assertRedirectContains('payment-fail');

        $this->assertCount(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 0]);
    }

    private function signedReturnUrl(PaymentRequest $paymentRequest, int $statusId, string $transactionId): string
    {
        $query = ['status_id' => $statusId, 'order_id' => $paymentRequest->id, 'transaction_id' => $transactionId, 'msg' => 'ok'];
        $query['hash'] = hash_hmac('sha256', self::SECRET.$statusId.$paymentRequest->id.$transactionId.'ok', self::SECRET);

        return url(self::CALLBACK_PATH).'?'.http_build_query($query);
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
            'failure_hook' => 'senang_pay_callback_test_failure_hook_not_defined',
            'currency_code' => 'MYR',
            'payment_method' => 'senang_pay',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'payment_platform' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($paymentRequestId);
    }
}

function recordSenangPaySuccessHook(PaymentRequest $paymentRequest): void
{
    SenangPayCallbackTest::$successHookCalls[] = ['id' => $paymentRequest->id, 'transaction_level' => DB::transactionLevel()];
}
