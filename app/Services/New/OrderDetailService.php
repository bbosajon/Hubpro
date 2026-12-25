<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Models\OrderDetail;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\BaseService;
use App\Utils\DigitalFileStorage;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Modules\TaxModule\app\Traits\VatTaxManagement;

class OrderDetailService extends BaseService
{
    use VatTaxManagement;

    public const PRODUCT_TYPE_PHYSICAL = 'physical';

    public const PRODUCT_TYPE_DIGITAL = 'digital';

    public const DISCOUNT_TYPE_ON_PRODUCT = 'discount_on_product';

    public const DELIVERY_STATUS_DELIVERED = 'delivered';

    public const PAYMENT_STATUS_PAID = 'paid';

    public const DIGITAL_FILE_DIRECTORY = 'product/digital-product/';

    public const REFUND_REQUEST_PENDING = 1;

    public const REASON_REFUND_ITEM_NOT_FOUND = 'refund_item_not_found';

    public const REASON_REFUND_ALREADY_REQUESTED = 'refund_already_requested';

    public const REASON_REFUND_NOT_DELIVERED = 'refund_not_delivered';

    public const REASON_REFUND_WINDOW_EXPIRED = 'refund_window_expired';

    public const REASON_REVIEW_ORDER_NOT_FOUND = 'review_order_not_found';

    public const REASON_REVIEW_PRODUCT_NOT_IN_ORDER = 'review_product_not_in_order';

    public const REASON_REVIEW_ORDER_NOT_DELIVERED = 'review_order_not_delivered';

    private const ORDER_STATUS_DELIVERED = 'delivered';

    public const REFUND_REQUEST_APPROVED = 2;

    public const REFUND_REQUEST_REFUNDED = 4;

    public const REFUND_REQUESTS_ACCEPTED = [self::REFUND_REQUEST_APPROVED, self::REFUND_REQUEST_REFUNDED];

    private const REFUND_STATUS_APPROVED = 'approved';

    private const SELLER_IS_SELLER = 'seller';

    private const FILE_TYPE_FILE = 'file';

    private const DEFAULT_TAX_MODEL = 'exclude';

    private const DELIVERY_STATUS_PENDING = 'pending';

    private const PAYMENT_STATUS_UNPAID = 'unpaid';

    private const DIGITAL_READY_PRODUCT = 'ready_product';

    private const DIGITAL_READY_AFTER_SELL = 'ready_after_sell';

    private const ADDED_BY_ADMIN = 'admin';

    private const IN_HOUSE_SELLER_ID = 1;

    private const DIGITAL_FILE_TYPES = [
        'jpg' => 'image',
        'jpeg' => 'image',
        'png' => 'image',
        'gif' => 'image',
        'pdf' => 'pdf',
        'zip' => 'zip',
    ];

    private const SELLER_SECRET_ATTRIBUTES = [
        'password', 'auth_token', 'remember_token', 'cm_firebase_token', 'cm_firebase_token_web',
        'bank_name', 'branch', 'account_no', 'holder_name',
    ];

    private const DEFAULT_DIGITAL_STORAGE = 'public';

    private const TAX_MODEL_INCLUDE = 'include';

    public const TAX_MODEL_EXCLUDE = 'exclude';

    private const PRODUCT_SNAPSHOT_EXCLUDED_KEYS = ['is_shop_temporary_close', 'meta_image_full_url', 'reviews', 'order_details', 'order_delivered', 'seo_info'];

    public function __construct(OrderDetail $orderDetail)
    {
        parent::__construct($orderDetail);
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
        $query = $this->query()->with($relations)->withCount($withCount);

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

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data);
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update($data);

