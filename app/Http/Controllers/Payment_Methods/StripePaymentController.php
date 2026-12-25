<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Http\Requests\Customer\Payment\CancelRequest;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;

class StripePaymentController extends Controller
{
    use Processor;

    private const TWO_DECIMAL_CURRENCIES_AT_STRIPE = ['HUF', 'ISK', 'UGX'];

    private const SESSION_STATUS_OPEN = 'open';

    private const SESSION_STATUS_EXPIRED = 'expired';

    private const GATEWAY_KEY = 'stripe';

    private $config_values;

    private bool $isGatewayActive = false;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config(self::GATEWAY_KEY, 'payment_config');
        $this->isGatewayActive = $config !== null && (int) ($config->is_active ?? 0) === 1;
        if (! is_null($config) && $config->mode == 'live') {
            $this->config_values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config_values = json_decode($config->test_values);
        }
    }

    public function index(Request $request): View|Factory|JsonResponse|Application
    {
        if (! $this->isGatewayUsable()) {
            return $this->gatewayUnavailableResponse();
        }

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
        $config = $this->config_values;

        return view('payment.stripe', compact('data', 'config'));
    }

    public function payment_process_3d(Request $request): JsonResponse|RedirectResponse
    {
        if (! $this->isGatewayUsable()) {
            return $this->gatewayUnavailableResponse();
        }

        $data = $this->paymentRequestService->find(id: $request['payment_id']);
        if (! isset($data) || $data->is_paid) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        $payment_amount = $data['payment_amount'];

        Stripe::setApiKey($this->config_values->api_key);
        header('Content-Type: application/json');
        $currency_code = $data->currency_code;

        if ($data['additional_data'] != null) {
            $business = json_decode($data['additional_data']);
            $business_name = $business->business_name ?? 'my_business';
            $business_logo = $business->business_logo ?? url('/');
        } else {
            $business_name = 'my_business';
            $business_logo = url('/');
        }

        $storedSessionId = (string) $data->gateway_reference;
        $storedSessionResponse = $storedSessionId === '' ? null : $this->reuseOpenCheckoutSession(data: $data, sessionId: $storedSessionId);

        if ($storedSessionResponse !== null) {
            return $storedSessionResponse;
        }

        $checkout_session = Session::create([
            'payment_method_types' => ['card'],
            'line_items' => [[
                'price_data' => [
                    'currency' => $currency_code ?? 'usd',
                    'unit_amount' => $this->paymentRequestService->getMinorUnitsFromAmount(
                        amount: $payment_amount,
                        currency: (string) $currency_code,
                        exponent: $this->getStripeMinorUnitExponent(currency: (string) $currency_code),
                    ),
                    'product_data' => [
                        'name' => $business_name,
                        'images' => [$business_logo],
                    ],
                ],
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            'client_reference_id' => $data->id,
            'metadata' => ['payment_id' => $data->id],
            'success_url' => url('/').'/payment/stripe/success?payment_session_id={CHECKOUT_SESSION_ID}&payment_id='.$data->id,
            'cancel_url' => $this->cancelUrl(paymentRequestId: (string) $data->id),
        ]);

        if (! $this->paymentRequestService->recordGatewayReference(id: $data->id, reference: (string) $checkout_session->id)) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'reference_not_recorded', 'payment_request_id' => $data->id]);

            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        return response()->json(['id' => $checkout_session->id]);
    }

    public function success(Request $request)
    {
        if (! $this->isGatewayUsable()) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'gateway_unavailable', 'payment_request_id' => null]);

            return $this->payment_response(null, 'fail');
        }

        Stripe::setApiKey($this->config_values->api_key);
        $paymentRequest = $this->paymentRequestService->findByGatewayReference(
            paymentMethod: self::GATEWAY_KEY,
            reference: (string) $request->get('payment_session_id'),
        );

        if ($paymentRequest === null) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'unknown_session', 'payment_request_id' => null]);

            return $this->payment_response(null, 'fail');
        }

        if ($paymentRequest->is_paid) {
            return $this->payment_response($paymentRequest, 'success');
        }

        $session = $this->retrieveCheckoutSession(sessionId: (string) $paymentRequest->gateway_reference);

        if ($session === null) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'session_unavailable', 'payment_request_id' => $paymentRequest->id]);

            return $this->payment_response($paymentRequest, 'fail');
        }

        $failureReason = $this->getSessionFailureReason(session: $session, paymentRequest: $paymentRequest);

        if ($failureReason === null) {
            $this->claimPaymentAndRunSuccessHook(paymentRequestId: (string) $paymentRequest->id, attributes: [
                'payment_method' => self::GATEWAY_KEY,
                'transaction_id' => $session->payment_intent,
            ]);

            $data = $this->paymentRequestService->find(id: $paymentRequest->id);

            return $this->payment_response($data, 'success');
        }

        Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => $failureReason, 'payment_request_id' => $paymentRequest->id]);
        $current = $this->paymentRequestService->find(id: $paymentRequest->id);

        if ($current === null || $current->is_paid) {
            return $this->payment_response($current, $current === null ? 'fail' : 'success');
        }

        if (function_exists($current->failure_hook)) {
            call_user_func($current->failure_hook, $current);
        }

        return $this->payment_response($current, 'fail');
    }

    public function cancel(CancelRequest $request): JsonResponse|RedirectResponse
    {
        $paymentRequest = $this->paymentRequestService->find(id: $request->validated('payment_id'));

        if ($paymentRequest === null || $paymentRequest->payment_method !== self::GATEWAY_KEY) {
            return $this->payment_response($paymentRequest, 'fail');
        }

        if ($paymentRequest->is_paid) {
            return $this->payment_response($paymentRequest, 'success');
        }

        $sessionId = (string) $paymentRequest->gateway_reference;

        if ($sessionId === '' || ! $this->isGatewayUsable()) {
            return $this->payment_response($paymentRequest, 'fail');
        }

        Stripe::setApiKey($this->config_values->api_key);
        $session = $this->retrieveCheckoutSession(sessionId: $sessionId);
        $session = $session === null ? null : $this->expireOpenCheckoutSession(session: $session);

        if ($session !== null && $this->getSessionFailureReason(session: $session, paymentRequest: $paymentRequest) === null) {
            $this->claimPaymentAndRunSuccessHook(paymentRequestId: (string) $paymentRequest->id, attributes: [
                'payment_method' => self::GATEWAY_KEY,
                'transaction_id' => $session->payment_intent,
            ]);

            return $this->payment_response($this->paymentRequestService->find(id: $paymentRequest->id), 'success');
        }

        if ($session !== null && $session->status === self::SESSION_STATUS_EXPIRED
            && $this->paymentRequestService->clearUnpaidGatewayReference(id: (string) $paymentRequest->id, reference: $sessionId)
            && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        if ($session === null || $session->status !== self::SESSION_STATUS_EXPIRED) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'cancel_session_not_expired', 'payment_request_id' => $paymentRequest->id]);
        }

        return $this->payment_response($this->paymentRequestService->find(id: $paymentRequest->id), 'fail');
    }

    private function isGatewayUsable(): bool
    {
        return $this->isGatewayActive && filled($this->config_values->api_key ?? null);
    }

    private function gatewayUnavailableResponse(): JsonResponse
    {
        Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'gateway_unavailable', 'payment_request_id' => null]);

        return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
    }

    private function cancelUrl(string $paymentRequestId): string
    {
        return URL::signedRoute('stripe.cancel', ['payment_id' => $paymentRequestId]);
    }

    private function isCancelPathOf(Session $session): bool
    {
        parse_str((string) parse_url((string) $session->cancel_url, PHP_URL_QUERY), $query);

        return parse_url((string) $session->cancel_url, PHP_URL_PATH) === parse_url(route('stripe.cancel'), PHP_URL_PATH)
            && isset($query['signature']);
    }

    private function expireOpenCheckoutSession(Session $session): ?Session
    {
        if ($session->status !== self::SESSION_STATUS_OPEN) {
            return $session;
        }

        try {
            return $session->expire();
        } catch (ApiErrorException $exception) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'session_expire_failed', 'error' => $exception::class]);

            return $this->retrieveCheckoutSession(sessionId: (string) $session->id);
        }
    }

    private function reuseOpenCheckoutSession(PaymentRequest $data, string $sessionId): JsonResponse|RedirectResponse|null
    {
        $session = $this->retrieveCheckoutSession(sessionId: $sessionId);

        if ($session !== null && $session->status === self::SESSION_STATUS_OPEN && $this->isCancelPathOf(session: $session)) {
            return response()->json(['id' => $session->id]);
        }

        $session = $session === null ? null : $this->expireOpenCheckoutSession(session: $session);

        if ($session?->status === self::SESSION_STATUS_EXPIRED && $this->paymentRequestService->clearUnpaidGatewayReference(id: (string) $data->id, reference: $sessionId)) {
            return null;
        }

        if ($session !== null && $this->getSessionFailureReason(session: $session, paymentRequest: $data) === null) {
            $this->claimPaymentAndRunSuccessHook(paymentRequestId: (string) $data->id, attributes: [
                'payment_method' => self::GATEWAY_KEY,
                'transaction_id' => $session->payment_intent,
            ]);

            return $this->payment_response($this->paymentRequestService->find(id: $data->id), 'success');
        }

        Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'stored_session_not_open', 'payment_request_id' => $data->id]);

        return $this->payment_response($data, 'fail');
    }

    private function retrieveCheckoutSession(string $sessionId): ?Session
    {
        try {
            return Session::retrieve($sessionId);
        } catch (ApiErrorException $exception) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'session_retrieve_failed', 'error' => $exception::class]);

            return null;
        }
    }

    private function getSessionFailureReason(Session $session, PaymentRequest $paymentRequest): ?string
    {
        $storedCurrency = strtoupper((string) $paymentRequest->currency_code);

        try {
            $expectedMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(
                amount: $paymentRequest->payment_amount,
                currency: $storedCurrency,
                exponent: $this->getStripeMinorUnitExponent(currency: $storedCurrency),
            );
        } catch (InvalidArgumentException) {
            return 'amount_invalid';
        }

        return match (true) {
            $session->payment_status !== 'paid' || $session->status !== 'complete' => 'not_paid',
            (string) $session->client_reference_id !== (string) $paymentRequest->id => 'reference_mismatch',
            strtoupper((string) $session->currency) !== $storedCurrency => 'currency_mismatch',
            (int) $session->amount_total !== $expectedMinorUnits => 'amount_mismatch',
            default => null,
        };
    }

    private function getStripeMinorUnitExponent(string $currency): ?int
    {
        return in_array(strtoupper($currency), self::TWO_DECIMAL_CURRENCIES_AT_STRIPE, true) ? 2 : null;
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
