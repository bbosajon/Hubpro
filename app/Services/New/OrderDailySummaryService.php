<?php

namespace App\Services\New;

use App\Models\OrderDailySummary;
use App\Services\BaseService;
use App\Traits\DailySummaryTrait;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrderDailySummaryService extends BaseService
{
    use DailySummaryTrait;

    public const SOURCE_COLUMNS = ['business_module', 'seller_is', 'seller_id', 'order_status', 'payment_status', 'order_amount', 'created_at', 'total_tax_amount', 'shipping_cost', 'discount_amount', 'extra_discount', 'extra_discount_type', 'coupon_code', 'is_guest', 'customer_id', 'admin_commission', 'refer_and_earn_discount', 'discount_type', 'free_delivery_bearer', 'is_shipping_free', 'order_type', 'shipping_responsibility', 'coupon_discount_bearer', 'delivery_type', 'deliveryman_charge', 'payment_method', 'init_order_amount'];

    public const SOURCE_LINE_COLUMNS = ['order_id', 'product_id', 'seller_id', 'product_details', 'qty', 'price', 'discount', 'tax', 'tax_model', 'refund_request', 'campaign_id'];

    public const SOURCE_REFUND_COLUMNS = ['order_id', 'status', 'amount'];

    public const FIGURE_COLUMNS = ['order_count', 'order_amount', 'refund_amount', 'tax_amount', 'shipping_amount', 'discount_amount', 'coupon_order_count', 'coupon_discount_amount', 'customer_order_count', 'item_line_count', 'item_order_count', 'item_quantity', 'item_amount', 'refunded_item_amount', 'item_discount_order_count', 'item_discount_amount', 'campaign_item_amount', 'admin_in_house_earning', 'admin_commission_earning', 'admin_shipping_earning', 'admin_discount_given', 'vendor_order_earning', 'vendor_shipping_earning', 'vendor_discount_given', 'vendor_sellerwise_shipping_earning', 'vendor_deliveryman_incentive', 'vendor_borne_discount', 'accepted_refund_count', 'accepted_refund_order_count', 'referral_discount', 'cash_payment', 'wallet_payment', 'offline_payment', 'digital_payment', 'vendor_sale_earning', 'expense_order_count', 'expense_referral_discount', 'expense_free_shipping_discount', 'expense_inhouse_coupon_discount', 'expense_admin_seller_coupon_discount', 'expense_admin_other_coupon_discount'];

    public const LAST_ORDER_COLUMN = 'vendor_last_order_at';

    public const HAS_KEPT_LINE_CONDITION = 'EXISTS (SELECT 1 FROM order_details WHERE order_details.order_id = orders.id AND order_details.refund_request NOT IN ('.OrderDetailService::REFUND_REQUEST_APPROVED.', '.OrderDetailService::REFUND_REQUEST_REFUNDED.'))';

    public const COUPON_ORDER_CONDITION = "orders.coupon_code IS NOT NULL AND orders.coupon_code NOT IN ('0', '') AND ".self::HAS_KEPT_LINE_CONDITION;

    public const CUSTOMER_ORDER_CONDITION = 'orders.is_guest = 0 AND orders.customer_id > 0';

    public const EXTRA_DISCOUNT_TYPE_PERCENT = 'percent';

    private const FILTER_COLUMNS = ['business_module', 'seller_is', 'seller_id', 'order_status', 'payment_status'];

    private const SELLER_PAYMENT_DATE_INDEX = 'order_daily_summaries_seller_payment_date_index';

    public function __construct(OrderDailySummary $orderDailySummary)
    {
        parent::__construct($orderDailySummary);
    }

    public function sumOrderAmounts(string|CarbonInterface $from, string|CarbonInterface $until, string $bucket, array $filters): Collection
    {
        $filters = array_intersect_key($filters, array_flip(self::FILTER_COLUMNS));

        return $this->sumPeriodAmounts(
            summaryQuery: $this->query()->toBase()->where($filters)->when($this->isEverySellerOfTypeRead(filters: $filters), fn (QueryBuilder $query) => $query->forceIndex(self::SELLER_PAYMENT_DATE_INDEX)),
            summaryAmountColumn: 'order_amount',
            sourceQuery: DB::table('orders')->where($filters),
            sourceAmountColumn: 'order_amount',
            sourceCreatedAtColumn: 'created_at',
            from: $from,
            until: $until,
            bucket: $bucket,
        );
    }

    public function getOrderCountResolver(): Closure
    {
        return fn (array $filters): int => $this->countOrders(filters: $filters);
    }

    public function getSellerOrderCountResolver(): Closure
    {
        return fn (array $sellerIds, array $filters): array => $this->countOrdersBySellers(sellerIds: $sellerIds, filters: $filters);
    }

    public function countOrders(array $filters): int
    {
        $filters = array_intersect_key($filters, array_flip(self::FILTER_COLUMNS));

        return array_sum($this->sumAllTimeFigure(
            summaryQuery: $this->query()->toBase()->where($filters),
            summaryFigure: 'order_count',
            sourceQuery: DB::table('orders')->where($filters),
            sourceFigure: 'COUNT(*)',
            sourceCreatedAtColumn: 'created_at',
        ));
    }

    /**
     * @return array<int, int>
     */
    public function countOrdersBySellers(array $sellerIds, array $filters): array
    {
        $sellerIds = array_values(array_unique(array_map(intval(...), $sellerIds)));
        $filters = array_intersect_key($filters, array_flip(self::FILTER_COLUMNS));
        unset($filters['seller_id']);

        if ($sellerIds === []) {
            return [];
        }

        $counts = $this->sumAllTimeFigure(
            summaryQuery: $this->query()->toBase()->where($filters)->whereIn('seller_id', $sellerIds),
            summaryFigure: 'order_count',
            sourceQuery: DB::table('orders')->where($filters)->whereIn('seller_id', $sellerIds),
            sourceFigure: 'COUNT(*)',
            sourceCreatedAtColumn: 'created_at',
            groupColumn: 'seller_id',
        );

        return array_map(fn (int $sellerId): int => $counts[$sellerId] ?? 0, array_combine($sellerIds, $sellerIds));
    }

    public function getFirstSourceDay(): ?string
    {
        $firstCreatedAt = DB::table('orders')->where('created_at', '>=', self::EARLIEST_SUMMARY_DAY)->min('created_at');

        return $firstCreatedAt === null ? null : substr((string) $firstCreatedAt, 0, 10);
    }

    protected function getSourceRowsBetween(string $fromDay, string $untilDay): array
    {
        $acceptedLine = 'order_details.refund_request IN ('.implode(', ', OrderDetailService::REFUND_REQUESTS_ACCEPTED).')';
        $keptLine = 'order_details.refund_request NOT IN ('.implode(', ', OrderDetailService::REFUND_REQUESTS_ACCEPTED).')';
        $lineAmount = 'order_details.price * order_details.qty - order_details.discount';
        $acceptedRefund = "'".RefundRequestService::STATUS_APPROVED."', '".RefundRequestService::STATUS_REFUNDED."'";
        $periodOrderIds = 'SELECT orders.id FROM orders WHERE orders.created_at >= ? AND orders.created_at < ?';

        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT DATE(orders.created_at) AS summary_date, orders.business_module, COALESCE(orders.seller_is, '') AS seller_is, COALESCE(orders.seller_id, 0) AS seller_id,
                orders.order_status, orders.payment_status, COUNT(*) AS order_count, SUM(orders.order_amount) AS order_amount,
                COALESCE(SUM(COALESCE(refunds.amount, 0)), 0) AS refund_amount,
                COALESCE(SUM(COALESCE(refunds.refund_count, 0)), 0) AS accepted_refund_count,
                SUM(CASE WHEN refunds.order_id IS NULL THEN 0 ELSE 1 END) AS accepted_refund_order_count,
                COALESCE(SUM(GREATEST(orders.total_tax_amount, COALESCE(order_lines.excluded_tax, 0))), 0) AS tax_amount,
                COALESCE(SUM(orders.shipping_cost), 0) AS shipping_amount,
                COALESCE(SUM(orders.discount_amount + CASE WHEN orders.extra_discount_type = '".self::EXTRA_DISCOUNT_TYPE_PERCENT."' THEN GREATEST(COALESCE(order_lines.goods, 0) - orders.discount_amount, 0) * orders.extra_discount / 100 ELSE orders.extra_discount END), 0) AS discount_amount,
                SUM(CASE WHEN ".self::COUPON_ORDER_CONDITION.' THEN 1 ELSE 0 END) AS coupon_order_count,
                COALESCE(SUM(CASE WHEN '.self::COUPON_ORDER_CONDITION.' THEN orders.discount_amount ELSE 0 END), 0) AS coupon_discount_amount,
                SUM(CASE WHEN '.self::CUSTOMER_ORDER_CONDITION.' THEN 1 ELSE 0 END) AS customer_order_count,
                COALESCE(SUM(order_lines.item_line_count), 0) AS item_line_count,
                SUM(CASE WHEN order_lines.item_line_count > 0 THEN 1 ELSE 0 END) AS item_order_count,
                COALESCE(SUM(order_lines.item_quantity), 0) AS item_quantity,
                COALESCE(SUM(order_lines.item_amount), 0) AS item_amount,
                COALESCE(SUM(order_lines.refunded_item_amount), 0) AS refunded_item_amount,
                SUM(CASE WHEN order_lines.item_discount_line_count > 0 THEN 1 ELSE 0 END) AS item_discount_order_count,
                COALESCE(SUM(order_lines.item_discount_amount), 0) AS item_discount_amount,
                COALESCE(SUM(order_lines.campaign_item_amount), 0) AS campaign_item_amount,
                '.$this->adminEarningColumns().',
                '.$this->vendorEarningColumns().',
                '.$this->reportFigureColumns().',
                MAX(orders.created_at) AS '.self::LAST_ORDER_COLUMN.'
             FROM orders
             LEFT JOIN (
                SELECT order_details.order_id,
                    SUM(CASE WHEN order_details.tax_model = \''.OrderDetailService::TAX_MODEL_EXCLUDE."' THEN order_details.tax ELSE 0 END) AS excluded_tax,
                    SUM({$lineAmount}) AS goods,
                    SUM(CASE WHEN {$keptLine} THEN 1 ELSE 0 END) AS item_line_count,
                    SUM(CASE WHEN {$keptLine} THEN order_details.qty ELSE 0 END) AS item_quantity,
                    SUM(CASE WHEN {$keptLine} THEN {$lineAmount} ELSE 0 END) AS item_amount,
                    SUM(CASE WHEN {$acceptedLine} THEN {$lineAmount} ELSE 0 END) AS refunded_item_amount,
                    SUM(CASE WHEN {$keptLine} AND order_details.discount > 0 THEN 1 ELSE 0 END) AS item_discount_line_count,
                    SUM(CASE WHEN {$keptLine} AND order_details.discount > 0 THEN order_details.discount ELSE 0 END) AS item_discount_amount,
                    SUM(CASE WHEN {$keptLine} AND order_details.campaign_id IS NOT NULL THEN {$lineAmount} ELSE 0 END) AS campaign_item_amount
                FROM order_details
                WHERE order_details.order_id IN ({$periodOrderIds})
                GROUP BY order_details.order_id
             ) AS order_lines ON order_lines.order_id = orders.id
             LEFT JOIN (
                SELECT refund_requests.order_id, SUM(refund_requests.amount) AS amount, COUNT(*) AS refund_count
                FROM refund_requests
                WHERE refund_requests.status IN ({$acceptedRefund}) AND refund_requests.order_id IN ({$periodOrderIds})
                GROUP BY refund_requests.order_id
             ) AS refunds ON refunds.order_id = orders.id
             WHERE orders.created_at >= ? AND orders.created_at < ?
             GROUP BY DATE(orders.created_at), orders.business_module, COALESCE(orders.seller_is, ''), COALESCE(orders.seller_id, 0), orders.order_status, orders.payment_status",
            [$fromDay, $untilDay, $fromDay, $untilDay, $fromDay, $untilDay],
        ));
    }

    private function adminEarningColumns(): string
    {
        return implode(', ', array_map(
            fn (string $alias, string $expression): string => "COALESCE(SUM({$expression}), 0) AS admin_{$alias}",
            array_keys(EarningReportService::adminEarningFigureExpressions()),
            EarningReportService::adminEarningFigureExpressions(),
        ));
    }

    private function vendorEarningColumns(): string
    {
        return implode(', ', array_map(
            fn (string $alias, string $expression): string => "COALESCE(SUM({$expression}), 0) AS vendor_{$alias}",
            array_keys(EarningReportService::vendorEarningFigureExpressions()),
            EarningReportService::vendorEarningFigureExpressions(),
        ));
    }

    private function reportFigureColumns(): string
    {
        return implode(', ', array_map(
            fn (string $column, string $expression): string => "COALESCE(SUM({$expression}), 0) AS {$column}",
            array_keys(self::reportFigureExpressions()),
            self::reportFigureExpressions(),
        ));
    }

    public static function reportFigureExpressions(): array
    {
        $expenseFigures = array_combine(
            array_map(fn (string $alias): string => "expense_{$alias}", array_keys(ExpenseTransactionReportService::expenseFigureExpressions())),
            ExpenseTransactionReportService::expenseFigureExpressions(),
        );

        return [
            ...OrderReportService::orderFigureExpressions(),
            'vendor_sale_earning' => VendorSaleReportService::saleEarningExpression(),
            ...$expenseFigures,
        ];
    }

    private function isEverySellerOfTypeRead(array $filters): bool
    {
        return isset($filters['seller_is'], $filters['payment_status']) && ! isset($filters['seller_id']) && ! isset($filters['business_module']);
    }

    protected function dayMarkerRow(): array
    {
        return ['seller_id' => 0, 'order_status' => '', 'payment_status' => '', ...array_fill_keys(self::FIGURE_COLUMNS, 0), self::LAST_ORDER_COLUMN => null];
    }
}