        return $record->refresh();
    }

    public function updateWhere(array $params, array $data): int
    {
        return $this->query()->where($params)->update($data);
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function getProductReviewBlockingReason(int|string $orderId, int|string $productId, int $customerId): ?string
    {
        $customerOrderLines = $this->query()
            ->where('order_id', $orderId)
            ->whereHasIn('order', fn (Builder $order): Builder => $order->where('customer_id', $customerId)->where('is_guest', 0));

        if (! (clone $customerOrderLines)->exists()) {
            return self::REASON_REVIEW_ORDER_NOT_FOUND;
        }

        $productLines = (clone $customerOrderLines)->where('product_id', $productId);

        if (! (clone $productLines)->exists()) {
            return self::REASON_REVIEW_PRODUCT_NOT_IN_ORDER;
        }

        return $productLines->whereHasIn('order', fn (Builder $order): Builder => $order->where('order_status', self::ORDER_STATUS_DELIVERED))->exists()
            ? null
            : self::REASON_REVIEW_ORDER_NOT_DELIVERED;
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function getDistinctProductCountsByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        return $this->query()
            ->whereIn('order_id', $orderIds)
            ->whereNotNull('product_id')
            ->groupBy('order_id')
            ->selectRaw('order_id, COUNT(DISTINCT product_id) AS total')
            ->toBase()
            ->pluck('total', 'order_id')
            ->all();
    }

    public function getLinesWithoutRefundRequest(int|string $orderId): Collection
    {
        return $this->query()
            ->where('order_id', $orderId)
            ->where(fn (Builder $builder) => $builder->whereNull('refund_request')->orWhere('refund_request', 0))
            ->get();
    }

    public function getLatestOrderId(): ?int
    {
        return $this->query()->orderBy('order_id', 'desc')->first()?->order_id;
    }

    /** @return array<string, mixed> */
    public function buildProductSnapshot(array $product, ?array $productDigitalVariations, ?Model $orderedDigitalVariation, ?Model $orderedVariationStorage): array
    {
        foreach (self::PRODUCT_SNAPSHOT_EXCLUDED_KEYS as $key) {
            unset($product[$key]);
        }

        if (! isset($product['digital_variation'])) {
            $product['digital_variation'] = $productDigitalVariations ?? [];
        }

        if ($product['digital_product_type'] == self::DIGITAL_READY_PRODUCT && $orderedDigitalVariation) {
            $product['digital_file_ready'] = $orderedDigitalVariation['file'];
            $product['storage_path'] = $orderedVariationStorage ? $orderedVariationStorage['value'] : self::DEFAULT_DIGITAL_STORAGE;
        } elseif ($product['digital_product_type'] == self::DIGITAL_READY_PRODUCT && ! empty($product['digital_file_ready'])) {
            $product['storage_path'] = $product['digital_file_ready_storage_type'] ?? self::DEFAULT_DIGITAL_STORAGE;
        }

        return $product;
    }

    /** @return array{id: int, final_amount: float|int} */
    public function createPlacedOrderDetail(int $orderId, object|array $cartItem, array $productSnapshot, float|int $appliedTaxAmount, array $attribution = []): array
    {
        $taxConfig = self::getTaxSystemType();
        $productDiscount = getProductPriceByType(product: $productSnapshot, type: 'discounted_amount', result: 'value', price: $cartItem['price']);

        $orderDetailId = $this->query()->insertGetId([
            'order_id' => $orderId,
            'product_id' => $cartItem['product_id'],
            'seller_id' => $cartItem['seller_id'],
            'product_details' => json_encode($this->removeSellerSecrets(productSnapshot: $productSnapshot)),
            'qty' => $cartItem['quantity'],
            'price' => $cartItem['price'],
            'discount' => $productDiscount * $cartItem['quantity'],
            'discount_type' => self::DISCOUNT_TYPE_ON_PRODUCT,
            'variant' => $cartItem['variant'],
            'variation' => $cartItem['variations'],
            'delivery_status' => self::DELIVERY_STATUS_PENDING,
            'shipping_method_id' => null,
            'payment_status' => self::PAYMENT_STATUS_UNPAID,
            'created_at' => now(),
            'updated_at' => now(),
            'tax' => $appliedTaxAmount,
            'tax_model' => $taxConfig['is_included'] ? self::TAX_MODEL_INCLUDE : self::TAX_MODEL_EXCLUDE,
        ] + $attribution);

        return [
            'id' => $orderDetailId,
            'final_amount' => ($cartItem['price'] - $productDiscount) * $cartItem['quantity'],
        ];
    }

    /** @return array<int|string, array{serial: int, product: mixed, is_product_unavailable: bool, digital_product_type: mixed, total_price: mixed, digital_file_url: string, digital_file_name: string, digital_file_type: string, is_in_house_upload: bool}> */
    public function getDisplayRows(iterable $details): array
    {
        $rows = [];
        $serial = 0;

        foreach ($details as $detail) {
            $productSnapshot = json_decode($detail->product_details, true);
            $product = $detail->productAllStatus ?? $productSnapshot;
            $digitalProductType = is_array($product)
                ? ($product['digital_product_type'] ?? null)
                : $product?->retailDetail?->digital_product_type;
            $digitalFile = $detail->digital_file_after_sell_full_url;
            $digitalFileName = '';
            $digitalFileType = self::FILE_TYPE_FILE;

            if ($digitalProductType == self::DIGITAL_READY_AFTER_SELL && isset($digitalFile['key'])) {
                $digitalFileName = $digitalFile['key'];
                $digitalFileType = self::DIGITAL_FILE_TYPES[strtolower(pathinfo($digitalFileName, PATHINFO_EXTENSION))] ?? self::FILE_TYPE_FILE;
            }

            $rows[$detail->id] = [
                'serial' => $product ? ++$serial : $serial,
                'product' => $product,
                'is_product_unavailable' => $detail->productAllStatus === null,
                'digital_product_type' => $digitalProductType,
                'total_price' => ($detail['price'] * $detail['qty']) - $detail['discount'],
                'digital_file_url' => ($digitalFile['status'] ?? null) === 200 && filled($digitalFile['key'] ?? null)
                    ? DigitalFileStorage::orderFileLink(orderDetailId: $detail->id, isPreview: true)
                    : '',
                'digital_file_name' => $digitalFileName,
                'digital_file_type' => $digitalFileType,
                'is_in_house_upload' => ($productSnapshot['added_by'] ?? null) == self::ADDED_BY_ADMIN
                    && $detail->seller_id == self::IN_HOUSE_SELLER_ID,
            ];
        }

        return $rows;
    }

    public function hasPhysicalProduct(int|string $orderId): bool
    {
        return $this->query()
            ->where('order_id', $orderId)
            ->whereHas('product', fn (Builder $product) => $product->where('product_type', self::PRODUCT_TYPE_PHYSICAL))
            ->exists();
    }

    /** @return array<int, array{product_price: mixed, product_total_price: mixed, product_discount: mixed, tax: mixed, sub_total: int|float, coupon_discount: int|float, referral_discount: int|float, total_refundable_amount: int|float}> */
    public function getRefundDetailsForOrder(Model $order): array
    {
        $orderLines = $this->getOrderLines(orderId: $order->id);
        $refundDetails = [];

        foreach ($orderLines as $orderLine) {
            $refundDetails[$orderLine->id] = $this->calculateRefundDetails(orderDetail: $orderLine, order: $order, orderLines: $orderLines);
        }

        return $refundDetails;
    }

    /** @return array{product_price: mixed, product_total_price: mixed, product_discount: mixed, tax: mixed, sub_total: int|float, coupon_discount: int|float, referral_discount: int|float, total_refundable_amount: int|float} */
    public function getRefundDetails(Model $orderDetail, Model $order): array
    {
        return $this->calculateRefundDetails(orderDetail: $orderDetail, order: $order, orderLines: $this->getOrderLines(orderId: $order->id));
    }

    public function getReferralDiscountAmount(Model $orderDetail, Model $order): int|float
    {
        return $this->calculateReferralDiscountAmount(orderDetail: $orderDetail, order: $order, orderLines: $this->getOrderLines(orderId: $order->id));
    }

    /** @return array{product_price: mixed, product_total_price: mixed, product_discount: mixed, tax: mixed, sub_total: int|float, coupon_discount: int|float, referral_discount: int|float, total_refundable_amount: int|float} */
    private function calculateRefundDetails(Model $orderDetail, Model $order, Collection $orderLines): array
    {
        $totalProductPrice = 0;
        foreach ($orderLines as $line) {
            $totalProductPrice += ($line->qty * $line->price) + $line->tax - $line->discount;
        }
        $subtotal = ($orderDetail->price * $orderDetail->qty) - $orderDetail->discount + $orderDetail->tax;

        $couponDiscount = $totalProductPrice > 0 ? (($order->discount_amount * $subtotal) / $totalProductPrice) : 0;
        $referralDiscount = $this->calculateReferralDiscountAmount(orderDetail: $orderDetail, order: $order, orderLines: $orderLines);

        return [
            'product_price' => $orderDetail->price,
            'product_total_price' => $orderDetail->price * $orderDetail->qty,
            'product_discount' => $orderDetail->discount,
            'tax' => $orderDetail->tax,
            'sub_total' => $subtotal,
            'coupon_discount' => $couponDiscount,
            'referral_discount' => $referralDiscount,
            'total_refundable_amount' => $subtotal - $couponDiscount - $referralDiscount,
        ];
    }

    private function calculateReferralDiscountAmount(Model $orderDetail, Model $order, Collection $orderLines): int|float
    {
        $orderLinesTotal = 0;
        foreach ($orderLines as $line) {
            $orderLinesTotal += $this->getDiscountedLineTotal(line: $line);
        }

        $rate = 0;
        if ($orderLinesTotal > 0) {
            $rate = ($this->getDiscountedLineTotal(line: $orderDetail) * 100) / $orderLinesTotal;
        }
        $orderReferralDiscount = $order->refer_and_earn_discount ?? 0;

        return $orderReferralDiscount > 0 ? ($rate * $orderReferralDiscount) / 100 : 0;
    }

    private function getDiscountedLineTotal(Model $line): int|float
    {
        return max(0, ($line['price'] * $line['qty']) - $line['discount']);
    }

    public function getOwnerOrderLines(int|string $orderId, int|string $customerId, bool $isGuest, array $relations = []): Collection
    {
        return $this->query()
            ->with($relations)
            ->whereHasIn('order', fn (Builder $order) => $order->businessModule($this->businessModule())->where([
                'customer_id' => $customerId,
                'is_guest' => $isGuest ? 1 : '0',
            ]))
            ->where(['order_id' => $orderId])
            ->get();
    }

    public function findForCustomerOwner(int|string $id, int|string $customerId, bool $isGuest, array $relations = []): ?Model
    {
        return $this->query()
            ->with($relations)
            ->whereHasIn('order', fn (Builder $order) => $order->businessModule($this->businessModule())->where([
                'customer_id' => $customerId,
                'is_guest' => $isGuest ? 1 : '0',
            ]))
            ->where('id', $id)
            ->first();
    }

    public function findForSeller(int|string $id, int $sellerId, array $relations = []): ?Model
    {
        return $this->query()
            ->with($relations)
            ->whereHasIn('order', fn (Builder $order) => $order->businessModule($this->businessModule())->where([
                'seller_is' => self::SELLER_IS_SELLER,
                'seller_id' => $sellerId,
            ]))
            ->where('id', $id)
            ->first();
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    public function getSellerOrderLines(int|string $orderId, int $sellerId, array $relations = []): Collection
    {
        return $this->query()
            ->with($relations)
            ->whereHasIn('order', fn (Builder $order) => $order->businessModule($this->businessModule())->where([
                'seller_is' => self::SELLER_IS_SELLER,
                'seller_id' => $sellerId,
            ]))
            ->where(['seller_id' => $sellerId, 'order_id' => $orderId])
            ->get();
    }

    public function markDeliveredForOrder(int|string $orderId): int
    {
        return $this->updateWhere(
            params: ['order_id' => $orderId],
            data: ['delivery_status' => self::DELIVERY_STATUS_DELIVERED, 'payment_status' => self::PAYMENT_STATUS_PAID],
        );
    }

    public function getProductIdsOfOrder(int|string $orderId): array
    {
        return $this->query()
            ->where('order_id', $orderId)
            ->distinct()
            ->pluck('product_id')
            ->map(fn (mixed $productId): int => (int) $productId)
            ->all();
    }

    public function startRefundWindowForOrder(int|string $orderId): int
    {
        $updated = $this->query()
            ->where('order_id', $orderId)
            ->whereNull('refund_started_at')
            ->update(['refund_started_at' => now()]);

        return $updated;
    }

    public function getRefundRequestBlocker(Model $orderDetail, mixed $refundDayLimit, ?string $orderStatus): ?string
    {
        return match (true) {
            $orderDetail->refund_request != 0 => self::REASON_REFUND_ALREADY_REQUESTED,
            $orderDetail->delivery_status !== self::DELIVERY_STATUS_DELIVERED,
            $orderStatus !== self::ORDER_STATUS_DELIVERED => self::REASON_REFUND_NOT_DELIVERED,
            $this->isRefundWindowExpired(orderDetail: $orderDetail, refundDayLimit: $refundDayLimit) => self::REASON_REFUND_WINDOW_EXPIRED,
            default => null,
        };
    }

    public function lockForRefundRequest(mixed $id): ?Model
    {
        return $this->query()->lockForUpdate()->find($id);
    }

    public function isRefundWindowExpired(Model $orderDetail, mixed $refundDayLimit): bool
    {
        return ! is_null($orderDetail->refund_started_at)
            && $orderDetail->refund_started_at->diffInDays(Carbon::now()) > $refundDayLimit;
    }

    /** @return array{current_stock: mixed, current_price: mixed} */
    public function getCurrentStockAndPrice(object|array $orderDetail, mixed $activeProduct): array
    {
        $unitPrice = $activeProduct ? $activeProduct['unit_price'] : $orderDetail['price'];
        $currentStock = max(0, $activeProduct['current_stock']);
        $variations = is_array($activeProduct['variation']) ? $activeProduct['variation'] : json_decode($activeProduct['variation'] ?? '', true);
        $matchedVariation = collect($variations)->first(
            static fn ($variation) => $variation['type'] == $orderDetail['variant'],
        );

        if ($orderDetail['variant'] && $matchedVariation) {
            $currentStock = $matchedVariation['qty'] ?? 0;
            $unitPrice = $matchedVariation['price'] ?? 0;
        }

        if ($orderDetail['is_stock_decreased'] == 1) {
            $currentStock += 1;
        }

        return [
            'current_stock' => $currentStock,
            'current_price' => $unitPrice,
        ];
    }

    /** @return array<int, int> */
    public function getOrderedProductIdQueryForCustomer(int|string $customerId): Builder
    {
        return $this->query()
            ->whereHasIn('order', fn (Builder $order) => $order->where('customer_id', $customerId))
            ->whereNotNull('product_id')
            ->select('product_id');
    }

    /** @return array{order_count: int, delivery_count: int} */
    public function getOrderCountsForProduct(int|string $productId): array
    {
        $counts = $this->query()
            ->toBase()
            ->where('product_id', $productId)
            ->selectRaw('count(*) as order_count')
            ->selectRaw('sum(case when delivery_status = ? then 1 else 0 end) as delivery_count', [self::DELIVERY_STATUS_DELIVERED])
            ->first();

        return [
            'order_count' => (int) ($counts->order_count ?? 0),
            'delivery_count' => (int) ($counts->delivery_count ?? 0),
        ];
    }

    /** @return array<int, array{product_id: int, total_qty_sold: int, total_sold_amount: float}> */
    public function getTopSellingProductSales(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $eligibleProductIds = $this->query()
            ->whereIn('product_id', $productIds)
            ->where('delivery_status', self::DELIVERY_STATUS_DELIVERED)
            ->whereDoesntHave('refundStatus', fn (Builder $refundStatus) => $refundStatus->where('status', self::REFUND_STATUS_APPROVED))
            ->distinct()
            ->pluck('product_id')
            ->all();

        if ($eligibleProductIds === []) {
            return [];
        }

        return $this->query()
            ->toBase()
            ->whereIn('product_id', $eligibleProductIds)
            ->where('delivery_status', self::DELIVERY_STATUS_DELIVERED)
            ->groupBy('product_id')
            ->orderBy('product_id')
            ->selectRaw('product_id, SUM(qty) as total_qty_sold, SUM(price * qty) - SUM(discount) as total_sold_amount')
            ->get()
            ->sortByDesc('total_qty_sold')
            ->values()
            ->map(static fn ($sale): array => [
                'product_id' => (int) $sale->product_id,
                'total_qty_sold' => (int) $sale->total_qty_sold,
                'total_sold_amount' => (float) $sale->total_sold_amount,
            ])
            ->all();
    }

    public function isDigitalFileInPaidOrder(string $fileName, int $productId): bool
    {
        return $this->query()
            ->where('product_id', $productId)
            ->where('product_details', 'like', '%"digital_file_ready":'.json_encode($fileName).'%')
            ->whereHasIn('order', fn ($order) => $order->where('payment_status', self::PAYMENT_STATUS_PAID))
            ->exists();
    }

    public function markDigitalSnapshotsPrivate(string $publicType, string $privateType, int $chunkSize): int
    {
        $updated = 0;
        $storedType = '"storage_path":"'.$publicType.'"';

        $this->query()
            ->where('product_details', 'like', '%'.$storedType.'%')
            ->select(['id', 'product_details'])
            ->chunkById($chunkSize, function (Collection $orderDetails) use ($publicType, $privateType, &$updated): void {
                foreach ($orderDetails as $orderDetail) {
                    $productDetails = json_decode((string) $orderDetail->getRawOriginal('product_details'), true);

                    if (! is_array($productDetails) || ($productDetails['storage_path'] ?? null) !== $publicType) {
                        continue;
                    }

                    $productDetails['storage_path'] = $privateType;
                    $updated += $this->query()->whereKey($orderDetail->id)->update(['product_details' => json_encode($productDetails)]);
                }
            });

        return $updated;
    }

    public function updateDigitalFileAfterSell(Model $orderDetail, UploadedFile $file): bool
    {
        $orderDetail->digital_file_after_sell = $this->replaceImage(
            dir: self::DIGITAL_FILE_DIRECTORY,
            oldImage: $orderDetail->digital_file_after_sell,
            format: $file->getClientOriginalExtension(),
            image: $file,
            fileType: self::FILE_TYPE_FILE,
        );

        return $orderDetail->save();
    }

    public function upsertEditedLine(int|string $orderId, array $item, float|int $appliedTaxAmount, mixed $editedAt, array $attribution = []): Model
    {
        return $this->query()->updateOrCreate(
            [
                'order_id' => $orderId,
                'product_id' => $item['product_id'],
                'variant' => $item['variant'] ?? null,
            ],
            [
                'seller_id' => $item['seller_id'] ?? null,
                'digital_file_after_sell' => $item['digital_file_after_sell'] ?? null,
                'product_details' => $item['product_details'] ?? null,
                'qty' => $item['qty'],
                'price' => $item['price'],
                'tax' => $appliedTaxAmount,
                'discount' => ($item['discount'] ?? 0) * ($item['qty'] ?? 0),
                'tax_model' => $item['tax_model'] ?? self::DEFAULT_TAX_MODEL,
                'delivery_status' => $item['delivery_status'] ?? self::DELIVERY_STATUS_PENDING,
                'payment_status' => $item['payment_status'] ?? self::PAYMENT_STATUS_UNPAID,
                'shipping_method_id' => $item['shipping_method_id'] ?? null,
                'variation' => $item['variation'] ?? null,
                'discount_type' => $item['discount_type'] ?? null,
                'is_stock_decreased' => $item['is_stock_decreased'] ?? 1,
                'refund_request' => $item['refund_request'] ?? 0,
                'refund_started_at' => $item['refund_started_at'] ?? $editedAt,
                'updated_at' => $editedAt,
            ] + $attribution,
        );
    }

    public function deleteLinesExcept(int|string $orderId, array $keepIds): int
    {
        if ($keepIds === []) {
            return 0;
        }

        $removedLines = $this->query()->where('order_id', $orderId)->whereNotIn('id', $keepIds);
        $vendorIds = (clone $removedLines)->distinct()->pluck('seller_id')->all();
        $deleted = $removedLines->delete();

        if ($deleted > 0) {
            CacheGroupObserver::forgetGroupsOfVendors(model: OrderDetail::class, vendorIds: $vendorIds);
        }

        return $deleted;
    }

    /** @return array{variant: mixed, product: object|array} */
    public function buildPosProductSnapshot(object|array $cartItem, object|array $product, ?Model $digitalVariation, ?Model $variationStorage): array
    {
        $variant = $cartItem['variant'];
        $unitPrice = $product['unit_price'];

        if ($cartItem['variant'] != null) {
            $storedVariation = is_array($product) ? ($product['variation'] ?? null) : ($product['variation'] ?? $product->retailDetail?->variation);
            foreach (json_decode($storedVariation ?? '', true) ?? [] as $variation) {
                if ($cartItem['variant'] == $variation['type']) {
                    $unitPrice = $variation['price'];
                }
            }
        }

        if ($product['product_type'] == self::PRODUCT_TYPE_DIGITAL
            && $product['digital_product_type'] == self::DIGITAL_READY_PRODUCT
            && ! empty($product['digital_file_ready'])
            && ! isset($cartItem['variant_key'])) {
            $product['storage_path'] = $product['digital_file_ready_storage_type'] ?? self::DEFAULT_DIGITAL_STORAGE;
        }

        if ($product['product_type'] == self::PRODUCT_TYPE_DIGITAL && ! empty($cartItem['variant_key'])) {
            foreach ($product['digitalVariation'] ?? [] as $productDigitalVariation) {
                if ($productDigitalVariation['variant_key'] == $cartItem['variant_key']) {
                    if ($product['digital_product_type'] == self::DIGITAL_READY_PRODUCT && $digitalVariation) {
                        $product['digital_file_ready'] = $digitalVariation['file'];
                        $product['storage_path'] = $variationStorage ? $variationStorage['value'] : self::DEFAULT_DIGITAL_STORAGE;
                    }

                    $variant = $productDigitalVariation['variant_key'];
                    $unitPrice = $productDigitalVariation['price'];
                }
            }
        }

        $product['unit_price_amount'] = $unitPrice;
        unset($product['order_details'], $product['order_delivered'], $product['seo_info'], $product['reviews']);

        return [
            'variant' => $variant,
            'product' => $product,
        ];
    }

    public function createPosOrderLine(int $orderId, object|array $cartItem, object|array $productSnapshot, mixed $variant, int|string $sellerId, bool $withoutSellerSecrets = false, array $attribution = []): bool
    {
        $taxConfig = self::getTaxSystemType();

        return $this->query()->insert([
            'order_id' => $orderId,
            'product_id' => $cartItem['id'],
            'product_details' => json_encode($withoutSellerSecrets ? $this->removeSellerSecrets(productSnapshot: $productSnapshot) : $productSnapshot),
            'qty' => $cartItem['quantity'],
            'price' => $cartItem['price'],
            'seller_id' => $sellerId,
            'tax' => $cartItem['applied_tax_amount'],
            'tax_model' => $taxConfig['is_included'] ? self::TAX_MODEL_INCLUDE : self::TAX_MODEL_EXCLUDE,
            'discount' => $cartItem['discount'] * $cartItem['quantity'],
            'discount_type' => self::DISCOUNT_TYPE_ON_PRODUCT,
            'delivery_status' => self::DELIVERY_STATUS_DELIVERED,
            'payment_status' => self::PAYMENT_STATUS_PAID,
            'variant' => $variant,
            'variation' => is_string($cartItem['variation']) ? $cartItem['variation'] : json_encode($cartItem['variation']),
            'created_at' => now(),
            'updated_at' => now(),
        ] + $attribution);
    }

    /** @return array<int, int|string> */
    public function getFirstLineCategoryIdsForCustomer(int|string $customerId): array
    {
        $firstLineIds = $this->query()
            ->whereHasIn('order', fn (Builder $order) => $order->where('customer_id', $customerId))
            ->selectRaw('MIN(id)')
            ->groupBy('order_id');

        return $this->query()
            ->toBase()
            ->whereIn('id', $firstLineIds)
            ->orderBy('order_id')
            ->pluck('product_details')
            ->map(static function ($productDetails) {
                $snapshot = json_decode((string) $productDetails, true);

                return is_array($snapshot) ? ($snapshot['category_id'] ?? null) : null;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function acceptsDigitalFileAfterSell(object|array $orderDetail): bool
    {
        $productDetails = is_array($orderDetail['product_details'])
            ? $orderDetail['product_details']
            : json_decode((string) $orderDetail['product_details'], true);
        $productDetails = is_array($productDetails) ? $productDetails : [];

        return ($productDetails['product_type'] ?? null) == self::PRODUCT_TYPE_DIGITAL
            && ($productDetails['digital_product_type'] ?? null) == self::DIGITAL_READY_AFTER_SELL;
    }

    private function removeSellerSecrets(object|array $productSnapshot): array
    {
        $snapshot = $productSnapshot instanceof Arrayable ? $productSnapshot->toArray() : (array) $productSnapshot;

        if (is_array($snapshot['seller'] ?? null)) {
            $snapshot['seller'] = array_diff_key($snapshot['seller'], array_flip(self::SELLER_SECRET_ATTRIBUTES));
        }

        return $snapshot;
    }

    private function getOrderLines(int|string $orderId): Collection
    {
        return $this->query()->where('order_id', $orderId)->orderBy('seller_id', 'ASC')->get();
    }
}
