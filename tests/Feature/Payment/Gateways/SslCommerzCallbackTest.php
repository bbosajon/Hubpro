<?php

namespace Tests\Feature\Payment\Gateways;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class SslCommerzCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const STORE_PASSWORD = 'ssl-commerz-callback-password';

    private const TRANSACTION_ID = 'ssl-first-tran';

    private const GATEWAY_PAGE_URL = 'https://sandbox.sslcommerz.com/EasyCheckOut/test-session';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\ssl_commerz_callback_test_success_hook';

    public static int $successHookCalls = 0;

    private array $validationResponse = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/sslcommerz/success');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        $this->useGatewayConfig();
        $this->validationResponse = ['status' => 'VALID', 'tran_id' => self::TRANSACTION_ID, 'amount' => '100.00', 'currency_type' => 'BDT', 'currency_amount' => '100.00'];
        Http::fake(['*validationserverAPI.php*' => fn () => Http::response($this->validationResponse)]);
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $successUrl = url('/payment/sslcommerz/success').'?payment_id='.$paymentRequestId;

        $firstResponse = $this->post($successUrl, $this->signedCallbackFields(transactionId: self::TRANSACTION_ID));
        $replayedResponse = $this->post($successUrl, $this->signedCallbackFields(transactionId: self::TRANSACTION_ID));

        $firstResponse->assertRedirect();
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'ssl_commerz', 'transaction_id' => self::TRANSACTION_ID]);
    }

    public function test_an_ipn_settles_a_payment_the_shopper_never_returned_from_and_the_late_return_does_not_settle_it_again(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->post(route('sslcommerz.ipn'), $this->signedCallbackFields(transactionId: self::TRANSACTION_ID))->assertOk();

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'ssl_commerz', 'transaction_id' => self::TRANSACTION_ID]);

        $this->post(route('sslcommerz.ipn'), $this->signedCallbackFields(transactionId: self::TRANSACTION_ID))->assertOk();
        $returnResponse = $this->post(url('/payment/sslcommerz/success').'?payment_id='.$paymentRequestId, $this->signedCallbackFields(transactionId: self::TRANSACTION_ID));

        $this->assertStringContainsString(route('payment-success'), (string) $returnResponse->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
    }

    public function test_an_ipn_for_a_smaller_amount_or_with_a_forged_signature_settles_nothing(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->validationResponse = [...$this->validationResponse, 'amount' => '1.00', 'currency_amount' => '1.00'];

        $this->post(route('sslcommerz.ipn'), $this->signedCallbackFields(transactionId: self::TRANSACTION_ID))->assertOk();
        $this->post(route('sslcommerz.ipn'), [...$this->signedCallbackFields(transactionId: self::TRANSACTION_ID), 'verify_sign' => md5('forged')])->assertOk();
        $this->post(route('sslcommerz.ipn'), [...$this->signedCallbackFields(transactionId: self::TRANSACTION_ID), 'status' => 'FAILED'])->assertOk();

        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
        Http::assertSentCount(1);
    }

    public function test_the_ipn_route_skips_the_csrf_check(): void
    {
        $this->assertContains(VerifyCsrfToken::class, Route::getRoutes()->getByName('sslcommerz.ipn')->excludedMiddleware());
    }

    public function test_the_session_request_sends_the_ipn_url_and_redirects_to_the_gateway_page(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        Http::fake([
            '*gwprocess/v4/api.php*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => self::GATEWAY_PAGE_URL]),
            '*validationserverAPI.php*' => fn () => Http::response($this->validationResponse),
        ]);

        $this->get(url('/payment/sslcommerz/pay').'?payment_id='.$paymentRequestId)->assertRedirect(self::GATEWAY_PAGE_URL);

        Http::assertSent(function (HttpClientRequest $request): bool {
            $fields = collect($request->data())->pluck('contents', 'name');

            return str_contains($request->url(), 'gwprocess/v4/api.php')
                && $fields->get('ipn_url') === route('sslcommerz.ipn')
                && $fields->get('tran_id') === self::TRANSACTION_ID;
        });
    }

    public function test_an_ipn_that_cannot_reach_the_validation_api_asks_for_a_retry_and_settles_nothing(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        Http::fake(['*validationserverAPI.php*' => fn () => throw new ConnectionException('timeout')]);

        $this->post(route('sslcommerz.ipn'), $this->signedCallbackFields(transactionId: self::TRANSACTION_ID))->assertStatus(503);

        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    public function test_a_payment_the_gateway_flags_as_risky_is_held_for_review_instead_of_settled(): void
    {
        $this->validationResponse = [...$this->validationResponse, 'risk_level' => '1', 'risk_title' => 'Not Safe'];

        foreach (['ipn', 'success'] as $callback) {
            $paymentRequestId = $this->unpaidPaymentRequest(transactionId: 'ssl-risky-'.$callback);
            $this->validationResponse['tran_id'] = 'ssl-risky-'.$callback;
            $url = $callback === 'ipn' ? route('sslcommerz.ipn') : url('/payment/sslcommerz/success').'?payment_id='.$paymentRequestId;

            $response = $this->post($url, $this->signedCallbackFields(transactionId: 'ssl-risky-'.$callback));

            $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'unapplied_reason' => PaymentRequestService::UNAPPLIED_TRANSACTION_RISKY]);

            if ($callback === 'success') {
                $this->assertStringContainsString('review=1', (string) $response->headers->get('Location'));
            }
        }

        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_a_signed_field_with_spaces_or_an_empty_value_still_verifies(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->post(route('sslcommerz.ipn'), $this->signedCallbackFields(transactionId: self::TRANSACTION_ID, extraSignedFields: ['value_a' => ' padded ', 'value_b' => '']))->assertOk();

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1]);
    }

    public function test_array_callback_fields_are_refused_without_an_error(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();

        $this->post(route('sslcommerz.ipn'), [...$this->signedCallbackFields(transactionId: self::TRANSACTION_ID), 'tran_id' => [self::TRANSACTION_ID]])->assertOk();
        $this->post(route('sslcommerz.ipn'), [...$this->signedCallbackFields(transactionId: self::TRANSACTION_ID), 'verify_key' => ['status']])->assertOk();
        $this->post(url('/payment/sslcommerz/failed').'?payment_id='.$paymentRequestId, ['tran_id' => ['x']])->assertRedirect();

        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    private function signedCallbackFields(string $transactionId, array $extraSignedFields = []): array
    {
        $fields = ['status' => 'VALID', 'tran_id' => $transactionId, 'val_id' => 'ssl-val-'.$transactionId, ...$extraSignedFields];
        $signedFields = [...$fields, 'store_passwd' => md5(self::STORE_PASSWORD)];
        ksort($signedFields);
        $hashString = implode('&', array_map(fn (string $key, string $value): string => $key.'='.$value, array_keys($signedFields), $signedFields));

        return [...$fields, 'verify_key' => implode(',', array_keys($fields)), 'verify_sign' => md5($hashString)];
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'ssl_commerz', 'mode' => 'test', 'status' => 1, 'store_id' => 'ssl-callback-store', 'store_password' => self::STORE_PASSWORD]);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'ssl_commerz', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'ssl_commerz', 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $values, 'test_values' => $values, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidPaymentRequest(string $transactionId = self::TRANSACTION_ID): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => 'add_fund_to_wallet_fail',
            'currency_code' => 'BDT',
            'payment_method' => 'ssl_commerz',
            'gateway_reference' => $transactionId,
            'payer_information' => json_encode(['name' => 'Ssl Payer', 'email' => 'ssl-payer@example.test', 'phone' => '+8801900000000']),
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function ssl_commerz_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    SslCommerzCallbackTest::$successHookCalls++;
}
