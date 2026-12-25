<?php

namespace Tests\Feature\Security\Payment;

use App\Models\PaymentRequest;
use ArrayObject;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Razorpay\Api\Api;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class RazorPayTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const HOOK = __NAMESPACE__.'\\recordRazorPaySecurityHook';

    private const FAILURE_HOOK = __NAMESPACE__.'\\recordRazorPaySecurityFailureHook';

    public static array $hookCalls = [];

    public static array $payment = [];

    public static array $createdOrders = [];

    public static array $captures = [];

    public static string $captureStatus = 'captured';

    public static array $failureHookCalls = [];

    public static ?\Closure $afterOrderCreate = null;

    private string $secret;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/razor-pay/callback', 'payment/razor-pay/payment', 'payment/razor-pay/verify-payment', 'payment/razor-pay/create-order');

        $this->secret = Str::random(24);
        self::$hookCalls = [];
        self::$createdOrders = [];
        self::$captures = [];
        self::$captureStatus = 'captured';
        self::$failureHookCalls = [];
        self::$afterOrderCreate = null;
        self::$payment = ['status' => 'captured', 'amount' => 10000, 'currency' => 'INR', 'order_id' => 'order_A'];
        $this->storeGatewayCredentials();
        $this->bindFakeApi();
    }

    public function test_a_callback_without_a_valid_signature_does_not_settle_the_request(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');

        $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1'])->assertRedirectContains('payment-fail');
        $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => 'forged'])->assertRedirectContains('payment-fail');

        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
        $this->assertCount(0, self::$hookCalls);
    }

    public function test_the_payment_and_verify_routes_reject_a_forged_signature(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');

        $this->post(route('razor-pay.payment'), ['payment_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => 'forged']);
        $this->post(route('razor-pay.verify-payment'), ['payment_request_id' => $request->id, 'order_id' => 'order_A', 'payment_id' => 'pay_1', 'signature' => 'forged']);

        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
        $this->assertCount(0, self::$hookCalls);
    }

    public function test_a_valid_signature_for_one_request_does_not_settle_another(): void
    {
        $requestA = $this->paymentRequest(orderId: 'order_A');
        $requestB = $this->paymentRequest(orderId: 'order_B');

        $this->post(route('razor-pay.callback'), ['payment_request_id' => $requestB->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')]);
        $this->post(route('razor-pay.verify-payment'), ['payment_request_id' => $requestB->id, 'order_id' => 'order_A', 'payment_id' => 'pay_1', 'signature' => $this->sign('order_A', 'pay_1')]);

        $this->assertDatabaseHas('payment_requests', ['id' => $requestB->id, 'is_paid' => 0]);
        $this->assertDatabaseHas('payment_requests', ['id' => $requestA->id, 'is_paid' => 0]);
    }

    public function test_a_captured_amount_lower_than_the_request_is_rejected(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');
        self::$payment['amount'] = 5000;

        $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')]);

        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
    }

    public function test_a_payment_that_is_not_captured_or_belongs_to_another_order_or_currency_is_rejected(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');

        foreach ([['status' => 'created'], ['order_id' => 'order_other'], ['currency' => 'USD']] as $override) {
            self::$payment = [...['status' => 'captured', 'amount' => 10000, 'currency' => 'INR', 'order_id' => 'order_A'], ...$override];
            $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')]);
            $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
        }
    }

    public function test_a_valid_flow_settles_once_and_a_replay_does_not_rerun_the_hook(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');
        $fields = ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')];

        $this->post(route('razor-pay.callback'), $fields)->assertRedirectContains('payment-success');
        $this->post(route('razor-pay.callback'), $fields)->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 1, 'transaction_id' => 'pay_1']);
    }

    public function test_the_order_is_created_from_the_stored_amount_and_currency_and_recorded(): void
    {
        $request = $this->paymentRequest(orderId: null);

        $this->postJson(route('razor-pay.create-order'), ['payment_request_id' => $request->id])
            ->assertJson(['status' => true, 'order_id' => 'order_new', 'amount' => 10000, 'currency' => 'INR']);

        $this->assertSame(10000, self::$createdOrders[0]['amount']);
        $this->assertSame('INR', self::$createdOrders[0]['currency']);
        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'gateway_reference' => 'order_new']);
    }

    public function test_creating_an_order_again_reuses_the_recorded_order(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');

        $this->postJson(route('razor-pay.create-order'), ['payment_request_id' => $request->id])
            ->assertJson(['status' => true, 'order_id' => 'order_A', 'amount' => 10000]);

        $this->assertCount(0, self::$createdOrders);
    }

    public function test_an_authorized_payment_is_captured_for_the_stored_amount_and_then_settles(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');
        self::$payment['status'] = 'authorized';

        $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')])->assertRedirectContains('payment-success');

        $this->assertSame([['amount' => 10000, 'currency' => 'INR']], self::$captures);
        $this->assertCount(1, self::$hookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 1]);
    }

    public function test_an_authorized_payment_whose_capture_fails_does_not_settle(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');
        self::$payment['status'] = 'authorized';
        self::$captureStatus = 'failed';

        $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')])->assertRedirectContains('payment-fail');

        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
        $this->assertCount(0, self::$hookCalls);
    }

    public function test_a_captured_status_settles_without_a_capture_call(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');

        $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')])->assertRedirectContains('payment-success');

        $this->assertSame([], self::$captures);
    }

    public function test_a_forged_signature_never_runs_the_failure_hook(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');

        $this->post(route('razor-pay.payment'), ['payment_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => 'forged']);
        $this->post(route('razor-pay.verify-payment'), ['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'signature' => 'forged']);

        $this->assertSame([], self::$failureHookCalls);
    }

    public function test_a_verified_signature_with_an_unsuccessful_payment_runs_the_failure_hook_once_for_an_unpaid_request_only(): void
    {
        $request = $this->paymentRequest(orderId: 'order_A');
        self::$payment['status'] = 'failed';
        $fields = ['payment_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_A', 'pay_1')];

        $this->post(route('razor-pay.payment'), $fields)->assertRedirectContains('payment-fail');
        $this->assertSame([$request->id], self::$failureHookCalls);

        DB::table('payment_requests')->where('id', $request->id)->update(['is_paid' => 1]);
        $this->post(route('razor-pay.payment'), $fields);
        $this->assertSame([$request->id], self::$failureHookCalls);
    }

    public function test_an_empty_key_secret_is_rejected_even_with_a_matching_empty_key_signature(): void
    {
        $this->storeGatewayCredentials(secret: '');
        $request = $this->paymentRequest(orderId: 'order_A');

        $this->post(route('razor-pay.callback'), ['payment_request_id' => $request->id, 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => hash_hmac('sha256', 'order_A|pay_1', '')])->assertRedirectContains('payment-fail');

        $this->assertDatabaseHas('payment_requests', ['id' => $request->id, 'is_paid' => 0]);
        $this->assertCount(0, self::$hookCalls);
    }

    public function test_two_racing_order_creations_both_get_the_recorded_order(): void
    {
        $request = $this->paymentRequest(orderId: null);
        self::$afterOrderCreate = fn () => DB::table('payment_requests')->where('id', $request->id)->update(['gateway_reference' => 'order_other_tab']);

        $this->postJson(route('razor-pay.create-order'), ['payment_request_id' => $request->id])
            ->assertJson(['status' => true, 'order_id' => 'order_other_tab']);
    }

    public function test_the_create_order_request_requires_a_uuid_payment_request_id(): void
    {
        $this->assertGreaterThanOrEqual(400, $this->postJson(route('razor-pay.create-order'), ['payment_request_id' => 'nope'])->status());
        $this->assertGreaterThanOrEqual(400, $this->postJson(route('razor-pay.create-order'), [])->status());
    }

    private function storeGatewayCredentials(?string $secret = null): void
    {
        $values = json_encode(['api_key' => 'rzp_test_key', 'api_secret' => $secret ?? $this->secret]);
        $row = ['mode' => 'test', 'test_values' => $values, 'live_values' => $values, 'is_active' => 1];

        DB::table('addon_settings')->where('key_name', 'razor_pay')->where('settings_type', 'payment_config')->exists()
            ? DB::table('addon_settings')->where('key_name', 'razor_pay')->where('settings_type', 'payment_config')->update($row)
            : DB::table('addon_settings')->insert([...$row, 'id' => (string) Str::uuid(), 'key_name' => 'razor_pay', 'settings_type' => 'payment_config', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function sign(string $orderId, string $paymentId): string
    {
        return hash_hmac('sha256', $orderId.'|'.$paymentId, $this->secret);
    }

    private function bindFakeApi(): void
    {
        $fakeApi = new class('rzp_test_key', 'rzp_test_secret') extends Api
        {
            public function __get($name)
            {
                return match ($name) {
                    'payment' => new class
                    {
                        public function fetch(string $paymentId): ArrayObject
                        {
                            return new class(RazorPayTest::$payment) extends ArrayObject
                            {
                                public function capture(array $attributes): ArrayObject
                                {
                                    RazorPayTest::$captures[] = $attributes;

                                    return new ArrayObject(['status' => RazorPayTest::$captureStatus]);
                                }
                            };
                        }
                    },
                    'order' => new class
                    {
                        public function create(array $attributes): ArrayObject
                        {
                            RazorPayTest::$createdOrders[] = $attributes;
                            if (RazorPayTest::$afterOrderCreate !== null) {
                                (RazorPayTest::$afterOrderCreate)();
                            }

                            return new ArrayObject(['id' => 'order_new', ...$attributes]);
                        }
                    },
                };
            }
        };

        $this->app->bind(Api::class, fn () => $fakeApi);
    }

    private function paymentRequest(?string $orderId): PaymentRequest
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => 'INR',
            'payment_method' => 'razor_pay',
            'gateway_reference' => $orderId,
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'payment_platform' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($id);
    }
}

function recordRazorPaySecurityHook(PaymentRequest $paymentRequest): void
{
    RazorPayTest::$hookCalls[] = $paymentRequest->id;
}

function recordRazorPaySecurityFailureHook(PaymentRequest $paymentRequest): void
{
    RazorPayTest::$failureHookCalls[] = $paymentRequest->id;
}
