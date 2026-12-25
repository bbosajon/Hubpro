<?php

namespace Tests\Feature\Security\Payment;

use App\Models\PaymentRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class PaystackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    public const SUCCESS_HOOK = __NAMESPACE__.'\\paystack_security_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\paystack_security_test_failure_hook';

    public static int $successHookCalls = 0;

    public static int $failureHookCalls = 0;

    private string $reference;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paystack/callback');

        self::$successHookCalls = 0;
        self::$failureHookCalls = 0;
        $this->reference = Str::random(40);
        $this->useGatewayConfig();
    }

    public function test_a_successful_charge_settles_once_and_a_replay_runs_the_hook_once(): void
    {
        $id = $this->unpaidPaymentRequest();
        $this->fakeVerify(['status' => 'success']);

        $first = $this->get(route('paystack.callback', ['reference' => $this->reference]));
        $second = $this->get(route('paystack.callback', ['reference' => $this->reference]));

        $this->assertStringContainsString(route('payment-success'), (string) $first->headers->get('Location'));
        $this->assertStringContainsString(route('payment-success'), (string) $second->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1, 'transaction_id' => $this->reference]);
    }

    public function test_an_abandoned_or_failed_charge_with_top_level_status_true_leaves_the_request_unpaid(): void
    {
        foreach (['abandoned', 'failed'] as $status) {
            $id = $this->unpaidPaymentRequest();
            $this->fakeVerify(['status' => $status]);

            $response = $this->get(route('paystack.callback', ['reference' => $this->reference]));

            $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
            $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
            $this->reference = Str::random(40);
        }

        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_reloading_the_payment_page_issues_a_new_reference_and_the_latest_one_settles(): void
    {
        $id = $this->unpaidPaymentRequest(reference: null);
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/x']])]);

        $this->get(route('paystack.pay', ['payment_id' => $id]))->assertRedirect('https://checkout.paystack.test/x');
        $firstReference = DB::table('payment_requests')->where('id', $id)->value('gateway_reference');
        $this->get(route('paystack.pay', ['payment_id' => $id]))->assertRedirect('https://checkout.paystack.test/x');
        $latestReference = DB::table('payment_requests')->where('id', $id)->value('gateway_reference');

        $this->assertNotSame($firstReference, $latestReference);
        $sentReferences = Http::recorded()->map(fn (array $pair) => $pair[0]->data()['reference'])->all();
        $this->assertSame($latestReference, end($sentReferences));

        $this->reference = $latestReference;
        $this->fakeVerify([]);
        $this->get(route('paystack.callback', ['reference' => $latestReference]))->assertRedirectContains('payment-success');
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1]);
    }

    public function test_an_xof_request_is_sent_and_compared_in_subunits_of_one_hundred(): void
    {
        $id = $this->unpaidPaymentRequest(reference: null, currency: 'XOF', amount: 5000);
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/x']])]);

        $this->get(route('paystack.pay', ['payment_id' => $id]));

        Http::assertSent(fn (HttpRequest $request) => $request->data()['amount'] === 500000 && $request->data()['currency'] === 'XOF');

        $this->reference = (string) DB::table('payment_requests')->where('id', $id)->value('gateway_reference');
        $verified = fn (int $amount) => ['status' => true, 'data' => ['status' => 'success', 'reference' => $this->reference, 'amount' => $amount, 'currency' => 'XOF']];
        Http::fake(['api.paystack.co/transaction/verify/*' => Http::sequence()->push($verified(5000))->push($verified(500000))]);

        $this->get(route('paystack.callback', ['reference' => $this->reference]))->assertRedirectContains('payment-fail');
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);

        $this->get(route('paystack.callback', ['reference' => $this->reference]))->assertRedirectContains('payment-success');
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 1]);
    }

    public function test_a_verify_timeout_takes_the_failure_path_without_a_server_error(): void
    {
        $id = $this->unpaidPaymentRequest();
        Http::fake(['api.paystack.co/transaction/verify/*' => fn () => throw new ConnectionException('timeout')]);

        $response = $this->get(route('paystack.callback', ['reference' => $this->reference]));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
    }

    public function test_a_forged_cancel_does_not_run_the_failure_hook_but_the_payers_own_cancel_does(): void
    {
        $id = $this->unpaidPaymentRequest();

        $this->get(route('paystack.cancel', ['payments_id' => $id]))->assertRedirectContains('payment-fail');
        $this->get(route('paystack.cancel', ['payments_id' => $id, 'reference' => 'someone-elses']))->assertRedirectContains('payment-fail');
        $otherId = $this->unpaidPaymentRequest(reference: 'other-ref');
        $this->get(route('paystack.cancel', ['payments_id' => $id, 'reference' => 'other-ref']))->assertRedirectContains('payment-fail');
        $this->assertSame(0, self::$failureHookCalls);

        $this->get(route('paystack.cancel', ['payments_id' => $id, 'reference' => $this->reference]));
        $this->assertSame(1, self::$failureHookCalls);

        DB::table('payment_requests')->where('id', $otherId)->update(['is_paid' => 1]);
        $this->get(route('paystack.cancel', ['payments_id' => $otherId, 'reference' => 'other-ref']));
        $this->assertSame(1, self::$failureHookCalls);
    }

    public function test_a_lower_amount_is_rejected(): void
    {
        $id = $this->unpaidPaymentRequest();
        $this->fakeVerify(['amount' => 100]);

        $this->get(route('paystack.callback', ['reference' => $this->reference]));

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_a_different_currency_is_rejected(): void
    {
        $id = $this->unpaidPaymentRequest();
        $this->fakeVerify(['currency' => 'NGN']);

        $this->get(route('paystack.callback', ['reference' => $this->reference]));

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_a_reference_echoed_back_differently_by_the_gateway_is_rejected(): void
    {
        $id = $this->unpaidPaymentRequest();
        $this->fakeVerify(['reference' => 'someone-elses-reference']);

        $this->get(route('paystack.callback', ['reference' => $this->reference]));

        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_a_reference_not_stored_on_any_request_is_rejected_without_calling_the_gateway(): void
    {
        $id = $this->unpaidPaymentRequest();
        Http::fake();

        $response = $this->get(route('paystack.callback', ['reference' => 'unknown-reference', 'payment_id' => $id]));

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        Http::assertNothingSent();
        $this->assertDatabaseHas('payment_requests', ['id' => $id, 'is_paid' => 0]);
        $this->assertSame(0, self::$successHookCalls);
        $this->assertSame(0, self::$failureHookCalls);
    }

    private function fakeVerify(array $dataOverrides): void
    {
        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => array_merge(['status' => 'success', 'reference' => $this->reference, 'amount' => 10000, 'currency' => 'USD'], $dataOverrides),
            ]),
        ]);
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'paystack', 'mode' => 'test', 'status' => 1, 'public_key' => 'pk_test_'.Str::random(12), 'secret_key' => 'sk_test_'.Str::random(12), 'merchant_email' => 'merchant@example.com']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'paystack', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'paystack', 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $values, 'test_values' => $values, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidPaymentRequest(?string $reference = '__default__', string $currency = 'USD', int $amount = 100): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => $amount,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => $currency,
            'payment_method' => 'paystack',
            'gateway_reference' => $reference === '__default__' ? $this->reference : $reference,
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}

function paystack_security_test_success_hook(PaymentRequest $paymentRequest): void
{
    PaystackTest::$successHookCalls++;
}

function paystack_security_test_failure_hook(PaymentRequest $paymentRequest): void
{
    PaystackTest::$failureHookCalls++;
}
