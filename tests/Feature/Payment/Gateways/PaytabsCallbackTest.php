<?php

namespace Tests\Feature\Payment\Gateways;

use App\Http\Controllers\Payment_Methods\Paytabs;
use App\Http\Controllers\Payment_Methods\PaytabsController;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class PaytabsCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const SERVER_KEY = 'paytabs-callback-server-key';

    private const FIRST_TRANSACTION_REF = 'TST-first-ref';

    private const REPLAYED_TRANSACTION_REF = 'TST-replayed-ref';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\paytabs_callback_test_success_hook';

    public static int $successHookCalls = 0;

    private Paytabs $paytabsClient;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paytabs/callback');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        $this->useGatewayConfig();
        class_exists(PaytabsController::class);
        $this->paytabsClient = new class extends Paytabs
        {
            public array $requestedQueries = [];

            public string $cartId = '';

            public function send_api_request($request_url, $data, $request_method = null)
            {
                $this->requestedQueries[] = [$request_url, $data['tran_ref']];

                return ['tran_ref' => $data['tran_ref'], 'cart_id' => $this->cartId, 'cart_amount' => '100.00', 'cart_currency' => 'SAR', 'payment_result' => ['response_status' => 'A']];
            }
        };
        $this->app->instance(Paytabs::class, $this->paytabsClient);
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $callbackUrl = route('paytabs.callback', ['payment_id' => $paymentRequestId]);
        $this->paytabsClient->cartId = $paymentRequestId;

        $firstResponse = $this->post($callbackUrl, $this->signedCallbackFields(transactionRef: self::FIRST_TRANSACTION_REF, paymentRequestId: $paymentRequestId));
        $replayedResponse = $this->post($callbackUrl, $this->signedCallbackFields(transactionRef: self::REPLAYED_TRANSACTION_REF, paymentRequestId: $paymentRequestId));

        $firstResponse->assertRedirect();
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertSame([['payment/query', self::FIRST_TRANSACTION_REF], ['payment/query', self::REPLAYED_TRANSACTION_REF]], $this->paytabsClient->requestedQueries);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'paytabs', 'transaction_id' => self::FIRST_TRANSACTION_REF]);
    }

    public function test_a_second_verified_capture_for_a_paid_request_is_flagged_as_unapplied(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $callbackUrl = route('paytabs.callback', ['payment_id' => $paymentRequestId]);
        $this->paytabsClient->cartId = $paymentRequestId;

        $this->post($callbackUrl, $this->signedCallbackFields(transactionRef: self::FIRST_TRANSACTION_REF, paymentRequestId: $paymentRequestId));
        $this->post($callbackUrl, $this->signedCallbackFields(transactionRef: self::FIRST_TRANSACTION_REF, paymentRequestId: $paymentRequestId));

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'unapplied_reason' => null]);

        $this->post($callbackUrl, $this->signedCallbackFields(transactionRef: self::REPLAYED_TRANSACTION_REF, paymentRequestId: $paymentRequestId));

        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', [
            'id' => $paymentRequestId,
            'is_paid' => 1,
            'transaction_id' => self::FIRST_TRANSACTION_REF,
            'unapplied_reason' => PaymentRequestService::UNAPPLIED_DUPLICATE_CAPTURE,
        ]);
    }

    private function signedCallbackFields(string $transactionRef, string $paymentRequestId): array
    {
        $fields = ['acquirerMessage' => '', 'cartId' => $paymentRequestId, 'respCode' => 'G12345', 'respMessage' => 'Authorised', 'respStatus' => 'A', 'tranRef' => $transactionRef];
        $signedFields = array_filter($fields);
        ksort($signedFields);

        return [...$fields, 'signature' => hash_hmac('sha256', http_build_query($signedFields), self::SERVER_KEY)];
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'paytabs', 'mode' => 'test', 'status' => 1, 'profile_id' => '100001', 'server_key' => self::SERVER_KEY, 'base_url' => 'https://secure-paytabs.example.test']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'paytabs', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'paytabs', 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $values, 'test_values' => $values, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidPaymentRequest(): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => 'add_fund_to_wallet_fail',
            'currency_code' => 'SAR',
            'payment_method' => 'paytabs',
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function paytabs_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    PaytabsCallbackTest::$successHookCalls++;
}
