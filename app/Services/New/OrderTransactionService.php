<?php

namespace App\Services\New;

use App\Events\OrderFiguresChangedEvent;
use App\Models\OrderTransaction;
use App\Services\BaseService;
use App\Traits\DailySummarySourceTrait;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class OrderTransactionService extends BaseService
{
    use DailySummarySourceTrait;

    public const SELLER_IS_ADMIN = 'admin';

    public const SELLER_IS_SELLER = 'seller';

    public const SORT_NEWEST = 'newest';

    public const SORT_OLDEST = 'oldest';

    public const RECEIVED_BY_ADMIN = 'admin';

    public const STATUS_HOLD = 'hold';

    private const DISCOUNT_TYPE_COUPON = 'coupon_discount';

    private const BEARER_INHOUSE = 'inhouse';

    private const BEARER_ADMIN = 'admin';

    private const BEARER_SELLER = 'seller';

    private const SHIPPING_SELLERWISE = 'sellerwise_shipping';

    public const STATUS_CANCELED = 'canceled';

    public const DELIVERED_BY_ADMIN = 'admin';

    public const STATUS_DISBURSE = 'disburse';

    public const STATUS_RETURNED = 'returned';

    public const AMOUNT_COLUMN_SELLER_AMOUNT = 'seller_amount';

    public const AMOUNT_COLUMN_ADMIN_COMMISSION = 'admin_commission';

    public const STATISTICS_YEAR = 'yearEarn';

    public const STATISTICS_MONTH = 'MonthEarn';

    public const STATISTICS_WEEK = 'WeekEarn';

    /** @var array<int, string> */
    public const STATISTICS_TYPES = [self::STATISTICS_YEAR, self::STATISTICS_MONTH, self::STATISTICS_WEEK];

    private const PAYMENT_METHODS_RECORDED_ON_SETTLEMENT = ['cash_on_delivery', 'offline_payment'];

    public function __construct(OrderTransaction $orderTransaction)
    {
        parent::__construct($orderTransaction);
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
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('order_id', 'like', "%{$searchValue}%")
                    ->orWhere('transaction_id', 'like', "%{$searchValue}%");
            }));

        match ($sortBy) {
            self::SORT_NEWEST => $query->latest('id'),
            self::SORT_OLDEST => $query->oldest('id'),
            default => $query->latest('id'),
        };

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

    public function voidHoldForOrder(int|string $orderId): int
    {
        return $this->updateWhere(params: ['order_id' => $orderId, 'status' => self::STATUS_HOLD], data: ['status' => self::STATUS_CANCELED]);
    }

    public function markDisbursedAsReturned(int|string $orderId): bool
    {
        return $this->updateWhere(params: ['order_id' => $orderId, 'status' => self::STATUS_DISBURSE], data: ['status' => self::STATUS_RETURNED]) > 0;
    }

    public function isSettled(int|string $orderId): bool
    {
        return $this->exists(params: ['order_id' => $orderId, 'status' => self::STATUS_DISBURSE]);
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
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
        return $this->updateWhereRefreshingSummaries(params: $params, data: $data);
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        return $this->updateOrInsertRefreshingSummaries(params: $params, data: $data);
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $record->delete();
    }

    public function getPastCreatedDaysForOrders(array $orderIds): array
    {
        return $this->query()
            ->toBase()
            ->whereIn('order_id', $orderIds)
            ->where('created_at', '<', Carbon::today())
            ->distinct()
            ->selectRaw('DATE(created_at) AS created_day')
            ->pluck('created_day')
            ->all();
    }

    public function sumAdminCommissionForSeller(int $sellerId): float
    {
        return (float) $this->query()
            ->where('seller_is', self::SELLER_IS_SELLER)
            ->where('seller_id', $sellerId)
            ->sum('admin_commission');
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function isRecordedAtPlacement(?string $paymentMethod): bool
    {
        return ! in_array($paymentMethod, self::PAYMENT_METHODS_RECORDED_ON_SETTLEMENT);
    }

    public function createForPlacedOrder(Model $order, float|int $adminCommission, string $paymentMethod, ?Model $shop, string $transactionId): bool
    {
        $amounts = self::buildAmounts(order: $order, commission: $adminCommission);

        return $this->query()->insert([
            'transaction_id' => $transactionId,
            'customer_id' => $order['customer_id'],
            'seller_id' => $order['seller_id'],
            'shop_id' => $shop?->id,
            'seller_is' => $order['seller_is'],
            'order_id' => $order['id'],
            'order_amount' => $amounts['order_amount'],
            'seller_amount' => $amounts['seller_amount'],
            'admin_commission' => $adminCommission,
            'received_by' => self::RECEIVED_BY_ADMIN,
            'status' => self::STATUS_HOLD,
            'delivery_charge' => $order['shipping_cost'] - $order['extra_discount'],
            'tax' => $order['total_tax_amount'],
            'delivered_by' => self::DELIVERED_BY_ADMIN,
            'payment_method' => $paymentMethod,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function createDisbursedOnDelivery(Model $order, Model $shop, string $receivedBy, float|int $tax): ?Model
    {
        $amounts = self::buildAmounts(order: $order, commission: (float) $order['admin_commission']);

        return $this->query()->create([
            'transaction_id' => getUniqueId(),
            'customer_id' => $order['customer_id'],
            'seller_id' => $order['seller_id'],
            'shop_id' => $shop['id'],
            'seller_is' => $order['seller_is'],
            'order_id' => $order['id'],
            'order_amount' => $amounts['order_amount'],
            'seller_amount' => $amounts['seller_amount'],
            'admin_commission' => $order['admin_commission'],
            'received_by' => $receivedBy,
            'status' => self::STATUS_DISBURSE,
            'delivery_charge' => $order['shipping_cost'] - ($order['is_shipping_free'] ? $order['extra_discount'] : 0),
            'tax' => $tax,
            'delivered_by' => $receivedBy,
            'payment_method' => $order['payment_method'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function markDisbursedOnDelivery(Model $order): bool
    {
        $amounts = self::buildAmounts(order: $order, commission: (float) $order['admin_commission']);
        $transaction = $this->findBy(params: ['order_id' => $order['id']]);

        $transaction->status = self::STATUS_DISBURSE;
        $transaction->order_amount = $amounts['order_amount'];
        $transaction->seller_amount = $amounts['seller_amount'];

        return $transaction->save();
    }

    /** @return array{order_amount: float, seller_amount: float} */
    public static function buildAmounts(Model $order, float|int $commission): array
    {
        $goodsAmount = -(float) $order['discount_amount'];

        foreach ($order->details as $detail) {
            $goodsAmount += (float) $detail->price * (int) $detail->qty - (float) $detail->discount;
        }

        return [
            'order_amount' => (float) $order['order_amount'] + (float) ($order['edit_due_amount'] ?? 0) - (float) ($order['edit_return_amount'] ?? 0),
            'seller_amount' => $goodsAmount - (float) $commission + (float) $order['total_tax_amount'] + self::getCouponReimbursement(order: $order) + self::getVendorShippingShare(order: $order),
        ];
    }

    public static function getCouponReimbursement(object|array $order): float
    {
        $isAdminFundedVendorCoupon = $order['seller_is'] == self::SELLER_IS_SELLER
            && ! empty($order['coupon_code'])
            && $order['coupon_code'] != '0'
            && $order['discount_type'] == self::DISCOUNT_TYPE_COUPON
            && $order['coupon_discount_bearer'] == self::BEARER_INHOUSE;

        return $isAdminFundedVendorCoupon ? (float) $order['discount_amount'] : 0.0;
    }

    public static function getVendorShippingShare(object|array $order): float
    {
        $isSellerwiseShipping = $order['seller_is'] == self::SELLER_IS_SELLER && $order['shipping_responsibility'] == self::SHIPPING_SELLERWISE;

        return match (true) {
            $isSellerwiseShipping && ! $order['is_shipping_free'] => (float) $order['shipping_cost'],
            $isSellerwiseShipping && $order['free_delivery_bearer'] == self::BEARER_ADMIN => (float) $order['extra_discount'],
            ! $isSellerwiseShipping && $order['seller_is'] == self::SELLER_IS_SELLER && $order['is_shipping_free'] && $order['free_delivery_bearer'] == self::BEARER_SELLER => -(float) $order['extra_discount'],
            default => 0.0,
        };
    }

    public function getSellerTaxReportSummary(int $sellerId, string $businessModule, Carbon $from, Carbon $to): array
    {
        $summary = $this->sellerTaxReportQuery(sellerId: $sellerId, businessModule: $businessModule, from: $from, to: $to)
            ->selectRaw('COUNT(*) as total_orders, IFNULL(SUM(order_amount),0) as total_order_amount, IFNULL(SUM(tax),0) as total_tax')
            ->first();

        return [
            'total_orders' => (int) $summary->total_orders,
            'total_order_amount' => (float) $summary->total_order_amount,
            'total_tax' => (float) $summary->total_tax,
        ];
    }

    /** @return array<int, int> */
    public function getSellerTaxReportOrderIds(int $sellerId, string $businessModule, Carbon $from, Carbon $to): array
    {
        return $this->sellerTaxReportQuery(sellerId: $sellerId, businessModule: $businessModule, from: $from, to: $to)
            ->pluck('order_id')
            ->all();
    }

    public function getSellerTaxReportList(int $sellerId, string $businessModule, Carbon $from, Carbon $to, int $dataLimit, int $page): LengthAwarePaginator
    {
        return $this->sellerTaxReportQuery(sellerId: $sellerId, businessModule: $businessModule, from: $from, to: $to)
            ->with(['orderTaxes'])
            ->latest('created_at')
            ->paginate(perPage: $dataLimit, page: $page);
    }

    private function sellerTaxReportQuery(int $sellerId, string $businessModule, Carbon $from, Carbon $to): Builder
    {
        return $this->query()
            ->where('seller_is', self::SELLER_IS_SELLER)
            ->where('seller_id', $sellerId)
            ->where('status', self::STATUS_DISBURSE)
            ->whereHasIn('order', fn (Builder $builder) => $builder
                ->businessModule($businessModule)
                ->where('order_status', OrderService::STATUS_DELIVERED)
                ->where('order_type', OrderService::ORDER_TYPE_DEFAULT))
            ->whereBetween('updated_at', [$from, $to]);
    }

    public function updateForEditedOrder(Model $editedOrder): int
    {
        $amounts = self::buildAmounts(order: $editedOrder, commission: (float) $editedOrder['admin_commission']);

        return $this->updateWhere(
            params: [
                'order_id' => $editedOrder['id'],
                'seller_is' => $editedOrder['seller_is'],
                'seller_id' => $editedOrder['seller_id'],
            ],
            data: [
                'order_amount' => $amounts['order_amount'],
                'seller_amount' => $amounts['seller_amount'],
                'admin_commission' => $editedOrder['admin_commission'],
                'delivery_charge' => $editedOrder['shipping_cost'] - $editedOrder['extra_discount'],
                'tax' => $editedOrder['total_tax_amount'],
            ],
        );
    }

    protected function getSummarisedColumns(): array
    {
        return OrderTransactionDailySummaryService::SOURCE_COLUMNS;
    }

    protected function makeFiguresChangedEvent(array $days, array $vendorIds): OrderFiguresChangedEvent
    {
        return new OrderFiguresChangedEvent(transactionDays: $days, vendorIds: $vendorIds);
    }
}
