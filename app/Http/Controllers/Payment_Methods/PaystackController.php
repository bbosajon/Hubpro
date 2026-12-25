<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PaystackController extends Controller
{
    use Processor;

    private const PAYMENT_METHOD = 'paystack';

    private const AMOUNT_EXPONENT = 2;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 30;

    private const REFERENCE_SEPARATOR = '-';

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config('paystack', 'payment_config');
        $values = false;
        if (! is_null($config) && $config->mode == 'live') {
            $values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $values = json_decode($config->test_values);
        }

        if ($values) {
            $config = [
                'publicKey' => envFileValue('PAYSTACK_PUBLIC_KEY', $values->public_key),
                'secretKey' => envFileValue('PAYSTACK_SECRET_KEY', $values->secret_key),
                'paymentUrl' => envFileValue('PAYSTACK_PAYMENT_URL', 'https://api.paystack.co'),
                'merchantEmail' => envFileValue('MERCHANT_EMAIL', $values->merchant_email),
            ];
            Config::set('paystack', $config);
        }
    }

    public function index(Request $request): JsonResponse|Redirector|RedirectResponse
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

        $payer = json_decode($data['payer_information'], true);

        $referenceNonce = Str::random(24);
        $reference = $referenceNonce.self::REFERENCE_SEPARATOR.$this->signReference(paymentRequestId: (string) $data['id'], nonce: $referenceNonce);
        if (! $this->paymentRequestService->replaceGatewayReference(id: $data['id'], reference: $reference)) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        $fields = [
            'email' => $payer['email'] ?? 'customer@email.com',
            'amount' => $this->paymentRequestService->getAmountInMinorUnits(paymentRequest: $data, exponent: self::AMOUNT_EXPONENT),
            'currency' => $data['currency_code'] ?? 'XOF',
            'reference' => $reference,
            'callback_url' => route('paystack.callback', ['payment_id' => $data['id']]),
            'metadata' => json_encode(['payment_id' => $data['id']]),
        ];

        try {
            $response = Http::asForm()
                ->withToken((string) Config::get('paystack.secretKey'))
                ->withHeaders(['Cache-Control' => 'no-cache'])
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->post('https://api.paystack.co/transaction/initialize', $fields)
                ->json();
        } catch (ConnectionException) {
            Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => 'initialize_unavailable', 'payment_request_id' => $data['id']]);

            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        if (($response['status'] ?? false) && isset($response['data']['authorization_url'])) {
            return redirect($response['data']['authorization_url']);
        }

        return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
    }

    public function handleGatewayCallback(Request $request): Redirector|RedirectResponse
    {
        $reference = (string) $request->query('reference', '');
        $paymentRequest = $this->paymentRequestService->findByGatewayReference(paymentMethod: self::PAYMENT_METHOD, reference: $reference);
        $isEarlierReference = $paymentRequest === null;
        $paymentRequest ??= $this->findPaymentRequestForEarlierReference(paymentRequestId: $request->query('payment_id'), reference: $reference);

        if (! isset($paymentRequest)) {
            Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => 'unknown_reference']);

            return $this->payment_response(null, 'fail');
        }

        try {
            $paymentDetails = $this->getPayStackPaymentData(reference: $reference);
        } catch (ConnectionException) {
            $paymentDetails = null;
        }

        $failureReason = $this->getVerificationFailureReason(
            paymentRequest: $paymentRequest,
            reference: $reference,
            paymentDetails: $paymentDetails,
        ) ?? ($isEarlierReference ? $this->getEarlierReferenceFailureReason(paymentRequest: $paymentRequest, paymentDetails: $paymentDetails) : null);

        if ($failureReason === null) {
            $data = $this->claimPaymentAndRunSuccessHook(
                paymentRequestId: (string) $paymentRequest->id,
                transactionId: $reference,
            );

            return $this->payment_response($data, 'success');
        }

        Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => $failureReason, 'payment_request_id' => $paymentRequest->id]);

        if (! $isEarlierReference && (int) $paymentRequest->is_paid === 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    public function cancel(Request $request): Application|JsonResponse|Redirector|RedirectResponse
    {
        $payment_data = $this->paymentRequestService->find(id: (string) $request['payments_id']);
        $referencedRequest = $this->paymentRequestService->findByGatewayReference(paymentMethod: self::PAYMENT_METHOD, reference: (string) $request->query('reference', ''));
        $isOwnCancellation = isset($payment_data) && $referencedRequest?->id === $payment_data->id;

        if ($isOwnCancellation && (int) $payment_data->is_paid === 0 && function_exists($payment_data->failure_hook)) {
            call_user_func($payment_data->failure_hook, $payment_data);
        }

        return $this->payment_response($payment_data, 'fail');
    }

    protected function getPayStackPaymentData(string $reference): ?array
    {
        $response = Http::withToken((string) Config::get('paystack.secretKey'))
            ->withHeaders(['Cache-Control' => 'no-cache'])
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::REQUEST_TIMEOUT_SECONDS)
            ->get('https://api.paystack.co/transaction/verify/'.rawurlencode($reference));

        return $response->json();
    }

    private function findPaymentRequestForEarlierReference(mixed $paymentRequestId, string $reference): ?PaymentRequest
    {
        [$nonce, $signature] = array_pad(explode(self::REFERENCE_SEPARATOR, $reference, 2), 2, '');

        if (! is_string($paymentRequestId) || ! Str::isUuid($paymentRequestId) || $nonce === '' || $signature === ''
            || ! hash_equals($this->signReference(paymentRequestId: $paymentRequestId, nonce: $nonce), $signature)) {
            return null;
        }

        $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);

        return $paymentRequest instanceof PaymentRequest && $paymentRequest->payment_method === self::PAYMENT_METHOD ? $paymentRequest : null;
    }

    private function signReference(string $paymentRequestId, string $nonce): string
    {
        return substr(hash_hmac('sha256', $paymentRequestId.'|'.$nonce, (string) config('app.key')), 0, 40);
    }

    private function getEarlierReferenceFailureReason(PaymentRequest $paymentRequest, ?array $paymentDetails): ?string
    {
        $metadata = $paymentDetails['data']['metadata'] ?? null;
        $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;

        return is_array($metadata) && (string) ($metadata['payment_id'] ?? '') === (string) $paymentRequest->id ? null : 'metadata_mismatch';
    }

    private function getVerificationFailureReason(PaymentRequest $paymentRequest, string $reference, ?array $paymentDetails): ?string
    {
        $data = $paymentDetails['data'] ?? null;

        return match (true) {
            ! is_array($data) || ($paymentDetails['status'] ?? null) !== true => 'verification_unavailable',
            ($data['status'] ?? null) !== 'success' => 'status_not_success',
            ($data['reference'] ?? null) !== $reference => 'reference_mismatch',
            ! is_int($data['amount'] ?? null) || ! is_string($data['currency'] ?? null) => 'malformed_amount',
            ! $this->paymentRequestService->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: $data['amount'], currency: $data['currency'], exponent: self::AMOUNT_EXPONENT) => 'amount_mismatch',
            default => null,
        };
    }

    private function claimPaymentAndRunSuccessHook(string $paymentRequestId, ?string $transactionId): ?Model
    {
        return DB::transaction(function () use ($paymentRequestId, $transactionId): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: [
                'payment_method' => self::PAYMENT_METHOD,
                'transaction_id' => $transactionId,
            ]);

            if (! $isClaimed) {
                $this->paymentRequestService->markDuplicateCapture(id: $paymentRequestId, transactionId: (string) $transactionId);
            }

            $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);
            if ($isClaimed && isset($paymentRequest)) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);
            }

            return $paymentRequest;
        });
    }
}
