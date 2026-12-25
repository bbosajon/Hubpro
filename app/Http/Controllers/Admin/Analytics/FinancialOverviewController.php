<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Http\Requests\Shared\Analytics\FilterRequest;
use Illuminate\Contracts\View\View;

class FinancialOverviewController extends FinancialBaseController
{
    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $ownerScope = $this->ownerScope(request: $request);
        $money = $this->moneyFigures(period: $period, module: $module, ownerScope: $ownerScope);
        $current = $money['current'];
        $previous = $money['previous'];
        $profit = $current['earnings'] - $current['expenses'];
        $previousProfit = $previous['earnings'] - $previous['expenses'];

        return view('admin-views.analytics.financial', [
            'guide' => $this->guide(breakdowns: [
                ...$this->moneyBreakdowns(window: $current, caption: $period['label']),
                $this->marginBreakdown(profit: $profit, earnings: $current['earnings'], caption: $period['label']),
            ]),
            'pageTitle' => translate('Financial overview'),
            'pageSubtitle' => translate('Monitor earnings, expenses, profitability and financial trends across the marketplace.'),
            'filterUrl' => route('admin.analytics.financial-overview'),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->ledgerScopeFilter(request: $request, source: $money['source']),
            'periodLabel' => $period['label'],
            'summary' => [
                'earnings' => ['value' => $this->kpiMoney(usdAmount: $current['earnings']), 'title' => $this->fullMoney(usdAmount: $current['earnings']), 'growth' => $this->growthBadge(current: $current['earnings'], previous: $previous['earnings'])],
                'expenses' => ['value' => $this->kpiMoney(usdAmount: $current['expenses']), 'title' => $this->fullMoney(usdAmount: $current['expenses']), 'growth' => $this->growthBadge(current: $current['expenses'], previous: $previous['expenses'], higherIsBetter: false), 'share' => $this->sharePercent(part: $current['expenses'], total: $current['earnings'])],
                'profit' => ['value' => $this->kpiMoney(usdAmount: $profit), 'title' => $this->fullMoney(usdAmount: $profit), 'growth' => $this->growthBadge(current: $profit, previous: $previousProfit), 'margin' => $current['earnings'] > 0 ? round($profit / $current['earnings'] * 100, 1) : 0.0, 'negative' => $profit < 0],
            ],
            'split' => $this->earningsSplit(earnings: $current['earnings'], expenses: $current['expenses']),
            'earningSources' => $this->breakdownRows(values: $current['sources'], labels: $this->earningSourceLabels()),
            'expenseTypes' => $this->breakdownRows(values: $current['types'], labels: $this->expenseTypeLabels()),
            'windows' => [
                'current' => $this->window(window: $current, label: translate('This period')),
                'previous' => $this->window(window: $previous, label: translate('Previous period')),
            ],
            'previousLabel' => $this->periodLabel(start: $period['previous_start'], end: $period['previous_end']),
            'trend' => $this->trendChart(period: $period, module: $module, source: $money['source'], ownerScope: $ownerScope),
        ]);
    }

    private function earningsSplit(float $earnings, float $expenses): array
    {
        if ($expenses > $earnings) {
            return [
                'parts' => [
                    ['tone' => 'profit', 'label' => translate('Earnings'), 'share' => $this->sharePercent(part: max($earnings, 0), total: $expenses)],
                    ['tone' => 'expenses', 'label' => translate('Loss'), 'share' => $this->sharePercent(part: $expenses - max($earnings, 0), total: $expenses)],
                ],
                'legend' => [
                    ['dot' => 'earnings', 'label' => translate('Earnings'), 'share' => $this->sharePercent(part: max($earnings, 0), total: $expenses), 'value' => $this->compactMoney(usdAmount: $earnings), 'title' => $this->fullMoney(usdAmount: $earnings)],
                    ['dot' => 'expenses', 'label' => translate('Loss'), 'share' => $this->sharePercent(part: $expenses - max($earnings, 0), total: $expenses), 'value' => $this->compactMoney(usdAmount: $earnings - $expenses), 'title' => $this->fullMoney(usdAmount: $earnings - $expenses)],
                ],
                'total' => ['label' => translate('Total expenses'), 'value' => $this->compactMoney(usdAmount: $expenses), 'title' => $this->fullMoney(usdAmount: $expenses)],
            ];
        }

        return [
            'parts' => [
                ['tone' => 'expenses', 'label' => translate('Expenses'), 'share' => $this->sharePercent(part: $expenses, total: $earnings)],
                ['tone' => 'profit', 'label' => translate('Profit'), 'share' => $this->sharePercent(part: $earnings - $expenses, total: $earnings)],
            ],
            'legend' => [
                ['dot' => 'expenses', 'label' => translate('Expenses'), 'share' => $this->sharePercent(part: $expenses, total: $earnings), 'value' => $this->compactMoney(usdAmount: $expenses), 'title' => $this->fullMoney(usdAmount: $expenses)],
                ['dot' => null, 'label' => translate('Profit'), 'share' => $this->sharePercent(part: $earnings - $expenses, total: $earnings), 'value' => $this->compactMoney(usdAmount: $earnings - $expenses), 'title' => $this->fullMoney(usdAmount: $earnings - $expenses)],
            ],
            'total' => ['label' => translate('Admin earnings'), 'value' => $this->compactMoney(usdAmount: $earnings), 'title' => $this->fullMoney(usdAmount: $earnings)],
        ];
    }

    private function breakdownRows(array $values, array $labels): array
    {
        $values = array_filter($values, fn (float $value): bool => abs($value) > 0.000001);
        arsort($values);
        $total = array_sum(array_map('abs', $values));

        return array_map(fn (string $key, float $value): array => [
            'label' => $labels[$key] ?? $key,
            'value' => $this->compactMoney(usdAmount: $value),
            'title' => $this->fullMoney(usdAmount: $value),
            'share' => $this->sharePercent(part: abs($value), total: $total),
        ], array_keys($values), $values);
    }

    private function window(array $window, string $label): array
    {
        $profit = $window['earnings'] - $window['expenses'];

        return [
            'label' => $label,
            'earnings' => $this->kpiMoney(usdAmount: $window['earnings']),
            'earnings_title' => $this->fullMoney(usdAmount: $window['earnings']),
            'expenses' => $this->kpiMoney(usdAmount: $window['expenses']),
            'expenses_title' => $this->fullMoney(usdAmount: $window['expenses']),
            'profit' => $this->kpiMoney(usdAmount: $profit),
            'profit_title' => $this->fullMoney(usdAmount: $profit),
            'negative' => $profit < 0,
        ];
    }

    private function trendChart(array $period, ?string $module, string $source, ?array $ownerScope): array
    {
        $trend = $this->moneyTrend(period: $period, module: $module, source: $source, ownerScope: $ownerScope);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $pick = fn (string $key): array => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $trend['current'][$bucket][$key] ?? 0), array_keys($buckets));

        return [
            'available' => $source === self::SOURCE_LEDGER,
            'chart' => [
                'type' => 'bar-lines',
                'labels' => array_values($buckets),
                'lines' => [
                    ['name' => translate('Earnings'), 'data' => $pick('revenue')],
                    ['name' => translate('Expenses'), 'data' => $pick('expenses')],
                    ['name' => translate('Profit / loss'), 'data' => $pick('profit')],
                ],
                'colors' => ['#10b981', '#ef4444', '#6366f1'],
                'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
                'isMoney' => true,
            ],
        ];
    }

    private function marginBreakdown(float $profit, float $earnings, string $caption): array
    {
        return $this->guideBreakdown(
            title: translate('How the profit margin is worked out'),
            caption: $caption,
            isMoney: false,
            isFormula: true,
            lines: [
                $this->guideLine(label: translate('Profit or loss'), value: $profit, operator: ''),
                $this->guideLine(label: translate('Earnings'), value: $earnings, operator: self::GUIDE_DIVIDE),
                $this->guideLine(label: translate('Percent'), value: 100, operator: self::GUIDE_TIMES, isMoney: false),
            ],
            totalLabel: translate('Profit margin (%)'),
            total: $earnings > 0 ? round($profit / $earnings * 100, 1) : 0.0,
        );
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Admin earnings'), formula: translate('What the marketplace itself earned: commission on vendor sales, sales of your own in-house products, delivery charges you collect, subscription fees and auction fees. Money that belongs to vendors is not included. Example: a $100 vendor order with 10% commission adds $10.'), note: translate('For dates before the accounting records started, the figure comes from the older earning report.')),
            $this->guideRow(figure: translate('Total expenses'), formula: translate('Money the marketplace paid out of its own pocket: discounts and free delivery you funded, wallet top-up bonuses, referral rewards, loyalty points converted to wallet money, deliveryman earnings, courier fees and wallet adjustments.'), note: translate('Loyalty points become an expense only when a customer converts them to wallet money, not when they are earned. For dates before the accounting records started, the older expense report is used.')),
            $this->guideRow(figure: translate('Net profit'), formula: translate('Earnings minus expenses. Example: $5,000 earned and $1,200 spent give a profit of $3,800. A negative number means a loss.'), note: translate('Tax customers pay on products and delivery is held for the government, so it is not earnings and does not change profit.')),
            $this->guideRow(figure: translate('Share of earnings'), formula: translate('How much of your earnings went on expenses. Example: $1,200 of expenses against $5,000 of earnings is 24%.')),
            $this->guideRow(figure: translate('Profit margin'), formula: translate('How much of what you earned you kept as profit. Example: $3,800 profit on $5,000 of earnings is a 76% margin.')),
            $this->guideRow(figure: translate('Earnings breakdown by source'), formula: translate('Your earnings split into groups such as commission, in-house sales and delivery charges, with each group\'s share of the total.')),
            $this->guideRow(figure: translate('Expense breakdown by type'), formula: translate('Your expenses split into groups such as marketing, delivery costs and wallet adjustments, with each group\'s share of the total.')),
            $this->guideRow(figure: translate('Financial trends'), formula: translate('Earnings, expenses and profit for each day, week or month in your dates.'), note: translate('Shown only when the accounting records cover your dates.')),
        ]);
    }
}
