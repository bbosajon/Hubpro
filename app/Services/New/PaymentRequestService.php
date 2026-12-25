<?php

namespace App\Services\New;

use App\Models\PaymentRequest;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class PaymentRequestService extends BaseService
{
    public const UNAPPLIED_ADDON_UNPUBLISHED = 'addon-unpublished';

    public const UNAPPLIED_MISSING_REFERENCE = 'missing-reference';

    public const UNAPPLIED_DUPLICATE_CAPTURE = 'duplicate-capture';

    public const UNAPPLIED_SETTLEMENT_UNVERIFIED = 'settlement-unverified';

    public const UNAPPLIED_AMOUNT_MISMATCH = 'amount-mismatch';

    public const UNAPPLIED_NOTHING_DUE = 'nothing-due';

    public const UNAPPLIED_CURRENCY_MISMATCH = 'currency-mismatch';

    public const UNAPPLIED_REFERENCE_MISMATCH = 'reference-mismatch';

    public const UNAPPLIED_SETTLEMENT_FAILED = 'settlement-failed';

    public const UNAPPLIED_HOOK_UNAVAILABLE = 'hook-unavailable';

    public const UNAPPLIED_TRANSACTION_RISKY = 'transaction-risky';

    private const AWAITING_REVIEW_REASONS = [self::UNAPPLIED_HOOK_UNAVAILABLE, self::UNAPPLIED_TRANSACTION_RISKY];

    public const FILTER_REFUND_STATUS = 'refund_status';

    public const REFUND_STATUS_AWAITING = 'awaiting';

    public const REFUND_STATUS_REFUNDED = 'refunded';

    public const REFUND_STATUSES = [self::REFUND_STATUS_AWAITING, self::REFUND_STATUS_REFUNDED];

    public const HOOK_AUCTION_ENTRY_FEE = 'auction_entry_fee_success';

    public const HOOK_AUCTION_CLAIM = 'auction_claim_payment_success';

    public const HOOK_AUCTION_COD_COMMISSION = 'auction_cod_commission_success';

    public const HOOK_AUCTION_COMMISSION = 'auction_commission_payment_success';

    public const HOOK_AUCTION_COMMISSION_DUE = 'auction_commission_due_success';

    public const HOOK_WHOLESALE_PAYMENT = 'wholesale_payment_success';

    public const HOOK_RETAIL_ORDER_EDIT_DUE = 'customer_order_edit_pay_due_amount_success';

    public const HOOK_VENDOR_COMMISSION_DUE = 'vendor_commission_due_success';

    public const PAYMENTS_IN_PROGRESS_WINDOW_HOURS = 24;

    private const MODULE_SUCCESS_HOOKS = [
        'Wholesale' => [self::HOOK_WHOLESALE_PAYMENT],
        'Auction' => [self::HOOK_AUCTION_ENTRY_FEE, self::HOOK_AUCTION_CLAIM, self::HOOK_AUCTION_COD_COMMISSION, self::HOOK_AUCTION_COMMISSION, self::HOOK_AUCTION_COMMISSION_DUE],
    ];

    public const PAYER_TYPE_SELLER = 'seller';

    public const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    public const GATEWAY_REFERENCE_MAX_LENGTH = 191;

    public const AMOUNT_MAX_INTEGER_DIGITS = 15;

    public const THREE_DECIMAL_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public function __construct(PaymentRequest $paymentRequest)
    {
        parent::__construct($paymentRequest);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $refundStatus = $filters[self::FILTER_REFUND_STATUS] ?? null;
        unset($filters[self::FILTER_REFUND_STATUS]);

        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when(in_array($refundStatus, self::REFUND_STATUSES, true), fn (Builder $builder) => $builder->whereNotNull('unapplied_reason')->where('is_paid', 1))
            ->when($refundStatus === self::REFUND_STATUS_AWAITING, fn (Builder $builder) => $builder->whereNull('unapplied_refunded_at'))
            ->when($refundStatus === self::REFUND_STATUS_REFUNDED, fn (Builder $builder) => $builder->whereNotNull('unapplied_refunded_at'))
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('id', 'like', "%{$searchValue}%")
                    ->orWhere('transaction_id', 'like', "%{$searchValue}%");
            }))
            ->latest();

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, [...$filters, self::FILTER_REFUND_STATUS => $refundStatus]));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function getUnappliedRefundStatusCounts(): array
    {
        $counts = $this->query()
            ->whereNotNull('unapplied_reason')
            ->selectRaw('COALESCE(SUM(unapplied_refunded_at IS NULL), 0) as awaiting, COALESCE(SUM(unapplied_refunded_at IS NOT NULL), 0) as refunded')
            ->toBase()
            ->first();

        return [
            self::REFUND_STATUS_AWAITING => (int) ($counts?->awaiting ?? 0),
            self::REFUND_STATUS_REFUNDED => (int) ($counts?->refunded ?? 0),
        ];
    }

    public function isPaid(string $id): bool
    {
        return $this->query()->whereKey($id)->where('is_paid', 1)->exists();
    }

    public function getPaymentStatesByIds(array $ids): array
    {
        return $ids === [] ? [] : $this->query()
            ->whereKey($ids)
            ->get(['id', 'payment_method', 'is_paid'])
            ->mapWithKeys(fn (PaymentRequest $paymentRequest): array => [(string) $paymentRequest->id => ['payment_method' => (string) $paymentRequest->payment_method, 'is_paid' => (int) $paymentRequest->is_paid]])
            ->all();
    }

    public function claimAsPaid(string $id, array $attributes): bool
    {
        $affectedRows = $this->query()
            ->whereKey($id)
            ->where('is_paid', 0)
            ->update([...$attributes, 'is_paid' => 1]);

        return $affectedRows === 1;
    }

    public function findByGatewayReference(string $paymentMethod, string $reference): ?PaymentRequest
    {
        if ($paymentMethod === '' || $reference === '') {
            return null;
        }

        return $this->query()
            ->where('payment_method', $paymentMethod)
            ->where('gateway_reference', $reference)
            ->first();
    }

    public function recordGatewayReference(string $id, string $reference): bool
    {
        if ($reference === '' || mb_strlen($reference) > self::GATEWAY_REFERENCE_MAX_LENGTH) {
            return false;
        }

        try {
            $recorded = $this->query()
                ->whereKey($id)
                ->whereNull('gateway_reference')
                ->update(['gateway_reference' => $reference]) === 1;
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return $recorded || $this->query()->whereKey($id)->where('gateway_reference', $reference)->exists();
    }

    public function clearUnpaidGatewayReference(string $id, string $reference): bool
    {
        return $reference !== '' && $this->query()
            ->whereKey($id)
            ->where('is_paid', 0)
            ->where('gateway_reference', $reference)
            ->update(['gateway_reference' => null]) === 1;
    }

    public function replaceGatewayReference(string $id, string $reference): bool
    {
        if ($reference === '' || mb_strlen($reference) > self::GATEWAY_REFERENCE_MAX_LENGTH) {
            return false;
        }

        try {
            $this->query()
                ->whereKey($id)
                ->where('is_paid', 0)
                ->update(['gateway_reference' => $reference]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return $this->query()->whereKey($id)->where('is_paid', 0)->where('gateway_reference', $reference)->exists();
    }

    public function getMinorUnitExponent(string $currency): int
    {
        $currency = strtoupper($currency);

        return match (true) {
            in_array($currency, self::ZERO_DECIMAL_CURRENCIES, true) => 0,
            in_array($currency, self::THREE_DECIMAL_CURRENCIES, true) => 3,
            default => 2,
        };
    }

    public function getMinorUnitsFromAmount(string|int|float $amount, string $currency, ?int $exponent = null): int
    {
        $exponent ??= $this->getMinorUnitExponent(currency: $currency);
        $decimal = is_float($amount) ? $this->getShortestDecimalString(amount: $amount) : trim((string) $amount);

        if (! preg_match('/^(\d{1,'.self::AMOUNT_MAX_INTEGER_DIGITS.'})(?:\.(\d*))?$/', $decimal, $parts)) {
            throw new InvalidArgumentException('Amount must be a non-negative decimal number with at most 15 integer digits.');
        }

        $fraction = str_pad($parts[2] ?? '', $exponent + 1, '0');
        $minorUnits = (int) ($parts[1].substr($fraction, 0, $exponent));

        return (int) $fraction[$exponent] >= 5 ? $minorUnits + 1 : $minorUnits;
    }

    private function getShortestDecimalString(float $amount): string
    {
        if (! is_finite($amount)) {
            return '';
        }

        $decimal = json_encode($amount);

        return str_contains($decimal, 'E') || str_contains($decimal, 'e')
            ? rtrim(rtrim(number_format($amount, 10, '.', ''), '0'), '.')
            : $decimal;
    }

    public function getAmountInMinorUnits(PaymentRequest $paymentRequest, ?int $exponent = null): int
    {
        return $this->getMinorUnitsFromAmount(
            amount: (string) $paymentRequest->payment_amount,
            currency: (string) $paymentRequest->currency_code,
            exponent: $exponent,
        );
    }

    public function isAmountMatched(
        PaymentRequest $paymentRequest,
        int $amountMinorUnits,
        string $currency,
        ?string $expectedCurrency = null,
        ?int $exponent = null,
    ): bool {
        $storedCurrency = strtoupper((string) $paymentRequest->currency_code);
        $expectedCurrency = $expectedCurrency === null ? $storedCurrency : strtoupper(trim($expectedCurrency));

        return strtoupper(trim($currency)) === $expectedCurrency
            && $storedCurrency === $expectedCurrency
            && $amountMinorUnits === $this->getAmountInMinorUnits(paymentRequest: $paymentRequest, exponent: $exponent);
    }

    public function hasPaymentsInProgressForModule(string $moduleName): bool
    {
        $successHooks = self::MODULE_SUCCESS_HOOKS[$moduleName] ?? [];

        return $successHooks !== [] && $this->query()
            ->where('is_paid', 0)
            ->whereIn('success_hook', $successHooks)
            ->where('created_at', '>=', now()->subHours(self::PAYMENTS_IN_PROGRESS_WINDOW_HOURS))
            ->exists();
    }

    public function applySuccessHook(Model $paymentRequest): ?string
    {
        $successHook = (string) $paymentRequest->success_hook;

        if ($successHook !== '' && function_exists($successHook)) {
            call_user_func($successHook, $paymentRequest);

            return null;
        }

        $this->markUnapplied(id: (string) $paymentRequest->id, reason: self::UNAPPLIED_HOOK_UNAVAILABLE);
        Log::error('Gateway payment captured but its success hook is not loaded', [
            'payment_request_id' => $paymentRequest->id,
            'success_hook' => $successHook,
        ]);

        return self::UNAPPLIED_HOOK_UNAVAILABLE;
    }

    public function isAwaitingReview(mixed $id): bool
    {
        return $this->query()->whereKey($id)->whereIn('unapplied_reason', self::AWAITING_REVIEW_REASONS)->exists();
    }

    public function markUnapplied(string $id, string $reason): bool
    {
        return $this->query()
            ->whereKey($id)
            ->where('is_paid', 1)
            ->update(['unapplied_reason' => $reason]) === 1;
    }

    public function markDuplicateCapture(string $id, string $transactionId): bool
    {
        if ($transactionId === '') {
            return false;
        }

        $isDuplicate = $this->query()
            ->whereKey($id)
            ->where('is_paid', 1)
            ->whereNotNull('transaction_id')
            ->where('transaction_id', '!=', $transactionId)
            ->exists();

        if (! $isDuplicate) {
            return false;
        }

        Log::error('payment_duplicate_capture', ['payment_request_id' => $id, 'gateway_transaction_id' => $transactionId]);

        $this->query()
            ->whereKey($id)
            ->whereNull('unapplied_reason')
            ->update(['unapplied_reason' => self::UNAPPLIED_DUPLICATE_CAPTURE]);

        return true;
    }

    public function markUnappliedRefunded(string $id, int $refundedBy, string $refundReference): bool
    {
        return $this->query()
            ->whereKey($id)
            ->where('is_paid', 1)
            ->whereNotNull('unapplied_reason')
            ->whereNull('unapplied_refunded_at')
            ->update([
                'unapplied_refunded_at' => now(),
                'unapplied_refunded_by' => $refundedBy,
                'unapplied_refund_reference' => $refundReference,
            ]) === 1;
    }
}
