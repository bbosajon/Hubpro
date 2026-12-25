<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Services\Cache\AppCache;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use MercadoPago\Client\Common\RequestOptions;
use MercadoPago\Client\Payment\PaymentClient;
use MercadoPago\MercadoPagoConfig;
use Throwable;

class MercadoPagoController extends Controller
{
    use Processor;

    private const COUNTRY_CURRENCIES = [
        'argentina' => 'ARS',
        'brasil' => 'BRL',
        'mexico' => 'MXN',
        'uruguay' => 'UYU',
        'colombia' => 'COP',
        'chile' => 'CLP',
        'peru' => 'PEN',
    ];

    private const SESSION_PAYMENT_KEY = 'mercadopago_payment_id';

    private const PAYMENT_LOCK_SECONDS = 60;

    private $config;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config('mercadopago', 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $this->config = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config = json_decode($config->test_values);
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
        $config = $this->config;
        session()->put(self::SESSION_PAYMENT_KEY, $data->id);

        return view('payment.payment-view-marcedo-pogo', compact('config', 'data'));
    }

    public function make_payment(Request $request)
    {
        $paymentRequestId = (string) $request['payment_id'];
        $response = AppCache::lock(
            key: 'mercadopago:payment:'.$paymentRequestId,
            seconds: self::PAYMENT_LOCK_SECONDS,
            callback: fn (): JsonResponse => $this->chargeUnpaidPaymentRequest(request: $request, paymentRequestId: $paymentRequestId),
        );

        return $response === false ? response()->json(['status' => 'fail'], 409) : $response;
    }

    private function chargeUnpaidPaymentRequest(Request $request, string $paymentRequestId): JsonResponse
    {
        $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);

        if (! isset($paymentRequest) || (int) $paymentRequest->is_paid !== 0) {
            return response()->json(['status' => 'fail']);
        }

        $accountCurrency = self::COUNTRY_CURRENCIES[strtolower((string) ($this->config->supported_country ?? ''))] ?? null;
        if ($accountCurrency !== null && strtoupper((string) $paymentRequest->currency_code) !== $accountCurrency) {
            Log::warning('payment_verification_failed', ['gateway' => 'mercadopago', 'reason' => 'account_currency_mismatch', 'payment_request_id' => $paymentRequest->id]);

            return response()->json(['status' => 'fail']);
        }

        MercadoPagoConfig::setAccessToken($this->config->access_token);

        $requestOptions = new RequestOptions;
        $requestOptions->setCustomHeaders([
            'x-idempotency-key' => 'mp_'.$paymentRequest->id,
        ]);

        $client = new PaymentClient;

        try {
            $payment = $client->create([
                'token' => $request['token'],
                'issuer_id' => $request['issuer_id'] ?? null,
                'payment_method_id' => $request['payment_method_id'],
                'transaction_amount' => (float) $paymentRequest->payment_amount,
                'installments' => (int) ($request['installments'] ?? 1),
                'external_reference' => (string) $paymentRequest->id,
                'payer' => [
                    'email' => $request['payer']['email'],
                    'identification' => [
                        'type' => $request['payer']['identification']['type'],
                        'number' => $request['payer']['identification']['number'],
                    ],
                ],
            ], $requestOptions);
        } catch (Throwable $exception) {
            Log::warning('payment_gateway_error', ['gateway' => 'mercadopago', 'payment_request_id' => $paymentRequest->id, 'exception' => $exception::class]);

            return response()->json(['status' => 'fail', 'message' => translate('Payment could not be processed')], 500);
        }

        if ($payment->status == 'approved') {
            if (! $this->isPaymentVerified(payment: $payment, paymentRequest: $paymentRequest)) {
                Log::error('payment_verification_failed', ['gateway' => 'mercadopago', 'reason' => 'approved_payment_mismatch', 'gateway_payment_id' => $payment->id ?? null, 'payment_request_id' => $paymentRequest->id]);

                return response()->json(['status' => 'fail']);
            }

            $this->claimPaidAndRunSuccessHook(paymentRequestId: (string) $paymentRequest->id, transactionId: $payment->id);

            return response()->json(['status' => 'success']);
        }

        return response()->json(['status' => 'fail']);
    }

    private function isPaymentVerified(object $payment, Model $paymentRequest): bool
    {
        $amount = $payment->transaction_amount ?? null;
        $currency = $payment->currency_id ?? null;

        if (($payment->external_reference ?? null) !== (string) $paymentRequest->id || ! is_numeric($amount) || $amount < 0 || ! is_string($currency)) {
            return false;
        }

        try {
            $amountMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: $amount, currency: $currency);
        } catch (InvalidArgumentException) {
            Log::warning('payment_verification_failed', ['gateway' => 'mercadopago', 'reason' => 'amount_invalid', 'payment_request_id' => $paymentRequest->id]);

            return false;
        }

        return $this->paymentRequestService->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: $amountMinorUnits, currency: $currency);
    }

    public function callback(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paymentRequest = $this->paymentRequestService->find(id: (string) $request['payment_id']);

        if ($request['status'] == 'success' && (int) ($paymentRequest?->is_paid ?? 0) === 1) {
            return $this->payment_response($paymentRequest, 'success');
        }

        $isOwnSession = isset($paymentRequest) && session()->get(self::SESSION_PAYMENT_KEY) === $paymentRequest->id;
        if ($request['status'] != 'success' && $isOwnSession && (int) $paymentRequest->is_paid === 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    private function claimPaidAndRunSuccessHook(string $paymentRequestId, mixed $transactionId): ?Model
    {
        return DB::transaction(function () use ($paymentRequestId, $transactionId): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: [
                'payment_method' => 'mercadopago',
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
