<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Models\PaymentRequest;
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

class FlutterwaveV3Controller extends Controller
{
    use Processor;

    private const PAYMENT_METHOD = 'flutterwave';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 30;

    private const SUPPORTED_CURRENCIES = [
        'NGN', 'GHS', 'KES', 'ZAR', 'USD', 'EUR', 'GBP', 'CAD',
        'XAF', 'CLP', 'COP', 'EGP', 'GNF', 'MWK', 'MAD', 'RWF',
        'SLL', 'STD', 'TZS', 'UGX', 'XOF', 'ZMW',
    ];

    private $config_values;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config('flutterwave', 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $this->config_values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config_values = json_decode($config->test_values);
        }
    }

    public function initialize(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $data = $this->paymentRequestService->find(id: $request['payment_id']);
        if (! isset($data) || (int) $data['is_paid'] !== 0) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        if ($data['additional_data'] != null) {
            $business = json_decode($data['additional_data']);
            $business_name = $business->business_name ?? 'my_business';
        } else {
            $business_name = 'my_business';
        }
        $payer = json_decode($data['payer_information']);

        $currencyCode = $this->getChargeCurrency(paymentRequest: $data);
        $chargeAmount = $currencyCode === null ? null : $this->getChargeAmount(paymentRequest: $data, currency: $currencyCode);

        if ($chargeAmount === null) {
            $this->logVerificationFailure(reason: 'currency_unsupported', paymentRequestId: $data->id);

            return 'We can not process your payment';
        }

        $transactionReference = ! empty($data->gateway_reference) ? (string) $data->gateway_reference : Str::random(40);
        if (! $this->paymentRequestService->recordGatewayReference(id: $data->id, reference: $transactionReference)) {
            $this->logVerificationFailure(reason: 'reference_not_recorded', paymentRequestId: $data->id);

            return 'We can not process your payment';
        }

        $paymentPayload = [
            'tx_ref' => $transactionReference,
            'amount' => $chargeAmount,
            'currency' => $currencyCode,
            'payment_options' => 'card',
            'redirect_url' => route('flutterwave-v3.callback', ['payment_id' => $data->id]),
            'customer' => [
                'email' => $payer?->email ?? 'customer@example.com',
                'name' => $payer?->name ?? 'Jhon Doe',
            ],
            'customizations' => [
                'title' => $business_name,
                'description' => $data->id,
            ],
        ];

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://api.flutterwave.com/v3/payments',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($paymentPayload),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$this->config_values->secret_key,
                'Content-Type: application/json',
            ],
        ]);

        $response = curl_exec($curl);

        curl_close($curl);

        $res = json_decode((string) $response);
        if (($res->status ?? null) == 'success') {
            return redirect()->away($res->data->link);
        }

        return 'We can not process your payment';
    }

    public function callback(Request $request)
    {
        $paymentRequest = null;
        $failureReason = 'status_not_successful';

        if ($request['status'] == 'successful' || $request['status'] == 'completed') {
            $transactionId = (string) $request['transaction_id'];
            $verified = $transactionId === '' ? null : $this->getVerifiedTransaction(transactionId: $transactionId);
            $transactionReference = (string) ($verified->data->tx_ref ?? '');
            $paymentRequest = $transactionReference === ''
                ? null
                : $this->paymentRequestService->findByGatewayReference(paymentMethod: self::PAYMENT_METHOD, reference: $transactionReference);
            $failureReason = $this->getVerificationFailureReason(verified: $verified, paymentRequest: $paymentRequest);

            if ($failureReason === null) {
                $data = $this->claimPaymentAndRunSuccessHook(
                    paymentRequestId: (string) $paymentRequest->id,
                    transactionId: $transactionId,
                );

                return $this->payment_response($data, 'success');
            }
        }

        $this->logVerificationFailure(reason: $failureReason, paymentRequestId: $paymentRequest?->id);

        $referencedRequest = $paymentRequest ?? $this->findByTransactionReference(reference: (string) $request['tx_ref']);
        if (isset($referencedRequest) && (int) $referencedRequest->is_paid === 0 && function_exists($referencedRequest->failure_hook)) {
            call_user_func($referencedRequest->failure_hook, $referencedRequest);
        }

        $payment_data = $referencedRequest ?? $this->paymentRequestService->find(id: $request['payment_id']);

        return $this->payment_response($payment_data, 'fail');
    }

    private function getVerificationFailureReason(?object $verified, ?PaymentRequest $paymentRequest): ?string
    {
        $transaction = $verified->data ?? null;

        return match (true) {
            ($verified->status ?? null) !== 'success' || $transaction === null => 'verification_failed',
            ($transaction->status ?? null) !== 'successful' => 'transaction_not_successful',
            $paymentRequest === null => 'unknown_reference',
            ! $this->isAmountMatched(paymentRequest: $paymentRequest, amount: $transaction->amount ?? null, currency: (string) ($transaction->currency ?? '')) => 'amount_mismatch',
            default => null,
        };
    }

    private function findByTransactionReference(string $reference): ?PaymentRequest
    {
        return $reference === '' ? null : $this->paymentRequestService->findByGatewayReference(paymentMethod: self::PAYMENT_METHOD, reference: $reference);
    }

    private function isAmountMatched(PaymentRequest $paymentRequest, mixed $amount, string $currency): bool
    {
        if ($this->getChargeCurrency(paymentRequest: $paymentRequest) === null) {
            return false;
        }

        try {
            $amountMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: is_string($amount) || is_int($amount) || is_float($amount) ? $amount : '', currency: $currency);
        } catch (InvalidArgumentException) {
            $this->logVerificationFailure(reason: 'amount_invalid', paymentRequestId: $paymentRequest->id);

            return false;
        }

        return $this->paymentRequestService->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: $amountMinorUnits, currency: $currency);
    }

    private function getChargeCurrency(PaymentRequest $paymentRequest): ?string
    {
        $currency = strtoupper((string) $paymentRequest->currency_code);

        return in_array($currency, self::SUPPORTED_CURRENCIES, true) ? $currency : null;
    }

    private function getChargeAmount(PaymentRequest $paymentRequest, string $currency): ?float
    {
        try {
            $exponent = $this->paymentRequestService->getMinorUnitExponent(currency: $currency);
            $minorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: $paymentRequest->payment_amount, currency: $currency, exponent: $exponent);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $minorUnits / (10 ** $exponent);
    }

    private function logVerificationFailure(string $reason, ?string $paymentRequestId): void
    {
        Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => $reason, 'payment_request_id' => $paymentRequestId]);
    }

    protected function getVerifiedTransaction(string $transactionId): ?object
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => "https://api.flutterwave.com/v3/transactions/{$transactionId}/verify",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer '.$this->config_values->secret_key,
            ],
        ]);
        $response = curl_exec($curl);
        curl_close($curl);

        return json_decode((string) $response);
    }

    private function claimPaymentAndRunSuccessHook(string $paymentRequestId, ?string $transactionId): ?Model
    {
        return DB::transaction(function () use ($paymentRequestId, $transactionId): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: [
                'payment_method' => self::PAYMENT_METHOD,
                'transaction_id' => $transactionId,
            ]);

            $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);
            if ($isClaimed && isset($paymentRequest)) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);
            }

            return $paymentRequest;
        });
    }
}
