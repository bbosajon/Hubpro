<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\RefundRequest;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\FileManagerTrait;
use App\Utils\DigitalFileStorage;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

class RefundRequestService extends BaseService
{
    use FileManagerTrait {
        update as private updateFile;
        delete as private deleteFile;
    }

    private const PANEL_STATUS_COUNTS_CACHE_KEY = 'refund-requests.panel-status-counts';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REFUNDED = 'refunded';

    public const CHANGED_BY_ADMIN = 'admin';

    public const CHANGED_BY_SELLER = 'seller';

    public const CHANGED_BY_CUSTOMER = 'customer';

    public const REASON_CHANGED_BY_ADMIN = 'changed_by_admin';

    public const REASON_ALREADY_REFUNDED = 'already_refunded';

    public const REASON_STATUS_CHANGE_LIMIT_REACHED = 'status_change_limit_reached';

    public const DATE_TYPE_THIS_YEAR = 'this_year';

    public const DATE_TYPE_THIS_MONTH = 'this_month';

    public const DATE_TYPE_THIS_WEEK = 'this_week';

    public const DATE_TYPE_TODAY = 'today';

    public const DATE_TYPE_CUSTOM = 'custom_date';

    public const SORT_OLDEST_ID = 'oldest-id';

    private const CUSTOM_DATE_DEFAULT_DAYS = 6;

    private const ORDER_DETAIL_REFUND_FLAGS = [
        self::STATUS_PENDING => 1,
        self::STATUS_APPROVED => 2,
        self::STATUS_REJECTED => 3,
    ];

    private const ORDER_DETAIL_REFUNDED_FLAG = 4;

    public const STATUS_CHANGE_LIMIT = 2;

    public const PAYMENT_METHOD_CUSTOMER_WALLET = 'customer_wallet';

    public const ACCEPTED_AT_EXPRESSION = "COALESCE((SELECT MAX(refund_statuses.created_at) FROM refund_statuses WHERE refund_statuses.refund_request_id = refund_requests.id AND refund_statuses.status = '".self::STATUS_APPROVED."'), (SELECT MAX(refund_statuses.created_at) FROM refund_statuses WHERE refund_statuses.refund_request_id = refund_requests.id AND refund_statuses.status = '".self::STATUS_REFUNDED."'), refund_requests.updated_at)";

    public const PAYMENT_STATUS_PAID = 'paid';

    public const PAYMENT_STATUS_UNPAID = 'unpaid';

    public const IMAGE_DIRECTORY = 'refund/';

    public const IMAGE_FORMAT = 'webp';

    public const SELLER_IS_SELLER = 'seller';

    public const SELLER_IS_ADMIN = 'admin';

    public const FILTER_ORDER_SELLER_IS = 'order_seller_is';

    public const FILTER_ORDER_SELLER_ID = 'order_seller_id';

    public const FILTER_DATE_FROM = 'date_from';

    public const FILTER_DATE_TO = 'date_to';

    public const SORT_LATEST = 'latest';

    public const SORT_NEWEST_ID = 'newest-id';

