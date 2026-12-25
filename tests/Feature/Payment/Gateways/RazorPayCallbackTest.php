<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use ArrayObject;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Razorpay\Api\Api;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class RazorPayCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const SUCCESS_HOOK = __NAMESPACE__.'\\recordRazorPaySuccessHook';

    private const THROWING_SUCCESS_HOOK = __NAMESPACE__.'\\failRazorPaySuccessHook';

    public const ORDER_ID = 'order_razor_001';

    private const SECRET = 'fake_secret_for_tests';

    private const GATEWAY_PAYMENT_ID = 'pay_razor_replay_001';

    public static array $successHookCalls = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/razor-pay/callback', 'payment/razor-pay/payment', 'payment/razor-pay/verify-payment');

        self::$successHookCalls = [];
    }

    public function test_a_replayed_callback_runs_the_success_hook_once_inside_its_own_transaction(): void
    {
        $paymentRequest = $this->unpaidPaymentRequest();
        $outerTransactionLevel = DB::transactionLevel();

        $this->fakeRazorpayApi();
        $this->post(route('razor-pay.callback'), ['payment_request_id' => $paymentRequest->id, 'razorpay_payment_id' => self::GATEWAY_PAYMENT_ID, 'razorpay_signature' => $this->signatureFor(self::GATEWAY_PAYMENT_ID)])->assertRedirectContains('payment-success');
        $this->post(route('razor-pay.callback'), ['payment_request_id' => $paymentRequest->id, 'razorpay_payment_id' => self::GATEWAY_PAYMENT_ID, 'razorpay_signature' => $this->signatureFor(self::GATEWAY_PAYMENT_ID)])->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertSame($paymentRequest->id, self::$successHookCalls[0]['id']);
        $this->assertSame($outerTransactionLevel + 1, self::$successHookCalls[0]['transaction_level']);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1, 'payment_method' => 'razor_pay', 'transaction_id' => self::GATEWAY_PAYMENT_ID]);
    }

    public function test_a_replayed_payment_capture_runs_the_success_hook_once(): void
    {
        $this->fakeRazorpayApi();
        $paymentRequest = $this->unpaidPaymentRequest();

        $this->post(route('razor-pay.payment'), ['payment_id' => $paymentRequest->id, 'razorpay_payment_id' => self::GATEWAY_PAYMENT_ID, 'razorpay_signature' => $this->signatureFor(self::GATEWAY_PAYMENT_ID)])->assertRedirectContains('payment-success');
        $this->post(route('razor-pay.payment'), ['payment_id' => $paymentRequest->id, 'razorpay_payment_id' => self::GATEWAY_PAYMENT_ID, 'razorpay_signature' => $this->signatureFor(self::GATEWAY_PAYMENT_ID)])->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1, 'transaction_id' => self::GATEWAY_PAYMENT_ID]);
    }

    public function test_a_replayed_payment_verification_runs_the_success_hook_once(): void
    {
        $this->fakeRazorpayApi();
        $paymentRequest = $this->unpaidPaymentRequest();
        $verification = ['payment_request_id' => $paymentRequest->id, 'payment_id' => self::GATEWAY_PAYMENT_ID, 'signature' => $this->signatureFor(self::GATEWAY_PAYMENT_ID)];

        $this->post(route('razor-pay.verify-payment'), $verification)->assertRedirectContains('payment-success');
        $this->post(route('razor-pay.verify-payment'), $verification)->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1, 'transaction_id' => self::GATEWAY_PAYMENT_ID]);
    }

    public static function successRoutes(): array
    {
        return [
            'callback' => ['razor-pay.callback', 'payment_request_id', 'razorpay_payment_id'],
            'payment capture' => ['razor-pay.payment', 'payment_id', 'razorpay_payment_id'],
            'payment verification' => ['razor-pay.verify-payment', 'payment_request_id', 'payment_id'],
        ];
    }

    #[DataProvider('successRoutes')]
    public function test_a_throwing_success_hook_leaves_the_payment_unpaid_so_a_retried_callback_settles_it(string $routeName, string $paymentRequestField, string $gatewayPaymentField): void
    {
        $this->fakeRazorpayApi();
        $paymentRequest = $this->unpaidPaymentRequest(successHook: self::THROWING_SUCCESS_HOOK);
        $fields = [$paymentRequestField => $paymentRequest->id, $gatewayPaymentField => self::GATEWAY_PAYMENT_ID, 'signature' => $this->signatureFor(self::GATEWAY_PAYMENT_ID), 'razorpay_signature' => $this->signatureFor(self::GATEWAY_PAYMENT_ID)];

        $this->post(route($routeName), $fields)->assertServerError();

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 0, 'transaction_id' => null]);

        DB::table('payment_requests')->where('id', $paymentRequest->id)->update(['success_hook' => self::SUCCESS_HOOK]);
        $this->post(route($routeName), $fields)->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1, 'payment_method' => 'razor_pay', 'transaction_id' => self::GATEWAY_PAYMENT_ID]);
    }

    private function fakeRazorpayApi(): void
    {
        $this->storeGatewayCredentials();

        $fakeApi = new class('rzp_test_key', 'rzp_test_secret') extends Api
        {
            public function __get($name)
            {
                return match ($name) {
                    'payment' => new class
                    {
                        public function fetch(string $paymentId): ArrayObject
                        {
                            return new ArrayObject(['id' => $paymentId, 'amount' => 10000, 'currency' => 'INR', 'order_id' => RazorPayCallbackTest::ORDER_ID, 'status' => 'captured']);
                        }
                    },
                };
            }
        };

        $this->app->bind(Api::class, fn () => $fakeApi);
    }

    private function storeGatewayCredentials(): void
    {
        $values = json_encode(['api_key' => 'rzp_test_key', 'api_secret' => self::SECRET]);
        $row = ['mode' => 'test', 'test_values' => $values, 'live_values' => $values, 'is_active' => 1];

        DB::table('addon_settings')->where('key_name', 'razor_pay')->where('settings_type', 'payment_config')->exists()
            ? DB::table('addon_settings')->where('key_name', 'razor_pay')->where('settings_type', 'payment_config')->update($row)
            : DB::table('addon_settings')->insert([...$row, 'id' => (string) Str::uuid(), 'key_name' => 'razor_pay', 'settings_type' => 'payment_config', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function signatureFor(string $paymentId): string
    {
        return hash_hmac('sha256', self::ORDER_ID.'|'.$paymentId, self::SECRET);
    }

    private function unpaidPaymentRequest(string $successHook = self::SUCCESS_HOOK): PaymentRequest
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => $successHook,
            'failure_hook' => 'razor_pay_callback_test_failure_hook_not_defined',
            'currency_code' => 'INR',
            'payment_method' => 'razor_pay',
            'gateway_reference' => self::ORDER_ID,
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'payment_platform' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($paymentRequestId);
    }
}

function recordRazorPaySuccessHook(PaymentRequest $paymentRequest): void
{
    RazorPayCallbackTest::$successHookCalls[] = ['id' => $paymentRequest->id, 'transaction_level' => DB::transactionLevel()];
}

function failRazorPaySuccessHook(PaymentRequest $paymentRequest): void
{
    throw new RuntimeException('RazorPay success hook failed');
}
