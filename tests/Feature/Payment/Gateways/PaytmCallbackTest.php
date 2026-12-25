<?php

namespace Tests\Feature\Payment\Gateways;

use App\Http\Controllers\Payment_Methods\PaytmController;
use App\Models\PaymentRequest;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class PaytmCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const TRANSACTION_ID = 'paytm-txn-replay';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\paytm_callback_test_success_hook';

    public static int $successHookCalls = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/paytm/response');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        $this->useGatewayConfig();
    }

    public function test_a_replayed_success_callback_runs_the_success_hook_once_and_redirects_the_same_way(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $callbackUrl = route('paytm.response', ['payment_id' => $paymentRequestId]);
        $callbackParameters = $this->signedCallbackParameters();

        $firstResponse = $this->post($callbackUrl, $callbackParameters);
        $replayedResponse = $this->post($callbackUrl, $callbackParameters);

        $firstResponse->assertRedirect();
        $replayedResponse->assertRedirect($firstResponse->headers->get('Location'));
        $this->assertStringContainsString(route('payment-success'), (string) $firstResponse->headers->get('Location'));
        $this->assertSame(1, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'payment_method' => 'paytm', 'transaction_id' => self::TRANSACTION_ID]);
    }

    public function test_a_callback_with_a_forged_checksum_is_not_claimed(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $callbackParameters = [...$this->signedCallbackParameters(), 'TXNAMOUNT' => '1.00'];

        $response = $this->post(route('paytm.response', ['payment_id' => $paymentRequestId]), $callbackParameters);

        $this->assertStringContainsString(route('payment-fail'), (string) $response->headers->get('Location'));
        $this->assertSame(0, self::$successHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0]);
    }

    private function signedCallbackParameters(): array
    {
        $controller = app(PaytmController::class);
        $parameters = [
            'ORDERID' => '1700000000',
            'MID' => (string) Config::get('paytm_config.PAYTM_MERCHANT_MID'),
            'TXNID' => self::TRANSACTION_ID,
            'TXNAMOUNT' => '100.00',
            'STATUS' => 'TXN_SUCCESS',
            'RESPCODE' => '01',
        ];

        return [...$parameters, 'CHECKSUMHASH' => $controller->getChecksumFromArray($parameters, Config::get('paytm_config.PAYTM_MERCHANT_KEY'))];
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'paytm', 'mode' => 'test', 'status' => 1, 'merchant_key' => 'gatewaycallback1', 'merchant_id' => 'GATEWAY00000001', 'merchant_website_link' => 'WEBSTAGING']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'paytm', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'paytm', 'settings_type' => 'payment_config', 'mode' => 'test',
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
            'currency_code' => 'USD',
            'payment_method' => 'paytm',
            'gateway_reference' => '1700000000',
            'payment_platform' => 'web',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function paytm_callback_test_success_hook(PaymentRequest $paymentRequest): void
{
    PaytmCallbackTest::$successHookCalls++;
}
