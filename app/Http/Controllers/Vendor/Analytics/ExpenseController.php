<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\BusinessModule;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Exports\Analytics\ExpenseDetailsExport;
use App\Http\Requests\Vendor\Analytics\ExpenseListRequest;
use App\Services\New\Analytics\Vendor\VendorExpenseReportBuilder;
use App\Traits\OverviewExportTrait;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ExpenseController extends AnalyticsBaseController
{
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'my-expense-report';

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const DATE_FORMAT = 'd M Y';

    private const SALES_UNIT = 100;

    private const AMOUNT_MARK = "\u{1F}";

    private const TYPE_TONES = [
        VendorExpenseReportBuilder::TYPE_COUPON => 'navy',
        VendorExpenseReportBuilder::TYPE_FREE_DELIVERY => 'amber',
        VendorExpenseReportBuilder::TYPE_EXTRA => 'violet',
    ];

    private const RANK_TONES = ['navy', 'good', 'amber', 'bad', 'violet'];

    private const ORDER_DETAIL_ROUTES = [
        BusinessModule::RETAIL => 'vendor.retail.orders.details',
        BusinessModule::WHOLESALE => 'vendor.wholesale.orders.details',
    ];

    public function __construct(
        private readonly VendorExpenseReportBuilder $expenseReportBuilder,
    ) {}

    public function index(ExpenseListRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(period: $period, module: $module);
        $type = $request->validated('type');
        ['expenses' => $expenses] = $this->expenseReportBuilder->expenseList(
            expenseOrders: $overview['expenseOrders'],
            searchValue: $request->validated('search'),
            type: $type,
            dataLimit: self::DETAIL_PAGE_SIZE,
            page: (int) ($request->validated('page') ?? 1),
        );
        $expenses = $expenses->withPath(route('vendor.analytics.expenses'))->withQueryString();

        return view('vendor-views.analytics.expenses', [
            ...$overview['view'],
            'pageTitle' => translate('Expense report'),
            'pageSubtitle' => translate('What you spent on coupons, extra discounts and free shipping to win orders.'),
            'filterUrl' => route('vendor.analytics.expenses'),
            'exportUrl' => route('vendor.analytics.expenses.export', $request->except(['page'])),
            'overviewExportUrl' => route('vendor.analytics.expenses.overview-export', $request->except(['page'])),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'expenses' => $expenses,
            'expenseRows' => $this->expenseRows(rows: $expenses->items()),
            'type' => $type,
            'typeTabs' => $this->typeTabs(request: $request),
        ]);
    }

    public function exportList(ExpenseListRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $type = $request->validated('type');
        ['expenses' => $expenses] = $this->expenseReportBuilder->expenseList(
            expenseOrders: $this->expenseReportBuilder->expenseOrders(sellerId: $this->sellerId(), period: $period, module: $module),
            searchValue: $request->validated('search'),
            type: $type,
            dataLimit: self::EXPORT_ROW_LIMIT,
            page: 1,
        );
        $criteria = [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)];

        if ($type !== null) {
            $criteria[translate('Expense type')] = $this->typeLabels()[$type];
        }

        return Excel::download(new ExpenseDetailsExport(rows: $this->expenseRows(rows: $expenses->items()), filters: $this->exportFilters(criteria: $criteria, searchValue: $request->validated('search'))), Analytics::EXPENSE_DETAILS);
    }

    public function exportOverview(ExpenseListRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $view = $this->overview(period: $period, module: $module)['view'];
        $barRow = fn (string $section): Closure => fn (array $row): array => $this->overviewRow(section: $section, metric: $row['label'], current: $row['full_value'], change: $row['share'].'%');

        return $this->downloadOverviewExport(
            title: translate('My expense report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)],
            rows: [
                ...$this->overviewKpiRows(section: translate('Expense summary'), cards: $view['summary']),
                $this->overviewRow(section: translate('Expense share of order sales'), metric: translate('Order sales'), current: $view['share']['full_sales']),
                $this->overviewRow(section: translate('Expense share of order sales'), metric: translate('Total expense'), current: $view['share']['full_expense'], change: $view['share']['expense_share'].'%'),
                ...array_map($barRow(translate('Expense calculation')), [...$view['calculation']['rows'], $view['calculation']['total']]),
                $this->overviewRow(section: translate('Expense calculation'), metric: translate('You spend'), current: $view['calculation']['spend_text'][0].$view['calculation']['per_unit'].$view['calculation']['spend_text'][1]),
                ...array_map($barRow(translate('Top coupons')), $view['topCoupons']),
                ...array_map($barRow(translate('By module')), $view['byModule']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(array $period, ?string $module): array
    {
        $sellerId = $this->sellerId();
        $totals = $this->expenseReportBuilder->totalFigures(sellerId: $sellerId, period: $period, module: $module);
        $expenseOrders = $this->expenseReportBuilder->expenseOrders(sellerId: $sellerId, period: $period, module: $module);
        $previousExpenseOrders = $this->expenseReportBuilder->expenseOrders(sellerId: $sellerId, period: ['start' => $period['previous_start'], 'end' => $period['previous_end']], module: $module);
        $categories = $this->expenseReportBuilder->categories(expenseOrders: $expenseOrders, funded: $totals['current']);

        return [
            'expenseOrders' => $expenseOrders,
            'view' => [
                'guide' => $this->guide(categories: $categories, total: $totals['current']['total'], caption: $period['label']),
                'summary' => $this->summaryCards(totals: $totals, orderCount: count($expenseOrders), previousOrderCount: count($previousExpenseOrders)),
                'share' => $this->salesShare(expense: $totals['current']['total'], sales: $totals['sales']),
                'calculation' => $this->calculation(categories: $categories, total: $totals['current']['total'], orderCount: count($expenseOrders), sales: $totals['sales']),
                'topCoupons' => $this->topCouponRows(coupons: $this->expenseReportBuilder->topCoupons(sellerId: $sellerId, period: $period, module: $module), couponTotal: $totals['current']['coupon']),
                'byModule' => $this->moduleRows(amounts: $this->expenseReportBuilder->amountsByModule(expenseOrders: $expenseOrders)),
                'trend' => $this->trend(period: $period, expenseOrders: $expenseOrders),
            ],
        ];
    }

    private function summaryCards(array $totals, int $orderCount, int $previousOrderCount): array
    {
        $total = $totals['current']['total'];
        $previousTotal = $totals['previous']['total'];
        $average = $orderCount > 0 ? $total / $orderCount : 0.0;
        $previousAverage = $previousOrderCount > 0 ? $previousTotal / $previousOrderCount : 0.0;
        $averageOrderValue = $totals['paid_orders'] > 0 ? $totals['sales'] / $totals['paid_orders'] : 0.0;
        $salesShare = $this->sharePercent(part: $total, total: $totals['sales']);
        $orderShare = $this->sharePercent(part: $orderCount, total: $totals['orders']);
        $valueShare = $this->sharePercent(part: $average, total: $averageOrderValue);

        return [
            [
                'label' => translate('Total expense'),
                'tone' => 'bad',
                'value' => $this->kpiMoney(usdAmount: $total),
                'full_value' => $this->fullMoney(usdAmount: $total),
                'full_previous' => $this->fullMoney(usdAmount: $previousTotal),
                'growth' => $this->growthBadge(current: $total, previous: $previousTotal, higherIsBetter: false),
                'bar' => min($salesShare, 100),
                'note' => translate(':percent% of order sales', ['percent' => number_format($salesShare, 1)]),
            ],
            [
                'label' => translate('Orders with expense'),
                'tone' => 'navy',
                'value' => number_format($orderCount),
                'full_value' => number_format($orderCount),
                'full_previous' => number_format($previousOrderCount),
                'growth' => $this->growthBadge(current: $orderCount, previous: $previousOrderCount),
                'bar' => min($orderShare, 100),
                'note' => translate(':percent% of :count orders', ['percent' => number_format($orderShare, 1), 'count' => number_format($totals['orders'])]),
            ],
            [
                'label' => translate('Avg. expense per order'),
                'tone' => 'amber',
                'value' => $this->kpiMoney(usdAmount: $average),
                'full_value' => $this->fullMoney(usdAmount: $average),
                'full_previous' => $this->fullMoney(usdAmount: $previousAverage),
                'growth' => $this->growthBadge(current: $average, previous: $previousAverage, higherIsBetter: false),
                'bar' => min($valueShare, 100),
                'note' => translate(':percent% of avg. order value (:amount)', ['percent' => number_format($valueShare, 1), 'amount' => $this->fullMoney(usdAmount: $averageOrderValue)]),
            ],
        ];
    }

    private function salesShare(float $expense, float $sales): array
    {
        $expenseShare = min($this->sharePercent(part: $expense, total: $sales), 100);

        return [
            'has_sales' => $sales > 0,
            'expense_share' => $expenseShare,
            'kept_share' => round(100 - $expenseShare, 1),
            'sales' => $this->compactMoney(usdAmount: $sales),
            'full_sales' => $this->fullMoney(usdAmount: $sales),
            'expense' => $this->compactMoney(usdAmount: $expense),
            'full_expense' => $this->fullMoney(usdAmount: $expense),
        ];
    }

    private function calculation(array $categories, float $total, int $orderCount, float $sales): array
    {
        $categories = array_filter($categories, fn (array $category): bool => $category['amount'] > 0);
        usort($categories, fn (array $first, array $second): int => $second['amount'] <=> $first['amount']);
        $labels = $this->calculationLabels();
        $perUnit = setCurrencySymbol(amount: $sales > 0 ? $total / $sales * self::SALES_UNIT : 0, currencyCode: getCurrencyCode());
        $unit = getCurrencySymbol(currencyCode: getCurrencyCode()).self::SALES_UNIT;

        return [
            'rows' => array_map(fn (array $category): array => $this->barRow(
                label: $labels[$category['key']],
                orders: $category['orders'],
                amount: $category['amount'],
                share: $category['share'],
                tone: self::TYPE_TONES[$category['key']],
            ), $categories),
            'total' => $this->barRow(label: translate('Total expense'), orders: $orderCount, amount: $total, share: $total > 0 ? 100.0 : 0.0, tone: 'bad'),
            'per_unit' => $perUnit,
            'unit' => $unit,
            'spend_text' => explode(self::AMOUNT_MARK, translate(':amount on every :unit of order sales', ['amount' => self::AMOUNT_MARK, 'unit' => $unit]), 2) + ['', ''],
        ];
    }

    private function topCouponRows(array $coupons, float $couponTotal): array
    {
        $total = max($couponTotal, array_sum(array_column($coupons, 'discount_given')));

        return array_map(fn (array $coupon, int $index): array => $this->barRow(
            label: $coupon['code'],
            orders: $coupon['orders'],
            amount: $coupon['discount_given'],
            share: $this->sharePercent(part: $coupon['discount_given'], total: $total),
            tone: self::RANK_TONES[$index % count(self::RANK_TONES)],
        ), $coupons, array_keys($coupons));
    }

    private function moduleRows(array $amounts): array
    {
        $amounts = array_filter(array_intersect_key($amounts, $this->moduleLabels()), fn (float $amount): bool => $amount > 0);
        arsort($amounts);
        $total = array_sum($amounts);
        $labels = $this->moduleLabels();

        return array_map(fn (string $module, float $amount, int $index): array => $this->barRow(
            label: $labels[$module],
            orders: null,
            amount: $amount,
            share: $this->sharePercent(part: $amount, total: $total),
            tone: self::RANK_TONES[$index % count(self::RANK_TONES)],
        ), array_keys($amounts), $amounts, array_keys(array_values($amounts)));
    }

    private function barRow(string $label, ?int $orders, float $amount, float $share, string $tone): array
    {
        return [
            'label' => $label,
            'orders' => $orders === null ? null : (isSingularCount(number_format($orders)) ? translate(':count order', ['count' => number_format($orders)]) : translate(':count orders', ['count' => number_format($orders)])),
            'value' => $this->compactMoney(usdAmount: $amount),
            'full_value' => $this->fullMoney(usdAmount: $amount),
            'share' => number_format($share, 1),
            'bar' => min($share, 100),
            'tone' => $tone,
        ];
    }

    private function trend(array $period, array $expenseOrders): array
    {
        $amounts = $this->expenseReportBuilder->amountsByInterval(expenseOrders: $expenseOrders, interval: $period['interval']);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);

        return [
            'type' => 'bar-lines',
            'labels' => array_values($buckets),
            'lines' => [['name' => translate('Total expense'), 'data' => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $amounts[$bucket] ?? 0), array_keys($buckets))]],
            'colors' => ['#f04545'],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'isMoney' => true,
        ];
    }

    private function expenseRows(array $rows): array
    {
        $moduleLabels = $this->moduleLabels();
        $typeLabels = $this->typeLabels();

        return array_map(fn (array $row): array => [
            'order_id' => $row['order_id'],
            'url' => $this->orderUrl(orderId: $row['order_id'], module: $row['business_module']),
            'date' => Carbon::parse($row['ordered_at'])->format(self::DATE_FORMAT),
            'module' => $row['business_module'],
            'module_label' => $moduleLabels[$row['business_module']] ?? $row['business_module'],
            'order_amount' => $this->fullMoney(usdAmount: $row['order_amount']),
            'types' => array_map(fn (string $type): array => ['key' => $type, 'label' => $typeLabels[$type]], $row['types']),
            'coupon_code' => $row['coupon_code'],
            'expense_share' => number_format($this->sharePercent(part: $row['amount'], total: $row['amount_before_expense']), 1),
            'expense' => $this->fullMoney(usdAmount: $row['amount']),
        ], $rows);
    }

    private function orderUrl(int $orderId, ?string $module): ?string
    {
        $routeName = self::ORDER_DETAIL_ROUTES[$module ?? BusinessModule::RETAIL] ?? null;

        return $routeName !== null && Route::has($routeName) ? route($routeName, ['id' => $orderId]) : null;
    }

    private function typeTabs(ExpenseListRequest $request): array
    {
        $query = $request->except(['type', 'page']);

        return array_map(fn (?string $key, string $label): array => [
            'key' => $key,
            'label' => $label,
            'url' => route('vendor.analytics.expenses', $key === null ? $query : array_merge($query, ['type' => $key])),
        ], [null, ...array_keys($this->typeLabels())], [translate('All'), ...array_values($this->typeLabels())]);
    }

    private function typeLabels(): array
    {
        return [
            VendorExpenseReportBuilder::TYPE_COUPON => translate('Coupon'),
            VendorExpenseReportBuilder::TYPE_FREE_DELIVERY => translate('Free shipping'),
            VendorExpenseReportBuilder::TYPE_EXTRA => translate('Extra discount'),
        ];
    }

    private function calculationLabels(): array
    {
        return [
            VendorExpenseReportBuilder::TYPE_COUPON => translate('Coupon discounts'),
            VendorExpenseReportBuilder::TYPE_FREE_DELIVERY => translate('Free shipping'),
            VendorExpenseReportBuilder::TYPE_EXTRA => translate('Extra discounts'),
        ];
    }

    private function guide(array $categories, float $total, string $caption): array
    {
        $labels = $this->calculationLabels();
        $lines = [];

        foreach ($categories as $category) {
            $lines[] = $this->guideLine(label: $labels[$category['key']], value: $category['amount'], operator: $lines === [] ? '' : self::GUIDE_PLUS, isOptional: true);
        }

        return $this->guidePanel(
            breakdowns: [$this->guideBreakdown(title: translate('How your expense is made up'), lines: array_values(array_filter($lines)), totalLabel: translate('Total expense'), total: $total, caption: $caption)],
            rows: [
                $this->guideRow(figure: translate('Total expense'), formula: translate('The discounts you paid for on your orders in the selected dates: coupons you funded, extra discounts you gave and free shipping you covered. Coupons the admin pays for and refunded orders are not counted.')),
                $this->guideRow(figure: translate('Orders with expense'), formula: translate('Your orders that had at least one discount you paid for, also shown as a share of all your orders. Example: 40 of 100 orders is 40%.')),
                $this->guideRow(figure: translate('Avg. expense per order'), formula: translate('Total expense divided by the orders with expense, compared with your average order value. Example: $120 over 10 orders is $12 per order.')),
                $this->guideRow(figure: translate('Expense share of order sales'), formula: translate('Total expense as a share of your order sales. The lower the share, the more of each sale stays with you. Example: $76 of expense on $1,000 of sales is 7.6%, so you spend $7.60 on every $100.')),
                $this->guideRow(figure: translate('Expense calculation'), formula: translate('Total expense split by type, each with the number of orders it touched. An order can have more than one type, so the order counts can add up to more than the total.')),
                $this->guideRow(figure: translate('Top coupons'), formula: translate('Your coupons used the most in the selected dates, with the discount each one gave.')),
                $this->guideRow(figure: translate('Expense details'), formula: translate('Every order with a discount you paid for. Expense % is the expense as a share of the order amount before these discounts. Example: an expense of 65.91 on an order paid at 6.46 is 65.91 of 72.37, or 91.1%.')),
            ],
        );
    }
}
