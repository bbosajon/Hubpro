<?php

namespace App\Services\New;

use App\Models\PaymentRequest;
use App\Services\Cache\AppCache;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class PaymentRequestGuardService extends PaymentRequestService
{
    public const STAGE_ORDER = 'order';

    public const STAGE_CHARGE = 'charge';

    public const STAGE_SETTLE = 'settle';

    public const STAGE_FAIL = 'fail';

    public const GATEWAY_RAZOR_PAY = 'razor_pay';

    public const GATEWAY_MERCADOPAGO = 'mercadopago';

    public const GATEWAY_PAYSTACK = 'paystack';

    public const GUARDED_GATEWAYS = [self::GATEWAY_RAZOR_PAY, self::GATEWAY_MERCADOPAGO, self::GATEWAY_PAYSTACK];

    public const VERIFIED_SETTLEMENT_ATTRIBUTE = 'payment_gateway_guard.verified_settlement';

    public const CREATION_SNAPSHOT_ATTRIBUTE = 'payment_gateway_guard.creation_snapshot';

    public const REASON_NOT_FOUND = 'payment-request-not-found';

    public const REASON_ALREADY_PAID = 'already-paid';

    public const REASON_ALREADY_CHARGED = 'already-charged';

    public const REASON_NOT_PAID = 'not-paid';

    public const REASON_AMOUNT_MISMATCH = self::UNAPPLIED_AMOUNT_MISMATCH;

    public const REASON_CURRENCY_MISMATCH = self::UNAPPLIED_CURRENCY_MISMATCH;

    public const REASON_REFERENCE_MISMATCH = self::UNAPPLIED_REFERENCE_MISMATCH;

    public const REASON_METHOD_MISMATCH = 'payment-method-mismatch';

    public const REASON_GATEWAY_MISMATCH = 'gateway-mismatch';

    public const REASON_REFERENCE_IN_USE = 'reference-in-use';

    public const REASON_NOT_CAPTURED = 'not-captured';

    public const REASON_AMOUNT_NOT_CHARGEABLE = 'amount-not-chargeable';

    public const REASON_PROVIDER_UNAVAILABLE = 'provider-unavailable';

    public const REASON_SETTLEMENT_IN_PROGRESS = 'settlement-in-progress';

    public const REASON_SETTLEMENT_FAILED = self::UNAPPLIED_SETTLEMENT_FAILED;

    public const REASON_GATEWAY_INACTIVE = 'gateway-inactive';

    public const REASON_AMBIGUOUS_LOOKUP = 'ambiguous-lookup';

    public const REASON_TOO_MANY_CANDIDATES = self::REASON_GATEWAY_MISMATCH;

    public const INSTALLED_AT_SETTING = 'payment_gateway_guard_installed_at';

    public const CUTOFF_FORMAT = 'Y-m-d H:i:s';

    public const TRANSACTION_REFERENCE_PATTERN = '/^[A-Za-z0-9_.:-]{1,100}$/';

    public const LOOKUP_SOURCE_JSON = 'json';

    public const LOOKUP_SOURCE_INPUT = 'input';

    public const LOOKUP_SOURCE_ROUTE = 'route';

    public const REASON_SETTLEMENT_UNVERIFIED = self::UNAPPLIED_SETTLEMENT_UNVERIFIED;

    public const OUTCOME_SETTLE = 'settle';

    public const OUTCOME_REFUSE = 'refuse';

    public const OUTCOME_UNAPPLIED = 'unapplied';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_CAPTURE = 'capture';

    public const OUTCOME_UNATTRIBUTED = 'unattributed';

    public const PAYSTACK_AMOUNT_EXPONENT = 2;

    public const RAZOR_PAY_CAPTURED_STATUS = 'captured';

    public const RAZOR_PAY_AUTHORIZED_STATUS = 'authorized';

    public const RAZOR_PAY_FAILED_STATUS = 'failed';

    public const RAZOR_PAY_THREE_DECIMAL_STEP = 10;

    public const MERCADOPAGO_APPROVED_STATUS = 'approved';

    public const PAYSTACK_SUCCESS_STATUS = 'success';

    public const PAYSTACK_FAILED_STATUSES = ['failed', 'abandoned', 'reversed'];

    public const PAYSTACK_ATTRIBUTE_METADATA_KEY = 'orderID';

    public const PAYSTACK_PAYMENT_REQUEST_METADATA_KEY = 'payment_request_id';

    public const PAYSTACK_CANCEL_ACTION_METADATA_KEY = 'cancel_action';

    public const PAYSTACK_REFERENCE_LENGTH = 40;

    public const PAYSTACK_REFERENCE_MAX_LENGTH = 100;

    public const SETTLEMENT_LOCK_PREFIX = 'payment-request-settlement:';

    public const SETTLEMENT_LOCK_SECONDS = 300;

    private const MINOR_UNITS_PATTERN = '/^\d{1,18}$/';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function getGuardedRoute(?string $routeName, ?string $controllerClass, ?string $controllerMethod): ?array
    {
        if ($this->isCoreGatewayController(controllerClass: $controllerClass)) {
            return null;
        }

        $routes = (array) config('payment-gateway-guard.routes', []);
        if ($routeName !== null && isset($routes[$routeName])) {
            return [...$routes[$routeName], 'name' => $routeName];
        }

        if ($controllerClass === null) {
            return null;
        }

        $gatewayControllers = (array) config('payment-gateway-guard.gateways', []);
        foreach ($routes as $name => $route) {
            if (($gatewayControllers[$route['gateway']] ?? null) === $controllerClass && $route['action'] === $controllerMethod) {
                return [...$route, 'name' => $name];
            }
        }

        return null;
    }

    public function normalizeControllerClass(?string $controllerClass): ?string
    {
        $controllerClass = ltrim((string) $controllerClass, '\\');

        return $controllerClass === '' ? null : $controllerClass;
    }

    public function isAddonController(?string $controllerClass): bool
    {
        if ($controllerClass === null) {
            return false;
        }

        foreach ((array) config('payment-gateway-guard.addon_controller_namespaces', []) as $namespace) {
            if (str_starts_with($controllerClass, (string) $namespace)) {
                return true;
            }
        }

        return false;
    }

    public function isPaymentRequestId(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, $value) === 1;
    }

    public function hasTooManyPaymentRequestCandidates(array $values): bool
    {
        $candidates = array_unique(array_filter($values, fn (mixed $value): bool => is_string($value) && $this->isPaymentRequestId(value: $value)));

        return count($candidates) > (int) config('payment-gateway-guard.max_payment_request_candidates', 20);
    }

    public function getLookupAction(?string $controllerClass, ?string $controllerMethod): ?array
    {
        $lookup = $controllerClass === null ? null : (config('payment-gateway-guard.lookup_actions', [])[$controllerClass.'@'.$controllerMethod] ?? null);

        return is_array($lookup) ? $lookup : null;
    }

    public function resolveLookupAction(array $lookup, string $value, ?string $gatewayKey, ?string $rewrittenTransactionId = null): array
    {
        $matches = $value === '' ? collect() : $this->query()
            ->where($lookup['column'], $value)
            ->limit(2)
            ->get(['id', 'is_paid', 'payment_method']);
        $match = $matches->first();

        $reason = match (true) {
            $match === null => self::REASON_NOT_FOUND,
            $matches->count() > 1 => self::REASON_AMBIGUOUS_LOOKUP,
            (int) $match->is_paid !== 0 => self::REASON_ALREADY_PAID,
            $gatewayKey === null || $this->normalizePaymentMethod(paymentMethod: (string) $match->payment_method) !== $gatewayKey => self::REASON_GATEWAY_MISMATCH,
            isset($lookup['rewrite']) => $this->getRewrittenTransactionRefusalReason(paymentRequestId: (string) $match->id, transactionId: (string) $rewrittenTransactionId),
            default => null,
        };

        return [
            'reason' => $reason,
            'snapshot' => $reason === null ? [(string) $match->id => ['payment_method' => (string) $match->payment_method, 'is_paid' => 0]] : [],
        ];
    }

    public function isPaidNotification(array $lookup, mixed $status): bool
    {
        return isset($lookup['paid_status']) && $status === $lookup['paid_status']['value'];
    }

    public function resolveUnboundCutoff(mixed $override, mixed $installedAt): Carbon
    {
        $installedAtTime = $this->parseCutoff(value: $installedAt) ?? Carbon::createFromTimestamp(0);

        if (blank($override)) {
            return $installedAtTime;
        }

        $overrideTime = $this->parseCutoff(value: $override);
        if ($overrideTime === null) {
            Log::warning('payment_gateway_guard_cutoff_invalid', ['value' => is_scalar($override) ? (string) $override : gettype($override)]);
        }

        return $overrideTime ?? $installedAtTime;
    }

    public function reportUnattributedPayment(string $gateway, string $reference, ?string $paymentRequestId, string $reason): void
    {
        Log::critical('Gateway payment received but not attributed to a payment request', [
            'gateway' => $gateway,
            'reference' => $reference,
            'payment_request_id' => $paymentRequestId,
            'reason' => $reason,
        ]);
    }

    public function getCreationSnapshot(array $paymentRequestIds): array
    {
        $ids = array_values(array_unique(array_filter($paymentRequestIds, fn (mixed $id): bool => is_string($id) && $this->isPaymentRequestId(value: $id))));
        $ids = array_slice($ids, 0, (int) config('payment-gateway-guard.max_payment_request_candidates', 20));

        return $this->getPaymentStatesByIds(ids: $ids);
    }

    public function isUnpaidAtRequestStart(?string $paymentRequestId, array $creationSnapshot): bool
    {
        return $paymentRequestId !== null && isset($creationSnapshot[$paymentRequestId]) && (int) $creationSnapshot[$paymentRequestId]['is_paid'] === 0;
    }

    public function getGatewayMismatchReason(?string $controllerClass, array $creationSnapshot): ?string
    {
        $controllerGateway = $this->getAddonGatewayKey(controllerClass: $controllerClass);
        if ($controllerGateway === null) {
            return null;
        }

        foreach ($creationSnapshot as $state) {
            if ($this->normalizePaymentMethod(paymentMethod: (string) $state['payment_method']) !== $controllerGateway) {
                return self::REASON_GATEWAY_MISMATCH;
            }
        }

        return null;
    }

    public function getSettlementHookRefusalReason(
        ?string $paymentRequestId,
        ?string $routeName,
        ?string $controllerClass,
        ?string $controllerMethod,
        mixed $verifiedSettlement,
        array $creationSnapshot = [],
    ): ?string {
        $guardedRoute = $this->getGuardedRoute(routeName: $routeName, controllerClass: $controllerClass, controllerMethod: $controllerMethod);
        if ($guardedRoute === null && ! $this->isAddonController(controllerClass: $controllerClass)) {
            return null;
        }

        $paymentRequest = $paymentRequestId === null ? null : $this->find(id: $paymentRequestId);
        if ($paymentRequest === null) {
            return self::REASON_NOT_FOUND;
        }

        $creationMethod = isset($creationSnapshot[$paymentRequest->id]) ? $this->normalizePaymentMethod(paymentMethod: (string) $creationSnapshot[$paymentRequest->id]['payment_method']) : null;
        $isVerified = $this->isVerifiedSettlement(paymentRequest: $paymentRequest, verifiedSettlement: $verifiedSettlement);
        $isGuardedSettlement = $guardedRoute !== null
            || in_array($controllerClass, (array) config('payment-gateway-guard.gateways', []), true)
            || in_array($creationMethod, self::GUARDED_GATEWAYS, true);

        return match (true) {
            $creationMethod !== null && $creationMethod !== $this->normalizePaymentMethod(paymentMethod: (string) $paymentRequest->payment_method) => self::REASON_SETTLEMENT_UNVERIFIED,
            (int) $paymentRequest->is_paid !== 1 => self::REASON_NOT_PAID,
            $isGuardedSettlement && ! $isVerified => self::REASON_SETTLEMENT_UNVERIFIED,
            $creationMethod === null && ! $isVerified => self::REASON_SETTLEMENT_UNVERIFIED,
            default => null,
        };
    }

    public function getUnpaidRefusalReason(?PaymentRequest $paymentRequest): ?string
    {
        return match (true) {
            $paymentRequest === null => self::REASON_NOT_FOUND,
            (int) $paymentRequest->is_paid !== 0 => self::REASON_ALREADY_PAID,
            default => null,
        };
    }

    public function isAlreadySettledWith(?PaymentRequest $paymentRequest, string $transactionId): bool
    {
        return $paymentRequest !== null
            && $transactionId !== ''
            && (int) $paymentRequest->is_paid === 1
            && (string) $paymentRequest->transaction_id === $transactionId
            && $paymentRequest->unapplied_reason === null;
    }

    public function getChargeRefusalReason(
        ?PaymentRequest $paymentRequest,
        mixed $amount,
        mixed $currency,
        string $paymentMethod,
        bool $isAmountInMinorUnits = false,
        ?int $exponent = null,
    ): ?string {
        $unpaidRefusalReason = $this->getUnpaidRefusalReason(paymentRequest: $paymentRequest);
        if ($unpaidRefusalReason !== null) {
            return $unpaidRefusalReason;
        }

        if ($paymentRequest->payment_method !== $paymentMethod) {
            return self::REASON_METHOD_MISMATCH;
        }

        if ($currency !== null && (! is_string($currency) || strtoupper(trim($currency)) !== strtoupper((string) $paymentRequest->currency_code))) {
            return self::REASON_CURRENCY_MISMATCH;
        }

        $requestedMinorUnits = $this->getRequestedMinorUnits(amount: $amount, isAmountInMinorUnits: $isAmountInMinorUnits, currency: (string) $paymentRequest->currency_code, exponent: $exponent);

        return $requestedMinorUnits === $this->getAmountInMinorUnits(paymentRequest: $paymentRequest, exponent: $exponent) ? null : self::REASON_AMOUNT_MISMATCH;
    }

    public function getRazorPayOrderRefusalReason(?PaymentRequest $paymentRequest, mixed $amount, mixed $currency): ?string
    {
        $chargeRefusalReason = $this->getChargeRefusalReason(paymentRequest: $paymentRequest, amount: $amount, currency: $currency ?? '', paymentMethod: self::GATEWAY_RAZOR_PAY);
        if ($chargeRefusalReason !== null) {
            return $chargeRefusalReason;
        }

        $isThreeDecimalCurrency = $this->getMinorUnitExponent(currency: (string) $paymentRequest->currency_code) === 3;

        return $isThreeDecimalCurrency && $this->getAmountInMinorUnits(paymentRequest: $paymentRequest) % self::RAZOR_PAY_THREE_DECIMAL_STEP !== 0
            ? self::REASON_AMOUNT_NOT_CHARGEABLE
            : null;
    }

    public function getMercadoPagoChargeRefusalReason(?PaymentRequest $paymentRequest, mixed $amount, ?string $accountCurrency): ?string
    {
        $chargeRefusalReason = $this->getChargeRefusalReason(paymentRequest: $paymentRequest, amount: $amount, currency: null, paymentMethod: self::GATEWAY_MERCADOPAGO);

        return match (true) {
            $chargeRefusalReason !== null => $chargeRefusalReason,
            ! blank($paymentRequest->transaction_id) => self::REASON_ALREADY_CHARGED,
            $accountCurrency === null => self::REASON_PROVIDER_UNAVAILABLE,
            strtoupper($accountCurrency) !== strtoupper((string) $paymentRequest->currency_code) => self::REASON_CURRENCY_MISMATCH,
            default => null,
        };
    }

    public function getPaystackChargeRefusalReason(
        ?PaymentRequest $paymentRequest,
        mixed $amount,
        mixed $quantity,
        mixed $currency,
        mixed $attribute,
    ): ?string {
        $amountUnits = $this->getRequestedMinorUnits(amount: $amount, isAmountInMinorUnits: false, currency: '', exponent: 0);
        $quantityCount = $quantity === null ? 1 : $this->getRequestedMinorUnits(amount: $quantity, isAmountInMinorUnits: false, currency: '', exponent: 0);
        $totalMinorUnits = $amountUnits === null || $quantityCount === null ? null : $amountUnits * $quantityCount;

        $chargeRefusalReason = $this->getChargeRefusalReason(
            paymentRequest: $paymentRequest,
            amount: $totalMinorUnits === null ? null : (string) $totalMinorUnits,
            currency: $currency ?? '',
            paymentMethod: self::GATEWAY_PAYSTACK,
            isAmountInMinorUnits: true,
            exponent: self::PAYSTACK_AMOUNT_EXPONENT,
        );

        return match (true) {
            $chargeRefusalReason !== null => $chargeRefusalReason,
            (string) ($attribute ?? '') !== (string) ($paymentRequest->attribute_id ?? '') => self::REASON_REFERENCE_MISMATCH,
            default => null,
        };
    }

    public function getRazorPaySettlementOutcome(PaymentRequest $paymentRequest, string $gatewayPaymentId, ?string $requestedOrderId, ?array $gatewayPayment, Carbon $unboundCutoff): array
    {
        $orderId = (string) ($paymentRequest->gateway_reference ?? '');
        $status = (string) ($gatewayPayment['status'] ?? '');

        $refusalReason = match (true) {
            $paymentRequest->payment_method !== self::GATEWAY_RAZOR_PAY => self::REASON_METHOD_MISMATCH,
            $gatewayPaymentId === '' => self::REASON_REFERENCE_MISMATCH,
            $orderId !== '' && ! in_array($requestedOrderId, [null, '', $orderId], true) => self::REASON_REFERENCE_MISMATCH,
            $gatewayPayment === null => self::REASON_PROVIDER_UNAVAILABLE,
            $gatewayPayment['id'] !== $gatewayPaymentId => self::REASON_REFERENCE_MISMATCH,
            $orderId !== '' && $gatewayPayment['order_id'] !== $orderId => self::REASON_REFERENCE_MISMATCH,
            $orderId === '' && $this->isOrderBoundElsewhere(paymentRequest: $paymentRequest, orderId: (string) $gatewayPayment['order_id']) => self::REASON_REFERENCE_IN_USE,
            default => $this->getReferenceInUseReason(paymentRequestId: (string) $paymentRequest->id, transactionId: $gatewayPaymentId),
        };

        if ($refusalReason !== null) {
            return $this->outcome(outcome: self::OUTCOME_REFUSE, reason: $refusalReason);
        }

        if ($orderId === '') {
            $isPaymentHeld = in_array($status, [self::RAZOR_PAY_CAPTURED_STATUS, self::RAZOR_PAY_AUTHORIZED_STATUS], true);

            return match (true) {
                ! $isPaymentHeld => $this->outcome(outcome: self::OUTCOME_REFUSE, reason: self::REASON_REFERENCE_MISMATCH),
                $this->isCreatedBefore(paymentRequest: $paymentRequest, cutoff: $unboundCutoff) => $this->outcome(outcome: self::OUTCOME_UNAPPLIED, reason: self::REASON_REFERENCE_MISMATCH),
                default => $this->outcome(outcome: self::OUTCOME_UNATTRIBUTED, reason: self::REASON_REFERENCE_MISMATCH),
            };
        }

        if ($status === self::RAZOR_PAY_FAILED_STATUS) {
            return $this->outcome(outcome: self::OUTCOME_FAILED, reason: self::REASON_NOT_CAPTURED);
        }

        if (! in_array($status, [self::RAZOR_PAY_CAPTURED_STATUS, self::RAZOR_PAY_AUTHORIZED_STATUS], true)) {
            return $this->outcome(outcome: self::OUTCOME_REFUSE, reason: self::REASON_NOT_CAPTURED);
        }

        $unappliedReason = $this->getConfirmedAmountRefusalReason(paymentRequest: $paymentRequest, amount: $gatewayPayment['amount'], currency: $gatewayPayment['currency'], isAmountInMinorUnits: true);

        return match (true) {
            $unappliedReason !== null => $this->outcome(outcome: self::OUTCOME_UNAPPLIED, reason: $unappliedReason),
            $status === self::RAZOR_PAY_AUTHORIZED_STATUS => $this->outcome(outcome: self::OUTCOME_CAPTURE, reason: null),
            default => $this->outcome(outcome: self::OUTCOME_SETTLE, reason: null),
        };
    }

    public function getRazorPayCaptureOutcome(PaymentRequest $paymentRequest, string $gatewayPaymentId, ?array $refetchedPayment): array
    {
        $isSamePayment = $refetchedPayment !== null
            && $refetchedPayment['id'] === $gatewayPaymentId
            && $refetchedPayment['order_id'] === (string) $paymentRequest->gateway_reference;
        $status = (string) ($refetchedPayment['status'] ?? '');

        if (! $isSamePayment || $status === self::RAZOR_PAY_AUTHORIZED_STATUS) {
            return $this->outcome(outcome: self::OUTCOME_REFUSE, reason: self::REASON_PROVIDER_UNAVAILABLE);
        }

        if ($status !== self::RAZOR_PAY_CAPTURED_STATUS) {
            return $this->outcome(outcome: self::OUTCOME_REFUSE, reason: self::REASON_NOT_CAPTURED);
        }

        $unappliedReason = $this->getConfirmedAmountRefusalReason(paymentRequest: $paymentRequest, amount: $refetchedPayment['amount'], currency: $refetchedPayment['currency'], isAmountInMinorUnits: true);

        return $unappliedReason === null
            ? $this->outcome(outcome: self::OUTCOME_SETTLE, reason: null)
            : $this->outcome(outcome: self::OUTCOME_UNAPPLIED, reason: $unappliedReason);
    }

    public function getMercadoPagoSettlementOutcome(PaymentRequest $paymentRequest, ?array $gatewayPayment): array
    {
        $transactionId = (string) ($paymentRequest->transaction_id ?? '');

        $refusalReason = match (true) {
            $paymentRequest->payment_method !== self::GATEWAY_MERCADOPAGO => self::REASON_METHOD_MISMATCH,
            $transactionId === '' => self::REASON_REFERENCE_MISMATCH,
            $gatewayPayment === null => self::REASON_PROVIDER_UNAVAILABLE,
            (string) ($gatewayPayment['id'] ?? '') !== $transactionId => self::REASON_REFERENCE_MISMATCH,
            ($gatewayPayment['status'] ?? null) !== self::MERCADOPAGO_APPROVED_STATUS => self::REASON_NOT_CAPTURED,
            default => $this->getReferenceInUseReason(paymentRequestId: (string) $paymentRequest->id, transactionId: $transactionId),
        };

        if ($refusalReason !== null) {
            return $this->outcome(outcome: self::OUTCOME_REFUSE, reason: $refusalReason);
        }

        $unappliedReason = $this->getConfirmedAmountRefusalReason(paymentRequest: $paymentRequest, amount: $gatewayPayment['transaction_amount'] ?? null, currency: $gatewayPayment['currency_id'] ?? null, isAmountInMinorUnits: false);

        return $unappliedReason === null
            ? $this->outcome(outcome: self::OUTCOME_SETTLE, reason: null)
            : $this->outcome(outcome: self::OUTCOME_UNAPPLIED, reason: $unappliedReason);
    }

    public function getPaystackSettlementOutcome(PaymentRequest $paymentRequest, string $reference, ?array $transaction, bool $isRebound = false): array
    {
        $data = is_array($transaction['data'] ?? null) ? $transaction['data'] : null;
        $status = $data['status'] ?? null;
        $metadataRequestId = $this->getPaystackMetadataValue(metadata: $data['metadata'] ?? null, key: self::PAYSTACK_PAYMENT_REQUEST_METADATA_KEY);

        $refusalReason = match (true) {
            $paymentRequest->payment_method !== self::GATEWAY_PAYSTACK => self::REASON_METHOD_MISMATCH,
            $data === null || ($transaction['status'] ?? null) !== true => self::REASON_PROVIDER_UNAVAILABLE,
            ($data['reference'] ?? null) !== $reference => self::REASON_REFERENCE_MISMATCH,
            $metadataRequestId !== null && $metadataRequestId !== (string) $paymentRequest->id => self::REASON_REFERENCE_MISMATCH,
            default => $this->getReferenceInUseReason(paymentRequestId: (string) $paymentRequest->id, transactionId: $reference),
        };

        if ($refusalReason !== null) {
            return $this->outcome(outcome: self::OUTCOME_REFUSE, reason: $refusalReason);
        }

        if ($status !== self::PAYSTACK_SUCCESS_STATUS) {
            $isVerifiedFailure = ! $isRebound && in_array($status, self::PAYSTACK_FAILED_STATUSES, true);

            return $this->outcome(outcome: $isVerifiedFailure ? self::OUTCOME_FAILED : self::OUTCOME_REFUSE, reason: self::REASON_NOT_CAPTURED);
        }

        $amountReason = $this->getConfirmedAmountRefusalReason(paymentRequest: $paymentRequest, amount: $data['amount'] ?? null, currency: $data['currency'] ?? null, isAmountInMinorUnits: true, exponent: self::PAYSTACK_AMOUNT_EXPONENT);

        return match (true) {
            $amountReason === null => $this->outcome(outcome: self::OUTCOME_SETTLE, reason: null),
            $isRebound => $this->outcome(outcome: self::OUTCOME_REFUSE, reason: $amountReason),
            default => $this->outcome(outcome: self::OUTCOME_UNAPPLIED, reason: $amountReason),
        };
    }

    public function findPaystackRebindCandidate(?array $transaction, Carbon $unboundCutoff): ?PaymentRequest
    {
        $data = is_array($transaction['data'] ?? null) ? $transaction['data'] : null;
        $metadata = $data['metadata'] ?? null;
        $paymentRequestId = $this->getPaystackMetadataValue(metadata: $metadata, key: self::PAYSTACK_PAYMENT_REQUEST_METADATA_KEY);

        if ($paymentRequestId !== null) {
            $paymentRequest = $this->isPaymentRequestId(value: $paymentRequestId) ? $this->find(id: $paymentRequestId) : null;

            return $paymentRequest !== null && $paymentRequest->payment_method === self::GATEWAY_PAYSTACK && (int) $paymentRequest->is_paid === 0 ? $paymentRequest : null;
        }

        $attribute = $this->getPaystackMetadataValue(metadata: $metadata, key: self::PAYSTACK_ATTRIBUTE_METADATA_KEY);
        $candidates = $attribute === null || $attribute === '' ? collect() : $this->query()
            ->where('payment_method', self::GATEWAY_PAYSTACK)
            ->where('attribute_id', $attribute)
            ->where('is_paid', 0)
            ->whereNull('gateway_reference')
            ->where('created_at', '<', $unboundCutoff)
            ->limit(2)
            ->get();

        if ($candidates->count() !== 1) {
            return null;
        }

        return $candidates->first();
    }

    public function settleVerifiedPaymentRequest(string $paymentRequestId, string $paymentMethod, string $transactionId, Closure $beforeHook): array
    {
        try {
            return DB::transaction(function () use ($paymentRequestId, $paymentMethod, $transactionId, $beforeHook): array {
                $isClaimed = $this->claimAsPaid(id: $paymentRequestId, attributes: ['payment_method' => $paymentMethod, 'transaction_id' => $transactionId]);
                $paymentRequest = $isClaimed ? $this->find(id: $paymentRequestId) : null;

                if ($paymentRequest === null) {
                    return ['reason' => self::REASON_ALREADY_PAID, 'paymentRequest' => null];
                }

                $beforeHook($paymentRequest);
                $hookReason = $this->applySuccessHook(paymentRequest: $paymentRequest);

                return ['reason' => $hookReason, 'paymentRequest' => $this->find(id: $paymentRequestId)];
            });
        } catch (Throwable $exception) {
            report($exception);
            $this->claimAsUnapplied(id: $paymentRequestId, paymentMethod: $paymentMethod, transactionId: $transactionId, reason: self::REASON_SETTLEMENT_FAILED);

            return ['reason' => self::REASON_SETTLEMENT_FAILED, 'paymentRequest' => null];
        }
    }

    public function applyRefusedOutcome(PaymentRequest $paymentRequest, string $paymentMethod, string $transactionId, array $outcome): ?PaymentRequest
    {
        if ($outcome['outcome'] === self::OUTCOME_UNAPPLIED) {
            $this->claimAsUnapplied(id: (string) $paymentRequest->id, paymentMethod: $paymentMethod, transactionId: $transactionId, reason: (string) $outcome['reason']);
            Log::error('Gateway payment captured but not applied', [
                'gateway' => $paymentMethod,
                'reason' => $outcome['reason'],
                'payment_request_id' => $paymentRequest->id,
            ]);
        }

        if ($outcome['outcome'] === self::OUTCOME_UNATTRIBUTED) {
            $this->reportUnattributedPayment(gateway: $paymentMethod, reference: $transactionId, paymentRequestId: (string) $paymentRequest->id, reason: (string) $outcome['reason']);
        }

        if ($outcome['outcome'] === self::OUTCOME_FAILED && function_exists((string) $paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->find(id: (string) $paymentRequest->id);
    }

    public function isFailureRouteOwner(?PaymentRequest $paymentRequest, string $paymentMethod, ?string $reference): bool
    {
        if ($paymentRequest === null || (int) $paymentRequest->is_paid !== 0 || $paymentRequest->payment_method !== $paymentMethod) {
            return false;
        }

        return $reference === null || ($reference !== '' && $this->findByGatewayReference(paymentMethod: $paymentMethod, reference: $reference)?->id === $paymentRequest->id);
    }

    public function isPaystackReferenceAcceptable(string $reference): bool
    {
        return $reference !== '' && mb_strlen($reference) <= self::PAYSTACK_REFERENCE_MAX_LENGTH;
    }

    public function getStoredAmountString(PaymentRequest $paymentRequest, ?int $exponent = null): string
    {
        $exponent ??= $this->getMinorUnitExponent(currency: (string) $paymentRequest->currency_code);
        $minorUnits = (string) $this->getAmountInMinorUnits(paymentRequest: $paymentRequest, exponent: $exponent);

        if ($exponent === 0) {
            return $minorUnits;
        }

        $padded = str_pad($minorUnits, $exponent + 1, '0', STR_PAD_LEFT);

        return substr($padded, 0, -$exponent).'.'.substr($padded, -$exponent);
    }

    public function runWithSettlementLock(string $paymentRequestId, Closure $callback): mixed
    {
        return AppCache::lock(key: self::SETTLEMENT_LOCK_PREFIX.$paymentRequestId, seconds: self::SETTLEMENT_LOCK_SECONDS, callback: $callback);
    }

    public function claimAsUnapplied(string $id, string $paymentMethod, string $transactionId, string $reason): bool
    {
        return $this->claimAsPaid(id: $id, attributes: [
            'payment_method' => $paymentMethod,
            'transaction_id' => $transactionId === '' ? null : mb_substr($transactionId, 0, 100),
            'unapplied_reason' => $reason,
        ]);
    }

    public function getVerifiedSettlement(string $paymentRequestId, string $transactionId): array
    {
        return ['payment_request_id' => $paymentRequestId, 'transaction_id' => $transactionId];
    }

    private function outcome(string $outcome, ?string $reason): array
    {
        return ['outcome' => $outcome, 'reason' => $reason];
    }

    private function isCoreGatewayController(?string $controllerClass): bool
    {
        return $controllerClass !== null && str_starts_with($controllerClass, (string) config('payment-gateway-guard.core_controller_namespace'));
    }

    private function getRewrittenTransactionRefusalReason(string $paymentRequestId, string $transactionId): ?string
    {
        if (preg_match(self::TRANSACTION_REFERENCE_PATTERN, $transactionId) !== 1) {
            return self::REASON_REFERENCE_MISMATCH;
        }

        $isTakenElsewhere = $this->query()
            ->where('transaction_id', $transactionId)
            ->whereKeyNot($paymentRequestId)
            ->exists();

        return $isTakenElsewhere ? self::REASON_REFERENCE_IN_USE : null;
    }

    private function isOrderBoundElsewhere(PaymentRequest $paymentRequest, string $orderId): bool
    {
        $boundRequest = $orderId === '' ? null : $this->findByGatewayReference(paymentMethod: self::GATEWAY_RAZOR_PAY, reference: $orderId);

        return $boundRequest !== null && $boundRequest->id !== $paymentRequest->id;
    }

    private function isCreatedBefore(PaymentRequest $paymentRequest, Carbon $cutoff): bool
    {
        return $paymentRequest->created_at !== null && Carbon::parse($paymentRequest->created_at)->lt($cutoff);
    }

    private function parseCutoff(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $cutoff = Carbon::createFromFormat(self::CUTOFF_FORMAT, trim($value));
        } catch (InvalidFormatException) {
            return null;
        }

        return $cutoff !== false && $cutoff->format(self::CUTOFF_FORMAT) === trim($value) ? $cutoff : null;
    }

    public function getAddonGatewayKey(?string $controllerClass): ?string
    {
        $gatewayKey = $controllerClass === null ? null : (config('payment-gateway-guard.addon_gateway_keys', [])[$controllerClass] ?? null);

        return $gatewayKey === null ? null : $this->normalizePaymentMethod(paymentMethod: (string) $gatewayKey);
    }

    private function normalizePaymentMethod(string $paymentMethod): string
    {
        return (string) (config('payment-gateway-guard.payment_method_aliases', [])[$paymentMethod] ?? $paymentMethod);
    }

    private function isVerifiedSettlement(PaymentRequest $paymentRequest, mixed $verifiedSettlement): bool
    {
        return is_array($verifiedSettlement)
            && ($verifiedSettlement['payment_request_id'] ?? null) === (string) $paymentRequest->id
            && ($verifiedSettlement['transaction_id'] ?? null) === (string) $paymentRequest->transaction_id;
    }

    private function getConfirmedAmountRefusalReason(PaymentRequest $paymentRequest, mixed $amount, mixed $currency, bool $isAmountInMinorUnits, ?int $exponent = null): ?string
    {
        if (! is_string($currency) || strtoupper(trim($currency)) !== strtoupper((string) $paymentRequest->currency_code)) {
            return self::REASON_CURRENCY_MISMATCH;
        }

        $confirmedMinorUnits = $this->getRequestedMinorUnits(amount: $amount, isAmountInMinorUnits: $isAmountInMinorUnits, currency: $currency, exponent: $exponent);

        return $confirmedMinorUnits === $this->getAmountInMinorUnits(paymentRequest: $paymentRequest, exponent: $exponent) ? null : self::REASON_AMOUNT_MISMATCH;
    }

    private function getRequestedMinorUnits(mixed $amount, bool $isAmountInMinorUnits, string $currency, ?int $exponent): ?int
    {
        if ($isAmountInMinorUnits) {
            $digits = is_int($amount) ? (string) $amount : (is_string($amount) ? trim($amount) : '');

            return preg_match(self::MINOR_UNITS_PATTERN, $digits) === 1 ? (int) $digits : null;
        }

        if (! is_int($amount) && ! is_float($amount) && ! (is_string($amount) && is_numeric(trim($amount)))) {
            return null;
        }

        try {
            return $this->getMinorUnitsFromAmount(amount: is_string($amount) ? trim($amount) : $amount, currency: $currency, exponent: $exponent);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function getReferenceInUseReason(string $paymentRequestId, string $transactionId): ?string
    {
        $isUsedElsewhere = $this->query()
            ->where('transaction_id', $transactionId)
            ->whereKeyNot($paymentRequestId)
            ->where('is_paid', 1)
            ->exists();

        return $isUsedElsewhere ? self::REASON_REFERENCE_IN_USE : null;
    }

    private function getPaystackMetadataValue(mixed $metadata, string $key): ?string
    {
        $decoded = is_string($metadata) ? json_decode($metadata, true) : $metadata;
        $value = is_array($decoded) ? ($decoded[$key] ?? null) : null;

        return is_scalar($value) ? (string) $value : null;
    }
}
