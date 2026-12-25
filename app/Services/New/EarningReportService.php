<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\OrderEditHistory;
use App\Models\OrderTransaction;
use App\Models\Product;
use App\Models\RefundRequest;
use App\Models\Seller;
use App\Models\SellerWallet;
use App\Services\BaseService;
use App\Traits\ReportFigureCacheTrait;
use App\Traits\ReportPeriodTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class EarningReportService extends BaseService
{
    use ReportFigureCacheTrait;
    use ReportPeriodTrait;

    private const SELLER_IS_ADMIN = 'admin';

    private const SELLER_IS_SELLER = 'seller';

    private const REFUND_STATUS_REFUNDED = 'refunded';

    private const IN_HOUSE_DELIVERY_MAN_SELLER_ID = '0';

    private const ORDER_STATUS_DELIVERED = 'delivered';

    private const ORDER_TYPE_DEFAULT = 'default_type';

    private const COUPON_BEARER_IN_HOUSE = 'inhouse';

    private const DISCOUNT_TYPE_COUPON = 'coupon_discount';

    private const FREE_DELIVERY_BEARER_ADMIN = 'admin';

    private const SHIPPING_RESPONSIBILITY_IN_HOUSE = 'inhouse_shipping';

    private const SHIPPING_RESPONSIBILITY_SELLER_WISE = 'sellerwise_shipping';

    private const COUPON_BEARER_SELLER = 'seller';

    private const FREE_DELIVERY_BEARER_SELLER = 'seller';

    private const DELIVERY_TYPE_SELF = 'self_delivery';

    private const TRANSACTION_STATUS_DISBURSED = 'disburse';

    private const CASH_PAYMENT_METHODS = ['cash', 'cash_on_delivery'];

    private const WALLET_PAYMENT_METHOD = 'pay_by_wallet';

    private const OFFLINE_PAYMENT_METHOD = 'offline_payment';

    private const EDIT_DUE_PAID = 'paid';

    private const EDIT_DUE_CASH_METHOD = 'cash_on_delivery';

    private const EDIT_DUE_WALLET_METHOD = 'wallet';

    private const EDIT_DUE_OFFLINE_METHOD = 'offline_payment';

    private const EDIT_RETURN_STATUS_RETURNED = 'returned';

    public function __construct(
        Order $order,
        private readonly OrderTransaction $orderTransaction,
        private readonly RefundRequest $refundRequest,
        private readonly OrderEditHistory $orderEditHistory,
        private readonly Product $product,
        private readonly Seller $seller,
        private readonly SellerWallet $sellerWallet,
    ) {
        parent::__construct($order);
    }

    private const DELIVERED_ORDERS_INDEX = 'idx_orders_module_status_created_amounts';

    private const IN_HOUSE_PRODUCTS_INDEX = 'idx_products_module_owner_created';

    private const TAX_MODEL_EXCLUDE = 'exclude';

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    protected function query(): Builder
    {
        return parent::query()->businessModule($this->businessModule());
    }

    /** @return array{rows: array<int, array<string, int|float|string>>, summary: array<string, float>} */
    public function getAdminEarningReport(string $dateType, ?string $from = null, ?string $to = null, ?string $asOf = null, ?Collection $orderAmounts = null): array
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to, asOf: $asOf);

        $orderAmounts ??= $this->getAdminOrderAmountsByBucket(period: $period);
        ['deliveryman_incentives' => $deliverymanIncentives, 'taxes' => $taxes, 'refunds' => $refunds, 'refund_taxes' => $refundTaxes] = $this->rememberReportFigures(
            key: 'earning-report.admin-bucket-deductions-with-refund-tax',
            period: $period,
            build: fn (): array => [
                'deliveryman_incentives' => $this->getAdminDeliverymanIncentivesByBucket(period: $period),
                'taxes' => $this->getTaxesByBucket(period: $period, sellerIs: self::SELLER_IS_ADMIN),
                'refunds' => $this->getRefundsByBucket(period: $period, paidBy: self::SELLER_IS_ADMIN),
                'refund_taxes' => $this->getRefundTaxesByBucket(period: $period, paidBy: self::SELLER_IS_ADMIN),
            ],
        );

        $rows = [];
        foreach ($period['buckets'] as $bucket => $duration) {
            $amounts = $orderAmounts->get($bucket);

            $rows[] = $this->buildAdminEarningRow(
                duration: $duration,
                inHouseEarning: (float) ($amounts->in_house_earning ?? 0),
                commissionEarning: (float) ($amounts->commission_earning ?? 0),
                shippingEarning: (float) ($amounts->shipping_earning ?? 0),
                deliverymanIncentive: (float) $deliverymanIncentives->get($bucket, 0),
                discountGiven: (float) ($amounts->discount_given ?? 0),
                vatTax: (float) $taxes->get($bucket, 0),
                refundGiven: (float) $refunds->get($bucket, 0),
                refundTax: (float) $refundTaxes->get($bucket, 0),
            );
        }

        return [
            'rows' => $rows,
            'summary' => $this->summarizeAdminEarningRows(rows: $rows),
        ];
    }

    /** @return array<string, float> */
    public function getAdminPaymentStatistics(string $dateType, ?string $from = null, ?string $to = null): array
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to);

        $orderPayments = (object) $this->rememberReportFigures(
            key: 'earning-report.admin-order-payments',
            period: $period,
            build: fn (): array => (array) $this->getAdminOrderPayments(period: $period),
        );
        $editPayments = $this->getOrderEditPayments(period: $period);

        $cashPayment = (float) $orderPayments->cash_payment + (float) $editPayments->cash_payment;
        $walletPayment = (float) $orderPayments->wallet_payment + (float) $editPayments->wallet_payment;
        $offlinePayment = (float) $orderPayments->offline_payment + (float) $editPayments->offline_payment;
        $digitalPayment = (float) $orderPayments->digital_payment + (float) $editPayments->digital_payment;
        $returnAmount = (float) $editPayments->return_amount;

        return [
            'cash_payment' => $cashPayment,
            'wallet_payment' => $walletPayment,
            'offline_payment' => $offlinePayment,
            'digital_payment' => $digitalPayment,
            'total_payment' => $cashPayment + $walletPayment + $offlinePayment + $digitalPayment - $returnAmount,
            'return_amount' => $returnAmount,
        ];
    }

    private function getAdminOrderPayments(array $period): object
    {
        return $this->deliveredOrdersQuery(period: $period)
            ->forceIndex(self::DELIVERED_ORDERS_INDEX)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN payment_method IN (?, ?) THEN init_order_amount ELSE 0 END), 0) AS cash_payment,
                COALESCE(SUM(CASE WHEN payment_method = ? THEN init_order_amount ELSE 0 END), 0) AS wallet_payment,
                COALESCE(SUM(CASE WHEN payment_method = ? THEN init_order_amount ELSE 0 END), 0) AS offline_payment,
                COALESCE(SUM(CASE WHEN payment_method NOT IN (?, ?, ?, ?) THEN init_order_amount ELSE 0 END), 0) AS digital_payment',
                [
                    ...self::CASH_PAYMENT_METHODS,
                    self::WALLET_PAYMENT_METHOD,
                    self::OFFLINE_PAYMENT_METHOD,
                    ...self::CASH_PAYMENT_METHODS, self::WALLET_PAYMENT_METHOD, self::OFFLINE_PAYMENT_METHOD,
                ]
            )
            ->toBase()
            ->first();
    }

    public function getAverageOrderValue(string $dateType, ?string $from = null, ?string $to = null): float
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to);

        return (float) $this->rememberReportFigures(
            key: 'earning-report.admin-average-order-value',
            period: $period,
            build: fn (): float => (float) $this->deliveredOrdersQuery(period: $period)
                ->forceIndex(self::DELIVERED_ORDERS_INDEX)
                ->where('seller_is', self::SELLER_IS_ADMIN)
                ->avg('order_amount'),
        );
    }

    public function countInHouseProducts(string $dateType, ?string $from = null, ?string $to = null): int
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to);

        return $this->product->newQuery()
            ->forceIndex(self::IN_HOUSE_PRODUCTS_INDEX)
            ->businessModule($this->businessModule())
            ->where('added_by', self::SELLER_IS_ADMIN)
            ->whereBetween('created_at', [$period['start'], $period['end']])
            ->count();
    }

    /** @return array<int, array{duration: int|string, total_earning: float}> */
    public function getVendorEarningChart(string $dateType, ?string $from = null, ?string $to = null, ?Collection $orderAmounts = null): array
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to);

        return $this->rememberReportFigures(
            key: 'earning-report.vendor-chart',
            period: $period,
            build: fn (): array => $this->buildVendorEarningChart(period: $period, orderAmounts: $orderAmounts ?? $this->getVendorOrderAmountsByBucket(period: $period)),
        );
    }

    private function buildVendorEarningChart(array $period, Collection $orderAmounts): array
    {
        $deliverymanIncentives = $this->getVendorDeliverymanIncentivesByBucket(period: $period);
        $taxes = $this->getTaxesByBucket(period: $period, sellerIs: self::SELLER_IS_SELLER);
        $refunds = $this->getRefundsByBucket(period: $period, paidBy: self::SELLER_IS_SELLER);

        $chart = [];
        foreach ($period['buckets'] as $bucket => $duration) {
            $amounts = $orderAmounts->get($bucket);

            $chart[] = [
                'duration' => $duration,
                'total_earning' => (float) ($amounts->vendor_earning ?? 0)
                    + (float) ($amounts->shipping_earning ?? 0)
                    + (float) $taxes->get($bucket, 0)
                    - (float) ($amounts->discount_given ?? 0)
                    - (float) ($amounts->commission_given ?? 0)
                    - (float) $refunds->get($bucket, 0)
                    - (float) $deliverymanIncentives->get($bucket, 0),
            ];
        }

        return $chart;
    }

    /** @return array{rows: array<int, array<string, int|float|string>>, summary: array<string, int|float>} */
    public function getVendorEarningList(string $dateType, ?string $from = null, ?string $to = null, ?string $asOf = null, ?Collection $orderAmounts = null): array
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to, asOf: $asOf);

        return $this->rememberReportFigures(
            key: 'earning-report.vendor-list',
            period: $period,
            build: fn (): array => $this->buildVendorEarningList(period: $period, orderAmounts: $orderAmounts ?? $this->getVendorOrderAmountsBySeller(period: $period)),
        );
    }

    private function buildVendorEarningList(array $period, Collection $orderAmounts): array
    {
        $taxes = $this->getVendorTaxesBySeller(period: $period);
        $refunds = $this->getVendorRefundsBySeller(period: $period);
        $refundOnlySellerIds = $refunds->keys()->diff($orderAmounts->keys());
        $vendorNames = $this->getVendorNames(sellerIds: $orderAmounts->keys()->merge($refundOnlySellerIds)->all());

        $rows = [];
        foreach ($orderAmounts as $sellerId => $amounts) {
            $rows[] = $this->buildVendorEarningRow(
                sellerId: $sellerId,
                vendorName: $vendorNames->get($sellerId, ''),
                earnFromOrder: (float) $amounts->vendor_earning,
                earnFromShipping: (float) $amounts->shipping_earning,
                deliverymanIncentive: (float) $amounts->deliveryman_incentive,
                commissionGiven: (float) $amounts->commission_given,
                discountGiven: $vendorNames->has($sellerId) ? (float) $amounts->discount_given : 0.0,
                taxCollected: (float) $taxes->get($sellerId, 0),
                refundGiven: (float) $refunds->get($sellerId, 0),
            );
        }

        foreach ($refundOnlySellerIds as $sellerId) {
            $rows[] = $this->buildVendorEarningRow(
                sellerId: $sellerId,
                vendorName: $vendorNames->get($sellerId, ''),
                earnFromOrder: 0.0,
                earnFromShipping: 0.0,
                deliverymanIncentive: 0.0,
                commissionGiven: 0.0,
                discountGiven: 0.0,
                taxCollected: (float) $taxes->get($sellerId, 0),
                refundGiven: (float) $refunds->get($sellerId, 0),
            );
        }

        return [
            'rows' => $rows,
            'summary' => $this->summarizeVendorEarningRows(rows: $rows, activeVendorCount: $orderAmounts->count()),
        ];
    }

    /** @return array<string, float> */
    public function getVendorWalletSummary(): array
    {
        $wallet = $this->sellerWallet->newQuery()
            ->selectRaw('COALESCE(SUM(total_earning), 0) AS total_earning, COALESCE(SUM(pending_withdraw), 0) AS pending_withdraw, COALESCE(SUM(withdrawn), 0) AS withdrawn')
            ->toBase()
            ->first();

        return [
            'wallet_amount' => (float) $wallet->total_earning,
            'withdrawable_balance' => (float) $wallet->total_earning - (float) $wallet->pending_withdraw,
            'pending_withdraw' => (float) $wallet->pending_withdraw,
            'already_withdrawn' => (float) $wallet->withdrawn,
        ];
    }

    private function deliveredOrdersQuery(array $period): Builder
    {
        return $this->query()
            ->where('order_status', self::ORDER_STATUS_DELIVERED)
            ->whereBetween('created_at', [$period['start'], $period['end']]);
    }

    private function getAdminOrderAmountsByBucket(array $period): Collection
    {
        $query = $this->deliveredOrdersQuery(period: $period)->selectRaw($this->bucketExpression(period: $period).' AS bucket');

        foreach (self::adminEarningFigureExpressions() as $alias => $expression) {
            $query->selectRaw("COALESCE(SUM({$expression}), 0) AS {$alias}");
        }

        return $query->groupBy('bucket')->toBase()->get()->keyBy('bucket');
    }

    public static function adminEarningFigureExpressions(): array
    {
        $admin = "'".self::SELLER_IS_ADMIN."'";
        $seller = "'".self::SELLER_IS_SELLER."'";
        $couponDiscount = "'".self::DISCOUNT_TYPE_COUPON."'";
        $adminBearer = "'".self::FREE_DELIVERY_BEARER_ADMIN."'";
        $defaultType = "'".self::ORDER_TYPE_DEFAULT."'";

        return [
            'in_house_earning' => "CASE WHEN seller_is = {$admin} THEN
                    COALESCE(order_amount, 0) + COALESCE(refer_and_earn_discount, 0) - COALESCE(total_tax_amount, 0) - COALESCE(shipping_cost, 0)
                    + CASE WHEN discount_type = {$couponDiscount} THEN COALESCE(discount_amount, 0) ELSE 0 END
                    + CASE WHEN free_delivery_bearer = {$adminBearer} AND is_shipping_free <> 0 THEN COALESCE(extra_discount, 0) ELSE 0 END
                ELSE 0 END",
            'commission_earning' => "CASE WHEN seller_is = {$seller} THEN COALESCE(admin_commission, 0) ELSE 0 END",
            'shipping_earning' => "CASE WHEN order_type = {$defaultType} AND (seller_is = {$admin} OR (seller_is = {$seller} AND shipping_responsibility = '".self::SHIPPING_RESPONSIBILITY_IN_HOUSE."')) THEN COALESCE(shipping_cost, 0) ELSE 0 END",
            'discount_given' => "CASE WHEN order_type = {$defaultType} THEN
                    CASE WHEN discount_type = {$couponDiscount} AND (coupon_discount_bearer = '".self::COUPON_BEARER_IN_HOUSE."' OR seller_is = {$admin}) THEN COALESCE(discount_amount, 0) ELSE 0 END
                    + CASE WHEN is_shipping_free = 1 AND free_delivery_bearer = {$adminBearer} THEN COALESCE(extra_discount, 0) ELSE 0 END
                    + COALESCE(refer_and_earn_discount, 0)
                ELSE 0 END",
        ];
    }

    public function getAdminEarningPeriod(string $dateType, ?string $from = null, ?string $to = null): array
    {
        $period = $this->resolvePeriod(dateType: $dateType, from: $from, to: $to);

        return $period + ['bucket_expression' => $this->bucketExpression(period: $period)];
    }

    private function getAdminDeliverymanIncentivesByBucket(array $period): Collection
    {
        return $this->deliveredOrdersQuery(period: $period)
            ->where('order_type', self::ORDER_TYPE_DEFAULT)
            ->whereHasIn('deliveryMan', fn (Builder $query) => $query->where('seller_id', self::IN_HOUSE_DELIVERY_MAN_SELLER_ID))
            ->selectRaw($this->bucketExpression(period: $period).' AS bucket')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN delivery_type = ? AND shipping_responsibility = ? OR seller_is = ? THEN COALESCE(deliveryman_charge, 0) ELSE 0 END), 0) AS amount',
                [self::DELIVERY_TYPE_SELF, self::SHIPPING_RESPONSIBILITY_IN_HOUSE, self::SELLER_IS_ADMIN]
            )
            ->groupBy('bucket')
            ->toBase()
            ->pluck('amount', 'bucket');
    }

    private function getTaxesByBucket(array $period, string $sellerIs): Collection
    {
        return $this->orderTransaction->newQuery()
            ->join('orders', 'orders.id', '=', 'order_transactions.order_id')
            ->where(['order_transactions.status' => self::TRANSACTION_STATUS_DISBURSED, 'order_transactions.seller_is' => $sellerIs])
            ->where('orders.business_module', $this->businessModule())
            ->whereBetween('orders.created_at', [$period['start'], $period['end']])
            ->selectRaw($this->bucketExpression(period: $period, dateColumn: 'orders.created_at').' AS bucket')
            ->selectRaw('COALESCE(SUM(order_transactions.tax), 0) AS amount')
            ->groupBy('bucket')
            ->toBase()
            ->pluck('amount', 'bucket');
    }

    private function getRefundsByBucket(array $period, string $paidBy): Collection
    {
        return $this->refundedQuery(period: $period)
            ->where('orders.seller_is', $paidBy)
            ->selectRaw($this->bucketExpression(period: $period, dateColumn: 'refund_requests.updated_at').' AS bucket')
            ->selectRaw('COALESCE(SUM(refund_requests.amount), 0) AS amount')
            ->groupBy('bucket')
            ->toBase()
            ->pluck('amount', 'bucket');
    }

    private function getRefundTaxesByBucket(array $period, string $paidBy): Collection
    {
        return $this->refundedQuery(period: $period)
            ->join('order_details', 'order_details.id', '=', 'refund_requests.order_details_id')
            ->where('orders.seller_is', $paidBy)
            ->selectRaw($this->bucketExpression(period: $period, dateColumn: 'refund_requests.updated_at').' AS bucket')
            ->selectRaw('COALESCE(SUM(LEAST(refund_requests.amount, CASE WHEN order_details.tax_model = ? THEN COALESCE(order_details.tax, 0) ELSE 0 END)), 0) AS amount', [self::TAX_MODEL_EXCLUDE])
            ->groupBy('bucket')
            ->toBase()
            ->pluck('amount', 'bucket');
    }

    public static function vendorEarningFigureExpressions(): array
    {
        $seller = "'".self::SELLER_IS_SELLER."'";
        $couponDiscount = "'".self::DISCOUNT_TYPE_COUPON."'";
        $inHouseCouponBearer = "'".self::COUPON_BEARER_IN_HOUSE."'";
        $sellerCouponBearer = "'".self::COUPON_BEARER_SELLER."'";
        $sellerDeliveryBearer = "'".self::FREE_DELIVERY_BEARER_SELLER."'";
        $adminDeliveryBearer = "'".self::FREE_DELIVERY_BEARER_ADMIN."'";
        $defaultType = "'".self::ORDER_TYPE_DEFAULT."'";
        $inHouseShipping = "'".self::SHIPPING_RESPONSIBILITY_IN_HOUSE."'";
        $sellerwiseShipping = "'".self::SHIPPING_RESPONSIBILITY_SELLER_WISE."'";
        $selfDelivery = "'".self::DELIVERY_TYPE_SELF."'";
        $sellerFreeDelivery = "CASE WHEN is_shipping_free = 1 AND free_delivery_bearer = {$sellerDeliveryBearer} THEN COALESCE(extra_discount, 0) ELSE 0 END";

        return [
            'order_earning' => "CASE WHEN seller_is = {$seller} THEN
                    COALESCE(order_amount, 0) + COALESCE(refer_and_earn_discount, 0) - COALESCE(total_tax_amount, 0) - COALESCE(shipping_cost, 0)
                    + CASE WHEN discount_type = {$couponDiscount} AND coupon_discount_bearer IN ({$inHouseCouponBearer}, {$sellerCouponBearer}) THEN COALESCE(discount_amount, 0) ELSE 0 END
                    + CASE WHEN is_shipping_free <> 0 AND free_delivery_bearer IN ({$sellerDeliveryBearer}, {$adminDeliveryBearer}) THEN COALESCE(extra_discount, 0) ELSE 0 END
                ELSE 0 END",
            'shipping_earning' => "CASE WHEN order_type = {$defaultType} AND seller_is = {$seller} AND COALESCE(shipping_responsibility, '') <> {$inHouseShipping} THEN COALESCE(shipping_cost, 0) ELSE 0 END",
            'discount_given' => "CASE WHEN order_type = {$defaultType} THEN
                    CASE WHEN discount_type = {$couponDiscount} AND seller_is = {$seller} AND COALESCE(coupon_discount_bearer, '') <> {$inHouseCouponBearer} THEN COALESCE(discount_amount, 0) ELSE 0 END
                    + {$sellerFreeDelivery}
                ELSE 0 END",
            'sellerwise_shipping_earning' => "CASE WHEN order_type = {$defaultType} AND shipping_responsibility = {$sellerwiseShipping} THEN
                    CASE WHEN COALESCE(is_shipping_free, 0) = 0 THEN COALESCE(shipping_cost, 0) WHEN is_shipping_free = 1 THEN COALESCE(extra_discount, 0) ELSE 0 END
                ELSE 0 END",
            'deliveryman_incentive' => "CASE WHEN order_type = {$defaultType} AND delivery_type = {$selfDelivery} AND shipping_responsibility = {$sellerwiseShipping} THEN COALESCE(deliveryman_charge, 0) ELSE 0 END",
            'borne_discount' => "CASE WHEN discount_type = {$couponDiscount} AND coupon_discount_bearer = {$sellerCouponBearer} THEN COALESCE(discount_amount, 0) ELSE 0 END
                + {$sellerFreeDelivery}",
        ];
    }

    private function getVendorOrderAmountsByBucket(array $period): Collection
    {
        $figures = self::vendorEarningFigureExpressions();

        return $this->deliveredOrdersQuery(period: $period)
            ->selectRaw($this->bucketExpression(period: $period).' AS bucket')
            ->selectRaw("COALESCE(SUM({$figures['order_earning']}), 0) AS vendor_earning")
            ->selectRaw('COALESCE(SUM('.self::adminEarningFigureExpressions()['commission_earning'].'), 0) AS commission_given')
            ->selectRaw("COALESCE(SUM({$figures['shipping_earning']}), 0) AS shipping_earning")
            ->selectRaw("COALESCE(SUM({$figures['discount_given']}), 0) AS discount_given")
            ->groupBy('bucket')
            ->toBase()
            ->get()
            ->keyBy('bucket');
    }

    private function getVendorDeliverymanIncentivesByBucket(array $period): Collection
    {
        return $this->deliveredOrdersQuery(period: $period)
            ->where('order_type', self::ORDER_TYPE_DEFAULT)
            ->whereHasIn('deliveryMan', fn (Builder $query) => $query->where('seller_id', '!=', self::IN_HOUSE_DELIVERY_MAN_SELLER_ID))
            ->selectRaw($this->bucketExpression(period: $period).' AS bucket')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN delivery_type = ? AND shipping_responsibility = ? AND seller_is = ? THEN COALESCE(deliveryman_charge, 0) ELSE 0 END), 0) AS amount',
                [self::DELIVERY_TYPE_SELF, self::SHIPPING_RESPONSIBILITY_SELLER_WISE, self::SELLER_IS_SELLER]
            )
            ->groupBy('bucket')
            ->toBase()
            ->pluck('amount', 'bucket');
    }

    private function getVendorOrderAmountsBySeller(array $period): Collection
    {
        $figures = self::vendorEarningFigureExpressions();

        return $this->deliveredOrdersQuery(period: $period)
            ->where('seller_is', self::SELLER_IS_SELLER)
            ->select('seller_id')
            ->selectRaw("COALESCE(SUM({$figures['order_earning']}), 0) AS vendor_earning")
            ->selectRaw('COALESCE(SUM(COALESCE(admin_commission, 0)), 0) AS commission_given')
            ->selectRaw("COALESCE(SUM({$figures['sellerwise_shipping_earning']}), 0) AS shipping_earning")
            ->selectRaw("COALESCE(SUM({$figures['deliveryman_incentive']}), 0) AS deliveryman_incentive")
            ->selectRaw("COALESCE(SUM({$figures['borne_discount']}), 0) AS discount_given")
            ->groupBy('seller_id')
            ->orderByRaw('MAX(created_at) DESC')
            ->toBase()
            ->get()
            ->keyBy('seller_id');
    }

    private function getVendorTaxesBySeller(array $period): Collection
    {
        return $this->orderTransaction->newQuery()
            ->where(['status' => self::TRANSACTION_STATUS_DISBURSED, 'seller_is' => self::SELLER_IS_SELLER])
            ->whereHasIn('order', fn (Builder $query) => $query->businessModule($this->businessModule()))
            ->whereBetween('created_at', [$period['start'], $period['end']])
            ->selectRaw('seller_id, COALESCE(SUM(tax), 0) AS amount')
            ->groupBy('seller_id')
            ->toBase()
            ->pluck('amount', 'seller_id');
    }

    private function getVendorRefundsBySeller(array $period): Collection
    {
        return $this->refundedQuery(period: $period)
            ->where('orders.seller_is', self::SELLER_IS_SELLER)
            ->selectRaw('orders.seller_id AS payer_id, COALESCE(SUM(refund_requests.amount), 0) AS amount')
            ->groupBy('orders.seller_id')
            ->orderByRaw('MAX(refund_requests.updated_at) DESC')
            ->toBase()
            ->pluck('amount', 'payer_id');
    }

    private function refundedQuery(array $period): Builder
    {
        return $this->refundRequest->newQuery()
            ->join('orders', 'orders.id', '=', 'refund_requests.order_id')
            ->where('orders.business_module', $this->businessModule())
            ->where('refund_requests.status', self::REFUND_STATUS_REFUNDED)
            ->whereBetween('refund_requests.updated_at', [$period['start'], $period['end']]);
    }

    private function getVendorNames(array $sellerIds): Collection
    {
        return $this->seller->newQuery()
            ->whereIn('id', $sellerIds)
            ->toBase()
            ->get(['id', 'f_name', 'l_name'])
            ->mapWithKeys(fn (object $seller): array => [$seller->id => $seller->f_name.' '.$seller->l_name]);
    }

    private function getOrderEditPayments(array $period): object
    {
        return $this->orderEditHistory->newQuery()
            ->whereIn('order_id', $this->deliveredOrdersQuery(period: $period)->select('id'))
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN order_due_payment_status = ? AND order_due_payment_method = ? THEN order_due_amount ELSE 0 END), 0) AS cash_payment,
                COALESCE(SUM(CASE WHEN order_due_payment_status = ? AND order_due_payment_method = ? THEN order_due_amount ELSE 0 END), 0) AS wallet_payment,
                COALESCE(SUM(CASE WHEN order_due_payment_status = ? AND order_due_payment_method = ? THEN order_due_amount ELSE 0 END), 0) AS offline_payment,
                COALESCE(SUM(CASE WHEN order_due_payment_status = ? AND order_due_payment_method <> '' AND order_due_payment_method NOT IN (?, ?, ?) THEN order_due_amount ELSE 0 END), 0) AS digital_payment,
                COALESCE(SUM(CASE WHEN order_return_payment_status = ? THEN order_return_amount ELSE 0 END), 0) AS return_amount",
                [
                    self::EDIT_DUE_PAID, self::EDIT_DUE_CASH_METHOD,
                    self::EDIT_DUE_PAID, self::EDIT_DUE_WALLET_METHOD,
                    self::EDIT_DUE_PAID, self::EDIT_DUE_OFFLINE_METHOD,
                    self::EDIT_DUE_PAID, self::EDIT_DUE_CASH_METHOD, self::EDIT_DUE_WALLET_METHOD, self::EDIT_DUE_OFFLINE_METHOD,
                    self::EDIT_RETURN_STATUS_RETURNED,
                ]
            )
            ->toBase()
            ->first();
    }

    /** @return array<string, int|float|string> */
    private function buildAdminEarningRow(
        int|string $duration,
        float $inHouseEarning,
        float $commissionEarning,
        float $shippingEarning,
        float $deliverymanIncentive,
        float $discountGiven,
        float $vatTax,
        float $refundGiven,
        float $refundTax,
    ): array {
        return [
            'duration' => $duration,
            'in_house_earning' => $inHouseEarning,
            'commission_earning' => $commissionEarning,
            'earn_from_shipping' => $shippingEarning,
            'deliveryman_incentive' => $deliverymanIncentive,
            'discount_given' => $discountGiven,
            'vat_tax' => $vatTax,
            'refund_given' => $refundGiven,
            'refund_tax' => $refundTax,
            'total_earning' => $inHouseEarning + $commissionEarning + $shippingEarning + $vatTax - $discountGiven - $refundGiven - $deliverymanIncentive,
        ];
    }

    /** @return array<string, float> */
    private function summarizeAdminEarningRows(array $rows): array
    {
        $rows = collect($rows);

        return [
            'total_earning' => (float) $rows->sum('total_earning'),
            'total_in_house_earning' => (float) $rows->sum('in_house_earning'),
            'total_commission' => (float) $rows->sum('commission_earning'),
            'total_shipping_earning' => (float) $rows->sum('earn_from_shipping'),
            'total_deliveryman_incentive' => (float) $rows->sum('deliveryman_incentive'),
            'total_refund_given' => (float) $rows->sum('refund_given'),
            'total_refund_tax' => (float) $rows->sum('refund_tax'),
            'total_earning_before_discounts' => (float) $rows->sum(fn (array $row): float => $row['in_house_earning'] - $row['refund_given'] + $row['refund_tax'] + $row['commission_earning'] + $row['earn_from_shipping']),
        ];
    }

    /** @return array<string, int|float|string> */
    private function buildVendorEarningRow(
        int|string $sellerId,
        string $vendorName,
        float $earnFromOrder,
        float $earnFromShipping,
        float $deliverymanIncentive,
        float $commissionGiven,
        float $discountGiven,
        float $taxCollected,
        float $refundGiven,
    ): array {
        return [
            'vendor_id' => $sellerId,
            'vendor_info' => $vendorName,
            'earn_from_order' => $earnFromOrder,
            'earn_from_shipping' => $earnFromShipping,
            'deliveryman_incentive' => $deliverymanIncentive,
            'commission_given' => $commissionGiven,
            'discount_given' => $discountGiven,
            'tax_collected' => $taxCollected,
            'refund_given' => $refundGiven,
            'total_earning' => $earnFromOrder + $earnFromShipping + $taxCollected - $discountGiven - $refundGiven - $commissionGiven - $deliverymanIncentive,
        ];
    }

    /** @return array<string, int|float> */
    private function summarizeVendorEarningRows(array $rows, int $activeVendorCount): array
    {
        $rows = collect($rows);
        $activeVendorEarning = (float) $rows->take($activeVendorCount)->sum('total_earning');

        return [
            'total_earning' => (float) $rows->sum('total_earning'),
            'active_vendor_count' => $activeVendorCount,
            'average_vendor_revenue' => $activeVendorCount > 0 ? $activeVendorEarning / $activeVendorCount : 0.0,
        ];
    }
}