    public function __construct(RefundRequest $refundRequest)
    {
        parent::__construct($refundRequest);
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    protected function query(): Builder
    {
        $module = $this->businessModule();

        return parent::query()->where(function (Builder $refund) use ($module): void {
            $refund->whereHasIn('order', fn (Builder $order) => $order->businessModule($module));

            if ($module === BusinessModule::RETAIL) {
                $refund->orWhereDoesntHave('order');
            }
        });
    }

    public function getOrderSellerIsIdQuery(string $sellerIs): Builder
    {
        return $this->model->newQuery()->whereHasIn('order', fn (Builder $order) => $order->where('seller_is', $sellerIs))->select('id');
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
            ->when($searchValue, function (Builder $builder) use ($searchValue): void {
                foreach (array_filter(explode(' ', $searchValue)) as $searchWord) {
                    $keyword = $this->escapeLikeWildcards($searchWord);
                    $builder->where(fn (Builder $keywordQuery) => $keywordQuery
                        ->where('order_id', 'like', "%{$keyword}%")
                        ->orWhere('id', 'like', "%{$keyword}%")
                        ->orWhereHas('customer', fn (Builder $customer) => $customer
                            ->where('f_name', 'like', "%{$keyword}%")
                            ->orWhere('l_name', 'like', "%{$keyword}%"))
                        ->orWhereHas('product', fn (Builder $product) => $product->where('name', 'like', "%{$keyword}%")));
                }
            });

        $filters = $this->applyKeyedFilters($query, $filters);

        match ($sortBy) {
            self::SORT_NEWEST_ID => $query->orderByDesc('id'),
            self::SORT_OLDEST_ID => $query->orderBy('id'),
            default => $query->latest(),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function applyKeyedFilters(Builder $query, array $filters): array
    {
        $sellerIs = $filters[self::FILTER_ORDER_SELLER_IS] ?? null;
        $sellerId = $filters[self::FILTER_ORDER_SELLER_ID] ?? null;

        if ($sellerIs !== null) {
            $query->whereHasIn('order', fn (Builder $order) => $order
                ->where('seller_is', $sellerIs)
                ->when($sellerIs === self::SELLER_IS_SELLER && $sellerId !== null, fn (Builder $scoped) => $scoped->where('seller_id', $sellerId)));
        }

        $from = $filters[self::FILTER_DATE_FROM] ?? null;
        $to = $filters[self::FILTER_DATE_TO] ?? null;

        if ($from !== null && $to !== null) {
            $query->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59']);
        } elseif ($from !== null) {
            $query->whereDate('created_at', '>=', $from);
        } elseif ($to !== null) {
            $query->whereDate('created_at', '<=', $to);
        }

        unset(
            $filters[self::FILTER_ORDER_SELLER_IS],
            $filters[self::FILTER_ORDER_SELLER_ID],
            $filters[self::FILTER_DATE_FROM],
            $filters[self::FILTER_DATE_TO],
        );

        return $filters;
    }

    public function getListByOrderDetail(
        int|string $orderDetailId,
        ?int $customerId = null,
        ?int $sellerId = null,
        array $relations = [],
    ): Collection {
        $query = $this->query()
            ->with($relations)
            ->where('order_details_id', $orderDetailId)
            ->when($customerId !== null, fn (Builder $builder) => $builder->where('customer_id', $customerId))
            ->orderBy('id');

        if ($sellerId !== null) {
            $this->applyKeyedFilters($query, [
                self::FILTER_ORDER_SELLER_IS => self::SELLER_IS_SELLER,
                self::FILTER_ORDER_SELLER_ID => $sellerId,
            ]);
        }

        return $query->get();
    }

    public function getListForSeller(
        int $sellerId,
        ?string $searchValue = null,
        ?string $dateType = null,
        ?string $startDate = null,
        ?string $endDate = null,
        array $relations = [],
        ?string $status = null,
        int|string $dataLimit = 'all',
        ?int $page = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()
            ->with($relations)
            ->when($searchValue, function (Builder $builder) use ($searchValue): void {
                foreach (explode(' ', $searchValue) as $keyword) {
                    $builder->where('order_id', 'like', '%'.$this->escapeLikeWildcards($keyword).'%');
                }
            })
            ->when($status !== null, fn (Builder $builder) => $builder->where('status', $status));

        $this->applyKeyedFilters($query, [
            self::FILTER_ORDER_SELLER_IS => self::SELLER_IS_SELLER,
            self::FILTER_ORDER_SELLER_ID => $sellerId,
        ]);

        $hasCustomRange = $startDate !== null && $endDate !== null;

        match ($dateType) {
            self::DATE_TYPE_THIS_YEAR => $query->whereYear('created_at', date('Y')),
            self::DATE_TYPE_THIS_MONTH => $query->whereMonth('created_at', date('m'))->whereYear('created_at', date('Y')),
            self::DATE_TYPE_THIS_WEEK => $query->whereBetween('created_at', [Carbon::now()->startOfWeek(), Carbon::now()->endOfWeek()]),
            self::DATE_TYPE_TODAY => $query->whereBetween('created_at', [Carbon::now()->startOfDay(), Carbon::now()->endOfDay()]),
            self::DATE_TYPE_CUSTOM => $query->whereBetween('created_at', $hasCustomRange
                ? [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()]
                : [now()->subDays(self::CUSTOM_DATE_DEFAULT_DAYS)->startOfDay(), now()->endOfDay()]),
            default => null,
        };

        $query->latest();

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function hasRefundWindowExpired(?CarbonInterface $refundStartedAt): bool
    {
        return $refundStartedAt !== null
            && $refundStartedAt->diffInDays(Carbon::now()) > getWebConfig(name: 'refund_day_limit');
    }

    public function getSellerStatusChangeBlocker(Model $refund): ?string
    {
        return match (true) {
            $refund->change_by === self::CHANGED_BY_ADMIN => self::REASON_CHANGED_BY_ADMIN,
            $refund->status === self::STATUS_REFUNDED => self::REASON_ALREADY_REFUNDED,
            default => null,
        };
    }

    public function getCountedSellerStatusChangeBlocker(Model $refund, string $status): ?string
    {
        if ($this->hasReachedStatusChangeLimit(refund: $refund, status: $status)) {
            return self::REASON_STATUS_CHANGE_LIMIT_REACHED;
        }

        return $this->getSellerStatusChangeBlocker(refund: $refund);
    }

    public function getOrderDetailRefundFlag(string $status): ?int
    {
        return self::ORDER_DETAIL_REFUND_FLAGS[$status] ?? null;
    }

    public function updateStatusBySeller(mixed $id, string $status, ?string $note): ?Model
    {
        $data = ['status' => $status, 'change_by' => self::CHANGED_BY_SELLER];

        if ($status === self::STATUS_APPROVED) {
            $data['approved_note'] = $note;
        } elseif ($status === self::STATUS_REJECTED) {
            $data['rejected_note'] = $note;
        }

        return $this->update(id: $id, data: $data);
    }

    public function updateCountedStatusBySeller(Model $refund, string $status, ?string $note): ?Model
    {
        $data = ['status' => $status, 'change_by' => self::CHANGED_BY_SELLER];

        if ($status === self::STATUS_APPROVED) {
            $data['approved_note'] = $note;
            $data['approved_count'] = $refund->approved_count + 1;
        } elseif ($status === self::STATUS_REJECTED) {
            $data['rejected_note'] = $note;
            $data['denied_count'] = $refund->denied_count + 1;
        }

        return $this->update(id: $refund->id, data: $data);
    }

    public function updateStatusByAdmin(Model $refund, string $status, ?string $approvedNote, ?string $rejectedNote, ?string $paymentInfo, ?string $paymentMethod = null): ?Model
    {
        $data = ['status' => $status, 'change_by' => self::CHANGED_BY_ADMIN];

        if ($status === self::STATUS_APPROVED) {
            $data['approved_note'] = $approvedNote;
        } elseif ($status === self::STATUS_REJECTED) {
            $data['rejected_note'] = $rejectedNote;
        } elseif ($status === self::STATUS_REFUNDED) {
            $data['payment_info'] = $paymentInfo;
            $data['payment_method'] = $paymentMethod;
            $data['payment_status'] = $this->getRefundPaymentStatus(paymentMethod: $paymentMethod);

            if (empty($refund->approved_note)) {
                $data['approved_note'] = $approvedNote;
            }
        }

        return $this->update(id: $refund->id, data: $data);
    }

    public function getRefundReportPdfData(array $company, iterable $refunds): array
    {
        $totalAmount = 0;

        foreach ($refunds as $refund) {
            $totalAmount += $refund['amount'];
        }

        return [
            'total_amount' => $totalAmount,
            'company_phone' => $company['phone'],
            'company_email' => $company['email'],
            'company_name' => $company['name'],
            'company_web_logo' => $company['web_logo'],
        ];
    }

    public function calculateAdminCommissionShare(float $orderCommission, float $lineGoodsAmount, float $orderGoodsAmount, float $refundAmount): float
    {
        if ($orderCommission <= 0 || $lineGoodsAmount <= 0 || $orderGoodsAmount <= 0 || $refundAmount <= 0) {
            return 0.0;
        }

        return round(min($refundAmount, $orderCommission * min(1.0, $lineGoodsAmount / $orderGoodsAmount)), 2);
    }

    public function needsAdminCommissionShare(Model $refund): bool
    {
        $acceptedStatuses = [self::STATUS_APPROVED, self::STATUS_REFUNDED];

        return $refund->isDirty('status')
            && in_array($refund->status, $acceptedStatuses, true)
            && ! in_array($refund->getOriginal('status'), $acceptedStatuses, true)
            && $refund->admin_commission_share === null;
    }

    public function calculatePlatformCouponShare(float $lineCouponShare, float $refundableAmount, float $refundAmount): float
    {
        if ($lineCouponShare <= 0 || $refundAmount <= 0) {
            return 0.0;
        }

        $refundedPart = $refundableAmount > 0 ? min(1.0, $refundAmount / $refundableAmount) : 1.0;

        return round($lineCouponShare * $refundedPart, 2);
    }

    public function getVendorRefundCharge(Model $refund): float
    {
        return max(0.0, (float) $refund->amount - (float) ($refund->admin_commission_share ?? 0) + (float) ($refund->platform_coupon_share ?? 0));
    }

    public function getApprovedUnpaidVendorRefundsBySeller(): array
    {
        return $this->model->newQuery()
            ->join('orders', 'orders.id', '=', 'refund_requests.order_id')
            ->where('refund_requests.status', self::STATUS_APPROVED)
            ->where('orders.seller_is', self::SELLER_IS_SELLER)
            ->groupBy('orders.seller_id')
            ->selectRaw('orders.seller_id, SUM(refund_requests.amount - COALESCE(refund_requests.admin_commission_share, 0) + COALESCE(refund_requests.platform_coupon_share, 0)) AS amount')
            ->toBase()
            ->pluck('amount', 'seller_id')
            ->map(fn (mixed $amount): string => (string) $amount)
            ->all();
    }

    public function getRefundPaymentStatus(?string $paymentMethod): string
    {
        return empty($paymentMethod) ? self::PAYMENT_STATUS_UNPAID : self::PAYMENT_STATUS_PAID;
    }

    public function getStatusChangeNote(string $status, ?string $approvedNote, ?string $rejectedNote, ?string $paymentInfo): ?string
    {
        return match ($status) {
            self::STATUS_APPROVED => $approvedNote,
            self::STATUS_REJECTED => $rejectedNote,
            self::STATUS_REFUNDED => $paymentInfo,
            default => null,
        };
    }

    public function getOrderDetailRefundFlagIncludingRefunded(string $status): ?int
    {
        return $status === self::STATUS_REFUNDED
            ? self::ORDER_DETAIL_REFUNDED_FLAG
            : $this->getOrderDetailRefundFlag(status: $status);
    }

    public function hasEmptyApprovedNote(mixed $id): bool
    {
        return empty($this->query()->where('id', $id)->value('approved_note'));
    }

    public function lockForStatusChange(mixed $id): ?Model
    {
        return $this->query()->lockForUpdate()->find($id);
    }

    public function isRefunded(Model $refund): bool
    {
        return $refund->status === self::STATUS_REFUNDED;
    }

    public function needsApprovalBeforeRefund(Model $refund): bool
    {
        return $refund->status !== self::STATUS_APPROVED;
    }

    /** @return array<string, int> */
    public function getRemainingStatusChanges(Model $refund): array
    {
        return [
            self::STATUS_APPROVED => max(0, self::STATUS_CHANGE_LIMIT - (int) $refund->approved_count),
            self::STATUS_REJECTED => max(0, self::STATUS_CHANGE_LIMIT - (int) $refund->denied_count),
        ];
    }

    public function hasReachedStatusChangeLimit(Model $refund, string $status): bool
    {
        return match ($status) {
            self::STATUS_APPROVED => $refund->approved_count >= self::STATUS_CHANGE_LIMIT,
            self::STATUS_REJECTED => $refund->denied_count >= self::STATUS_CHANGE_LIMIT,
            default => false,
        };
    }

    public function hasInsufficientLoyaltyPoint(float|int|string|null $customerLoyaltyPoint, int $refundLoyaltyPoint, string $status): bool
    {
        return $refundLoyaltyPoint > 0
            && (float) $customerLoyaltyPoint < $refundLoyaltyPoint
            && in_array($status, [self::STATUS_APPROVED, self::STATUS_REFUNDED], true);
    }

    public function shouldCreditCustomerWallet(?string $paymentMethod): bool
    {
        return getWebConfig(name: 'wallet_status') == 1
            && getWebConfig(name: 'wallet_add_refund') == 1
            && $paymentMethod === self::PAYMENT_METHOD_CUSTOMER_WALLET;
    }

    public function getOrderedProductDetails(Model $refund): ?array
    {
        $productDetails = $refund->orderDetails?->product_details;

        if (is_array($productDetails)) {
            return $productDetails;
        }

        return is_string($productDetails) ? json_decode($productDetails, true) : null;
    }

    public function getExportRows(iterable $refunds): array
    {
        $rows = [];

        foreach ($refunds as $refund) {
            $productDetails = $this->getOrderedProductDetails(refund: $refund);
            $unitPrice = $productDetails['unit_price'] ?? null;

            $rows[$refund->id] = [
                'product_name' => $refund->product?->name ?? $productDetails['name'] ?? null,
                'product_amount' => $unitPrice === null ? null : $unitPrice - getProductDiscount(product: $productDetails, price: $unitPrice),
                'order_date' => $refund->order?->created_at,
            ];
        }

        return $rows;
    }

    public function getOrderedProductNames(iterable $refunds): array
    {
        $names = [];

        foreach ($refunds as $refund) {
            $names[$refund->id] = $this->getOrderedProductDetails(refund: $refund)['name'] ?? null;
        }

        return $names;
    }

    public function getDigitalFileDownloadPath(Model $refund): ?string
    {
        $orderDetail = $refund->orderDetails;

        if ($orderDetail === null || DigitalFileStorage::locate(fileName: $orderDetail->digital_file_after_sell, type: DigitalFileStorage::afterSellType(orderDetail: $orderDetail)) === null) {
            return null;
        }

        return DigitalFileStorage::orderFileLink(orderDetailId: $orderDetail->id, isPreview: true);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $query = $this->query()->with($relations);

        $params = $this->applyKeyedFilters($query, $params);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create([
            'order_details_id' => $data['order_details_id'],
            'customer_id' => $data['customer_id'],
            'status' => $data['status'],
            'amount' => $data['amount'],
            'product_id' => $data['product_id'],
            'order_id' => $data['order_id'],
            'refund_reason' => $data['refund_reason'],
            'images' => empty($data['images']) ? null : $data['images'],
        ]);
    }

    /**
     * @param  array<int, UploadedFile>  $images
     * @return array<int, array{image_name: string, storage: string}>
     */
    public function uploadImages(array $images): array
    {
        $storedImages = [];

        foreach ($images as $image) {
            $storedImages[] = [
                'image_name' => $this->upload(dir: self::IMAGE_DIRECTORY, format: self::IMAGE_FORMAT, image: $image),
                'storage' => getWebConfig(name: 'storage_connection_type') ?? 'public',
            ];
        }

        return $storedImages;
    }

    public function update(mixed $id, array $data): ?Model
    {
        $refundRequest = $this->query()->find($id);

        if ($refundRequest === null) {
            return null;
        }

        $refundRequest->update($data);

        return $refundRequest->refresh();
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        return (bool) $this->query()->where('id', $id)->update(['status' => $status]);
    }

    public function updateWhere(array $params, array $data): int
    {
        return $this->query()->where($params)->update($data);
    }

    /** @return array<string, int> */
    public function getStatusCounts(?int $sellerId = null): array
    {
        return $this->query()
            ->when(
                $sellerId !== null,
                fn (Builder $builder) => $builder->whereHasIn('order', fn (Builder $order) => $order
                    ->where('seller_is', self::SELLER_IS_SELLER)
                    ->where('seller_id', $sellerId)),
            )
            ->select('status')
            ->selectRaw('count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->toArray();
    }

    public function getCachedPanelBadgeCounts(?int $sellerId = null): array
    {
        return AppCache::remember(
            group: CacheGroup::PANEL,
            key: self::PANEL_STATUS_COUNTS_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'seller_id' => $sellerId],
            build: fn (): array => $this->getStatusCounts(sellerId: $sellerId),
        );
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function chunkForLedgerBackfill(Closure $callback, int $chunkSize = 200, array $statuses = [self::STATUS_REFUNDED]): void
    {
        $this->model->newQuery()
            ->with(['order', 'orderDetails'])
            ->whereIn('status', $statuses)
            ->chunkById($chunkSize, $callback);
    }

    public function findForLedger(mixed $id): ?Model
    {
        return $this->model->newQuery()->with(['order', 'orderDetails'])->find($id);
    }

    public function getForLedgerBackfill(int $afterId, int $limit): Collection
    {
        return $this->model->newQuery()->with(['order', 'orderDetails'])->whereIn('status', [self::STATUS_APPROVED, self::STATUS_REFUNDED])
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
