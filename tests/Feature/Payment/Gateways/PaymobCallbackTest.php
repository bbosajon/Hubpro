<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class PaymobCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const SUCCESS_HOOK = __NAMESPACE__.'\\recordPaymobSuccessHook';

    private const HMAC_SECRET = 'gateway-callback-hmac-secret';

    private const PAYMENT_AMOUNT = 125.5;

    private const AMOUNT_CENTS = 12550;

    private const GATEWAY_TRANSACTION_ID = 910001;

    private const HMAC_FIELDS = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id',
        'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment',
        'is_voided', 'order', 'owner', 'pending', 'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success',
    ];

    public static array $successHookCalls = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paymob/callback', 'payment/paymob/webhook');

        Http::preventStrayRequests();
        $this->configurePaymob();
        self::$successHookCalls = [];
    }

    public function test_a_replayed_redirect_runs_the_success_hook_once_inside_the_claim_transaction(): void
    {
        $paymentRequest = $this->unpaidPaymentRequest();
        $outerTransactionLevel = DB::transactionLevel();

        $this->get(route('paymob.callback', $this->signedRedirectQuery(paymentRequest: $paymentRequest)))->assertRedirectContains('payment-success');
        $this->get(route('paymob.callback', $this->signedRedirectQuery(paymentRequest: $paymentRequest)))->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertSame($paymentRequest->id, self::$successHookCalls[0]['id']);
        $this->assertSame($outerTransactionLevel + 1, self::$successHookCalls[0]['transaction_level']);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1, 'payment_method' => 'paymob_accept', 'transaction_id' => (string) self::GATEWAY_TRANSACTION_ID]);
    }

    public function test_a_redirect_after_the_webhook_lands_on_success_without_running_the_hook_again(): void
    {
        $paymentRequest = $this->unpaidPaymentRequest();
        [$body, $hmac] = $this->signedWebhook(paymentRequest: $paymentRequest);

        $this->postJson(route('paymob.webhook', ['hmac' => $hmac]), $body)->assertOk()->assertJson(['received' => true]);
        $this->postJson(route('paymob.webhook', ['hmac' => $hmac]), $body)->assertOk()->assertJson(['received' => true]);
        $this->get(route('paymob.callback', $this->signedRedirectQuery(paymentRequest: $paymentRequest)))->assertRedirectContains('payment-success');

        $this->assertCount(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequest->id, 'is_paid' => 1]);
    }

    private function configurePaymob(): void
    {
        $values = json_encode([
            'gateway' => 'paymob_accept',
            'mode' => 'test',
            'status' => '1',
            'supported_country' => 'egypt',
            'public_key' => 'egy_pk_callback_public',
            'secret_key' => 'egy_sk_callback_secret',
            'integration_id' => '111',
            'hmac' => self::HMAC_SECRET,
        ]);
        $attributes = ['key_name' => 'paymob_accept', 'settings_type' => 'payment_config'];
        $data = ['live_values' => $values, 'test_values' => $values, 'mode' => 'test', 'is_active' => 1];

        DB::table('addon_settings')->where($attributes)->exists()
            ? DB::table('addon_settings')->where($attributes)->update($data)
            : DB::table('addon_settings')->insert(['id' => (string) Str::uuid()] + $attributes + $data);
    }

    private function unpaidPaymentRequest(): PaymentRequest
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => self::PAYMENT_AMOUNT,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => 'paymob_callback_test_failure_hook_not_defined',
            'currency_code' => 'EGP',
            'payment_method' => 'paymob_accept',
            'gateway_reference' => '710001',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'payer_information' => json_encode(['name' => 'Jane Customer', 'email' => 'jane@example.com', 'phone' => '01000000000']),
            'is_paid' => 0,
            'payment_platform' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($paymentRequestId);
    }

    private function transactionValues(PaymentRequest $paymentRequest): array
    {
        return [
            'amount_cents' => (string) self::AMOUNT_CENTS,
            'created_at' => '2026-10-27T10:00:00.000000',
            'currency' => 'EGP',
            'error_occured' => 'false',
            'has_parent_transaction' => 'false',
            'id' => (string) self::GATEWAY_TRANSACTION_ID,
            'integration_id' => '111',
            'is_3d_secure' => 'true',
            'is_auth' => 'false',
            'is_capture' => 'false',
            'is_refunded' => 'false',
            'is_standalone_payment' => 'true',
            'is_voided' => 'false',
            'order' => '710001',
            'owner' => '42',
            'pending' => 'false',
            'source_data.pan' => '2346',
            'source_data.sub_type' => 'MasterCard',
            'source_data.type' => 'card',
            'success' => 'true',
            'merchant_order_id' => $paymentRequest->id.'-1760000000',
        ];
    }

    private function signatureFor(array $values): string
    {
        $signedString = implode('', array_map(fn (string $field): string => $values[$field], self::HMAC_FIELDS));

        return hash_hmac('sha512', $signedString, self::HMAC_SECRET);
    }

    private function signedRedirectQuery(PaymentRequest $paymentRequest): array
    {
        $values = $this->transactionValues(paymentRequest: $paymentRequest);
        $query = [];
        foreach ($values as $key => $value) {
            $query[str_replace('.', '_', $key)] = $value;
        }
        $query['hmac'] = $this->signatureFor(values: $values);

        return $query;
    }

    private function signedWebhook(PaymentRequest $paymentRequest): array
    {
        $values = $this->transactionValues(paymentRequest: $paymentRequest);
        $body = [
            'type' => 'TRANSACTION',
            'obj' => [
                'id' => self::GATEWAY_TRANSACTION_ID,
                'pending' => false,
                'amount_cents' => self::AMOUNT_CENTS,
                'success' => true,
                'is_auth' => false,
                'is_capture' => false,
                'is_standalone_payment' => true,
                'is_voided' => false,
                'is_refunded' => false,
                'is_3d_secure' => true,
                'integration_id' => 111,
                'has_parent_transaction' => false,
                'order' => ['id' => 710001, 'merchant_order_id' => $values['merchant_order_id']],
                'created_at' => $values['created_at'],
                'currency' => 'EGP',
                'source_data' => ['pan' => '2346', 'sub_type' => 'MasterCard', 'type' => 'card'],
                'error_occured' => false,
                'owner' => 42,
            ],
        ];

        return [$body, $this->signatureFor(values: $values)];
    }
}

function recordPaymobSuccessHook(PaymentRequest $paymentRequest): void
{
    PaymobCallbackTest::$successHookCalls[] = ['id' => $paymentRequest->id, 'transaction_level' => DB::transactionLevel()];
}
