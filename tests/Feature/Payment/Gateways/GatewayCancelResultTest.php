<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class GatewayCancelResultTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    public const FAILURE_HOOK = __NAMESPACE__.'\\gateway_cancel_result_test_failure_hook';

    public static int $failureHookCalls = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paypal/cancel', 'payment/sslcommerz/canceled', 'payment/razor-pay/cancel');

        RequestMemo::flush();
        self::$failureHookCalls = 0;
    }

    public function test_a_paypal_cancel_shows_the_failure_page_instead_of_a_missing_cancel_page(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'paypal', gatewayReference: 'PAYPAL-ORDER-1');

        $this->get(route('paypal.cancel', ['payment_id' => $paymentRequestId, 'token' => 'PAYPAL-ORDER-1']))
            ->assertRedirect(route('payment-fail', $this->failQuery(paymentMethod: 'paypal')));

        $this->assertSame(1, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    public function test_a_paypal_cancel_for_another_order_token_does_not_run_the_failure_hook(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'paypal', gatewayReference: 'PAYPAL-ORDER-1');

        $this->get(route('paypal.cancel', ['payment_id' => $paymentRequestId, 'token' => 'SOMEONE-ELSE']))->assertRedirect(route('payment-fail', $this->failQuery(paymentMethod: 'paypal')));

        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_a_replayed_paypal_cancel_runs_the_failure_hook_once(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'paypal', gatewayReference: 'PAYPAL-ORDER-1');
        $cancelUrl = route('paypal.cancel', ['payment_id' => $paymentRequestId, 'token' => 'PAYPAL-ORDER-1']);

        $this->get($cancelUrl)->assertRedirect();
        $this->get($cancelUrl)->assertRedirect();

        $this->assertSame(1, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'gateway_reference' => null]);
    }

    public function test_a_paypal_cancel_for_a_row_of_another_gateway_fails_without_the_hook(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'stripe', gatewayReference: 'PAYPAL-ORDER-1');

        $this->get(route('paypal.cancel', ['payment_id' => $paymentRequestId, 'token' => 'PAYPAL-ORDER-1']))->assertRedirect(route('payment-fail', $this->failQuery(paymentMethod: 'stripe')));

        $this->assertSame(0, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'gateway_reference' => 'PAYPAL-ORDER-1']);
    }

    public function test_an_app_paypal_cancel_returns_the_fail_flag(): void
    {
        $returnLink = rtrim((string) config('app.url'), '/').'/app-return';
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'paypal', gatewayReference: 'PAYPAL-ORDER-1', platform: 'app', externalRedirectLink: $returnLink);

        $location = (string) $this->get(route('paypal.cancel', ['payment_id' => $paymentRequestId]))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith($returnLink.'?flag=fail', $location);
    }

    public function test_an_sslcommerz_cancel_shows_the_failure_page(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'ssl_commerz', gatewayReference: 'SSL-TRAN-1');

        $this->post(url('payment/sslcommerz/canceled?payment_id='.$paymentRequestId), ['tran_id' => 'SSL-TRAN-1'])->assertRedirect(route('payment-fail', $this->failQuery(paymentMethod: 'ssl_commerz')));

        $this->assertSame(1, self::$failureHookCalls);
    }

    public function test_a_razorpay_cancel_of_a_paid_request_answers_success(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'razor_pay', gatewayReference: 'order_1');
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1, 'transaction_id' => 'pay_1']);

        $location = (string) $this->get(url('payment/razor-pay/cancel?payment_id='.$paymentRequestId))->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString(route('payment-success'), $location);
    }

    public function test_an_unpaid_razorpay_cancel_shows_the_failure_page(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(paymentMethod: 'razor_pay', gatewayReference: 'order_1');

        $this->get(url('payment/razor-pay/cancel?payment_id='.$paymentRequestId))->assertRedirect(route('payment-fail', $this->failQuery(paymentMethod: 'razor_pay')));
    }

    private function failQuery(string $paymentMethod): array
    {
        return ['token' => base64_encode('payment_method='.$paymentMethod.'&&transaction_reference='), 'new_user' => 0, 'order_ids' => base64_encode(json_encode([]))];
    }

    private function unpaidPaymentRequest(string $paymentMethod, string $gatewayReference, string $platform = 'web', ?string $externalRedirectLink = null): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => 'add_fund_to_wallet',
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => 'USD',
            'payment_method' => $paymentMethod,
            'payment_platform' => $platform,
            'external_redirect_link' => $externalRedirectLink,
            'additional_data' => json_encode(['payment_mode' => $platform]),
            'gateway_reference' => $gatewayReference,
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function gateway_cancel_result_test_failure_hook(PaymentRequest $paymentRequest): void
{
    GatewayCancelResultTest::$failureHookCalls++;
}
