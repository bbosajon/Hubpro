<?php

namespace App\Services\PaymentGateway;

use App\Models\PaymentRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\PaymentRequestGuardService;
use App\Services\New\PaymentRequestService;
use App\Services\New\SettingService;
use App\Traits\Processor;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AddonGatewayRequestGuard
{
    use Processor;

    private const PAYMENT_CONFIG_SETTINGS_TYPE = 'payment_config';

    private const PAYSTACK_CANCEL_ROUTE = 'paystack.cancel';

    private const SESSION_PAYMENT_REQUEST_KEY = 'payment_id';

    private const MODE_LIVE = 'live';

    private const MODE_TEST = 'test';

    private const FLAG_SUCCESS = 'success';

    private const FLAG_FAIL = 'fail';

    public function __construct(
        private readonly PaymentRequestGuardService $guardService,
        private readonly GatewayProviderClient $lookupService,
        private readonly SettingService $settingService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    public function handle(Request $request, Route $route, Closure $next): Response
    {
        $controllerClass = $this->guardService->normalizeControllerClass(controllerClass: $route->getControllerClass());
        $controllerMethod = $route->getActionMethod();
        $guardedRoute = $this->guardService->getGuardedRoute(routeName: $route->getName(), controllerClass: $controllerClass, controllerMethod: $controllerMethod);
        $isAddonRoute = $this->guardService->isAddonController(controllerClass: $controllerClass);

        if ($guardedRoute === null && ! $isAddonRoute) {
            return $next($request);
        }

        $gatewayKey = $guardedRoute['gateway'] ?? $this->guardService->getAddonGatewayKey(controllerClass: $controllerClass);
        $routeContext = $guardedRoute ?? ['gateway' => $gatewayKey ?? (string) $controllerClass, 'name' => $route->getName()];
        if ($gatewayKey !== null && ! $this->settingService->isPaymentGatewayActive(keyName: $gatewayKey)) {
            return $this->refuseRedirect(guardedRoute: $routeContext, paymentRequest: null, reason: PaymentRequestGuardService::REASON_GATEWAY_INACTIVE);
        }

        $requestedIds = $this->getRequestedPaymentRequestIds(request: $request, route: $route);
        if ($this->guardService->hasTooManyPaymentRequestCandidates(values: $requestedIds)) {
            return $this->refuseRedirect(guardedRoute: $routeContext, paymentRequest: null, reason: PaymentRequestGuardService::REASON_TOO_MANY_CANDIDATES);
        }

        $requestedSnapshot = $this->guardService->getCreationSnapshot(paymentRequestIds: $requestedIds);
        $lookupAction = $this->guardService->getLookupAction(controllerClass: $controllerClass, controllerMethod: $controllerMethod);
        if ($lookupAction !== null) {
            $lookupValue = $this->getLookupValue(request: $request, route: $route, source: $lookupAction['source'], field: $lookupAction['field']);
            $lookup = $this->guardService->resolveLookupAction(
                lookup: $lookupAction,
                value: $lookupValue,
                gatewayKey: $gatewayKey,
                rewrittenTransactionId: isset($lookupAction['rewrite']) ? $this->getLookupValue(request: $request, route: $route, source: $lookupAction['rewrite']['source'], field: $lookupAction['rewrite']['field']) : null,
            );

            if ($lookup['reason'] !== null) {
                $this->reportRefusedPaidNotification(request: $request, route: $route, lookupAction: $lookupAction, gatewayKey: (string) $gatewayKey, reference: $lookupValue, reason: $lookup['reason']);

                return $this->refuseRedirect(guardedRoute: $routeContext, paymentRequest: null, reason: $lookup['reason']);
            }

            $requestedSnapshot += $lookup['snapshot'];
        }

        $sessionSnapshot = $this->guardService->getCreationSnapshot(paymentRequestIds: [$this->getSessionPaymentRequestId(request: $request)]);
        $request->attributes->set(PaymentRequestGuardService::CREATION_SNAPSHOT_ATTRIBUTE, $requestedSnapshot + $sessionSnapshot);

        $gatewayMismatchReason = $this->guardService->getGatewayMismatchReason(controllerClass: $controllerClass, creationSnapshot: $requestedSnapshot);
        if ($gatewayMismatchReason !== null) {
            return $this->refuseRedirect(guardedRoute: $routeContext, paymentRequest: null, reason: $gatewayMismatchReason);
        }

        if ($guardedRoute === null) {
            return $next($request);
        }

        return match ($guardedRoute['gateway'].'.'.$guardedRoute['stage']) {
            PaymentRequestGuardService::GATEWAY_RAZOR_PAY.'.'.PaymentRequestGuardService::STAGE_ORDER => $this->serveRazorPayOrder(request: $request, guardedRoute: $guardedRoute),
            PaymentRequestGuardService::GATEWAY_RAZOR_PAY.'.'.PaymentRequestGuardService::STAGE_SETTLE => $this->settleRazorPay(request: $request, guardedRoute: $guardedRoute),
            PaymentRequestGuardService::GATEWAY_MERCADOPAGO.'.'.PaymentRequestGuardService::STAGE_CHARGE => $this->guardMercadoPagoCharge(request: $request, next: $next, guardedRoute: $guardedRoute),
            PaymentRequestGuardService::GATEWAY_MERCADOPAGO.'.'.PaymentRequestGuardService::STAGE_SETTLE => $this->guardMercadoPagoSettlement(request: $request, next: $next, guardedRoute: $guardedRoute),
            PaymentRequestGuardService::GATEWAY_PAYSTACK.'.'.PaymentRequestGuardService::STAGE_CHARGE => $this->guardPaystackCharge(request: $request, next: $next, guardedRoute: $guardedRoute),
            PaymentRequestGuardService::GATEWAY_PAYSTACK.'.'.PaymentRequestGuardService::STAGE_SETTLE => $this->settlePaystack(request: $request, guardedRoute: $guardedRoute),
            PaymentRequestGuardService::GATEWAY_RAZOR_PAY.'.'.PaymentRequestGuardService::STAGE_FAIL,
            PaymentRequestGuardService::GATEWAY_MERCADOPAGO.'.'.PaymentRequestGuardService::STAGE_FAIL,
            PaymentRequestGuardService::GATEWAY_PAYSTACK.'.'.PaymentRequestGuardService::STAGE_FAIL => $this->guardFailure(request: $request, next: $next, guardedRoute: $guardedRoute),
            default => $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: null, reason: PaymentRequestGuardService::REASON_PROVIDER_UNAVAILABLE),
        };
    }

    private function serveRazorPayOrder(Request $request, array $guardedRoute): JsonResponse
    {
        $paymentRequest = $this->findPaymentRequest(request: $request, guardedRoute: $guardedRoute);
        $reason = $this->guardService->getRazorPayOrderRefusalReason(
            paymentRequest: $paymentRequest,
            amount: $request->input($guardedRoute['amount_field']),
            currency: $request->input($guardedRoute['currency_field']),
        );

        if ($reason !== null) {
            return $this->refuseOrder(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: $reason);
        }

        $amount = $this->guardService->getAmountInMinorUnits(paymentRequest: $paymentRequest);
        $currency = strtoupper((string) $paymentRequest->currency_code);

        if (! blank($paymentRequest->gateway_reference)) {
            return $this->razorPayOrderResponse(paymentRequestId: (string) $paymentRequest->id, orderId: (string) $paymentRequest->gateway_reference, amount: $amount, currency: $currency);
        }

        $credentials = $this->getGatewayCredentials(gateway: PaymentRequestGuardService::GATEWAY_RAZOR_PAY);
        $orderId = $this->lookupService->createRazorPayOrder(
            apiKey: (string) ($credentials['api_key'] ?? ''),
            apiSecret: (string) ($credentials['api_secret'] ?? ''),
            amountMinorUnits: $amount,
            currency: $currency,
        );

        if ($orderId === null) {
            return $this->refuseOrder(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: PaymentRequestGuardService::REASON_PROVIDER_UNAVAILABLE);
        }

        if (! $this->guardService->recordGatewayReference(id: (string) $paymentRequest->id, reference: $orderId)) {
            $recordedRequest = $this->guardService->find(id: (string) $paymentRequest->id);

            return $recordedRequest !== null && (int) $recordedRequest->is_paid === 0 && ! blank($recordedRequest->gateway_reference)
                ? $this->razorPayOrderResponse(paymentRequestId: (string) $recordedRequest->id, orderId: (string) $recordedRequest->gateway_reference, amount: $amount, currency: $currency)
                : $this->refuseOrder(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: PaymentRequestGuardService::REASON_REFERENCE_IN_USE);
        }

        return $this->razorPayOrderResponse(paymentRequestId: (string) $paymentRequest->id, orderId: $orderId, amount: $amount, currency: $currency);
    }

    private function settleRazorPay(Request $request, array $guardedRoute): Response
    {
        $gatewayPaymentId = $this->getStringInput(request: $request, field: $guardedRoute['gateway_payment_field']);
        $requestedOrderId = $this->getStringInput(request: $request, field: $guardedRoute['gateway_order_field']);
        $paymentRequest = $this->findPaymentRequest(request: $request, guardedRoute: $guardedRoute)
            ?? ($requestedOrderId === '' ? null : $this->guardService->findByGatewayReference(paymentMethod: PaymentRequestGuardService::GATEWAY_RAZOR_PAY, reference: $requestedOrderId));
        $credentials = $this->getGatewayCredentials(gateway: PaymentRequestGuardService::GATEWAY_RAZOR_PAY);
        $apiKey = (string) ($credentials['api_key'] ?? '');
        $apiSecret = (string) ($credentials['api_secret'] ?? '');

        if ($this->isSecondPaymentOnPaidRequest(paymentRequest: $paymentRequest, transactionId: $gatewayPaymentId)) {
            $this->reportSecondRazorPayPayment(paymentRequest: $paymentRequest, gatewayPaymentId: $gatewayPaymentId, gatewayPayment: $this->lookupService->getRazorPayPayment(apiKey: $apiKey, apiSecret: $apiSecret, paymentId: $gatewayPaymentId));
        }

        return $this->underSettlementLock(
            guardedRoute: $guardedRoute,
            paymentRequest: $paymentRequest,
            transactionId: $gatewayPaymentId,
            settlement: function (PaymentRequest $lockedRequest) use ($request, $guardedRoute, $gatewayPaymentId, $requestedOrderId, $apiKey, $apiSecret): Response {
                $gatewayPayment = $gatewayPaymentId === '' ? null : $this->lookupService->getRazorPayPayment(apiKey: $apiKey, apiSecret: $apiSecret, paymentId: $gatewayPaymentId);
                $outcome = $this->guardService->getRazorPaySettlementOutcome(paymentRequest: $lockedRequest, gatewayPaymentId: $gatewayPaymentId, requestedOrderId: $requestedOrderId, gatewayPayment: $gatewayPayment, unboundCutoff: $this->getUnboundCutoff());

                if ($outcome['outcome'] === PaymentRequestGuardService::OUTCOME_CAPTURE) {
                    $capturedStatus = $this->lookupService->captureRazorPayPayment(
                        apiKey: $apiKey,
                        apiSecret: $apiSecret,
                        paymentId: $gatewayPaymentId,
                        amountMinorUnits: $this->guardService->getAmountInMinorUnits(paymentRequest: $lockedRequest),
                        currency: strtoupper((string) $lockedRequest->currency_code),
                    );
                    $outcome = $capturedStatus === PaymentRequestGuardService::RAZOR_PAY_CAPTURED_STATUS
                        ? ['outcome' => PaymentRequestGuardService::OUTCOME_SETTLE, 'reason' => null]
                        : $this->guardService->getRazorPayCaptureOutcome(
                            paymentRequest: $lockedRequest,
                            gatewayPaymentId: $gatewayPaymentId,
                            refetchedPayment: $this->lookupService->getRazorPayPayment(apiKey: $apiKey, apiSecret: $apiSecret, paymentId: $gatewayPaymentId),
                        );
                }

                return $this->applyCoreSettlementOutcome(request: $request, guardedRoute: $guardedRoute, paymentRequest: $lockedRequest, transactionId: $gatewayPaymentId, outcome: $outcome);
            },
        );
    }

    private function guardMercadoPagoCharge(Request $request, Closure $next, array $guardedRoute): Response
    {
        $paymentRequest = $this->findPaymentRequest(request: $request, guardedRoute: $guardedRoute);
        $unpaidRefusalReason = $this->guardService->getUnpaidRefusalReason(paymentRequest: $paymentRequest);
        if ($unpaidRefusalReason !== null) {
            return $this->refuseMercadoPagoCharge(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: $unpaidRefusalReason);
        }

        $credentials = $this->getGatewayCredentials(gateway: PaymentRequestGuardService::GATEWAY_MERCADOPAGO);
        $accessToken = (string) ($credentials['access_token'] ?? '');

        $response = $this->guardService->runWithSettlementLock(
            paymentRequestId: (string) $paymentRequest->id,
            callback: function () use ($request, $next, $guardedRoute, $paymentRequest, $accessToken): Response {
                $lockedRequest = $this->guardService->find(id: (string) $paymentRequest->id);
                $reason = $this->guardService->getMercadoPagoChargeRefusalReason(
                    paymentRequest: $lockedRequest,
                    amount: $request->input($guardedRoute['amount_field']),
                    accountCurrency: $lockedRequest === null ? null : $this->lookupService->getMercadoPagoAccountCurrency(accessToken: $accessToken),
                );

                if ($reason !== null) {
                    return $this->refuseMercadoPagoCharge(guardedRoute: $guardedRoute, paymentRequest: $lockedRequest, reason: $reason);
                }

                $request->merge([$guardedRoute['amount_field'] => $this->guardService->getStoredAmountString(paymentRequest: $lockedRequest)]);

                return $next($request);
            },
        );

        return $response instanceof Response
            ? $response
            : $this->refuseMercadoPagoCharge(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: PaymentRequestGuardService::REASON_SETTLEMENT_IN_PROGRESS);
    }

    private function guardMercadoPagoSettlement(Request $request, Closure $next, array $guardedRoute): Response
    {
        $paymentRequest = $this->findPaymentRequest(request: $request, guardedRoute: $guardedRoute);
        $credentials = $this->getGatewayCredentials(gateway: PaymentRequestGuardService::GATEWAY_MERCADOPAGO);
        $accessToken = (string) ($credentials['access_token'] ?? '');

        return $this->underSettlementLock(
            guardedRoute: $guardedRoute,
            paymentRequest: $paymentRequest,
            transactionId: (string) ($paymentRequest?->transaction_id ?? ''),
            settlement: function (PaymentRequest $lockedRequest) use ($request, $next, $guardedRoute, $accessToken): Response {
                $transactionId = (string) ($lockedRequest->transaction_id ?? '');
                $gatewayPayment = $transactionId === '' ? null : $this->lookupService->getMercadoPagoPayment(accessToken: $accessToken, paymentId: $transactionId);
                $outcome = $this->guardService->getMercadoPagoSettlementOutcome(paymentRequest: $lockedRequest, gatewayPayment: $gatewayPayment);

                if ($outcome['outcome'] !== PaymentRequestGuardService::OUTCOME_SETTLE) {
                    return $this->applyRefusalOutcome(guardedRoute: $guardedRoute, paymentRequest: $lockedRequest, transactionId: $transactionId, outcome: $outcome);
                }

                $request->attributes->set(
                    PaymentRequestGuardService::VERIFIED_SETTLEMENT_ATTRIBUTE,
                    $this->guardService->getVerifiedSettlement(paymentRequestId: (string) $lockedRequest->id, transactionId: $transactionId),
                );

                return $next($request);
            },
        );
    }

    private function guardPaystackCharge(Request $request, Closure $next, array $guardedRoute): Response
    {
        $paymentRequest = $this->findPaymentRequest(request: $request, guardedRoute: $guardedRoute);
        $reference = Str::random(PaymentRequestGuardService::PAYSTACK_REFERENCE_LENGTH);
        $reason = $this->guardService->getPaystackChargeRefusalReason(
            paymentRequest: $paymentRequest,
            amount: $request->input($guardedRoute['amount_field']),
            quantity: $request->input($guardedRoute['quantity_field']),
            currency: $request->input($guardedRoute['currency_field']),
            attribute: $request->input($guardedRoute['attribute_field']),
        );

        if ($reason === null && ! $this->guardService->replaceGatewayReference(id: (string) $paymentRequest->id, reference: $reference)) {
            $reason = PaymentRequestGuardService::REASON_REFERENCE_IN_USE;
        }

        if ($reason !== null) {
            return $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: $reason);
        }

        $this->replaceInput(request: $request, values: [
            $guardedRoute['amount_field'] => (string) $this->guardService->getAmountInMinorUnits(paymentRequest: $paymentRequest, exponent: PaymentRequestGuardService::PAYSTACK_AMOUNT_EXPONENT),
            $guardedRoute['quantity_field'] => '1',
            $guardedRoute['currency_field'] => strtoupper((string) $paymentRequest->currency_code),
            $guardedRoute['attribute_field'] => (string) $paymentRequest->attribute_id,
            $guardedRoute['reference_field'] => $reference,
            $guardedRoute['metadata_field'] => json_encode(array_filter([
                PaymentRequestGuardService::PAYSTACK_ATTRIBUTE_METADATA_KEY => (string) $paymentRequest->attribute_id,
                PaymentRequestGuardService::PAYSTACK_PAYMENT_REQUEST_METADATA_KEY => (string) $paymentRequest->id,
                PaymentRequestGuardService::PAYSTACK_CANCEL_ACTION_METADATA_KEY => app('router')->has(self::PAYSTACK_CANCEL_ROUTE)
                    ? route(self::PAYSTACK_CANCEL_ROUTE, ['payments_id' => $paymentRequest->id, 'reference' => $reference])
                    : null,
            ])),
        ], removedFields: $guardedRoute['removed_fields'] ?? []);

        return $next($request);
    }

    private function settlePaystack(Request $request, array $guardedRoute): Response
    {
        $reference = $this->getStringQuery(request: $request, field: $guardedRoute['reference_field']);
        if (! $this->guardService->isPaystackReferenceAcceptable(reference: $reference) || $request->input($guardedRoute['reference_field']) !== $reference) {
            return $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: null, reason: PaymentRequestGuardService::REASON_REFERENCE_MISMATCH);
        }

        $paymentRequest = $this->guardService->findByGatewayReference(paymentMethod: PaymentRequestGuardService::GATEWAY_PAYSTACK, reference: $reference);
        if ($this->guardService->isAlreadySettledWith(paymentRequest: $paymentRequest, transactionId: $reference)) {
            return $this->payment_response(payment_info: $paymentRequest, payment_flag: self::FLAG_SUCCESS);
        }

        $transaction = $this->lookupService->getPaystackTransaction(secretKey: $this->getPaystackSecretKey(), reference: $reference);
        $isRebound = $paymentRequest === null;
        if ($isRebound) {
            $paymentRequest = $this->guardService->findPaystackRebindCandidate(transaction: $transaction, unboundCutoff: $this->getUnboundCutoff());
        }

        if (($paymentRequest === null || (int) $paymentRequest->is_paid === 1) && ($transaction['data']['status'] ?? null) === PaymentRequestGuardService::PAYSTACK_SUCCESS_STATUS && ! $this->guardService->isAlreadySettledWith(paymentRequest: $paymentRequest, transactionId: $reference)) {
            $this->guardService->reportUnattributedPayment(gateway: PaymentRequestGuardService::GATEWAY_PAYSTACK, reference: $reference, paymentRequestId: $paymentRequest?->id, reason: $paymentRequest === null ? PaymentRequestGuardService::REASON_NOT_FOUND : PaymentRequestGuardService::REASON_ALREADY_PAID);
        }

        return $this->underSettlementLock(
            guardedRoute: $guardedRoute,
            paymentRequest: $paymentRequest,
            transactionId: $reference,
            settlement: function (PaymentRequest $lockedRequest) use ($request, $guardedRoute, $reference, $transaction, $isRebound): Response {
                $outcome = $this->guardService->getPaystackSettlementOutcome(paymentRequest: $lockedRequest, reference: $reference, transaction: $transaction, isRebound: $isRebound);
                $isRebindRefused = $isRebound
                    && $outcome['outcome'] === PaymentRequestGuardService::OUTCOME_SETTLE
                    && ! $this->guardService->replaceGatewayReference(id: (string) $lockedRequest->id, reference: $reference);

                return $isRebindRefused
                    ? $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $lockedRequest, reason: PaymentRequestGuardService::REASON_REFERENCE_IN_USE)
                    : $this->applyCoreSettlementOutcome(request: $request, guardedRoute: $guardedRoute, paymentRequest: $lockedRequest, transactionId: $reference, outcome: $outcome);
            },
        );
    }

    private function guardFailure(Request $request, Closure $next, array $guardedRoute): Response
    {
        $paymentRequest = $this->findPaymentRequest(request: $request, guardedRoute: $guardedRoute);
        $reference = isset($guardedRoute['reference_field']) ? $this->getStringQuery(request: $request, field: $guardedRoute['reference_field']) : null;

        return $this->guardService->isFailureRouteOwner(paymentRequest: $paymentRequest, paymentMethod: $guardedRoute['gateway'], reference: $reference)
            ? $next($request)
            : $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: PaymentRequestGuardService::REASON_REFERENCE_MISMATCH);
    }

    private function underSettlementLock(array $guardedRoute, ?PaymentRequest $paymentRequest, string $transactionId, Closure $settlement): Response
    {
        if ($this->guardService->isAlreadySettledWith(paymentRequest: $paymentRequest, transactionId: $transactionId)) {
            return $this->payment_response(payment_info: $paymentRequest, payment_flag: self::FLAG_SUCCESS);
        }

        $reason = $this->guardService->getUnpaidRefusalReason(paymentRequest: $paymentRequest);
        if ($reason !== null) {
            return $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: $reason);
        }

        $response = $this->guardService->runWithSettlementLock(
            paymentRequestId: (string) $paymentRequest->id,
            callback: function () use ($guardedRoute, $paymentRequest, $transactionId, $settlement): Response {
                $lockedRequest = $this->guardService->find(id: (string) $paymentRequest->id);
                if ($this->guardService->isAlreadySettledWith(paymentRequest: $lockedRequest, transactionId: $transactionId)) {
                    return $this->payment_response(payment_info: $lockedRequest, payment_flag: self::FLAG_SUCCESS);
                }

                $reason = $this->guardService->getUnpaidRefusalReason(paymentRequest: $lockedRequest);

                return $reason === null
                    ? $settlement($lockedRequest)
                    : $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $lockedRequest ?? $paymentRequest, reason: $reason);
            },
        );

        return $response instanceof Response
            ? $response
            : $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: PaymentRequestGuardService::REASON_SETTLEMENT_IN_PROGRESS);
    }

    private function applyCoreSettlementOutcome(Request $request, array $guardedRoute, PaymentRequest $paymentRequest, string $transactionId, array $outcome): Response
    {
        if ($outcome['outcome'] !== PaymentRequestGuardService::OUTCOME_SETTLE) {
            return $this->applyRefusalOutcome(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, transactionId: $transactionId, outcome: $outcome);
        }

        $settlement = $this->guardService->settleVerifiedPaymentRequest(
            paymentRequestId: (string) $paymentRequest->id,
            paymentMethod: $guardedRoute['gateway'],
            transactionId: $transactionId,
            beforeHook: fn (PaymentRequest $claimedRequest) => $request->attributes->set(
                PaymentRequestGuardService::VERIFIED_SETTLEMENT_ATTRIBUTE,
                $this->guardService->getVerifiedSettlement(paymentRequestId: (string) $claimedRequest->id, transactionId: $transactionId),
            ),
        );

        return in_array($settlement['reason'], [null, PaymentRequestService::UNAPPLIED_HOOK_UNAVAILABLE], true)
            ? $this->payment_response(payment_info: $settlement['paymentRequest'], payment_flag: self::FLAG_SUCCESS)
            : $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $this->guardService->find(id: (string) $paymentRequest->id) ?? $paymentRequest, reason: $settlement['reason'], isOwnershipProven: true);
    }

    private function applyRefusalOutcome(array $guardedRoute, PaymentRequest $paymentRequest, string $transactionId, array $outcome): Response
    {
        $refusedRequest = $this->guardService->applyRefusedOutcome(paymentRequest: $paymentRequest, paymentMethod: $guardedRoute['gateway'], transactionId: $transactionId, outcome: $outcome);

        $isOwnershipProven = in_array($outcome['outcome'], [PaymentRequestGuardService::OUTCOME_UNAPPLIED, PaymentRequestGuardService::OUTCOME_FAILED], true);

        return $this->refuseRedirect(guardedRoute: $guardedRoute, paymentRequest: $refusedRequest ?? $paymentRequest, reason: (string) $outcome['reason'], isOwnershipProven: $isOwnershipProven);
    }

    private function getRequestedPaymentRequestIds(Request $request, Route $route): array
    {
        $values = [...Arr::flatten($request->all()), ...array_values($route->parameters())];

        foreach ((array) config('payment-gateway-guard.base64_payment_request_fields', []) as $field) {
            $values[] = (string) base64_decode($this->getStringInput(request: $request, field: $field), true);
        }

        return array_values(array_filter(array_map(fn (mixed $value): string => is_string($value) ? trim($value) : '', $values), fn (string $value): bool => $value !== ''));
    }

    private function isSecondPaymentOnPaidRequest(?PaymentRequest $paymentRequest, string $transactionId): bool
    {
        return $paymentRequest !== null && $transactionId !== '' && (int) $paymentRequest->is_paid === 1 && (string) $paymentRequest->transaction_id !== $transactionId;
    }

    private function reportSecondRazorPayPayment(PaymentRequest $paymentRequest, string $gatewayPaymentId, ?array $gatewayPayment): void
    {
        $isHeldOnThisOrder = $gatewayPayment !== null
            && $gatewayPayment['id'] === $gatewayPaymentId
            && ! blank($paymentRequest->gateway_reference)
            && $gatewayPayment['order_id'] === (string) $paymentRequest->gateway_reference
            && in_array($gatewayPayment['status'], [PaymentRequestGuardService::RAZOR_PAY_CAPTURED_STATUS, PaymentRequestGuardService::RAZOR_PAY_AUTHORIZED_STATUS], true);

        if ($isHeldOnThisOrder) {
            $this->guardService->reportUnattributedPayment(gateway: PaymentRequestGuardService::GATEWAY_RAZOR_PAY, reference: $gatewayPaymentId, paymentRequestId: (string) $paymentRequest->id, reason: PaymentRequestGuardService::REASON_ALREADY_PAID);
        }
    }

    private function getLookupValue(Request $request, Route $route, string $source, string $field): string
    {
        $value = match ($source) {
            PaymentRequestGuardService::LOOKUP_SOURCE_JSON => (json_decode($request->getContent(), true) ?: [])[$field] ?? null,
            PaymentRequestGuardService::LOOKUP_SOURCE_ROUTE => $route->parameter($field),
            default => $request->input($field),
        };

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    private function reportRefusedPaidNotification(Request $request, Route $route, array $lookupAction, string $gatewayKey, string $reference, string $reason): void
    {
        $status = isset($lookupAction['paid_status'])
            ? $this->getLookupValue(request: $request, route: $route, source: $lookupAction['source'], field: $lookupAction['paid_status']['field'])
            : null;

        if ($this->guardService->isPaidNotification(lookup: $lookupAction, status: $status)) {
            $this->guardService->reportUnattributedPayment(gateway: $gatewayKey, reference: $reference, paymentRequestId: null, reason: $reason);
        }
    }

    private function getUnboundCutoff(): Carbon
    {
        return $this->guardService->resolveUnboundCutoff(
            override: config('payment-gateway-guard.unbound_order_cutoff'),
            installedAt: $this->businessSettingService->getValueByType(type: PaymentRequestGuardService::INSTALLED_AT_SETTING),
        );
    }

    private function getSessionPaymentRequestId(Request $request): string
    {
        $value = $request->hasSession() ? $request->session()->get(self::SESSION_PAYMENT_REQUEST_KEY) : null;

        return is_string($value) ? $value : '';
    }

    private function findPaymentRequest(Request $request, array $guardedRoute): ?PaymentRequest
    {
        $field = $guardedRoute['payment_request_field'] ?? null;
        $paymentRequestId = $this->getStringInput(request: $request, field: $field);
        if (in_array($field, (array) config('payment-gateway-guard.base64_payment_request_fields', []), true)) {
            $paymentRequestId = (string) base64_decode($paymentRequestId, true);
        }

        return $this->guardService->isPaymentRequestId(value: $paymentRequestId) ? $this->guardService->find(id: $paymentRequestId) : null;
    }

    private function getStringInput(Request $request, ?string $field): string
    {
        $value = $field === null ? null : $request->input($field);

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    private function getStringQuery(Request $request, string $field): string
    {
        $value = $request->query($field);

        return is_string($value) ? trim($value) : '';
    }

    private function getGatewayCredentials(string $gateway): array
    {
        $setting = $this->settingService->findByKeyName(keyName: $gateway, settingsType: self::PAYMENT_CONFIG_SETTINGS_TYPE);
        $values = match ($setting?->mode) {
            self::MODE_LIVE => $setting->live_values,
            self::MODE_TEST => $setting->test_values,
            default => null,
        };

        return is_array($values) ? $values : [];
    }

    private function getPaystackSecretKey(): string
    {
        $storedSecretKey = (string) ($this->getGatewayCredentials(gateway: PaymentRequestGuardService::GATEWAY_PAYSTACK)['secret_key'] ?? '');
        $environmentSecretKey = app()->configurationIsCached() ? null : config('payment-gateway-guard.paystack_secret_key');

        return (string) ($environmentSecretKey ?? $storedSecretKey);
    }

    private function replaceInput(Request $request, array $values, array $removedFields): void
    {
        foreach ($removedFields as $field) {
            $request->query->remove($field);
            $request->request->remove($field);
            if ($request->isJson()) {
                $request->json()->remove($field);
            }
        }

        $request->merge($values);
    }

    private function razorPayOrderResponse(string $paymentRequestId, string $orderId, int $amount, string $currency): JsonResponse
    {
        return response()->json([
            'status' => true,
            'payment_request_id' => $paymentRequestId,
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => $currency,
        ]);
    }

    private function refuseOrder(array $guardedRoute, ?PaymentRequest $paymentRequest, string $reason): JsonResponse
    {
        $this->logRefusal(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: $reason);

        $message = $reason === PaymentRequestGuardService::REASON_AMOUNT_NOT_CHARGEABLE
            ? translate('Razorpay cannot charge this amount in this currency')
            : translate('Unable to create the payment order');

        return response()->json(['status' => false, 'message' => $message]);
    }

    private function refuseMercadoPagoCharge(array $guardedRoute, ?PaymentRequest $paymentRequest, string $reason): JsonResponse
    {
        $this->logRefusal(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: $reason);

        return response()->json(['status' => 'rejected', 'error' => translate('Payment could not be processed')]);
    }

    private function refuseRedirect(array $guardedRoute, ?PaymentRequest $paymentRequest, string $reason, bool $isOwnershipProven = false): Response
    {
        $this->logRefusal(guardedRoute: $guardedRoute, paymentRequest: $paymentRequest, reason: $reason);

        return $this->payment_response(payment_info: $isOwnershipProven ? $paymentRequest : null, payment_flag: self::FLAG_FAIL);
    }

    private function logRefusal(array $guardedRoute, ?PaymentRequest $paymentRequest, string $reason): void
    {
        Log::warning('payment_verification_failed', [
            'gateway' => $guardedRoute['gateway'],
            'route' => $guardedRoute['name'],
            'reason' => $reason,
            'payment_request_id' => $paymentRequest?->id,
        ]);
    }
}
