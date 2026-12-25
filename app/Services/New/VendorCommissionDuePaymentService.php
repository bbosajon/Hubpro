<?php

namespace App\Services\New;

use App\Library\Payer;
use App\Library\Payment as PaymentInfo;
use App\Library\Receiver;
use App\Models\VendorCommissionDuePayment;
use App\Services\BaseService;
use App\Traits\Payment;
use App\Traits\PaymentGatewayTrait;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VendorCommissionDuePaymentService extends BaseService
{
    use Payment, PaymentGatewayTrait;

    public const PAYMENT_ATTRIBUTE = 'vendor_commission_due';

    public const SUCCESS_HOOK = 'vendor_commission_due_success';

    public const FAILURE_HOOK = 'vendor_commission_due_fail';

    public const PLATFORM_WEB = 'web';

    public const PLATFORM_APP = 'app';

    public const SESSION_PENDING_GATEWAY_PAYMENT = 'vendor_commission_due_gateway_payment';

    private const RECEIVER_ID = '100';

    private const MULTI_CURRENCY = 'multi_currency';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_PAID, self::STATUS_REJECTED];

    public const METHOD_WALLET = 'wallet';

    public const METHOD_OFFLINE = 'offline_payment';

    public const REFERENCE_BALANCE_PREFIX = 'BAL-';

    public const REFERENCE_PAYMENT_REQUEST_PREFIX = 'payment_request:';

    public const REFERENCE_OFFLINE_PREFIX = 'vendor_commission_due:';

    public const AMOUNT_EPSILON = 0.000001;

    public const OUTCOME_OK = 'ok';

    public const OUTCOME_ALREADY_RECORDED = 'already-recorded';

    public const REASON_NOTHING_DUE = 'nothing-due';

    public const REASON_PAYMENT_IN_REVIEW = 'payment-in-review';

    public const REASON_INSUFFICIENT_BALANCE = 'insufficient-balance';

    public const REASON_OFFLINE_METHOD_INVALID = 'offline-method-invalid';

    public const REASON_OFFLINE_FIELDS_MISSING = 'offline-fields-missing';

    public const REASON_DUE_CHANGED = 'due-changed';

    public const REASON_NOT_PENDING = 'not-pending';

    public const REASON_AUCTION_UNAVAILABLE = 'auction-unavailable';

    public const REASON_AUCTION_NOT_SETTLED = 'auction-not-settled';

    public const REASON_GATEWAY_CURRENCY_UNSUPPORTED = 'gateway-currency-unsupported';

    public const REASON_RESPONSE_KEYS = [
        self::REASON_NOTHING_DUE => 'commission_due_nothing_due',
        self::REASON_PAYMENT_IN_REVIEW => 'commission_due_payment_in_review',
        self::REASON_INSUFFICIENT_BALANCE => 'commission_due_insufficient_balance',
        self::REASON_OFFLINE_METHOD_INVALID => 'commission_due_offline_method_invalid',
        self::REASON_OFFLINE_FIELDS_MISSING => 'commission_due_offline_fields_missing',
        self::REASON_GATEWAY_CURRENCY_UNSUPPORTED => 'commission_due_gateway_currency_unsupported',
    ];

    public const RESPONSE_KEY_NOT_SETTLED = 'commission_due_not_settled';

    public function __construct(VendorCommissionDuePayment $vendorCommissionDuePayment)
    {
        parent::__construct($vendorCommissionDuePayment);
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
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $this->applySearch(query: $builder, searchValue: (string) $searchValue))
            ->latest('id');

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data);
    }

    public function getStatusCounts(?string $searchValue = null, array $filters = []): array
    {
        $query = $this->query()
            ->when($searchValue, fn (Builder $builder) => $this->applySearch(query: $builder, searchValue: (string) $searchValue));

        $this->applyFilters($query, $filters);

        $counts = $query->select('payment_status')
            ->selectRaw('count(*) as total')
            ->groupBy('payment_status')
            ->pluck('total', 'payment_status');

        return collect(self::STATUSES)->mapWithKeys(fn (string $status): array => [$status => (int) ($counts[$status] ?? 0)])->all();
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function sumPaidOrderCommission(): float
    {
        return (float) $this->query()->where('payment_status', self::STATUS_PAID)->sum('order_commission_amount');
    }

    public function hasPendingForSeller(int $sellerId): bool
    {
        return $this->exists(params: ['seller_id' => $sellerId, 'payment_status' => self::STATUS_PENDING]);
    }

    public function isReferenceRecorded(string $reference): bool
    {
        return $this->exists(params: ['reference' => $reference]);
    }

    public function findPendingForUpdate(mixed $id): ?Model
    {
        return $this->query()
            ->where('id', $id)
            ->where('payment_status', self::STATUS_PENDING)
            ->lockForUpdate()
            ->first();
    }

    public function makeBalanceReference(): string
    {
        return self::REFERENCE_BALANCE_PREFIX.Str::upper((string) Str::ulid());
    }

    public function makePaymentRequestReference(string $paymentRequestId): string
    {
        return self::REFERENCE_PAYMENT_REQUEST_PREFIX.$paymentRequestId;
    }

    public function makeOfflineReference(Model $payment): string
    {
        return self::REFERENCE_OFFLINE_PREFIX.$payment->id;
    }

    public function recordPaid(int $sellerId, float $orderAmount, float $auctionAmount, float $creditedAmount, string $paymentMethod, string $reference, ?string $transactionRef = null): Model
    {
        return $this->create(data: [
            'seller_id' => $sellerId,
            'amount' => $orderAmount + $auctionAmount + $creditedAmount,
            'order_commission_amount' => $orderAmount,
            'auction_commission_amount' => $auctionAmount,
            'credited_amount' => $creditedAmount,
            'payment_method' => $paymentMethod,
            'payment_status' => self::STATUS_PAID,
            'reference' => $reference,
            'transaction_ref' => $transactionRef,
            'paid_at' => now(),
        ]);
    }

    public function submitOffline(int $sellerId, float $orderAmount, float $auctionAmount, array $paymentInfo): Model
    {
        return $this->create(data: [
            'seller_id' => $sellerId,
            'amount' => $orderAmount + $auctionAmount,
            'order_commission_amount' => $orderAmount,
            'auction_commission_amount' => $auctionAmount,
            'payment_method' => self::METHOD_OFFLINE,
            'payment_info' => $paymentInfo,
            'payment_status' => self::STATUS_PENDING,
        ]);
    }

    public function approveOffline(Model $payment, int $reviewedBy, float $creditedAmount): bool
    {
        $payment->forceFill([
            'payment_status' => self::STATUS_PAID,
            'reference' => $this->makeOfflineReference(payment: $payment),
            'credited_amount' => $creditedAmount,
            'reviewed_by' => $reviewedBy,
            'paid_at' => now(),
        ]);

        return $payment->save();
    }

    public function rejectPendingOffline(mixed $id, int $reviewedBy, ?string $note): bool
    {
        return DB::transaction(function () use ($id, $reviewedBy, $note): bool {
            $payment = $this->findPendingForUpdate(id: $id);

            return $payment !== null && $this->rejectOffline(payment: $payment, reviewedBy: $reviewedBy, note: $note);
        });
    }

    public function rejectOffline(Model $payment, int $reviewedBy, ?string $note): bool
    {
        $payment->forceFill([
            'payment_status' => self::STATUS_REJECTED,
            'payment_info' => array_merge((array) $payment->payment_info, ['rejection_note' => $note]),
            'reviewed_by' => $reviewedBy,
        ]);

        return $payment->save();
    }

    public function generatePaymentLink(
        Model $seller,
        float $orderAmount,
        float $auctionAmount,
        string $paymentMethod,
        string $paymentPlatform,
        ?string $currentCurrencyCode,
        ?string $defaultCurrencyCode,
        ?string $externalRedirectLink = null,
    ): mixed {
        $amount = $orderAmount + $auctionAmount;
        [$currencyCode, $gatewayAmount] = $this->resolveGatewayCurrency(amount: $amount, paymentMethod: $paymentMethod, currentCurrencyCode: $currentCurrencyCode, defaultCurrencyCode: $defaultCurrencyCode);

        return $this->generate_link(
            new Payer(trim($seller->f_name.' '.$seller->l_name), $seller->email, $seller->phone, ''),
            new PaymentInfo(
                success_hook: self::SUCCESS_HOOK,
                failure_hook: self::FAILURE_HOOK,
                currency_code: $currencyCode,
                payment_method: $paymentMethod,
                payment_platform: $paymentPlatform,
                payer_id: $seller->id,
                receiver_id: self::RECEIVER_ID,
                additional_data: [
                    'business_name' => getWebConfig(name: 'company_name'),
                    'business_logo' => getWebConfig(name: 'company_web_logo')['path'] ?? null,
                    'payment_mode' => $paymentPlatform,
                    'seller_id' => $seller->id,
                    'base_amount' => $amount,
                    'order_amount' => $orderAmount,
                    'auction_amount' => $auctionAmount,
                ],
                payment_amount: $gatewayAmount,
                external_redirect_link: $paymentPlatform === self::PLATFORM_WEB ? $externalRedirectLink : null,
                attribute: self::PAYMENT_ATTRIBUTE,
                attribute_id: $seller->id,
            ),
            new Receiver('receiver_name', 'example.png'),
        );
    }

    public function getPaymentRequestIdFromLink(mixed $paymentLink): ?string
    {
        parse_str((string) parse_url((string) $paymentLink, PHP_URL_QUERY), $query);

        return isset($query['payment_id']) && is_string($query['payment_id']) && $query['payment_id'] !== '' ? $query['payment_id'] : null;
    }

    public function isPaidStatus(Model $payment): bool
    {
        return $payment->payment_status === self::STATUS_PAID;
    }

    public function resolveGatewayCurrencyCode(string $paymentMethod, ?string $currentCurrencyCode, ?string $defaultCurrencyCode): ?string
    {
        $currencyCode = getWebConfig(name: 'currency_model') === self::MULTI_CURRENCY
            ? $this->getPaymentGatewayCurrencyCode(key: $paymentMethod, currentCurrency: $currentCurrencyCode)
            : $defaultCurrencyCode;
        $supportedCodes = $this->getGatewaySupportedCurrencyCodes(paymentMethod: $paymentMethod);

        return $currencyCode !== null && ($supportedCodes === [] || in_array($currencyCode, $supportedCodes, true)) ? $currencyCode : null;
    }

    public function getGatewaySupportedCurrencyCodes(string $paymentMethod): array
    {
        return array_keys($this->getPaymentGatewaySupportedCurrencies(key: $paymentMethod));
    }

    public function withGatewayCurrencySupport(array $paymentOptions, ?string $currentCurrencyCode, ?string $defaultCurrencyCode): array
    {
        $paymentOptions['gateways'] = array_map(fn (array $gateway): array => $gateway + [
            'is_supported' => $this->resolveGatewayCurrencyCode(paymentMethod: $gateway['key'], currentCurrencyCode: $currentCurrencyCode, defaultCurrencyCode: $defaultCurrencyCode) !== null,
            'supported_currencies' => $this->getGatewaySupportedCurrencyCodes(paymentMethod: $gateway['key']),
        ], $paymentOptions['gateways'] ?? []);

        return $paymentOptions;
    }

    private function resolveGatewayCurrency(float $amount, string $paymentMethod, ?string $currentCurrencyCode, ?string $defaultCurrencyCode): array
    {
        $currencyCode = $this->resolveGatewayCurrencyCode(paymentMethod: $paymentMethod, currentCurrencyCode: $currentCurrencyCode, defaultCurrencyCode: $defaultCurrencyCode) ?? $defaultCurrencyCode;

        if (getWebConfig(name: 'currency_model') !== self::MULTI_CURRENCY) {
            return [$currencyCode, $amount];
        }

        return [$currencyCode, (float) usdToAnotherCurrencyConverter(currencyCode: $currencyCode, amount: $amount)];
    }

    private function applySearch(Builder $query, string $searchValue): Builder
    {
        return $query->where(function (Builder $inner) use ($searchValue): void {
            $inner->where('reference', 'like', '%'.$this->escapeLikeWildcards(value: $searchValue).'%')
                ->orWhere('transaction_ref', 'like', '%'.$this->escapeLikeWildcards(value: $searchValue).'%')
                ->when(is_numeric($searchValue), fn (Builder $numeric) => $numeric->orWhere('id', (int) $searchValue)->orWhere('seller_id', (int) $searchValue));
        });
    }
}
