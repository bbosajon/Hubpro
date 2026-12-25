<?php

namespace App\Services\New\Analytics\Vendor;

use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;

class VendorExpenseReportBuilder
{
    use AnalyticsPresentationTrait;

    public const TYPE_COUPON = 'coupon';

    public const TYPE_EXTRA = 'extra';

    public const TYPE_FREE_DELIVERY = 'free_delivery';

    public const TYPE_ITEM = 'item';

    public const LIST_TYPES = [self::TYPE_COUPON, self::TYPE_EXTRA, self::TYPE_FREE_DELIVERY];

    private const TOP_COUPON_LIMIT = 5;

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly VendorSalesReportBuilder $salesReportBuilder,
    ) {}

    public function typeLabels(): array
    {
        return [
            self::TYPE_COUPON => translate('Coupons you carried'),
            self::TYPE_EXTRA => translate('Extra discounts'),
            self::TYPE_FREE_DELIVERY => translate('Free delivery you covered'),
            self::TYPE_ITEM => translate('Item discounts'),
        ];
    }

    public function fundedDiscount(int $sellerId, CarbonInterface $from, CarbonInterface $to, ?string $module, float $lineDiscount, bool $excludeRefunded = false): array
    {
        $orderDiscounts = $this->orderAnalyticsService->getSellerFundedOrderDiscounts(from: $from, to: $to, businessModule: $module, sellerId: $sellerId, excludeRefunded: $excludeRefunded);

        return [
            'total' => $orderDiscounts['coupon'] + $orderDiscounts['extra'] + $orderDiscounts['free_delivery'] + $lineDiscount,
            'coupon' => (float) $orderDiscounts['coupon'],
            'extra' => (float) $orderDiscounts['extra'],
            'free_delivery' => $orderDiscounts['free_delivery'],
            'items' => $lineDiscount,
        ];
    }

    public function topCouponUsage(array $usage): array
    {
        return array_slice($usage, 0, self::TOP_COUPON_LIMIT, true);
    }

    public function totalFigures(int $sellerId, array $period, ?string $module): array
    {
        $salesSummary = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);

        return [
            'current' => $this->fundedDiscount(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module, lineDiscount: 0.0, excludeRefunded: true),
            'previous' => $this->fundedDiscount(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], module: $module, lineDiscount: 0.0, excludeRefunded: true),
            'sales' => $salesSummary['total_sales'],
            'orders' => (int) $this->salesReportBuilder->orderTotals(sellerId: $sellerId, period: $period, module: $module)['current']['total_orders'],
            'paid_orders' => (int) $salesSummary['total_orders'],
        ];
    }

    public function topCoupons(int $sellerId, array $period, ?string $module): array
    {
        $rows = [];

        foreach ($this->topCouponUsage(usage: $this->orderAnalyticsService->getCouponUsageByCode(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId)) as $code => $figures) {
            $rows[] = ['rank' => count($rows) + 1, 'code' => (string) $code, 'orders' => $figures['orders'], 'discount_given' => $figures['discount']];
        }

        return $rows;
    }

    public function expenseOrders(int $sellerId, array $period, ?string $module): array
    {
        $orders = $this->orderAnalyticsService->getSellerFundedOrders(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId, excludeRefunded: true);

        return array_map(fn (array $order): array => $this->withAmounts(order: $order), $orders);
    }

    public function categories(array $expenseOrders, array $funded): array
    {
        $amounts = [self::TYPE_COUPON => $funded['coupon'], self::TYPE_EXTRA => $funded['extra'], self::TYPE_FREE_DELIVERY => $funded['free_delivery']];
        $labels = $this->typeLabels();
        $rows = [];

        foreach (self::LIST_TYPES as $type) {
            $rows[] = [
                'key' => $type,
                'label' => $labels[$type],
                'orders' => count(array_filter($expenseOrders, fn (array $order): bool => $order['amounts'][$type] > 0)),
                'amount' => $amounts[$type],
                'share' => $this->sharePercent(part: $amounts[$type], total: $funded['total']),
            ];
        }

        return $rows;
    }

    public function expenseRows(array $expenseOrders): array
    {
        return array_map(fn (array $order): array => $this->expenseRow(order: $order), $expenseOrders);
    }

    public function expenseList(array $expenseOrders, ?string $searchValue, ?string $type, int $dataLimit, int $page): array
    {
        $listed = array_values(array_filter($expenseOrders, fn (array $order): bool => ($type === null || $order['amounts'][$type] > 0)
            && $this->matchesSearch(order: $order, searchValue: $searchValue)));
        $typeCounts = ['all' => count($expenseOrders)];

        foreach (self::LIST_TYPES as $listType) {
            $typeCounts[$listType] = count(array_filter($expenseOrders, fn (array $order): bool => $order['amounts'][$listType] > 0));
        }

        return [
            'typeCounts' => $typeCounts,
            'expenses' => new Paginator(
                items: $this->expenseRows(expenseOrders: array_slice($listed, ($page - 1) * $dataLimit, $dataLimit)),
                total: count($listed),
                perPage: $dataLimit,
                currentPage: $page,
            ),
        ];
    }

    public function expenseDetails(int $sellerId, int $orderId): ?array
    {
        $order = $this->orderAnalyticsService->findSellerFundedOrder(id: $orderId, sellerId: $sellerId, excludeRefunded: true);

        if ($order === null) {
            return null;
        }

        $expenseOrder = $this->withAmounts(order: $order);

        if ($expenseOrder['amount'] <= 0) {
            return null;
        }

        $labels = $this->typeLabels();
        $breakdown = [];

        foreach (self::LIST_TYPES as $type) {
            $breakdown[] = ['key' => $type, 'label' => $labels[$type], 'amount' => $expenseOrder['amounts'][$type]];
        }

        return [
            ...$this->expenseRow(order: $expenseOrder),
            'breakdown' => $breakdown,
            'total' => ['label' => translate('Total expense'), 'amount' => $expenseOrder['amount']],
        ];
    }

    public function amountsByInterval(array $expenseOrders, string $interval): array
    {
        $amounts = [];

        foreach ($expenseOrders as $order) {
            $bucket = $this->intervalKey(date: Carbon::parse($order['ordered_at']), interval: $interval);
            $amounts[$bucket] = ($amounts[$bucket] ?? 0.0) + $order['amount'];
        }

        return $amounts;
    }

    public function amountsByModule(array $expenseOrders): array
    {
        $amounts = [];

        foreach ($expenseOrders as $order) {
            $amounts[$order['business_module']] = ($amounts[$order['business_module']] ?? 0.0) + $order['amount'];
        }

        return $amounts;
    }

    private function matchesSearch(array $order, ?string $searchValue): bool
    {
        $searchValue = ltrim(trim((string) $searchValue), '#');

        return $searchValue === ''
            || str_contains((string) $order['id'], $searchValue)
            || ($order['amounts'][self::TYPE_COUPON] > 0 && str_contains(mb_strtolower((string) $order['coupon_code']), mb_strtolower($searchValue)));
    }

    private function withAmounts(array $order): array
    {
        $amounts = [
            self::TYPE_COUPON => $order['coupon'],
            self::TYPE_EXTRA => $order['extra'],
            self::TYPE_FREE_DELIVERY => $order['free_delivery'],
        ];

        return [...$order, 'amounts' => $amounts, 'amount' => array_sum($amounts)];
    }

    private function expenseRow(array $order): array
    {
        $orderedAt = Carbon::parse($order['ordered_at']);
        $types = array_keys(array_filter($order['amounts'], fn (float $amount): bool => $amount > 0));
        $primaryType = array_search(max($order['amounts']), $order['amounts'], true);

        return [
            'order_id' => $order['id'],
            'business_module' => $order['business_module'],
            'ordered_at' => $orderedAt->toIso8601String(),
            'month' => $orderedAt->format('F Y'),
            'order_amount' => $order['order_amount'],
            'amount_before_expense' => $order['order_amount'] * $order['kept_share'] + $order['amount'],
            'amount' => $order['amount'],
            'primary_type' => $primaryType,
            'primary_label' => $this->typeLabels()[$primaryType],
            'coupon_code' => $order['amounts'][self::TYPE_COUPON] > 0 ? $order['coupon_code'] : null,
            'types' => $types,
        ];
    }
}
