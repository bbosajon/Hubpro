<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Http\Requests\Admin\Analytics\ExpensesFilterRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

class ExpensesOverviewController extends FinancialBaseController
{
    private const DETAIL_PAGE_SIZE = 10;

    private const WALLET_REFERENCE_LENGTH = 8;

    private const ORDER_DETAIL_ROUTES = [
        BusinessModule::RETAIL => 'admin.retail.orders.details',
        BusinessModule::WHOLESALE => 'admin.wholesale.orders.details',
    ];

    private const REFUND_DETAIL_ROUTES = [
        BusinessModule::RETAIL => 'admin.retail.refund-section.refund.details',
        BusinessModule::WHOLESALE => 'admin.wholesale.refund-section.refund.details',
    ];

    public function index(ExpensesFilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $ownerScope = $this->ownerScope(request: $request);
        $money = $this->moneyFigures(period: $period, module: $module, ownerScope: $ownerScope);
        $current = $money['current'];
        $previous = $money['previous'];
        $usesLedger = $money['source'] === self::SOURCE_LEDGER;
        $lines = $usesLedger
            ? $this->ledgerReportService->getExpenseLines(from: $period['start'], to: $period['end'], businessModule: $module, searchValue: $this->sourceIdSearch(searchValue: $request->validated('search')), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), ownerScope: $ownerScope)->withQueryString()
            : null;
        $moduleExpenses = $this->moduleExpenses(period: $period, module: $module, excludedModules: $request->excludedModules(), ownerScope: $ownerScope);

