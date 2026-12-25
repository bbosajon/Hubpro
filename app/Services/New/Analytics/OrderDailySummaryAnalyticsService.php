<?php

namespace App\Services\New\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Services\New\EarningReportService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderReportService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Traits\AnalyticsFigureCacheTrait;
use App\Traits\AnalyticsParticipantSalesTrait;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrderDailySummaryAnalyticsService extends OrderDailySummaryService
{
    use AnalyticsFigureCacheTrait;
    use AnalyticsParticipantSalesTrait;
    use ComparablePeriodTrait;

    private const STORE_KEY_EXPRESSION = "CASE WHEN seller_is = 'admin' THEN 'admin' ELSE CAST(seller_id AS CHAR) END";

    private const KEPT_LINES_OF_ORDER = 'FROM order_details WHERE order_details.order_id = orders.id AND order_details.refund_request NOT IN ('.OrderDetailService::REFUND_REQUEST_APPROVED.', '.OrderDetailService::REFUND_REQUEST_REFUNDED.')';

    private const LINE_AMOUNT = 'order_details.price * order_details.qty - order_details.discount';

    private const FIGURE_ORDERS = 'orders';

    private const FIGURE_SALES = 'sales';

    private const FIGURE_TAX = 'tax';

    private const FIGURE_SHIPPING = 'shipping';

    private const FIGURE_DISCOUNTS = 'discounts';

    private const FIGURE_REFUNDS = 'refunds';

    private const FIGURE_COUPON_ORDERS = 'coupon_orders';

    private const FIGURE_COUPON_DISCOUNT = 'coupon_discount';

    private const FIGURE_CUSTOMER_ORDERS = 'customer_orders';

    private const FIGURE_ITEM_LINES = 'item_lines';

    private const FIGURE_ITEM_ORDERS = 'item_orders';

    private const FIGURE_ITEM_QUANTITY = 'item_quantity';

    private const FIGURE_REFUNDED_ITEMS = 'refunded_items';

    private const FIGURE_ITEM_DISCOUNT_ORDERS = 'item_discount_orders';

    private const FIGURE_ITEM_DISCOUNT = 'item_discount';

    private const FIGURE_CAMPAIGN_ITEMS = 'campaign_items';

    private const FIGURES = [
        self::FIGURE_ORDERS => ['summary' => 'SUM(order_count)', 'source' => 'COUNT(*)'],
        self::FIGURE_SALES => ['summary' => 'SUM(order_amount - refund_amount)', 'source' => 'COALESCE(SUM(orders.order_amount - '.OrderService::ACCEPTED_REFUND_AMOUNT_EXPRESSION.'), 0)'],
        self::FIGURE_TAX => ['summary' => 'SUM(tax_amount)', 'source' => 'COALESCE(SUM(GREATEST(orders.total_tax_amount, '.OrderAnalyticsService::EXCLUDED_LINE_TAX_EXPRESSION.')), 0)'],
        self::FIGURE_SHIPPING => ['summary' => 'SUM(shipping_amount)', 'source' => 'COALESCE(SUM(orders.shipping_cost), 0)'],
        self::FIGURE_DISCOUNTS => ['summary' => 'SUM(discount_amount)', 'source' => 'COALESCE(SUM(orders.discount_amount + '.OrderAnalyticsService::EXTRA_DISCOUNT_AMOUNT_EXPRESSION.'), 0)'],
        self::FIGURE_REFUNDS => ['summary' => 'SUM(refund_amount)', 'source' => 'COALESCE(SUM('.OrderService::ACCEPTED_REFUND_AMOUNT_EXPRESSION.'), 0)'],
        self::FIGURE_COUPON_ORDERS => ['summary' => 'SUM(coupon_order_count)', 'source' => 'COALESCE(SUM(CASE WHEN '.self::COUPON_ORDER_CONDITION.' THEN 1 ELSE 0 END), 0)'],
        self::FIGURE_COUPON_DISCOUNT => ['summary' => 'SUM(coupon_discount_amount)', 'source' => 'COALESCE(SUM(CASE WHEN '.self::COUPON_ORDER_CONDITION.' THEN orders.discount_amount ELSE 0 END), 0)'],
        self::FIGURE_CUSTOMER_ORDERS => ['summary' => 'SUM(customer_order_count)', 'source' => 'COALESCE(SUM(CASE WHEN '.self::CUSTOMER_ORDER_CONDITION.' THEN 1 ELSE 0 END), 0)'],
        self::FIGURE_ITEM_LINES => ['summary' => 'SUM(item_line_count)', 'source' => 'COALESCE(SUM((SELECT COUNT(*) '.self::KEPT_LINES_OF_ORDER.')), 0)'],
        self::FIGURE_ITEM_ORDERS => ['summary' => 'SUM(item_order_count)', 'source' => 'COALESCE(SUM(EXISTS (SELECT 1 '.self::KEPT_LINES_OF_ORDER.')), 0)'],
        self::FIGURE_ITEM_QUANTITY => ['summary' => 'SUM(item_quantity)', 'source' => 'COALESCE(SUM((SELECT SUM(order_details.qty) '.self::KEPT_LINES_OF_ORDER.')), 0)'],
        self::FIGURE_REFUNDED_ITEMS => ['summary' => 'SUM(refunded_item_amount)', 'source' => 'COALESCE(SUM((SELECT SUM('.self::LINE_AMOUNT.') FROM order_details WHERE order_details.order_id = orders.id AND order_details.refund_request IN ('.OrderDetailService::REFUND_REQUEST_APPROVED.', '.OrderDetailService::REFUND_REQUEST_REFUNDED.'))), 0)'],
        self::FIGURE_ITEM_DISCOUNT_ORDERS => ['summary' => 'SUM(item_discount_order_count)', 'source' => 'COALESCE(SUM(EXISTS (SELECT 1 '.self::KEPT_LINES_OF_ORDER.' AND order_details.discount > 0)), 0)'],
        self::FIGURE_ITEM_DISCOUNT => ['summary' => 'SUM(item_discount_amount)', 'source' => 'COALESCE(SUM((SELECT SUM(order_details.discount) '.self::KEPT_LINES_OF_ORDER.' AND order_details.discount > 0)), 0)'],
        self::FIGURE_CAMPAIGN_ITEMS => ['summary' => 'SUM(campaign_item_amount)', 'source' => 'COALESCE(SUM((SELECT SUM('.self::LINE_AMOUNT.') '.self::KEPT_LINES_OF_ORDER.' AND order_details.campaign_id IS NOT NULL)), 0)'],
    ];

    public function getSalesSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $row = $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_ORDERS, self::FIGURE_SALES], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);

        return ['total_sales' => (float) $row[self::FIGURE_SALES], 'total_orders' => (int) $row[self::FIGURE_ORDERS]];
    }

    public function getSalesAmountParts(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $row = $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_TAX, self::FIGURE_SHIPPING, self::FIGURE_DISCOUNTS, self::FIGURE_REFUNDS], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);

        return ['tax' => (float) $row[self::FIGURE_TAX], 'shipping' => (float) $row[self::FIGURE_SHIPPING], 'discounts' => (float) $row[self::FIGURE_DISCOUNTS], 'refunds' => (float) $row[self::FIGURE_REFUNDS]];
    }

    public function getCouponRedemptionSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $row = $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_COUPON_ORDERS, self::FIGURE_COUPON_DISCOUNT], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);

        return ['redeemed' => (int) $row[self::FIGURE_COUPON_ORDERS], 'discount' => (float) $row[self::FIGURE_COUPON_DISCOUNT]];
    }

    public function getQuantitySold(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): int
    {
        return (int) $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_ITEM_QUANTITY], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)[self::FIGURE_ITEM_QUANTITY];
    }

    public function getAcceptedRefundLineAmount(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): float
    {
        return (float) $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_REFUNDED_ITEMS], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)[self::FIGURE_REFUNDED_ITEMS];
    }

    public function countSoldLines(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): int
    {
        return (int) $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_ITEM_LINES], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)[self::FIGURE_ITEM_LINES];
    }

    public function countOrdersWithSoldLines(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): int
    {
        return (int) $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_ITEM_ORDERS], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs)[self::FIGURE_ITEM_ORDERS];
    }

    public function getProductDiscountSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $row = $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_ITEM_DISCOUNT_ORDERS, self::FIGURE_ITEM_DISCOUNT], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);

        return ['redeemed' => (int) $row[self::FIGURE_ITEM_DISCOUNT_ORDERS], 'discount' => (float) $row[self::FIGURE_ITEM_DISCOUNT]];
    }

    public function getCampaignSalesTotal(CarbonInterface $from, CarbonInterface $to, ?int $sellerId = null, ?string $sellerIs = null): float
    {
        return (float) $this->salesTotals(from: $from, to: $to, figures: [self::FIGURE_CAMPAIGN_ITEMS], businessModule: null, sellerId: $sellerId, sellerIs: $sellerIs)[self::FIGURE_CAMPAIGN_ITEMS];
    }

    public function getSalesTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->bucketGroup(interval: $interval), figures: [self::FIGURE_ORDERS, self::FIGURE_SALES], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, statuses: OrderAnalyticsService::salesStatuses(), canReadSummary: $this->isSummarisedInterval(interval: $interval));

        return $this->keyedFigures(rows: $rows, key: 'bucket', map: fn (array $row): array => ['sales' => (float) $row[self::FIGURE_SALES], 'orders' => (int) $row[self::FIGURE_ORDERS]]);
    }

    public function getVendorSalesTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->bucketGroup(interval: $interval), figures: [self::FIGURE_SALES], businessModule: $businessModule, statuses: OrderAnalyticsService::salesStatuses(), sellerIs: OrderService::SELLER_IS_SELLER, canReadSummary: $this->isSummarisedInterval(interval: $interval));
        $trend = $this->keyedFigures(rows: $rows, key: 'bucket', map: fn (array $row): float => (float) $row[self::FIGURE_SALES]);

        foreach ($this->vendorParticipantSales(from: $from, to: $to, businessModule: $businessModule) as $sale) {
            $bucket = $this->intervalKey(date: Carbon::parse($sale['at']), interval: $interval);
            $trend[$bucket] = ($trend[$bucket] ?? 0.0) + $sale['amount'];
        }

        return $trend;
    }

    public function getCustomerOrderTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?string $orderStatus = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->bucketGroup(interval: $interval), figures: [self::FIGURE_CUSTOMER_ORDERS], businessModule: $businessModule, statuses: $orderStatus === null ? null : [$orderStatus], canReadSummary: $this->isSummarisedInterval(interval: $interval));
        $trend = $this->keyedFigures(rows: array_filter($rows, fn (array $row): bool => (int) $row[self::FIGURE_CUSTOMER_ORDERS] > 0), key: 'bucket', map: fn (array $row): int => (int) $row[self::FIGURE_CUSTOMER_ORDERS]);

        foreach ($orderStatus === null ? $this->participantSales(from: $from, to: $to, businessModule: $businessModule) : [] as $sale) {
            $bucket = $this->intervalKey(date: Carbon::parse($sale['at']), interval: $interval);
            $trend[$bucket] = ($trend[$bucket] ?? 0) + 1;
        }

        return $trend;
    }

    public function getSalesByModule(CarbonInterface $from, CarbonInterface $to, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->columnGroup(column: 'business_module'), figures: [self::FIGURE_ORDERS, self::FIGURE_SALES], sellerId: $sellerId, sellerIs: $sellerIs, statuses: OrderAnalyticsService::salesStatuses());

        return $this->keyedFigures(rows: $rows, key: 'business_module', map: fn (array $row): array => ['sales' => (float) $row[self::FIGURE_SALES], 'orders' => (int) $row[self::FIGURE_ORDERS]]);
    }

    public function getSalesByStore(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?string $sellerIs = null): array
    {
        $rows = array_filter(
            $this->periodFigures(from: $from, to: $to, groups: $this->storeGroup(), figures: [self::FIGURE_ORDERS, self::FIGURE_SALES], businessModule: $businessModule, statuses: OrderAnalyticsService::salesStatuses(), sellerIs: $sellerIs),
            fn (array $row): bool => (float) $row[self::FIGURE_SALES] > 0,
        );
        usort($rows, fn (array $first, array $second): int => (float) $second[self::FIGURE_SALES] <=> (float) $first[self::FIGURE_SALES]);
        $stores = $this->keyedFigures(rows: $rows, key: 'store_key', map: fn (array $row): array => ['sales' => (float) $row[self::FIGURE_SALES], 'orders' => (int) $row[self::FIGURE_ORDERS]]);

        foreach ($this->participantSales(from: $from, to: $to, businessModule: $businessModule, sellerIs: $sellerIs) as $sale) {
            if ($sale['store_key'] === null) {
                continue;
            }

            $stores[$sale['store_key']] ??= ['sales' => 0.0, 'orders' => 0];
            $stores[$sale['store_key']]['sales'] += $sale['amount'];
            $stores[$sale['store_key']]['orders']++;
        }

        uasort($stores, fn (array $first, array $second): int => $second['sales'] <=> $first['sales']);

        return $stores;
    }

    public function getStatusCountsBetween(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->columnGroup(column: 'order_status'), figures: [self::FIGURE_ORDERS], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs);

        return $this->keyedFigures(rows: $rows, key: 'order_status', map: fn (array $row): int => (int) $row[self::FIGURE_ORDERS]);
    }

    public function getOrderCountTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->bucketGroup(interval: $interval), figures: [self::FIGURE_ORDERS], businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, canReadSummary: $this->isSummarisedInterval(interval: $interval));

        return $this->keyedFigures(rows: $rows, key: 'bucket', map: fn (array $row): int => (int) $row[self::FIGURE_ORDERS]);
    }

    public function getOrderCountsByModule(CarbonInterface $from, CarbonInterface $to, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->columnGroup(column: 'business_module'), figures: [self::FIGURE_ORDERS], sellerId: $sellerId, sellerIs: $sellerIs);

        return $this->keyedFigures(rows: $rows, key: 'business_module', map: fn (array $row): int => (int) $row[self::FIGURE_ORDERS]);
    }

    public function getOrderCountsByStore(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?string $sellerIs = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: $this->storeGroup(), figures: [self::FIGURE_ORDERS], businessModule: $businessModule, sellerIs: $sellerIs);
        usort($rows, fn (array $first, array $second): int => (int) $second[self::FIGURE_ORDERS] <=> (int) $first[self::FIGURE_ORDERS]);

        return $this->keyedFigures(rows: $rows, key: 'store_key', map: fn (array $row): int => (int) $row[self::FIGURE_ORDERS]);
    }

    public function getAdminEarningAmountsByBucket(CarbonInterface $from, CarbonInterface $to, string $createdAtBucketExpression, string $businessModule): Collection
    {
        $figures = [];

        foreach (EarningReportService::adminEarningFigureExpressions() as $alias => $expression) {
            $figures[$alias] = ['summary' => "SUM(admin_{$alias})", 'source' => "COALESCE(SUM({$expression}), 0)"];
        }

        $rows = $this->sumPeriodFigures(
            summaryQuery: $this->query()->toBase()->where('order_count', '>', 0)->where('business_module', $businessModule)->where('order_status', OrderService::STATUS_DELIVERED),
            sourceQuery: DB::table('orders')->where('orders.business_module', $businessModule)->where('orders.order_status', OrderService::STATUS_DELIVERED),
            sourceCreatedAtColumn: 'orders.created_at',
            from: $from,
            to: $to,
            groups: ['bucket' => ['summary' => str_replace('created_at', 'summary_date', $createdAtBucketExpression), 'source' => str_replace('created_at', 'orders.created_at', $createdAtBucketExpression)]],
            sums: $figures,
        );

        return collect($rows)->map(fn (array $row): object => (object) $row)->keyBy('bucket');
    }

    public function getVendorEarningAmountsByBucket(CarbonInterface $from, CarbonInterface $to, string $createdAtBucketExpression, string $businessModule): Collection
    {
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: fn (): array => $this->sumDeliveredOrderFigures(
            from: $from,
            to: $to,
            businessModule: $businessModule,
            sellerIs: null,
            groups: ['bucket' => ['summary' => str_replace('created_at', 'summary_date', $createdAtBucketExpression), 'source' => str_replace('created_at', 'orders.created_at', $createdAtBucketExpression)]],
            sums: [
                'vendor_earning' => $this->vendorEarningFigure(alias: 'order_earning'),
                'commission_given' => ['summary' => 'SUM(admin_commission_earning)', 'source' => 'COALESCE(SUM('.EarningReportService::adminEarningFigureExpressions()['commission_earning'].'), 0)'],
                'shipping_earning' => $this->vendorEarningFigure(alias: 'shipping_earning'),
                'discount_given' => $this->vendorEarningFigure(alias: 'discount_given'),
            ],
        ));

        return collect($rows)->map(fn (array $row): object => (object) $row)->keyBy('bucket');
    }

    public function getVendorEarningAmountsBySeller(CarbonInterface $from, CarbonInterface $to, string $businessModule): Collection
    {
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: fn (): array => $this->sumDeliveredOrderFigures(
            from: $from,
            to: $to,
            businessModule: $businessModule,
            sellerIs: OrderService::SELLER_IS_SELLER,
            groups: ['seller_id' => ['summary' => 'seller_id', 'source' => 'orders.seller_id']],
            sums: [
                'vendor_earning' => $this->vendorEarningFigure(alias: 'order_earning'),
                'commission_given' => ['summary' => 'SUM(admin_commission_earning)', 'source' => 'COALESCE(SUM(COALESCE(orders.admin_commission, 0)), 0)'],
                'shipping_earning' => $this->vendorEarningFigure(alias: 'sellerwise_shipping_earning'),
                'deliveryman_incentive' => $this->vendorEarningFigure(alias: 'deliveryman_incentive'),
                'discount_given' => $this->vendorEarningFigure(alias: 'borne_discount'),
                self::LAST_ORDER_COLUMN => ['summary' => 'MAX('.self::LAST_ORDER_COLUMN.')', 'source' => 'MAX(orders.created_at)', 'outer' => 'MAX'],
            ],
        ));

        usort($rows, fn (array $first, array $second): int => strcmp((string) $second[self::LAST_ORDER_COLUMN], (string) $first[self::LAST_ORDER_COLUMN]));

        return collect($rows)
            ->map(fn (array $row): object => (object) array_diff_key($row, [self::LAST_ORDER_COLUMN => true]))
            ->keyBy('seller_id');
    }

    public function getVendorSalesTotal(CarbonInterface $from, CarbonInterface $to, string $businessModule): float
    {
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: fn (): array => $this->sumDeliveredOrderFigures(
            from: $from,
            to: $to,
            businessModule: $businessModule,
            sellerIs: OrderService::SELLER_IS_SELLER,
            groups: [],
            sums: ['vendor_sales' => $this->vendorEarningFigure(alias: 'order_earning')],
        ));

        return (float) ($rows[0]['vendor_sales'] ?? 0);
    }

    public function getAcceptedRefundSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): array
    {
        if ($sellerId !== null && $sellerIs !== null && $sellerIs !== OrderService::SELLER_IS_SELLER) {
            return ['refunds' => 0, 'orders' => 0, 'amount' => 0.0];
        }

        $arguments = get_defined_vars();
        $acceptedRefunds = "FROM refund_requests WHERE refund_requests.order_id = orders.id AND refund_requests.status IN ('".RefundRequestService::STATUS_APPROVED."', '".RefundRequestService::STATUS_REFUNDED."')";
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: $arguments, build: fn (): array => $this->sumOrderFigureColumns(
            from: $from,
            to: $to,
            scope: ['business_module' => $businessModule, 'seller_id' => $sellerId, 'seller_is' => $sellerId === null ? $sellerIs : OrderService::SELLER_IS_SELLER, 'statuses' => OrderAnalyticsService::salesStatuses()],
            groups: [],
            sums: [
                'refunds' => ['summary' => 'SUM(accepted_refund_count)', 'source' => "COALESCE(SUM((SELECT COUNT(*) {$acceptedRefunds})), 0)"],
                'orders' => ['summary' => 'SUM(accepted_refund_order_count)', 'source' => "COALESCE(SUM(EXISTS (SELECT 1 {$acceptedRefunds})), 0)"],
                'amount' => ['summary' => 'SUM(refund_amount)', 'source' => 'COALESCE(SUM('.OrderService::ACCEPTED_REFUND_AMOUNT_EXPRESSION.'), 0)'],
            ],
        ), sellerId: $sellerId);

        return ['refunds' => (int) ($rows[0]['refunds'] ?? 0), 'orders' => (int) ($rows[0]['orders'] ?? 0), 'amount' => (float) ($rows[0]['amount'] ?? 0)];
    }

    public function getOrderReportFigures(CarbonInterface $from, CarbonInterface $to, string $businessModule, ?string $sellerIs = null, ?int $sellerId = null): array
    {
        $paymentExpressions = OrderReportService::orderFigureExpressions();
        $delivered = "'".OrderService::STATUS_DELIVERED."'";
        $whenStatus = fn (string $column, array $statuses, bool $isIn, string $value): string => "CASE WHEN {$column} ".($isIn ? 'IN' : 'NOT IN')." ('".implode("', '", $statuses)."') THEN {$value} ELSE 0 END";
        $statusCount = fn (array $statuses): array => ['summary' => 'SUM('.$whenStatus('order_status', $statuses, true, 'order_count').')', 'source' => 'COALESCE(SUM('.$whenStatus('orders.order_status', $statuses, true, '1').'), 0)'];
        $deliveredFigure = fn (string $summaryValue, string $sourceValue): array => ['summary' => "SUM(CASE WHEN order_status = {$delivered} THEN {$summaryValue} ELSE 0 END)", 'source' => "COALESCE(SUM(CASE WHEN orders.order_status = {$delivered} THEN {$sourceValue} ELSE 0 END), 0)"];
        $sums = [
            'order_count' => ['summary' => 'SUM(order_count)', 'source' => 'COUNT(*)'],
            'ongoing_order' => $statusCount(OrderReportService::ONGOING_STATUSES),
            'canceled_order' => $statusCount(OrderReportService::CANCELED_STATUSES),
            'delivered_order' => $statusCount([OrderService::STATUS_DELIVERED]),
            'due_amount' => ['summary' => 'SUM('.$whenStatus('order_status', OrderReportService::SETTLED_OR_CLOSED_STATUSES, false, 'order_amount').')', 'source' => 'COALESCE(SUM('.$whenStatus('orders.order_status', OrderReportService::SETTLED_OR_CLOSED_STATUSES, false, 'orders.order_amount').'), 0)'],
            'settled_amount' => $deliveredFigure('order_amount - refund_amount', 'orders.order_amount - '.OrderService::ACCEPTED_REFUND_AMOUNT_EXPRESSION),
            'referral_discount' => $deliveredFigure('referral_discount', $paymentExpressions['referral_discount']),
        ];

        foreach (OrderReportService::PAYMENT_FIGURES as $figure) {
            $sums[$figure] = $deliveredFigure($figure, $paymentExpressions[$figure]);
        }

        $rows = $this->rememberFigures(
            figure: __FUNCTION__,
            arguments: ['from' => $from, 'to' => $to, 'business_module' => $businessModule, 'seller_is' => $sellerIs, 'seller_id' => $sellerId],
            build: fn (): array => $this->sumOrderFigureColumns(
                from: $from,
                to: $to,
                scope: ['business_module' => $businessModule, 'seller_is' => $sellerIs, 'seller_id' => $sellerId],
                groups: [],
                sums: $sums,
            ),
        );

        return $rows[0] ?? array_fill_keys(array_keys($sums), 0);
    }

    public function getOrderAmountsByBucket(CarbonInterface $from, CarbonInterface $to, string $createdAtBucketExpression, string $businessModule, ?string $sellerIs = null, ?int $sellerId = null, ?array $statuses = null): array
    {
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: fn (): array => $this->sumOrderFigureColumns(
            from: $from,
            to: $to,
            scope: ['business_module' => $businessModule, 'seller_is' => $sellerIs, 'seller_id' => $sellerId, 'statuses' => $statuses],
            groups: $this->createdAtBucketGroup(createdAtBucketExpression: $createdAtBucketExpression),
            sums: ['order_amount' => ['summary' => 'SUM(order_amount)', 'source' => 'COALESCE(SUM(orders.order_amount), 0)']],
        ));

        return $this->keyedFigures(rows: $rows, key: 'bucket', map: fn (array $row): float => (float) $row['order_amount']);
    }

    public function getVendorSaleFiguresBySeller(CarbonInterface $from, CarbonInterface $to, string $businessModule, ?int $sellerId = null): array
    {
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: fn (): array => $this->sumOrderFigureColumns(
            from: $from,
            to: $to,
            scope: ['business_module' => $businessModule, 'seller_is' => OrderService::SELLER_IS_SELLER, 'seller_id' => $sellerId, 'statuses' => [OrderService::STATUS_DELIVERED]],
            groups: ['seller_id' => ['summary' => 'seller_id', 'source' => 'COALESCE(orders.seller_id, 0)']],
            sums: [
                'total_order_count' => ['summary' => 'SUM(order_count)', 'source' => 'COUNT(*)'],
                'total_order_amount' => ['summary' => 'SUM(order_amount)', 'source' => 'COALESCE(SUM(orders.order_amount), 0)'],
                'total_admin_commission' => ['summary' => 'SUM(admin_commission_earning)', 'source' => 'COALESCE(SUM(COALESCE(orders.admin_commission, 0)), 0)'],
                ...$this->reportFigures(aliases: ['vendor_sale_earning']),
            ],
        ));

        usort($rows, fn (array $first, array $second): int => (int) $first['seller_id'] <=> (int) $second['seller_id']);

        return $rows;
    }

    public function getVendorSaleTotals(CarbonInterface $from, CarbonInterface $to, string $businessModule, ?int $sellerId = null): array
    {
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: fn (): array => $this->sumOrderFigureColumns(
            from: $from,
            to: $to,
            scope: ['business_module' => $businessModule, 'seller_is' => OrderService::SELLER_IS_SELLER, 'seller_id' => $sellerId, 'statuses' => [OrderService::STATUS_DELIVERED]],
            groups: [],
            sums: [
                'total_order_amount' => ['summary' => 'SUM(order_amount)', 'source' => 'COALESCE(SUM(orders.order_amount), 0)'],
                'earn_from_order' => $this->reportFigures(aliases: ['vendor_sale_earning'])['vendor_sale_earning'],
                'admin_commission' => ['summary' => 'SUM(admin_commission_earning)', 'source' => 'COALESCE(SUM(COALESCE(orders.admin_commission, 0)), 0)'],
                'delivered_order_count' => ['summary' => 'SUM(order_count)', 'source' => 'COUNT(*)'],
            ],
        ));

        return [
            'total_order_amount' => $rows[0]['total_order_amount'] ?? 0,
            'earn_from_order' => $rows[0]['earn_from_order'] ?? 0,
            'admin_commission' => $rows[0]['admin_commission'] ?? 0,
            'delivered_order_count' => (int) ($rows[0]['delivered_order_count'] ?? 0),
            'active_vendor_count' => count($this->getVendorSaleFiguresBySeller(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)),
        ];
    }

    public function getExpenseFigures(CarbonInterface $from, CarbonInterface $to, string $businessModule, ?string $createdAtBucketExpression = null): array
    {
        $rows = $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: fn (): array => $this->sumOrderFigureColumns(
            from: $from,
            to: $to,
            scope: ['business_module' => $businessModule, 'statuses' => [OrderService::STATUS_DELIVERED]],
            groups: $createdAtBucketExpression === null ? [] : $this->createdAtBucketGroup(createdAtBucketExpression: $createdAtBucketExpression),
            sums: $this->reportFigures(aliases: array_map(fn (string $alias): string => "expense_{$alias}", array_keys(ExpenseTransactionReportService::expenseFigureExpressions()))),
        ));

        return $createdAtBucketExpression === null ? ($rows[0] ?? []) : $this->keyedFigures(rows: $rows, key: 'bucket', map: fn (array $row): array => array_diff_key($row, ['bucket' => true]));
    }

    private function reportFigures(array $aliases): array
    {
        $expressions = self::reportFigureExpressions();
        $figures = [];

        foreach ($aliases as $alias) {
            $figures[$alias] = ['summary' => "SUM({$alias})", 'source' => "COALESCE(SUM({$expressions[$alias]}), 0)"];
        }

        return $figures;
    }

    private function createdAtBucketGroup(string $createdAtBucketExpression): array
    {
        return ['bucket' => [
            'summary' => str_replace('created_at', 'summary_date', $createdAtBucketExpression),
            'source' => str_replace('created_at', 'orders.created_at', $createdAtBucketExpression),
        ]];
    }

    private function sumOrderFigureColumns(CarbonInterface $from, CarbonInterface $to, array $scope, array $groups, array $sums): array
    {
        $scoped = fn (QueryBuilder $query, string $table): QueryBuilder => $query
            ->when(($scope['business_module'] ?? null) !== null, fn (QueryBuilder $filtered) => $filtered->where("{$table}.business_module", $scope['business_module']))
            ->when(($scope['seller_is'] ?? null) !== null, fn (QueryBuilder $filtered) => $filtered->where("{$table}.seller_is", $scope['seller_is']))
            ->when(($scope['seller_id'] ?? null) !== null, fn (QueryBuilder $filtered) => $filtered->where("{$table}.seller_id", $scope['seller_id']))
            ->when(($scope['statuses'] ?? null) !== null, fn (QueryBuilder $filtered) => $filtered->whereIn("{$table}.order_status", $scope['statuses']));

        return $this->sumPeriodFigures(
            summaryQuery: $scoped($this->query()->toBase()->where('order_count', '>', 0), $this->model->getTable()),
            sourceQuery: $scoped(DB::table('orders'), 'orders'),
            sourceCreatedAtColumn: 'orders.created_at',
            from: $from,
            to: $to,
            groups: $groups,
            sums: $sums,
        );
    }

    private function vendorEarningFigure(string $alias): array
    {
        return ['summary' => "SUM(vendor_{$alias})", 'source' => 'COALESCE(SUM('.EarningReportService::vendorEarningFigureExpressions()[$alias].'), 0)'];
    }

    private function sumDeliveredOrderFigures(CarbonInterface $from, CarbonInterface $to, string $businessModule, ?string $sellerIs, array $groups, array $sums): array
    {
        $scope = fn (QueryBuilder $query, string $table): QueryBuilder => $query
            ->where("{$table}.business_module", $businessModule)
            ->where("{$table}.order_status", OrderService::STATUS_DELIVERED)
            ->when($sellerIs !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.seller_is", $sellerIs));

        return $this->sumPeriodFigures(
            summaryQuery: $scope($this->query()->toBase()->where('order_count', '>', 0), $this->model->getTable()),
            sourceQuery: $scope(DB::table('orders'), 'orders'),
            sourceCreatedAtColumn: 'orders.created_at',
            from: $from,
            to: $to,
            groups: $groups,
            sums: $sums,
        );
    }

    private function salesTotals(CarbonInterface $from, CarbonInterface $to, array $figures, ?string $businessModule, ?int $sellerId, ?string $sellerIs = null): array
    {
        $rows = $this->periodFigures(from: $from, to: $to, groups: [], figures: $figures, businessModule: $businessModule, sellerId: $sellerId, sellerIs: $sellerIs, statuses: OrderAnalyticsService::salesStatuses());

        return $rows[0] ?? array_fill_keys($figures, 0);
    }

    private function periodFigures(
        CarbonInterface $from,
        CarbonInterface $to,
        array $groups,
        array $figures,
        ?string $businessModule = null,
        ?int $sellerId = null,
        ?array $statuses = null,
        ?string $sellerIs = null,
        bool $canReadSummary = true,
    ): array {
        return $this->rememberFigures(
            figure: __FUNCTION__,
            arguments: get_defined_vars(),
            build: fn (): array => $this->sumOrderFigures(from: $from, to: $to, groups: $groups, figures: $figures, businessModule: $businessModule, sellerId: $sellerId, statuses: $statuses, sellerIs: $sellerIs, canReadSummary: $canReadSummary),
            sellerId: $sellerId,
        );
    }

    private function sumOrderFigures(CarbonInterface $from, CarbonInterface $to, array $groups, array $figures, ?string $businessModule, ?int $sellerId, ?array $statuses, ?string $sellerIs, bool $canReadSummary): array
    {
        $scope = function (QueryBuilder $query, string $table) use ($businessModule, $sellerId, $statuses, $sellerIs): QueryBuilder {
            return $query
                ->when($businessModule !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.business_module", $businessModule))
                ->when($sellerId !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.seller_is", OrderService::SELLER_IS_SELLER)->where("{$table}.seller_id", $sellerId))
                ->when($sellerIs !== null, fn (QueryBuilder $scoped) => $scoped->where("{$table}.seller_is", $sellerIs))
                ->when($statuses !== null, fn (QueryBuilder $scoped) => $scoped->whereIn("{$table}.order_status", $statuses));
        };

        return $this->sumPeriodFigures(
            summaryQuery: $scope($this->query()->toBase()->where('order_count', '>', 0), $this->model->getTable()),
            sourceQuery: $scope(DB::table('orders'), 'orders'),
            sourceCreatedAtColumn: 'orders.created_at',
            from: $from,
            to: $to,
            groups: $groups,
            sums: array_intersect_key(self::FIGURES, array_flip($figures)),
            canReadSummary: $canReadSummary,
        );
    }

    private function bucketGroup(string $interval): array
    {
        return ['bucket' => [
            'summary' => $this->intervalBucketExpression(interval: $interval, column: 'summary_date'),
            'source' => $this->intervalBucketExpression(interval: $interval, column: 'orders.created_at'),
        ]];
    }

    private function columnGroup(string $column): array
    {
        return [$column => ['summary' => $column, 'source' => "orders.{$column}"]];
    }

    private function storeGroup(): array
    {
        return ['store_key' => ['summary' => self::STORE_KEY_EXPRESSION, 'source' => self::STORE_KEY_EXPRESSION]];
    }

    private function isSummarisedInterval(string $interval): bool
    {
        return $interval !== AnalyticsPeriod::INTERVAL_HOURLY;
    }

    private function keyedFigures(array $rows, string $key, callable $map): array
    {
        $figures = [];

        foreach ($rows as $row) {
            $figures[$row[$key]] = $map($row);
        }

        return $figures;
    }
}
