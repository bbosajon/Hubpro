<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Http\Requests\Customer\Payment\CancelRequest;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PaypalPaymentController extends Controller
{
    use Processor;

    private const PAYMENT_METHOD = 'paypal';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 30;

    private const WHOLE_UNIT_CURRENCIES = ['JPY', 'HUF', 'TWD'];

    private mixed $config_values;

    private string $base_url;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config(self::PAYMENT_METHOD, 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $this->config_values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config_values = json_decode($config->test_values);
        }

        if ($config) {
            $this->base_url = ($config->mode == 'test') ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
        }
    }

    public function token(): bool|string
    {
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $this->base_url.'/v1/oauth2/token');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, 'grant_type=client_credentials');
        curl_setopt($ch, CURLOPT_USERPWD, $this->config_values->client_id.':'.$this->config_values->client_secret);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);

        $headers = [];
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $accessToken = curl_exec($ch);
        if (curl_errno($ch)) {
            Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => 'curl_error', 'errno' => curl_errno($ch)]);
        }
        curl_close($ch);

        return $accessToken;
    }

    public function payment(Request $request): JsonResponse|RedirectResponse|Application|Redirector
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

        $accessToken = json_decode((string) $this->token(), true)['access_token'] ?? null;

        if (! is_string($accessToken)) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        if ($data->gateway_reference !== null && $data->gateway_reference !== '') {
            return $this->redirectToStoredOrder(data: $data, accessToken: $accessToken);
        }

        $payment_data = [
            'intent' => 'CAPTURE',
            'purchase_units' => [
                [
                    'reference_id' => $data->id,
                    'amount' => [
                        'currency_code' => $data->currency_code ?? 'USD',
                        'value' => number_format((float) $data->payment_amount, $this->getPaypalDecimals(currency: (string) ($data->currency_code ?? 'USD')), '.', ''),
                    ],
                    'description' => 'payment ID :'.$data->id,
                ],
            ],
            'application_context' => [
                'return_url' => route('paypal.success', ['payment_id' => $data->id]),
                'cancel_url' => route('paypal.cancel', ['payment_id' => $data->id]),
            ],
        ];

        $response = $this->createOrder(accessToken: $accessToken, payload: $payment_data);
        $approveUrl = $this->getApproveUrl(order: $response);

        if ($approveUrl === null || ! $this->paymentRequestService->recordGatewayReference(id: $data->id, reference: (string) ($response->id ?? ''))) {
            Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => 'order_not_created', 'payment_request_id' => $data->id]);

            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        return Redirect::away($approveUrl);
    }

    protected function createOrder(string $accessToken, array $payload): mixed
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->base_url.'/v2/checkout/orders');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            "Authorization: Bearer $accessToken",
            'Paypal-Request-Id: '.Str::uuid(),
        ]);

        $response = curl_exec($ch);
        curl_close($ch);

        return json_decode((string) $response);
    }

    protected function fetchOrder(string $accessToken, string $orderId): mixed
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->base_url.'/v2/checkout/orders/'.rawurlencode($orderId));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            "Authorization: Bearer $accessToken",
        ]);

        $response = curl_exec($ch);
        curl_close($ch);

        return json_decode((string) $response);
    }

    private function redirectToStoredOrder(PaymentRequest $data, string $accessToken): JsonResponse|RedirectResponse|Application|Redirector
    {
        $order = $this->fetchOrder(accessToken: $accessToken, orderId: (string) $data->gateway_reference);
        $approveUrl = in_array($order->status ?? null, ['CREATED', 'PAYER_ACTION_REQUIRED'], true) ? $this->getApproveUrl(order: $order) : null;

        if ($approveUrl === null) {
            Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => 'stored_order_not_open', 'payment_request_id' => $data->id]);

            return $this->payment_response($data, 'fail');
        }

        return Redirect::away($approveUrl);
    }

    private function getApproveUrl(mixed $order): ?string
    {
        foreach ($order->links ?? [] as $link) {
            if (in_array($link->rel ?? null, ['approve', 'payer-action'], true) && isset($link->href)) {
                return (string) $link->href;
            }
        }

        return null;
    }

    public function cancel(CancelRequest $request): Application|JsonResponse|Redirector|\Illuminate\Contracts\Foundation\Application|RedirectResponse
    {
        $paymentRequest = $this->paymentRequestService->find(id: $request->validated('payment_id'));

        if ($paymentRequest === null || $paymentRequest->payment_method !== self::PAYMENT_METHOD) {
            return $this->payment_response($paymentRequest, 'fail');
        }

        if ($paymentRequest->is_paid) {
            return $this->payment_response($paymentRequest, 'success');
        }

        $orderToken = (string) $request->query('token', '');
        $isOwnCancellation = $orderToken !== ''
            && hash_equals((string) $paymentRequest->gateway_reference, $orderToken)
            && $this->paymentRequestService->clearUnpaidGatewayReference(id: (string) $paymentRequest->id, reference: $orderToken);

        if ($isOwnCancellation && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    public function success(Request $request): Application|JsonResponse|Redirector|\Illuminate\Contracts\Foundation\Application|RedirectResponse
    {
        $paymentRequest = $this->paymentRequestService->findByGatewayReference(paymentMethod: self::PAYMENT_METHOD, reference: (string) $request->token);

        if ($paymentRequest === null) {
            Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => 'unknown_order', 'payment_request_id' => null]);

            return $this->payment_response(null, 'fail');
        }

        if ($paymentRequest->is_paid) {
            return $this->payment_response($paymentRequest, 'success');
        }

        $accessToken = json_decode((string) $this->token(), true)['access_token'] ?? null;
        $response = is_string($accessToken) ? $this->captureOrder(accessToken: $accessToken, orderToken: (string) $paymentRequest->gateway_reference) : null;
        $failureReason = $this->getCaptureFailureReason(response: $response, paymentRequest: $paymentRequest);

        if ($failureReason === null) {
            return $this->settle(paymentRequest: $paymentRequest, transactionId: (string) $response->id);
        }

        Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => $failureReason, 'payment_request_id' => $paymentRequest->id]);
        $current = $this->paymentRequestService->find(id: $paymentRequest->id);

        if ($current === null || $current->is_paid) {
            return $this->payment_response($current, $current === null ? 'fail' : 'success');
        }

        $order = is_string($accessToken) ? $this->fetchOrder(accessToken: $accessToken, orderId: (string) $current->gateway_reference) : null;

        if ($order !== null && $this->getCaptureFailureReason(response: $order, paymentRequest: $current) === null) {
            return $this->settle(paymentRequest: $current, transactionId: (string) ($order->purchase_units[0]->payments->captures[0]->id ?? $order->id));
        }

        if ($response === null || $order === null) {
            return $this->payment_response($current, 'fail');
        }

        if (function_exists($current->failure_hook)) {
            call_user_func($current->failure_hook, $current);
        }

        return $this->payment_response($current, 'fail');
    }

    private function settle(PaymentRequest $paymentRequest, string $transactionId): Application|JsonResponse|Redirector|\Illuminate\Contracts\Foundation\Application|RedirectResponse
    {
        $this->claimPaymentAndRunSuccessHook(paymentRequestId: (string) $paymentRequest->id, attributes: [
            'payment_method' => self::PAYMENT_METHOD,
            'transaction_id' => $transactionId,
        ]);

        return $this->payment_response($this->paymentRequestService->find(id: $paymentRequest->id), 'success');
    }

    private function getPaypalDecimals(string $currency): int
    {
        return in_array(strtoupper($currency), self::WHOLE_UNIT_CURRENCIES, true) ? 0 : 2;
    }

    private function getCaptureFailureReason(mixed $response, PaymentRequest $paymentRequest): ?string
    {
        if (($response->status ?? null) !== 'COMPLETED') {
            return 'not_completed';
        }

        $capture = $response->purchase_units[0]->payments->captures[0] ?? null;
        $captureAmount = (string) ($capture->amount->value ?? '');
        $captureCurrency = strtoupper((string) ($capture->amount->currency_code ?? ''));

        if (($capture->status ?? null) !== 'COMPLETED' || ! preg_match('/^\d+(\.\d+)?$/', $captureAmount)) {
            return 'capture_missing';
        }

        $storedCurrency = strtoupper((string) $paymentRequest->currency_code);
        $decimals = $this->getPaypalDecimals(currency: $storedCurrency);

        try {
            $amountMatched = $captureCurrency === $storedCurrency
                && $this->paymentRequestService->getMinorUnitsFromAmount(amount: $captureAmount, currency: $captureCurrency, exponent: $decimals)
                    === $this->paymentRequestService->getMinorUnitsFromAmount(amount: $paymentRequest->payment_amount, currency: $storedCurrency, exponent: $decimals);
        } catch (InvalidArgumentException) {
            return 'amount_invalid';
        }

        return $amountMatched ? null : 'amount_mismatch';
    }

    protected function captureOrder(string $accessToken, string $orderToken): mixed
    {
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $this->base_url."/v2/checkout/orders/{$orderToken}/capture");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);

        $headers = [];
        $headers[] = 'Content-Type: application/json';
        $headers[] = "Authorization: Bearer  $accessToken";
        $headers[] = 'Paypal-Request-Id:'.Str::uuid();
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $result = curl_exec($ch);
        if (curl_errno($ch)) {
            Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => 'curl_error', 'errno' => curl_errno($ch)]);
        }
        curl_close($ch);

        return json_decode($result);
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
