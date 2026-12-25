<?php

namespace Tests\Feature\Security\Payment;

use App\Models\PaymentRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class LiqPaySenangPayTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const HOOK = __NAMESPACE__.'\\recordLiqPaySenangPaySecurityHook';

    private const FAILURE_HOOK = __NAMESPACE__.'\\recordLiqPaySenangPaySecurityFailureHook';

    public static array $hookCalls = [];

    public static array $failureHookCalls = [];

    private string $privateKey;

    private string $secret;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/liqpay/callback', 'payment/senang-pay/callback');

        $this->privateKey = Str::random(24);
        $this->secret = Str::random(24);
        self::$hookCalls = [];
        self::$failureHookCalls = [];
        $this->storeGatewayCredentials('liqpay', ['public_key' => 'pub_'.Str::random(8), 'private_key' => $this->privateKey]);
        $this->storeGatewayCredentials('senang_pay', ['merchant_id' => '123', 'secret_key' => $this->secret]);
    }

    public function test_liqpay_success_without_a_valid_signature_leaves_the_request_unpaid(): void
    {
        $request = $this->paymentRequest('liqpay', 'USD');
        $data = $this->liqPayData($request, 'success');

        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => 'forged', 'payment_id' => $request->id])->assertRedirectContains('payment-fail');
        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $this->liqPaySignature($data, Str::random(24))])->assertRedirectContains('payment-fail');
        $this->get(route('liqpay.callback', ['payment_id' => $request->id, 'status' => 'success']))->assertRedirectContains('payment-fail');

        $this->assertUnpaid($request);
    }

    public function test_liqpay_signature_for_one_request_does_not_settle_another(): void
    {
        $requestA = $this->paymentRequest('liqpay', 'USD');
        $requestB = $this->paymentRequest('liqpay', 'USD');
        $data = $this->liqPayData($requestA, 'success');

        $this->post(route('liqpay.callback', ['payment_id' => $requestB->id]), ['data' => $data, 'signature' => $this->liqPaySignature($data)]);

        $this->assertDatabaseHas('payment_requests', ['id' => $requestB->id, 'is_paid' => 0]);
        $this->assertSame([$requestA->id], self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestA->id, 'is_paid' => 1]);
    }

    public function test_liqpay_amount_or_currency_mismatch_does_not_settle(): void
    {
        $request = $this->paymentRequest('liqpay', 'USD');

        foreach ([['amount' => 1.0, 'currency' => 'USD'], ['amount' => 100.0, 'currency' => 'EUR']] as $override) {
            $data = $this->liqPayData($request, 'success', $override);
            $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $this->liqPaySignature($data)])->assertRedirectContains('payment-fail');
        }

        $this->assertUnpaid($request);
    }

    public function test_liqpay_signed_success_marks_paid_and_replay_runs_the_hook_once(): void
    {
        $request = $this->paymentRequest('liqpay', 'USD');
        $data = $this->liqPayData($request, 'success');
        $signature = $this->liqPaySignature($data);

        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $signature])->assertRedirectContains('payment-success');
        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $signature])->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 1, 'payment_method' => 'liqpay', 'transaction_id' => '777']);
    }

    public function test_liqpay_signed_failure_status_leaves_the_request_unpaid(): void
    {
        $request = $this->paymentRequest('liqpay', 'USD');
        $data = $this->liqPayData($request, 'failure');

        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $this->liqPaySignature($data)])->assertRedirectContains('payment-fail');

        $this->assertUnpaid($request);
    }

    public function test_senang_pay_success_without_a_valid_hash_leaves_the_request_unpaid(): void
    {
        $request = $this->paymentRequest('senang_pay', 'MYR');
        $query = ['status_id' => 1, 'order_id' => $request->id, 'transaction_id' => 'sp-1', 'msg' => 'ok'];

        $this->withSession(['payment_id' => $request->id])->get($this->senangPayUrl($query))->assertRedirectContains('payment-fail');
        $this->get($this->senangPayUrl([...$query, 'hash' => 'forged']))->assertRedirectContains('payment-fail');
        $this->get($this->senangPayUrl([...$query, 'hash' => $this->senangPayHash($query, Str::random(24))]))->assertRedirectContains('payment-fail');
        $this->get($this->senangPayUrl([...$query, 'transaction_id' => 'sp-2', 'hash' => $this->senangPayHash($query)]))->assertRedirectContains('payment-fail');

        $this->assertUnpaid($request);
    }

    public function test_senang_pay_hash_for_one_request_does_not_settle_another_through_the_session(): void
    {
        $requestA = $this->paymentRequest('senang_pay', 'MYR');
        $requestB = $this->paymentRequest('senang_pay', 'MYR');
        $query = ['status_id' => 1, 'order_id' => $requestA->id, 'transaction_id' => 'sp-1', 'msg' => 'ok'];

        $this->withSession(['payment_id' => $requestB->id])->get($this->senangPayUrl([...$query, 'hash' => $this->senangPayHash($query)]));

        $this->assertDatabaseHas('payment_requests', ['id' => $requestB->id, 'is_paid' => 0]);
        $this->assertSame([$requestA->id], self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestA->id, 'is_paid' => 1]);
    }

    public function test_senang_pay_signed_success_marks_paid_and_replay_runs_the_hook_once(): void
    {
        $request = $this->paymentRequest('senang_pay', 'MYR');
        $query = ['status_id' => 1, 'order_id' => $request->id, 'transaction_id' => 'sp-1', 'msg' => 'Payment_was_successful'];
        $query['hash'] = $this->senangPayHash($query);

        $this->get($this->senangPayUrl($query))->assertRedirectContains('payment-success');
        $this->get($this->senangPayUrl($query))->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 1, 'payment_method' => 'senang_pay', 'transaction_id' => 'sp-1']);
    }

    public function test_senang_pay_signed_failure_status_leaves_the_request_unpaid(): void
    {
        $request = $this->paymentRequest('senang_pay', 'MYR');
        $query = ['status_id' => 0, 'order_id' => $request->id, 'transaction_id' => 'sp-1', 'msg' => 'declined'];
        $query['hash'] = $this->senangPayHash($query);

        $this->get($this->senangPayUrl($query))->assertRedirectContains('payment-fail');

        $this->assertUnpaid($request);
    }

    public function test_liqpay_sandbox_status_settles_only_in_test_mode(): void
    {
        $request = $this->paymentRequest('liqpay', 'USD');
        $data = $this->liqPayData($request, 'sandbox');
        $signature = $this->liqPaySignature($data);

        DB::table('addon_settings')->where('key_name', 'liqpay')->where('settings_type', 'payment_config')->update(['mode' => 'live']);
        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $signature])->assertRedirectContains('payment-fail');
        $this->assertUnpaid($request);

        DB::table('addon_settings')->where('key_name', 'liqpay')->where('settings_type', 'payment_config')->update(['mode' => 'test']);
        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $signature])->assertRedirectContains('payment-success');
        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 1]);
    }

    public function test_liqpay_failure_hook_runs_only_for_failure_statuses(): void
    {
        foreach (['failure', 'error', 'reversed'] as $status) {
            $request = $this->paymentRequest('liqpay', 'USD');
            $data = $this->liqPayData($request, $status);
            $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $this->liqPaySignature($data)])->assertRedirectContains('payment-fail');
            $this->assertContains($request->id, self::$failureHookCalls);
        }

        self::$failureHookCalls = [];
        foreach (['processing', 'wait_secure', '3ds_verify', 'wait_accept'] as $status) {
            $request = $this->paymentRequest('liqpay', 'USD');
            $data = $this->liqPayData($request, $status);
            $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $this->liqPaySignature($data)])->assertRedirectContains('payment-fail');
            $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
        }
        $this->assertSame([], self::$failureHookCalls);
    }

    public function test_liqpay_forged_callback_never_runs_the_failure_hook(): void
    {
        $request = $this->paymentRequest('liqpay', 'USD');
        $data = $this->liqPayData($request, 'failure');

        $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => 'forged']);

        $this->assertSame([], self::$failureHookCalls);
    }

    public function test_liqpay_malformed_amounts_fail_verification_without_a_server_error(): void
    {
        $request = $this->paymentRequest('liqpay', 'USD');

        foreach (['1e5', '-5', '99999999999999999999'] as $amount) {
            $data = $this->liqPayData($request, 'success', ['amount' => $amount]);
            $this->post(route('liqpay.callback'), ['data' => $data, 'signature' => $this->liqPaySignature($data)])->assertRedirectContains('payment-fail');
        }

        $this->assertUnpaid($request);
    }

    public function test_senang_pay_pending_status_leaves_the_request_unpaid_without_the_failure_hook(): void
    {
        $request = $this->paymentRequest('senang_pay', 'MYR');
        $query = ['status_id' => 2, 'order_id' => $request->id, 'transaction_id' => 'sp-1', 'msg' => 'pending'];
        $query['hash'] = $this->senangPayHash($query);

        $this->get($this->senangPayUrl($query))->assertRedirectContains('payment-fail');

        $this->assertUnpaid($request);
        $this->assertSame([], self::$failureHookCalls);
    }

    public function test_senang_pay_declined_status_runs_the_failure_hook_for_a_signed_unpaid_request(): void
    {
        $request = $this->paymentRequest('senang_pay', 'MYR');
        $query = ['status_id' => 0, 'order_id' => $request->id, 'transaction_id' => 'sp-1', 'msg' => 'declined'];
        $query['hash'] = $this->senangPayHash($query);

        $this->get($this->senangPayUrl($query));

        $this->assertSame([$request->id], self::$failureHookCalls);
    }

    public function test_senang_pay_form_carries_the_request_id_and_a_creation_hash_computed_by_the_controller(): void
    {
        $request = $this->paymentRequest('senang_pay', 'MYR');
        $amount = number_format(100, 2, '.', '');

        $response = $this->get(url('payment/senang-pay/pay').'?payment_id='.$request->id);

        $response->assertOk()
            ->assertSee('name="order_id" value="'.$request->id.'"', false)
            ->assertSee('name="hash" value="'.hash_hmac('sha256', $this->secret.$amount.$request->id, $this->secret).'"', false);
    }

    private function senangPayUrl(array $query): string
    {
        return url('payment/senang-pay/callback').'?'.http_build_query($query);
    }

    private function liqPayData(PaymentRequest $request, string $status, array $override = []): string
    {
        return base64_encode(json_encode([
            'status' => $status,
            'order_id' => $request->id,
            'amount' => 100.0,
            'currency' => 'USD',
            'transaction_id' => 777,
            ...$override,
        ]));
    }

    private function liqPaySignature(string $data, ?string $key = null): string
    {
        $key ??= $this->privateKey;

        return base64_encode(sha1($key.$data.$key, true));
    }

    private function senangPayHash(array $query, ?string $secret = null): string
    {
        $secret ??= $this->secret;

        return hash_hmac('sha256', $secret.$query['status_id'].$query['order_id'].$query['transaction_id'].$query['msg'], $secret);
    }

    private function assertUnpaid(PaymentRequest $request): void
    {
        $this->assertCount(0, self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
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

    private function paymentRequest(string $method, string $currency): PaymentRequest
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => $currency,
            'payment_method' => $method,
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'payment_platform' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($id);
    }
}

function recordLiqPaySenangPaySecurityHook(PaymentRequest $paymentRequest): void
{
    LiqPaySenangPayTest::$hookCalls[] = $paymentRequest->id;
}

function recordLiqPaySenangPaySecurityFailureHook(PaymentRequest $paymentRequest): void
{
    LiqPaySenangPayTest::$failureHookCalls[] = $paymentRequest->id;
}
