<?php

namespace Tests\Feature\Checkout;

use App\Models\PaymentRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class PaymobUnifiedCheckoutTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const HMAC_SECRET = 'test-hmac-secret';

    private const PAYMENT_AMOUNT = 125.5;

    private const AMOUNT_CENTS = 12550;

    private const HMAC_FIELDS = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id',
        'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment',
        'is_voided', 'order', 'owner', 'pending', 'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paymob/pay', 'payment/paymob/callback', 'payment/paymob/webhook');

        $this->configurePaymob();
    }

    public function test_pay_creates_an_intention_and_redirects_to_unified_checkout(): void
    {
        Http::fake(['accept.paymob.com/v1/intention/' => Http::response(['client_secret' => 'egy_csk_test_secret', 'intention_order_id' => 700001], 201)]);
        $payment = $this->createPaymentRequest(gatewayReference: null);

        $response = $this->get('/payment/paymob/pay?payment_id='.$payment->id);

        $response->assertRedirect('https://eg.checkout.paymob.com/?publicKey=egy_pk_test_public&clientSecret=egy_csk_test_secret');
        Http::assertSent(function (HttpRequest $request) use ($payment): bool {
            return $request->hasHeader('Authorization', 'Token egy_sk_test_secret')
                && $request['amount'] === self::AMOUNT_CENTS
                && $request['payment_methods'] === [111, 222]
                && str_starts_with($request['special_reference'], $payment->id.'-')
                && $request['notification_url'] === route('paymob.webhook')
                && $request['redirection_url'] === route('paymob.callback')
                && $request['billing_data']['first_name'] === 'Jane'
                && $request['billing_data']['last_name'] === 'Customer';
        });
    }

    public function test_pay_does_not_redirect_when_the_intention_is_rejected(): void
    {
        Http::fake(['accept.paymob.com/v1/intention/' => Http::response(['detail' => 'Invalid integration'], 404)]);
        $payment = $this->createPaymentRequest(gatewayReference: null);

        $this->get('/payment/paymob/pay?payment_id='.$payment->id)->assertOk()->assertJsonMissingPath('client_secret');
    }

    public function test_a_signed_successful_redirect_marks_the_payment_paid(): void
    {
        $payment = $this->createPaymentRequest();
        $query = $this->signedResponseQuery(payment: $payment);

        $response = $this->get(route('paymob.callback', $query));

        $response->assertRedirectContains('payment-success');
        $this->assertDatabaseHas('payment_requests', ['id' => $payment->id, 'is_paid' => 1, 'transaction_id' => '900001', 'payment_method' => 'paymob_accept']);
    }

    public function test_a_tampered_redirect_is_rejected(): void
    {
        $payment = $this->createPaymentRequest();
        $query = $this->signedResponseQuery(payment: $payment);
        $query['amount_cents'] = '100';

        $this->get(route('paymob.callback', $query))->assertRedirectContains('payment-fail');
        $this->assertDatabaseHas('payment_requests', ['id' => $payment->id, 'is_paid' => 0]);
    }

    public function test_a_signed_redirect_for_a_different_amount_is_rejected(): void
    {
        $payment = $this->createPaymentRequest();
        $query = $this->signedResponseQuery(payment: $payment, overrides: ['amount_cents' => '100']);

        $this->get(route('paymob.callback', $query))->assertRedirectContains('payment-fail');
        $this->assertDatabaseHas('payment_requests', ['id' => $payment->id, 'is_paid' => 0]);
    }

    public function test_a_signed_declined_redirect_leaves_the_payment_unpaid(): void
    {
        $payment = $this->createPaymentRequest();
        $query = $this->signedResponseQuery(payment: $payment, overrides: ['success' => 'false']);

        $this->get(route('paymob.callback', $query))->assertRedirectContains('payment-fail');
        $this->assertDatabaseHas('payment_requests', ['id' => $payment->id, 'is_paid' => 0]);
    }

    public function test_a_signed_webhook_marks_the_payment_paid(): void
    {
        $payment = $this->createPaymentRequest();
        [$body, $hmac] = $this->signedProcessedCallback(payment: $payment);

        $this->postJson(route('paymob.webhook', ['hmac' => $hmac]), $body)->assertOk();

        $this->assertDatabaseHas('payment_requests', ['id' => $payment->id, 'is_paid' => 1, 'transaction_id' => '900001']);
    }

    public function test_an_unsigned_webhook_is_rejected(): void
    {
        $payment = $this->createPaymentRequest();
        [$body] = $this->signedProcessedCallback(payment: $payment);

        $this->postJson(route('paymob.webhook', ['hmac' => 'forged']), $body)->assertUnauthorized();

        $this->assertDatabaseHas('payment_requests', ['id' => $payment->id, 'is_paid' => 0]);
    }

    public function test_a_repeated_webhook_does_not_settle_the_payment_twice(): void
    {
        $payment = $this->createPaymentRequest();
        [$firstBody, $firstHmac] = $this->signedProcessedCallback(payment: $payment);
        [$secondBody, $secondHmac] = $this->signedProcessedCallback(payment: $payment, transactionId: 900002);

        $this->postJson(route('paymob.webhook', ['hmac' => $firstHmac]), $firstBody)->assertOk();
        $this->postJson(route('paymob.webhook', ['hmac' => $secondHmac]), $secondBody)->assertOk();

        $this->assertDatabaseHas('payment_requests', ['id' => $payment->id, 'is_paid' => 1, 'transaction_id' => '900001']);
    }

    public function test_a_redirect_after_the_webhook_still_lands_on_success(): void
    {
        $payment = $this->createPaymentRequest();
        [$body, $hmac] = $this->signedProcessedCallback(payment: $payment);

        $this->postJson(route('paymob.webhook', ['hmac' => $hmac]), $body)->assertOk();

        $this->get(route('paymob.callback', $this->signedResponseQuery(payment: $payment)))->assertRedirectContains('payment-success');
    }

    private function configurePaymob(): void
    {
        $values = json_encode([
            'gateway' => 'paymob_accept',
            'mode' => 'test',
            'status' => '1',
            'supported_country' => 'egypt',
            'public_key' => 'egy_pk_test_public',
            'secret_key' => 'egy_sk_test_secret',
            'integration_id' => '111, 222',
            'hmac' => self::HMAC_SECRET,
        ]);
        $attributes = ['key_name' => 'paymob_accept', 'settings_type' => 'payment_config'];
        $data = ['live_values' => $values, 'test_values' => $values, 'mode' => 'test', 'is_active' => 1];

        DB::table('addon_settings')->where($attributes)->exists()
            ? DB::table('addon_settings')->where($attributes)->update($data)
            : DB::table('addon_settings')->insert(['id' => (string) Str::uuid()] + $attributes + $data);
    }

    private function createPaymentRequest(?string $gatewayReference = '700001'): PaymentRequest
    {
        return PaymentRequest::create([
            'id' => (string) Str::uuid(),
            'payer_id' => 1,
            'payment_amount' => self::PAYMENT_AMOUNT,
            'success_hook' => 'paymob_test_hook_not_defined',
            'failure_hook' => 'paymob_test_hook_not_defined',
            'currency_code' => 'EGP',
            'payment_method' => 'paymob_accept',
            'is_paid' => 0,
            'payer_information' => json_encode(['name' => 'Jane Customer', 'email' => 'jane@example.com', 'phone' => '01000000000']),
            'payment_platform' => 'web',
            'gateway_reference' => $gatewayReference,
        ]);
    }

    private function transactionValues(PaymentRequest $payment, int $transactionId, array $overrides = []): array
    {
        return array_merge([
            'amount_cents' => (string) self::AMOUNT_CENTS,
            'created_at' => '2026-10-17T10:00:00.000000',
            'currency' => 'EGP',
            'error_occured' => 'false',
            'has_parent_transaction' => 'false',
            'id' => (string) $transactionId,
            'integration_id' => '111',
            'is_3d_secure' => 'true',
            'is_auth' => 'false',
            'is_capture' => 'false',
            'is_refunded' => 'false',
            'is_standalone_payment' => 'true',
            'is_voided' => 'false',
            'order' => '700001',
            'owner' => '42',
            'pending' => 'false',
            'source_data.pan' => '2346',
            'source_data.sub_type' => 'MasterCard',
            'source_data.type' => 'card',
            'success' => 'true',
            'merchant_order_id' => $payment->id.'-1760000000',
        ], $overrides);
    }

    private function signatureFor(array $values): string
    {
        $signedString = implode('', array_map(fn (string $field): string => $values[$field], self::HMAC_FIELDS));

        return hash_hmac('sha512', $signedString, self::HMAC_SECRET);
    }

    private function signedResponseQuery(PaymentRequest $payment, array $overrides = []): array
    {
        $values = $this->transactionValues(payment: $payment, transactionId: 900001, overrides: $overrides);
        $query = [];
        foreach ($values as $key => $value) {
            $query[str_replace('.', '_', $key)] = $value;
        }
        $query['hmac'] = $this->signatureFor(values: $values);

        return $query;
    }

    private function signedProcessedCallback(PaymentRequest $payment, int $transactionId = 900001): array
    {
        $values = $this->transactionValues(payment: $payment, transactionId: $transactionId);
        $body = [
            'type' => 'TRANSACTION',
            'obj' => [
                'id' => $transactionId,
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
                'order' => ['id' => 700001, 'merchant_order_id' => $values['merchant_order_id']],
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
