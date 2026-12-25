<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use Illuminate\Contracts\View\View;

class ProfitLossOverviewController extends FinancialBaseController
{
    private const UNASSIGNED_MODULE = 'unassigned';

    private const MODULES_WITHOUT_EXPENSES = [BusinessModule::AUCTION];

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $showsExpenses = ! in_array($module, self::MODULES_WITHOUT_EXPENSES, true);
        $period = $this->reportPeriod(request: $request);
        $ownerScope = $this->ownerScope(request: $request);
        $money = $this->moneyFigures(period: $period, module: $module, ownerScope: $ownerScope);
        $current = $money['current'];
        $previous = $money['previous'];
        $profit = $current['earnings'] - $current['expenses'];
        $previousProfit = $previous['earnings'] - $previous['expenses'];
        $margin = $current['earnings'] > 0 ? round($profit / $current['earnings'] * 100, 1) : 0.0;
        $previousMargin = $previous['earnings'] > 0 ? round($previousProfit / $previous['earnings'] * 100, 1) : 0.0;
        $flowMax = max(abs($current['earnings']), abs($current['expenses']), abs($profit), 1);
        $moduleRows = $this->moduleRows(period: $period, module: $module, current: $current, ownerScope: $ownerScope);

        return view('admin-views.analytics.profit-loss', [
            'showsExpenses' => $showsExpenses,
            'guide' => $this->guide(showsExpenses: $showsExpenses, breakdowns: [
                $this->netProfitBreakdown(current: $current, profit: $profit, caption: $period['label']),
                $module === null ? $this->moduleProfitBreakdown(rows: $moduleRows, profit: $profit, caption: $period['label']) : null,
            ]),
            'pageTitle' => translate('Profit & loss'),
            'pageSubtitle' => translate('Analyze overall marketplace earnings, expenses and profitability trends.'),
            'filterUrl' => route('admin.analytics.profit-loss-overview'),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->ledgerScopeFilter(request: $request, source: $money['source']),
            'periodLabel' => $period['label'],
            'cards' => [
                ['label' => translate('Admin earnings'), 'value' => $this->kpiMoney(usdAmount: $current['earnings']), 'title' => $this->fullMoney(usdAmount: $current['earnings']), 'growth' => $this->growthBadge(current: $current['earnings'], previous: $previous['earnings']), 'bar' => 100, 'tone' => 'good', 'note' => translate('100% revenue base')],
                ...($showsExpenses ? [['label' => translate('Total expenses'), 'value' => $this->kpiMoney(usdAmount: $current['expenses']), 'title' => $this->fullMoney(usdAmount: $current['expenses']), 'growth' => $this->growthBadge(current: $current['expenses'], previous: $previous['expenses'], higherIsBetter: false), 'bar' => min($this->sharePercent(part: $current['expenses'], total: $current['earnings']), 100), 'tone' => 'bad', 'note' => translate(':percent% of earnings', ['percent' => $this->sharePercent(part: $current['expenses'], total: $current['earnings'])])]] : []),
                ['label' => translate('Net profit / loss'), 'value' => $this->kpiMoney(usdAmount: $profit), 'title' => $this->fullMoney(usdAmount: $profit), 'growth' => $this->growthBadge(current: $profit, previous: $previousProfit), 'bar' => min(abs($margin), 100), 'tone' => $profit < 0 ? 'bad' : 'good', 'note' => translate(':percent% of earnings', ['percent' => $margin])],
                $this->profitMarginCard(margin: $margin, previousMargin: $previousMargin, hasPreviousEarnings: $previous['earnings'] > 0),
            ],
            'split' => [
                'expenses_share' => $this->sharePercent(part: $current['expenses'], total: max($current['earnings'], $current['expenses'])),
                'profit_share' => $this->sharePercent(part: max($profit, 0), total: max($current['earnings'], $current['expenses'])),
                'expenses' => $this->fullMoney(usdAmount: $current['expenses']),
                'expenses_title' => $this->fullMoney(usdAmount: $current['expenses']),
                'profit' => $this->fullMoney(usdAmount: $profit),
                'profit_title' => $this->fullMoney(usdAmount: $profit),
                'earnings' => $this->fullMoney(usdAmount: $current['earnings']),
                'earnings_title' => $this->fullMoney(usdAmount: $current['earnings']),
            ],
            'flow' => [
                ['label' => translate('Admin earnings'), 'value' => $this->fullMoney(usdAmount: $current['earnings']), 'bar' => $this->sharePercent(part: abs($current['earnings']), total: $flowMax), 'tone' => 'good'],
                ...($showsExpenses ? [['label' => translate('Expenses'), 'value' => $this->fullMoney(usdAmount: $current['expenses']), 'bar' => $this->sharePercent(part: abs($current['expenses']), total: $flowMax), 'tone' => 'bad']] : []),
                ['label' => translate('Net profit'), 'value' => $this->fullMoney(usdAmount: $profit), 'bar' => $this->sharePercent(part: abs($profit), total: $flowMax), 'tone' => $profit < 0 ? 'bad' : 'good'],
            ],
            'contribution' => $this->contribution(current: $current),
            'contributionTotals' => [
                ['label' => translate('Total platform earnings'), 'value' => $this->fullMoney(usdAmount: $current['earnings']), 'negative' => false],
                ...($showsExpenses ? [['label' => translate('Total expenses'), 'value' => $this->fullMoney(usdAmount: -$current['expenses']), 'negative' => true]] : []),
            ],
            'trend' => $this->trend(period: $period, module: $module, source: $money['source'], ownerScope: $ownerScope, showsExpenses: $showsExpenses),
            'modules' => $this->modules(rows: $moduleRows),
            'comparison' => [
                'current' => $this->compactMoney(usdAmount: $profit),
                'current_title' => $this->fullMoney(usdAmount: $profit),
                'current_tone' => $profit < 0 ? 'bad' : 'good',
                'previous' => $this->compactMoney(usdAmount: $previousProfit),
                'previous_title' => $this->fullMoney(usdAmount: $previousProfit),
                'growth' => $this->moneyGrowthBadge(current: $profit, previous: $previousProfit),
                'growth_title' => $this->moneyGrowthTitle(current: $profit, previous: $previousProfit),
            ],
        ]);
    }

    private function contribution(array $current): array
    {
        $rows = [];
        foreach ($current['sources'] as $key => $value) {
            $rows[] = ['label' => $this->earningSourceLabels()[$key] ?? $key, 'amount' => $value];
        }
        foreach ($current['types'] as $key => $value) {
            $rows[] = ['label' => $this->expenseTypeLabels()[$key] ?? $key, 'amount' => -$value];
        }

        $rows = array_filter($rows, fn (array $row): bool => abs($row['amount']) > 0.000001);
        usort($rows, fn (array $first, array $second): int => $second['amount'] <=> $first['amount']);
        $max = max(array_map(fn (array $row): float => abs($row['amount']), $rows) ?: [1]);

        return array_map(fn (array $row): array => ['label' => $row['label'], 'value' => $this->fullMoney(usdAmount: $row['amount']), 'bar' => $this->sharePercent(part: abs($row['amount']), total: $max), 'negative' => $row['amount'] < 0], $rows);
    }

    private function trend(array $period, ?string $module, string $source, ?array $ownerScope, bool $showsExpenses): array
    {
        $money = $this->moneyTrend(period: $period, module: $module, source: $source, ownerScope: $ownerScope);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $pick = fn (string $key): array => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $money['current'][$bucket][$key] ?? 0), array_keys($buckets));

        return [
            'available' => $source === self::SOURCE_LEDGER,
            'chart' => [
                'type' => 'bar-lines',
                'labels' => array_values($buckets),
                'lines' => [
                    ['name' => translate('Admin earnings'), 'data' => $pick('revenue')],
                    ...($showsExpenses ? [['name' => translate('Expenses'), 'data' => $pick('expenses')]] : []),
                    ['name' => translate('Net profit'), 'data' => $pick('profit')],
                ],
                'colors' => $showsExpenses ? ['#10b981', '#ef4444', '#1e3a8a'] : ['#10b981', '#1e3a8a'],
                'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
                'isMoney' => true,
            ],
        ];
    }

    private function moduleRows(array $period, ?string $module, array $current, ?array $ownerScope): array
    {
        $keys = $module === null ? array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules())) : [$module];
        $rows = [];

        foreach ($keys as $key) {
            $window = $this->moneyFigures(period: $period, module: $key, ownerScope: $ownerScope)['current'];
            $rows[$key] = ['earnings' => $window['earnings'], 'expenses' => $window['expenses'], 'net' => $window['earnings'] - $window['expenses']];
        }

        $unassignedEarnings = $current['earnings'] - array_sum(array_column($rows, 'earnings'));
        $unassignedExpenses = $current['expenses'] - array_sum(array_column($rows, 'expenses'));

        if ($module === null && (abs($unassignedEarnings) > 0.005 || abs($unassignedExpenses) > 0.005)) {
            $rows[self::UNASSIGNED_MODULE] = ['earnings' => $unassignedEarnings, 'expenses' => $unassignedExpenses, 'net' => $unassignedEarnings - $unassignedExpenses];
        }

        return $rows;
    }

    private function moduleLabel(string $key): string
    {
        return $key === self::UNASSIGNED_MODULE ? translate('Not tied to a module') : ($this->moduleLabels()[$key] ?? $key);
    }

    private function netProfitBreakdown(array $current, float $profit, string $caption): array
    {
        return $this->guideBreakdown(
            title: translate('How net profit is worked out'),
            caption: $caption,
            lines: [
                ...$this->keyedLines(values: $current['sources'], labels: $this->earningSourceLabels()),
                $this->guideRemainder(label: translate('Other earnings'), total: $current['earnings'], sumOfParts: array_sum($current['sources'])),
                $this->guideLine(label: translate('Admin earnings'), value: $current['earnings'], operator: '', isSubtotal: true),
                ...$this->keyedLines(values: $current['types'], labels: $this->expenseTypeLabels(), isNegative: true),
                $this->guideRemainder(label: translate('Other expenses'), total: -$current['expenses'], sumOfParts: -array_sum($current['types'])),
            ],
            totalLabel: translate('Net profit / loss'),
            total: $profit,
        );
    }

    private function moduleProfitBreakdown(array $rows, float $profit, string $caption): array
    {
        $lines = [];

        foreach ($rows as $key => $row) {
            $lines[] = $this->guideLine(label: $this->moduleLabel(key: (string) $key), value: $row['net'], isOptional: true);
        }

        return $this->guideBreakdown(
            title: translate('Net profit by module'),
            caption: $caption,
            lines: [...$lines, $this->guideRemainder(label: translate('Other'), total: $profit, sumOfParts: array_sum(array_column($rows, 'net')))],
            totalLabel: translate('Net profit / loss'),
            total: $profit,
            isModuleComparison: true,
        );
    }

    private function modules(array $rows): array
    {
        $totalNet = array_sum(array_map(fn (array $row): float => abs($row['net']), $rows));
        $max = max(array_merge(array_column($rows, 'earnings'), array_column($rows, 'expenses'), [1]));

        return array_map(fn (string $key, array $row): array => [
            'label' => $this->moduleLabel(key: (string) $key),
            'net' => $this->compactMoney(usdAmount: $row['net']),
            'net_title' => $this->fullMoney(usdAmount: $row['net']),
            'is_loss' => $row['net'] < 0,
            'tone' => $row['net'] < 0 ? 'bad' : $key,
            'share' => $this->sharePercent(part: abs($row['net']), total: $totalNet),
            'earnings' => $this->compactMoney(usdAmount: $row['earnings']),
            'earnings_title' => $this->fullMoney(usdAmount: $row['earnings']),
            'expenses' => $this->compactMoney(usdAmount: $row['expenses']),
            'expenses_title' => $this->fullMoney(usdAmount: $row['expenses']),
            'earnings_bar' => $this->sharePercent(part: $row['earnings'], total: $max),
            'expenses_bar' => $this->sharePercent(part: $row['expenses'], total: $max),
            'key' => $key,
        ], array_keys($rows), $rows);
    }

    private function guide(bool $showsExpenses, array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Admin earnings'), formula: translate('What the marketplace itself earned: commission on vendor sales, sales of your own in-house products, delivery charges you collect, subscription fees and auction fees. Money that belongs to vendors is not included.'), note: translate('For dates before the accounting records started, the figure comes from the older earning report.')),
            ...($showsExpenses ? [$this->guideRow(figure: translate('Total expenses'), formula: translate('Money the marketplace paid out of its own pocket: discounts and free delivery you funded, wallet top-up bonuses, referral rewards, loyalty points converted to wallet money, deliveryman earnings, courier fees and wallet adjustments.'), note: translate('Loyalty points become an expense only when a customer converts them to wallet money, not when they are earned. For dates before the accounting records started, the older expense report is used.'))] : []),
            $this->guideRow(figure: translate('Net profit / loss'), formula: translate('Earnings minus expenses. Example: $5,000 earned and $1,200 spent give a profit of $3,800. A negative number means a loss.'), note: translate('Tax customers pay on products and delivery is held for the government, so it is not earnings and does not change profit.')),
            $this->guideRow(figure: translate('Profit margin'), formula: translate('How much of what you earned you kept as profit. Example: $3,800 profit on $5,000 of earnings is a 76% margin.'), note: translate('The change is shown in percentage points (pp). A margin going from 20% to 25% shows +5pp.')),
            $this->guideRow(figure: translate('Profit contribution by source'), formula: translate('Each kind of earning adds to profit and each kind of expense takes away from it. Example: $3,000 of commission adds $3,000, and $500 of free delivery takes away $500.')),
            $this->guideRow(figure: translate('Profit & loss by module'), formula: translate('Each business module\'s earnings minus its expenses, and its share of the total.'), note: translate('Money that cannot be linked to a single module is shown as Not tied to a module.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Total growth'), formula: translate('How much net profit rose or fell against the previous period. When the previous period had nothing, the amount is shown instead.')),
        ]);
    }

    private function profitMarginCard(float $margin, float $previousMargin, bool $hasPreviousEarnings): array
    {
        $card = ['label' => translate('Profit margin'), 'value' => $margin.'%', 'bar' => min(abs($margin), 100), 'tone' => 'navy'];

        if (! $hasPreviousEarnings) {
            return $card + ['growth' => $this->growthBadge(current: $margin, previous: 0.0), 'note' => translate('No earnings in the previous period')];
        }

        $marginChange = round($margin - $previousMargin, 1);

        return $card + [
            'growth' => ['text' => ($marginChange >= 0 ? '+' : '').$marginChange.'pp', 'direction' => $marginChange > 0 ? 'up' : ($marginChange < 0 ? 'down' : 'flat'), 'tone' => $marginChange > 0 ? 'good' : ($marginChange < 0 ? 'bad' : 'neutral')],
            'note' => translate('Previous period :percent%', ['percent' => $previousMargin]),
        ];
    }
}
