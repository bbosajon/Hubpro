<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Http\Requests\Customer\Order\RazorPayCreateOrderRequest;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Exception;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Razorpay\Api\Api;

class RazorPayController extends Controller
{
    use Processor;

    private const GATEWAY_KEY = 'razor_pay';

    private const SIGNATURE_STAGE_FAILURES = ['payment_request_not_found', 'order_not_recorded', 'secret_missing', 'signature_missing', 'signature_mismatch'];

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config(self::GATEWAY_KEY, 'payment_config');
        $razor = false;
        if (! is_null($config) && $config->mode == 'live') {
            $razor = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $razor = json_decode($config->test_values);
        }

        if ($razor) {
            Config::set('razor_config', [
                'api_key' => $razor->api_key,
                'api_secret' => $razor->api_secret,
            ]);
        }
    }

    public function index(Request $request): View|Factory|JsonResponse|Application
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $data = $this->paymentRequestService->find(id: $request['payment_id']);
        if ($data === null || $data->is_paid != 0) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        $payer = json_decode($data['payer_information']);

        if ($data['additional_data'] != null) {
            $business = json_decode($data['additional_data']);
            $business_name = $business->business_name ?? 'my_business';
            $business_logo = $business->business_logo ?? url('/');
        } else {
            $business_name = 'my_business';
            $business_logo = url('/');
        }

        return view('payment.razor-pay', compact('data', 'payer', 'business_logo', 'business_name'));
    }

    public function payment(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paymentRequestId = (string) $request['payment_id'];

        $failureReason = $this->getVerificationFailureReason(paymentRequestId: $paymentRequestId, razorpayPaymentId: (string) $request['razorpay_payment_id'], signature: (string) $request['razorpay_signature']);
        if ($failureReason === null) {
            $data = $this->claimAndRunSuccessHook(paymentId: $paymentRequestId, transactionId: (string) $request['razorpay_payment_id']);

            return $this->payment_response($data, 'success');
        }

        return $this->failedPaymentResponse(paymentId: $paymentRequestId, failureReason: $failureReason);
    }

    public function callback(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paymentRequest = $this->paymentRequestService->find(id: (string) $request->payment_request_id);

        if ($paymentRequest && $this->getVerificationFailureReason(paymentRequestId: $paymentRequest->id, razorpayPaymentId: (string) $request['razorpay_payment_id'], signature: (string) $request['razorpay_signature']) === null) {
            $data = $this->claimAndRunSuccessHook(paymentId: $paymentRequest->id, transactionId: (string) $request['razorpay_payment_id']);

            return $this->payment_response($data, 'success');
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    public function cancel(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paymentRequest = $this->paymentRequestService->find(id: (string) $request['payment_id']);

        return $this->payment_response($paymentRequest, $paymentRequest?->is_paid ? 'success' : 'fail');
    }

    public function createOrder(RazorPayCreateOrderRequest $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paymentRequest = $this->paymentRequestService->find(id: (string) $request['payment_request_id']);
        if ($paymentRequest === null || $paymentRequest->is_paid != 0) {
            return response()->json(['status' => false, 'message' => translate('Unable to create the payment order')]);
        }

        $amount = $this->paymentRequestService->getAmountInMinorUnits(paymentRequest: $paymentRequest);
        $currency = strtoupper((string) $paymentRequest->currency_code);

        if (! empty($paymentRequest->gateway_reference)) {
            return $this->orderResponse(paymentRequestId: $paymentRequest->id, orderId: $paymentRequest->gateway_reference, amount: $amount, currency: $currency);
        }

        try {
            $razorpayOrder = $this->razorpayApi()->order->create([
                'receipt' => 'order_'.uniqid(),
                'amount' => $amount,
                'currency' => $currency,
                'payment_capture' => 1,
            ]);
        } catch (Exception $exception) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'order_creation_failed', 'payment_request_id' => $paymentRequest->id]);

            return response()->json(['status' => false, 'message' => translate('Unable to create the payment order')]);
        }

        if (! $this->paymentRequestService->recordGatewayReference(id: $paymentRequest->id, reference: (string) $razorpayOrder['id'])) {
            $recordedRequest = $this->paymentRequestService->find(id: $paymentRequest->id);
            if ($recordedRequest !== null && (int) $recordedRequest->is_paid === 0 && ! empty($recordedRequest->gateway_reference)) {
                return $this->orderResponse(paymentRequestId: $recordedRequest->id, orderId: (string) $recordedRequest->gateway_reference, amount: $amount, currency: $currency);
            }

            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'reference_not_recorded', 'payment_request_id' => $paymentRequest->id]);

            return response()->json(['status' => false, 'message' => translate('Unable to create the payment order')]);
        }

        return $this->orderResponse(paymentRequestId: $paymentRequest->id, orderId: (string) $razorpayOrder['id'], amount: $amount, currency: $currency);
    }

    public function verifyPayment(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paymentRequestId = (string) $request['payment_request_id'];

        $failureReason = $this->getVerificationFailureReason(paymentRequestId: $paymentRequestId, razorpayPaymentId: (string) $request['payment_id'], signature: (string) $request['signature']);
        if ($failureReason === null) {
            $data = $this->claimAndRunSuccessHook(paymentId: $paymentRequestId, transactionId: (string) $request['payment_id']);

            return $this->payment_response($data, 'success');
        }

        return $this->failedPaymentResponse(paymentId: $paymentRequestId, failureReason: $failureReason);
    }

    private function orderResponse(string $paymentRequestId, string $orderId, int $amount, string $currency): JsonResponse
    {
        return response()->json([
            'status' => true,
            'payment_request_id' => $paymentRequestId,
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => $currency,
        ]);
    }

    private function getVerificationFailureReason(string $paymentRequestId, string $razorpayPaymentId, string $signature): ?string
    {
        $paymentRequest = $paymentRequestId === '' ? null : $this->paymentRequestService->find(id: $paymentRequestId);
        $orderId = (string) ($paymentRequest?->gateway_reference ?? '');
        $secret = trim((string) config('razor_config.api_secret'));

        $failureReason = match (true) {
            $paymentRequest === null => 'payment_request_not_found',
            $orderId === '' => 'order_not_recorded',
            $secret === '' => 'secret_missing',
            $razorpayPaymentId === '' || $signature === '' => 'signature_missing',
            ! hash_equals(hash_hmac('sha256', $orderId.'|'.$razorpayPaymentId, $secret), $signature) => 'signature_mismatch',
            default => null,
        };

        if ($failureReason === null) {
            $failureReason = $this->getCapturedPaymentFailureReason(paymentRequest: $paymentRequest, orderId: $orderId, razorpayPaymentId: $razorpayPaymentId);
        }

        if ($failureReason !== null) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => $failureReason, 'payment_request_id' => $paymentRequestId]);
        }

        return $failureReason;
    }

    private function getCapturedPaymentFailureReason(PaymentRequest $paymentRequest, string $orderId, string $razorpayPaymentId): ?string
    {
        try {
            $payment = $this->razorpayApi()->payment->fetch($razorpayPaymentId);
        } catch (Exception) {
            return 'payment_fetch_failed';
        }

        $failureReason = match (true) {
            ! $payment => 'payment_not_captured',
            ($payment['order_id'] ?? null) !== $orderId => 'order_mismatch',
            ! $this->paymentRequestService->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: (int) ($payment['amount'] ?? -1), currency: (string) ($payment['currency'] ?? '')) => 'amount_mismatch',
            default => null,
        };

        if ($failureReason !== null) {
            return $failureReason;
        }

        return match ($payment['status'] ?? null) {
            'captured' => null,
            'authorized' => $this->getCaptureFailureReason(paymentRequest: $paymentRequest, payment: $payment),
            default => 'payment_not_captured',
        };
    }

    private function getCaptureFailureReason(PaymentRequest $paymentRequest, mixed $payment): ?string
    {
        try {
            $captured = $payment->capture([
                'amount' => $this->paymentRequestService->getAmountInMinorUnits(paymentRequest: $paymentRequest),
                'currency' => strtoupper((string) $paymentRequest->currency_code),
            ]);
        } catch (Exception) {
            return 'capture_failed';
        }

        return ($captured['status'] ?? null) === 'captured' ? null : 'capture_failed';
    }

    private function razorpayApi(): Api
    {
        return app(Api::class, ['key' => config('razor_config.api_key'), 'secret' => config('razor_config.api_secret')]);
    }

    private function claimAndRunSuccessHook(string $paymentId, ?string $transactionId): ?Model
    {
        DB::transaction(function () use ($paymentId, $transactionId): void {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentId, attributes: [
                'payment_method' => self::GATEWAY_KEY,
                'transaction_id' => $transactionId,
            ]);
            $paymentRequest = $isClaimed ? $this->paymentRequestService->find(id: $paymentId) : null;

            if ($paymentRequest !== null) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);
            }
        });

        return $this->paymentRequestService->find(id: $paymentId);
    }

    private function failedPaymentResponse(string $paymentId, string $failureReason): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paymentRequest = $this->paymentRequestService->find(id: $paymentId);
        $isSignatureVerified = ! in_array($failureReason, self::SIGNATURE_STAGE_FAILURES, true);
        if ($isSignatureVerified && isset($paymentRequest) && (int) $paymentRequest->is_paid === 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }
}