        return view('admin-views.analytics.expenses', [
            'guide' => $this->guide(breakdowns: [
                $this->expensesBreakdown(window: $current, caption: $period['label'], totalLabel: translate('Total expenses')),
                $module === null ? $this->moduleExpensesBreakdown(values: $moduleExpenses, total: $current['expenses'], caption: $period['label']) : null,
            ]),
            'pageTitle' => translate('Expenses'),
            'pageSubtitle' => translate('Analyze overall expenses, expense sources, expense distribution and expense trends for the marketplace.'),
            'filterUrl' => route('admin.analytics.expenses-overview'),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->ledgerScopeFilter(request: $request, source: $money['source']),
            'periodLabel' => $period['label'],
            'total' => [
                'value' => $this->kpiMoney(usdAmount: $current['expenses']),
                'title' => $this->fullMoney(usdAmount: $current['expenses']),
                'previous' => $this->kpiMoney(usdAmount: $previous['expenses']),
                'previous_title' => $this->fullMoney(usdAmount: $previous['expenses']),
                'growth' => $this->growthBadge(current: $current['expenses'], previous: $previous['expenses'], higherIsBetter: false),
            ],
            'byType' => $this->rows(values: $current['types'], labels: $this->expenseTypeLabels()),
            'byModule' => $this->rows(values: $moduleExpenses, labels: $this->moduleLabels()),
            'comparison' => ['current' => $this->compactMoney(usdAmount: $current['expenses']), 'current_title' => $this->fullMoney(usdAmount: $current['expenses']), 'previous' => $this->compactMoney(usdAmount: $previous['expenses']), 'previous_title' => $this->fullMoney(usdAmount: $previous['expenses']), 'growth' => $this->moneyGrowthBadge(current: $current['expenses'], previous: $previous['expenses'], higherIsBetter: false), 'growth_title' => $this->moneyGrowthTitle(current: $current['expenses'], previous: $previous['expenses'])],
            'trend' => $this->trend(period: $period, module: $module, source: $money['source'], ownerScope: $ownerScope),
            'lines' => $lines,
            'lineRows' => $lines ? $this->lineRows(lines: $lines->items()) : [],
        ]);
    }

    private function rows(array $values, array $labels): array
    {
        $values = array_filter($values, fn (float $value): bool => abs($value) > 0.000001);
        arsort($values);
        $total = array_sum(array_map('abs', $values));

        return array_map(fn (string $key, float $value): array => ['label' => $labels[$key] ?? $key, 'value' => $this->compactMoney(usdAmount: $value), 'title' => $this->fullMoney(usdAmount: $value), 'share' => $this->sharePercent(part: abs($value), total: $total)], array_keys($values), $values);
    }

    private function moduleExpenses(array $period, ?string $module, array $excludedModules, ?array $ownerScope): array
    {
        $modules = $module === null ? array_diff(array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules())), $excludedModules) : [$module];
        $values = [];

        foreach ($modules as $key) {
            $values[$key] = $this->moneyFigures(period: $period, module: $key, ownerScope: $ownerScope)['current']['expenses'];
        }

        return $values;
    }

    private function moduleExpensesBreakdown(array $values, float $total, string $caption): array
    {
        return $this->guideBreakdown(
            title: translate('Expenses by module'),
            caption: $caption,
            lines: [
                ...$this->keyedLines(values: $values, labels: $this->moduleLabels()),
                $this->guideRemainder(label: translate('Not tied to a module'), total: $total, sumOfParts: array_sum($values)),
            ],
            totalLabel: translate('Total expenses'),
            isModuleComparison: true,
            total: $total,
        );
    }

    private function trend(array $period, ?string $module, string $source, ?array $ownerScope): array
    {
        $money = $this->moneyTrend(period: $period, module: $module, source: $source, ownerScope: $ownerScope);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);

        return [
            'available' => $source === self::SOURCE_LEDGER,
            'chart' => [
                'type' => 'bar-lines',
                'labels' => array_values($buckets),
                'lines' => [['name' => translate('Total expenses'), 'data' => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $money['current'][$bucket]['expenses'] ?? 0), array_keys($buckets))]],
                'colors' => ['#ef4444'],
                'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
                'isMoney' => true,
            ],
        ];
    }

    private function lineRows(array $lines): array
    {
        return array_map(fn (object $line): array => [
            'date' => date('d M Y', strtotime($line->occurred_at)),
            ...$this->lineSource(sourceType: $line->source_type, sourceId: (string) $line->source_id, segment: $line->segment, transactionRef: $line->transaction_ref),
            'module' => $line->segment,
            'module_label' => $line->segment ? ($this->moduleLabels()[$line->segment] ?? $line->segment) : translate('Common'),
            'type' => LedgerAccount::label(code: $line->account_code),
            'activity' => LedgerEvent::label(event: $line->event),
            'detail' => LedgerTag::label(tag: $line->tag),
            'amount' => $this->fullMoney(usdAmount: (float) $line->amount),
        ], $lines);
    }

    private function sourceIdSearch(?string $searchValue): ?string
    {
        $searchValue = trim((string) $searchValue);

        if (str_contains($searchValue, '#')) {
            $searchValue = trim(substr($searchValue, strrpos($searchValue, '#') + 1));
        }

        return $searchValue === '' ? null : $searchValue;
    }

    private function lineSource(?string $sourceType, string $sourceId, ?string $segment, ?string $transactionRef): array
    {
        $orderRoute = self::ORDER_DETAIL_ROUTES[$segment ?? BusinessModule::RETAIL] ?? null;
        $refundRoute = self::REFUND_DETAIL_ROUTES[$segment ?? BusinessModule::RETAIL] ?? null;

        return match ($sourceType) {
            'order' => ['source' => translate('Order #:id', ['id' => $sourceId]), 'url' => $orderRoute !== null && Route::has($orderRoute) ? route($orderRoute, ['id' => $sourceId]) : null],
            'refund' => ['source' => translate('Refund #:id', ['id' => $sourceId]), 'url' => $refundRoute !== null && Route::has($refundRoute) ? route($refundRoute, ['id' => $sourceId]) : null],
            'wallet_transaction' => ['source' => translate('Wallet #:id', ['id' => substr($transactionRef ?? $sourceId, 0, self::WALLET_REFERENCE_LENGTH)]), 'url' => route('admin.people.customer.wallet.report', ['searchValue' => $transactionRef ?? $sourceId])],
            'loyalty_point_transaction' => ['source' => translate('Loyalty points #:id', ['id' => $sourceId]), 'url' => route('admin.people.customer.loyalty.report', array_filter(['business_module' => $segment, 'searchValue' => $transactionRef]))],
            'withdraw_request' => ['source' => translate('Payout #:id', ['id' => $sourceId]), 'url' => null],
            'delivery_man_transaction' => ['source' => translate('Cash collection #:id', ['id' => $sourceId]), 'url' => null],
            default => ['source' => '#'.$sourceId, 'url' => null],
        };
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total expenses'), formula: translate('Money the marketplace paid out of its own pocket: discounts and free delivery you funded, wallet top-up bonuses, referral rewards, loyalty points converted to wallet money, deliveryman earnings, courier fees and wallet adjustments.'), note: translate('For dates before the accounting records started, the older expense report is used.')),
            $this->guideRow(figure: translate('Loyalty points'), formula: translate('Loyalty points cost you nothing when a customer earns them. They become an expense only when the customer converts them to wallet money. Example: 500 points converted to $5 adds $5 to expenses on the day of the conversion.')),
            $this->guideRow(figure: translate('By type'), formula: translate('Expenses grouped by kind, such as marketing and promotion costs, delivery costs or wallet adjustments, with each group\'s share of the total.')),
            $this->guideRow(figure: translate('By module'), formula: translate('Expenses for each business module, such as retail and wholesale.'), note: translate('Costs that belong to no single module are counted in the total but not in any module.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Total growth'), formula: translate('How much expenses rose or fell against the previous period. When the previous period had nothing, the amount spent is shown instead.')),
            $this->guideRow(figure: translate('Expense details'), formula: translate('Every single expense with its date, what caused it, such as an order, refund, wallet or loyalty point entry, and its amount.'), note: translate('Shown only when the accounting records cover your dates.')),
        ]);
    }
}
