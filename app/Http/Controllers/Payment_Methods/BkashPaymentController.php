<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class BkashPaymentController extends Controller
{
    use Processor;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 30;

    private $config_values;

    private $base_url;

    private $app_key;

    private $app_secret;

    private $username;

    private $password;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config('bkash', 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $this->config_values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config_values = json_decode($config->test_values);
        }

        if ($config) {
            $this->app_key = $this->config_values->app_key;
            $this->app_secret = $this->config_values->app_secret;
            $this->username = $this->config_values->username;
            $this->password = $this->config_values->password;
            $this->base_url = ($config->mode == 'live') ? 'https://tokenized.pay.bka.sh/v1.2.0-beta' : 'https://tokenized.sandbox.bka.sh/v1.2.0-beta';
        }
    }

    public function getToken()
    {
        $post_token = [
            'app_key' => $this->app_key,
            'app_secret' => $this->app_secret,
        ];

        $url = curl_init($this->base_url.'/tokenized/checkout/token/grant');
        $post_token_json = json_encode($post_token);
        $header = [
            'Content-Type:application/json',
            'username:'.$this->username,
            'password:'.$this->password,
        ];

        curl_setopt($url, CURLOPT_HTTPHEADER, $header);
        curl_setopt($url, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($url, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($url, CURLOPT_POSTFIELDS, $post_token_json);
        curl_setopt($url, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($url, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($url, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($url, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);

        $resultdata = curl_exec($url);
        curl_close($url);

        return json_decode($resultdata, true);
    }

    public function make_tokenize_payment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $data = $this->paymentRequestService->find(id: $request['payment_id']);
        if (! isset($data) || $data->is_paid) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        $payer = json_decode($data['payer_information']);

        $response = self::getToken();
        $auth = $response['id_token'] ?? null;
        if (empty($auth)) {
            Log::warning('payment_verification_failed', ['gateway' => 'bkash', 'reason' => 'token_grant_failed', 'payment_request_id' => $data->id]);

            return redirect()->route('payment-fail');
        }
        $callbackURL = route('bkash.callback', ['payment_id' => $request['payment_id']]);

        $requestbody = [
            'mode' => '0011',
            'amount' => round($data->payment_amount, 2),
            'currency' => 'BDT',
            'intent' => 'sale',
            'payerReference' => ! empty($payer->phone) ? $payer->phone : getWebConfig(name: 'company_phone'),
            'merchantInvoiceNumber' => 'invoice_'.Str::random('15'),
            'callbackURL' => $callbackURL,
        ];

        $url = curl_init($this->base_url.'/tokenized/checkout/create');
        $requestbodyJson = json_encode($requestbody);

        $header = [
            'Content-Type:application/json',
            'Authorization:'.$auth,
            'X-APP-Key:'.$this->app_key,
        ];

        curl_setopt($url, CURLOPT_HTTPHEADER, $header);
        curl_setopt($url, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($url, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($url, CURLOPT_POSTFIELDS, $requestbodyJson);
        curl_setopt($url, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($url, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($url, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($url, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        $resultdata = curl_exec($url);
        curl_close($url);

        $obj = json_decode($resultdata);

        if (empty($obj->paymentID) || empty($obj->bkashURL)
            || ! $this->paymentRequestService->recordGatewayReference(id: $data->id, reference: (string) $obj->paymentID)) {
            Log::warning('payment_verification_failed', ['gateway' => 'bkash', 'reason' => 'create_failed', 'payment_request_id' => $data->id]);

            return redirect()->route('payment-fail');
        }

        return redirect()->away($obj->bkashURL);
    }

    public function callback(Request $request)
    {
        $gatewayPaymentId = (string) $request->query('paymentID');
        $paymentRequest = $this->paymentRequestService->findByGatewayReference(paymentMethod: 'bkash', reference: $gatewayPaymentId);

        if (! isset($paymentRequest)) {
            return $this->failCallback(paymentRequest: null, reason: 'unknown_reference');
        }

        if ((int) $paymentRequest->is_paid === 1) {
            return $this->payment_response($paymentRequest, 'success');
        }

        $token = (string) ($this->getToken()['id_token'] ?? '');
        $obj = $this->executePayment(paymentId: $gatewayPaymentId, auth: $token);
        $failureReason = $this->getExecutionFailureReason(obj: $obj, paymentRequest: $paymentRequest);

        if ($failureReason === null) {
            return $this->settle(paymentRequest: $paymentRequest, obj: $obj);
        }

        $current = $this->paymentRequestService->find(id: $paymentRequest->id);

        if ($current === null || (int) $current->is_paid === 1) {
            return $this->payment_response($current, $current === null ? 'fail' : 'success');
        }

        $status = $this->queryPaymentStatus(paymentId: $gatewayPaymentId, auth: $token);

        if ($status !== null && $this->getExecutionFailureReason(obj: $status, paymentRequest: $current) === null) {
            return $this->settle(paymentRequest: $current, obj: $status);
        }

        if ($obj === null || $status === null) {
            Log::warning('payment_verification_failed', ['gateway' => 'bkash', 'reason' => 'gateway_unreachable', 'payment_request_id' => $current->id]);

            return $this->payment_response($current, 'fail');
        }

        return $this->failCallback(paymentRequest: $current, reason: $failureReason);
    }

    private function getExecutionFailureReason(mixed $obj, Model $paymentRequest): ?string
    {
        if (($obj->statusCode ?? null) !== '0000' || ($obj->transactionStatus ?? null) !== 'Completed') {
            return 'not_completed';
        }

        try {
            $amountMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: $obj->amount ?? '', currency: 'BDT');
        } catch (InvalidArgumentException) {
            return 'amount_invalid';
        }

        $matched = $this->paymentRequestService->isAmountMatched(
            paymentRequest: $paymentRequest,
            amountMinorUnits: $amountMinorUnits,
            currency: (string) ($obj->currency ?? 'BDT'),
            expectedCurrency: 'BDT',
        );

        return $matched ? null : 'amount_mismatch';
    }

    private function settle(Model $paymentRequest, mixed $obj): mixed
    {
        $this->claimPaymentAndRunSuccessHook(paymentRequestId: (string) $paymentRequest->id, attributes: [
            'payment_method' => 'bkash',
            'transaction_id' => $obj->trxID ?? null,
        ]);

        return $this->payment_response($this->paymentRequestService->find(id: $paymentRequest->id), 'success');
    }

    private function failCallback(?Model $paymentRequest, string $reason): mixed
    {
        Log::warning('payment_verification_failed', ['gateway' => 'bkash', 'reason' => $reason, 'payment_request_id' => $paymentRequest?->id]);

        if (isset($paymentRequest) && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    protected function queryPaymentStatus(string $paymentId, string $auth): mixed
    {
        $url = curl_init($this->base_url.'/tokenized/checkout/payment/status');

        curl_setopt($url, CURLOPT_HTTPHEADER, [
            'Content-Type:application/json',
            'Authorization:'.$auth,
            'X-APP-Key:'.$this->app_key,
        ]);
        curl_setopt($url, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($url, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($url, CURLOPT_POSTFIELDS, json_encode(['paymentID' => $paymentId]));
        curl_setopt($url, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($url, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($url, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        $resultdata = curl_exec($url);
        curl_close($url);

        return json_decode((string) $resultdata);
    }

    protected function executePayment(string $paymentId, string $auth): mixed
    {
        $request_body = [
            'paymentID' => $paymentId,
        ];
        $url = curl_init($this->base_url.'/tokenized/checkout/execute');

        $request_body_json = json_encode($request_body);

        $header = [
            'Content-Type:application/json',
            'Authorization:'.$auth,
            'X-APP-Key:'.$this->app_key,
        ];

        curl_setopt($url, CURLOPT_HTTPHEADER, $header);
        curl_setopt($url, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($url, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($url, CURLOPT_POSTFIELDS, $request_body_json);
        curl_setopt($url, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($url, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($url, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($url, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        $resultdata = curl_exec($url);
        curl_close($url);

        return json_decode((string) $resultdata);
    }

    private function claimPaymentAndRunSuccessHook(string $paymentRequestId, array $attributes): void
    {
        DB::transaction(function () use ($paymentRequestId, $attributes): void {
            if (! $this->paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: $attributes)) {
                return;
            }

            $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);

            if (isset($paymentRequest)) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);
            }
        });
    }
}
