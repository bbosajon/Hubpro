<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SslCommerzPaymentController extends Controller
{
    use Processor;

    public const CALLBACK_PATHS = 'payment/sslcommerz/*';

    private const REASON_NOT_SUCCESSFUL = 'transaction_not_successful';

    private const REASON_SIGNATURE_INVALID = 'signature_invalid';

    private const REASON_UNKNOWN_REFERENCE = 'unknown_reference';

    private const REASON_VERIFICATION_FAILED = 'verification_failed';

    private const RISK_LEVEL_HIGH = '1';

    private $store_id;

    private $store_password;

    private string $direct_api_url;

    private string $validation_api_url;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config('ssl_commerz', 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $values = json_decode($config->test_values);
        }

        if ($config) {
            $this->store_id = $values->store_id;
            $this->store_password = $values->store_password;

            $this->direct_api_url = 'https://sandbox.sslcommerz.com/gwprocess/v4/api.php';
            $this->validation_api_url = 'https://sandbox.sslcommerz.com/validator/api/validationserverAPI.php';

            if ($config->mode == 'live') {
                $this->direct_api_url = 'https://securepay.sslcommerz.com/gwprocess/v4/api.php';
                $this->validation_api_url = 'https://securepay.sslcommerz.com/validator/api/validationserverAPI.php';
            }
        }
    }

    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $data = $this->paymentRequestService->find(id: $request['payment_id']);
        if (! isset($data) || (int) $data->is_paid !== 0) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        $payment_amount = $data['payment_amount'];

        $transactionReference = ! empty($data->gateway_reference) ? (string) $data->gateway_reference : Str::random(30);
        if (! $this->paymentRequestService->recordGatewayReference(id: $data->id, reference: $transactionReference)) {
            $this->logVerificationFailure(reason: 'reference_not_recorded', paymentRequestId: $data->id);

            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        $payer_information = json_decode($data['payer_information']);

        $post_data = [];
        $post_data['store_id'] = $this->store_id;
        $post_data['store_passwd'] = $this->store_password;
        $post_data['total_amount'] = round($payment_amount, 2);
        $post_data['currency'] = $data['currency_code'];
        $post_data['tran_id'] = $transactionReference;

        $post_data['success_url'] = url('/').'/payment/sslcommerz/success?payment_id='.$data['id'];
        $post_data['fail_url'] = url('/').'/payment/sslcommerz/failed?payment_id='.$data['id'];
        $post_data['cancel_url'] = url('/').'/payment/sslcommerz/canceled?payment_id='.$data['id'];
        $post_data['ipn_url'] = route('sslcommerz.ipn');

        $post_data['cus_name'] = $payer_information->name;
        $post_data['cus_email'] = $payer_information->email && $payer_information->email != '' ? $payer_information->email : 'example@example.com';
        $post_data['cus_add1'] = 'N/A';
        $post_data['cus_add2'] = '';
        $post_data['cus_city'] = '';
        $post_data['cus_state'] = '';
        $post_data['cus_postcode'] = '';
        $post_data['cus_country'] = '';
        $post_data['cus_phone'] = $payer_information->phone ?? '0000000000';
        $post_data['cus_fax'] = '';

        $post_data['ship_name'] = 'N/A';
        $post_data['ship_add1'] = 'N/A';
        $post_data['ship_add2'] = 'N/A';
        $post_data['ship_city'] = 'N/A';
        $post_data['ship_state'] = 'N/A';
        $post_data['ship_postcode'] = 'N/A';
        $post_data['ship_phone'] = '';
        $post_data['ship_country'] = 'N/A';

        $post_data['shipping_method'] = 'NO';
        $post_data['product_name'] = 'N/A';
        $post_data['product_category'] = 'N/A';
        $post_data['product_profile'] = 'service';

        $post_data['value_a'] = 'ref001';
        $post_data['value_b'] = 'ref002';
        $post_data['value_c'] = 'ref003';
        $post_data['value_d'] = 'ref004';

        try {
            $response = Http::connectTimeout(5)->timeout(30)->asMultipart()->post($this->direct_api_url, $post_data);
        } catch (ConnectionException) {
            return back();
        }

        if (! $response->successful()) {
            return back();
        }

        $gatewayPageUrl = $response->json('GatewayPageURL');

        return is_string($gatewayPageUrl) && $gatewayPageUrl !== ''
            ? redirect()->away($gatewayPageUrl)
            : response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
    }

    protected function SSLCOMMERZ_hash_verify($store_passwd, $post_data)
    {
        $verifyKey = $post_data['verify_key'] ?? null;
        $verifySign = $post_data['verify_sign'] ?? null;

        if (! is_string($verifyKey) || ! is_string($verifySign) || $verifyKey === '' || $verifySign === '') {
            return false;
        }

        $signedData = [];

        foreach (explode(',', $verifyKey) as $value) {
            if (! isset($post_data[$value])) {
                continue;
            }

            if (! is_string($post_data[$value])) {
                return false;
            }

            $signedData[$value] = $post_data[$value];
        }

        $signedData['store_passwd'] = md5($store_passwd);

        ksort($signedData);

        $hashString = '';
        foreach ($signedData as $key => $value) {
            $hashString .= $key.'='.$value.'&';
        }

        return hash_equals(md5(rtrim($hashString, '&')), $verifySign);
    }

    public function success(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $verification = $this->verifyCallback(request: $request);

        if ($verification['reason'] === null) {
            $data = $this->settleVerifiedPayment(paymentRequestId: (string) $verification['payment_request']->id, transactionId: $verification['transaction_reference'], isRisky: $verification['is_risky']);

            return $this->payment_response($data, 'success');
        }

        $this->logVerificationFailure(reason: $verification['reason'], paymentRequestId: $verification['payment_request']?->id);

        if ($verification['reason'] !== self::REASON_VERIFICATION_FAILED) {
            $this->runFailureHook(paymentRequest: $verification['payment_request']);
        }

        return $this->payment_response($verification['payment_request'] ?? $this->paymentRequestService->find(id: $request['payment_id']), 'fail');
    }

    public function ipn(Request $request): JsonResponse
    {
        $verification = $this->verifyCallback(request: $request);

        if ($verification['reason'] === null) {
            $this->settleVerifiedPayment(paymentRequestId: (string) $verification['payment_request']->id, transactionId: $verification['transaction_reference'], isRisky: $verification['is_risky']);

            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_200), 200);
        }

        $this->logVerificationFailure(reason: $verification['reason'], paymentRequestId: $verification['payment_request']?->id);

        return $verification['reason'] === self::REASON_VERIFICATION_FAILED
            ? response()->json($this->response_formatter(GATEWAYS_DEFAULT_400), 503)
            : response()->json($this->response_formatter(GATEWAYS_DEFAULT_400), 200);
    }

    /** @return array{reason: ?string, payment_request: ?PaymentRequest, transaction_reference: string, is_risky: bool} */
    private function verifyCallback(Request $request): array
    {
        $transactionReference = $this->stringInput(request: $request, key: 'tran_id');
        $verification = ['reason' => null, 'payment_request' => null, 'transaction_reference' => $transactionReference, 'is_risky' => false];

        if ($request['status'] !== 'VALID') {
            return ['reason' => self::REASON_NOT_SUCCESSFUL] + $verification;
        }

        if (! $this->SSLCOMMERZ_hash_verify(store_passwd: $this->store_password, post_data: $request)) {
            return ['reason' => self::REASON_SIGNATURE_INVALID] + $verification;
        }

        $paymentRequest = $transactionReference === '' ? null : $this->paymentRequestService->findByGatewayReference(paymentMethod: 'ssl_commerz', reference: $transactionReference);

        if ($paymentRequest === null) {
            return ['reason' => self::REASON_UNKNOWN_REFERENCE] + $verification;
        }

        $validation = $this->fetchValidation(validationId: $this->stringInput(request: $request, key: 'val_id'));

        return [
            'reason' => $validation === null ? self::REASON_VERIFICATION_FAILED : $this->getValidationFailureReason(validation: $validation, transactionReference: $transactionReference, paymentRequest: $paymentRequest),
            'payment_request' => $paymentRequest,
            'transaction_reference' => $transactionReference,
            'is_risky' => $validation !== null && (string) ($validation['risk_level'] ?? '0') === self::RISK_LEVEL_HIGH,
        ];
    }

    private function fetchValidation(string $validationId): ?array
    {
        try {
            $response = Http::connectTimeout(5)->timeout(30)->get($this->validation_api_url, [
                'val_id' => $validationId,
                'store_id' => $this->store_id,
                'store_passwd' => $this->store_password,
                'v' => 1,
                'format' => 'json',
            ]);
        } catch (ConnectionException) {
            return null;
        }

        $validation = $response->successful() ? $response->json() : null;

        return is_array($validation) ? $validation : null;
    }

    private function getValidationFailureReason(array $validation, string $transactionReference, PaymentRequest $paymentRequest): ?string
    {
        $currency = strtoupper((string) ($validation['currency_type'] ?? ''));
        $amount = $currency === 'BDT' ? ($validation['amount'] ?? null) : ($validation['currency_amount'] ?? null);

        if (! in_array($validation['status'] ?? null, ['VALID', 'VALIDATED'], true)) {
            return self::REASON_NOT_SUCCESSFUL;
        }

        if (! hash_equals($transactionReference, (string) ($validation['tran_id'] ?? ''))) {
            return 'reference_mismatch';
        }

        try {
            $amountMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: is_string($amount) || is_int($amount) || is_float($amount) ? $amount : '', currency: $currency);
        } catch (InvalidArgumentException) {
            return 'amount_invalid';
        }

        return $this->paymentRequestService->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: $amountMinorUnits, currency: $currency)
            ? null
            : 'amount_mismatch';
    }

    private function stringInput(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    private function logVerificationFailure(string $reason, ?string $paymentRequestId): void
    {
        Log::warning('payment_verification_failed', ['gateway' => 'ssl_commerz', 'reason' => $reason, 'payment_request_id' => $paymentRequestId]);
    }

    public function failed(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        return $this->handleAbandonedPayment(request: $request);
    }

    public function canceled(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        return $this->handleAbandonedPayment(request: $request);
    }

    private function handleAbandonedPayment(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $transactionReference = $this->stringInput(request: $request, key: 'tran_id');
        $referencedRequest = $transactionReference === '' ? null : $this->paymentRequestService->findByGatewayReference(paymentMethod: 'ssl_commerz', reference: $transactionReference);

        $this->runFailureHook(paymentRequest: $referencedRequest);

        return $this->payment_response($referencedRequest ?? $this->paymentRequestService->find(id: $request['payment_id']), 'fail');
    }

    private function runFailureHook(?PaymentRequest $paymentRequest): void
    {
        if (isset($paymentRequest) && (int) $paymentRequest->is_paid === 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }
    }

    private function settleVerifiedPayment(string $paymentRequestId, string $transactionId, bool $isRisky): ?Model
    {
        return DB::transaction(function () use ($paymentRequestId, $transactionId, $isRisky): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: [
                'payment_method' => 'ssl_commerz',
                'transaction_id' => $transactionId,
            ]);

            $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);

            if (! $isClaimed || $paymentRequest === null) {
                return $paymentRequest;
            }

            if ($isRisky) {
                $this->paymentRequestService->markUnapplied(id: $paymentRequestId, reason: PaymentRequestService::UNAPPLIED_TRANSACTION_RISKY);
                Log::warning('payment_held_as_risky', ['gateway' => 'ssl_commerz', 'payment_request_id' => $paymentRequestId]);

                return $paymentRequest->refresh();
            }

            $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);

            return $paymentRequest;
        });
    }
}
