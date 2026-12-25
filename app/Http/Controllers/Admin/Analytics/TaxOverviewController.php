<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\OrderTaxAnalyticsService;
use App\Services\New\Analytics\ShopAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use Illuminate\Contracts\View\View;

class TaxOverviewController extends Controller
{
    use AnalyticsPresentationTrait;

    private const TOP_STORE_LIMIT = 5;

    private const NO_PREVIOUS_TAX = 0.000001;

    private const PAYER_CUSTOMER = 'customer';

    private const AUCTION_OWNER_PAYERS = ['admin' => OrderTaxAnalyticsService::PAYER_ADMIN, 'seller' => OrderTaxAnalyticsService::PAYER_VENDOR, 'customer' => self::PAYER_CUSTOMER];

    public function __construct(
        private readonly OrderTaxAnalyticsService $orderTaxAnalyticsService,
        private readonly ShopAnalyticsService $shopAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $auctionFigures = $this->auctionTaxFigures(period: $period, module: $module);
        $auctionTax = $auctionFigures['tax'] ?? null;
        $payers = $this->scopedPayers(scope: $request->scope());
        $current = $this->moduleTotals(collected: $this->orderTaxAnalyticsService->getCollectedTaxByModule(from: $period['start'], to: $period['end'], businessModule: $module), auction: $auctionTax['current'] ?? null, scopedPayers: $payers);
        $previous = $this->moduleTotals(collected: $this->orderTaxAnalyticsService->getCollectedTaxByModule(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module), auction: $auctionTax['previous'] ?? null, scopedPayers: $payers);
        $modules = $module === null ? array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules())) : [$module];
        $isCustomerTaxCovered = $auctionTax !== null;
        $isModuleSplitShown = $module === null;

        return view('admin-views.analytics.tax', [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, modules: $modules, current: $current, isCustomerTaxCovered: $isCustomerTaxCovered, isModuleSplitShown: $isModuleSplitShown), isCustomerTaxCovered: $isCustomerTaxCovered, isModuleSplitShown: $isModuleSplitShown),
            'pageTitle' => translate('Tax overview'),
            'pageSubtitle' => translate('Marketplace tax collected, who it is collected for, and how it moves across modules.'),
            'filterUrl' => route('admin.analytics.tax-overview'),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'comparedRange' => translate('Vs :range', ['range' => $this->periodLabel(start: $period['previous_start'], end: $period['previous_end'])]),
            'summary' => $this->summary(current: $current, previous: $previous, isCustomerTaxCovered: $isCustomerTaxCovered),
            'moduleTax' => $isModuleSplitShown ? $this->moduleTax(modules: $modules, current: $current, previous: $previous) : null,
            'trend' => $this->trend(period: $period, module: $module, scopedPayers: $payers, auctionTrend: $auctionFigures['tax_trend'] ?? null),
            'adminAnalysis' => $this->adminAnalysis(modules: $modules, current: $current),
            'vendorAnalysis' => $this->vendorAnalysis(period: $period, module: $module, scope: $request->scope(), auctionStores: $auctionFigures['tax_by_seller'] ?? null),
            'customerTax' => $this->customerTax(current: $current, previous: $previous, auctionAvailable: $isCustomerTaxCovered),
        ]);
    }

    private function auctionTaxFigures(array $period, ?string $module): array
    {
        $event = new AnalyticsModuleFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            businessModule: $module,
            needsLegacyMoney: false,
            needsTax: true,
            interval: $period['interval'],
        );
        event($event);

        return $event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION] ?? [];
    }

    private function scopedPayers(string $scope): ?array
    {
        return match ($scope) {
            AnalyticsPeriod::SCOPE_ADMIN => [OrderTaxAnalyticsService::PAYER_ADMIN],
            AnalyticsPeriod::SCOPE_VENDOR => [OrderTaxAnalyticsService::PAYER_VENDOR, self::PAYER_CUSTOMER],
            default => null,
        };
    }

    private function moduleTotals(array $collected, ?array $auction, ?array $scopedPayers): array
    {
        if ($auction !== null) {
            foreach (self::AUCTION_OWNER_PAYERS as $owner => $payer) {
                $collected[BusinessModule::AUCTION][$payer] = ($collected[BusinessModule::AUCTION][$payer] ?? 0) + ($auction[$owner] ?? 0);
            }
        }

        if ($scopedPayers !== null) {
            $collected = array_map(fn (array $amounts): array => array_intersect_key($amounts, array_flip($scopedPayers)), $collected);
        }

        $payers = [OrderTaxAnalyticsService::PAYER_ADMIN => 0.0, OrderTaxAnalyticsService::PAYER_VENDOR => 0.0, self::PAYER_CUSTOMER => 0.0];
        $byModule = [];

        foreach ($collected as $moduleKey => $amounts) {
            $byModule[$moduleKey] = array_sum($amounts);
            foreach ($amounts as $payer => $amount) {
                $payers[$payer] = ($payers[$payer] ?? 0) + $amount;
            }
        }

        return ['payers' => $payers, 'modules' => $byModule, 'admin_by_module' => array_map(fn (array $amounts): float => $amounts[OrderTaxAnalyticsService::PAYER_ADMIN] ?? 0.0, $collected), 'total' => array_sum($payers)];
    }

    private function summary(array $current, array $previous, bool $isCustomerTaxCovered): array
    {
        $cards = [['key' => 'total', 'label' => translate('Total tax'), 'value' => $current['total'], 'previous' => $previous['total'], 'tone' => 'neutral', 'note' => $isCustomerTaxCovered ? translate('Admin, vendor and customer tax') : translate('Admin and vendor tax')]];
        $payers = [
            OrderTaxAnalyticsService::PAYER_ADMIN => [translate('Admin tax'), 'violet'],
            OrderTaxAnalyticsService::PAYER_VENDOR => [translate('Vendor tax'), 'blue'],
        ];

        if ($isCustomerTaxCovered) {
            $payers[self::PAYER_CUSTOMER] = [translate('Customer tax'), 'amber'];
        }

        foreach ($payers as $payer => [$label, $tone]) {
            $share = $this->sharePercent(part: $current['payers'][$payer], total: $current['total']);
            $cards[] = [
                'key' => $payer,
                'label' => $label,
                'value' => $current['payers'][$payer],
                'previous' => $previous['payers'][$payer],
                'tone' => $tone,
                'note' => $payer === self::PAYER_CUSTOMER ? translate('Auction only · :percent% of total tax', ['percent' => $share]) : translate(':percent% of total tax', ['percent' => $share]),
            ];
        }

        return array_map(fn (array $card): array => $card + [
            'display' => $this->kpiMoney(usdAmount: $card['value']),
            'title' => $this->fullMoney(usdAmount: $card['value']),
            'growth' => $this->taxGrowthBadge(current: $card['value'], previous: $card['previous']),
        ], $cards);
    }

    private function taxGrowthBadge(float $current, float $previous): array
    {
        if (abs($previous) < self::NO_PREVIOUS_TAX) {
            return ['text' => translate('No data last period'), 'direction' => 'flat', 'tone' => 'neutral'];
        }

        return $this->growthBadge(current: $current, previous: $previous);
    }

    private function moduleTax(array $modules, array $current, array $previous): array
    {
        $total = array_sum(array_map(fn (string $key): float => $current['modules'][$key] ?? 0.0, $modules));

        return [
            'total' => $this->compactMoney(usdAmount: $total),
            'full_total' => $this->fullMoney(usdAmount: $total),
            'rows' => array_map(fn (string $key): array => [
                'key' => $key,
                'label' => $this->moduleLabels()[$key] ?? $key,
                'value' => $this->compactMoney(usdAmount: $current['modules'][$key] ?? 0.0),
                'full_value' => $this->fullMoney(usdAmount: $current['modules'][$key] ?? 0.0),
                'share' => $this->sharePercent(part: $current['modules'][$key] ?? 0.0, total: $total),
                'growth' => $this->taxGrowthBadge(current: $current['modules'][$key] ?? 0.0, previous: $previous['modules'][$key] ?? 0.0),
            ], $modules),
        ];
    }

    private function trend(array $period, ?string $module, ?array $scopedPayers, ?array $auctionTrend): array
    {
        $current = $this->trendWithAuctionTax(trend: $this->orderTaxAnalyticsService->getCollectedTaxTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module), auctionTrend: $auctionTrend['current'] ?? []);
        $previous = $this->trendWithAuctionTax(trend: $this->orderTaxAnalyticsService->getCollectedTaxTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module), auctionTrend: $auctionTrend['previous'] ?? []);
        $tabs = [OrderTaxAnalyticsService::PAYER_ADMIN => translate('Admin tax'), OrderTaxAnalyticsService::PAYER_VENDOR => translate('Vendor tax')];

        if ($scopedPayers !== null) {
            $tabs = array_intersect_key($tabs, array_flip($scopedPayers));
        }

        $series = [];
        $labels = [];

        foreach (array_keys($tabs) as $payer) {
            $compared = $this->compareSeries(period: $period, current: $current, previous: $previous, value: fn (?array $bucket): float => $this->chartMoney(usdAmount: $bucket[$payer] ?? 0));
            $labels = $compared['labels'];
            $series[$payer] = ['current' => $compared['current'], 'previous' => $compared['previous']];
        }

        return [
            'type' => 'area',
            'tab' => array_key_first($tabs),
            'labels' => $labels,
            'series' => $series,
            'tabs' => $tabs,
            'money' => array_fill_keys(array_keys($tabs), true),
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function trendWithAuctionTax(array $trend, array $auctionTrend): array
    {
        foreach ($auctionTrend as $owner => $buckets) {
            $payer = self::AUCTION_OWNER_PAYERS[$owner];

            foreach ($buckets as $bucket => $tax) {
                $trend[$bucket][$payer] = ($trend[$bucket][$payer] ?? 0) + $tax;
            }
        }

        return $trend;
    }

    private function storesWithAuctionTax(array $stores, array $auctionStores): array
    {
        foreach ($auctionStores as $sellerId => $tax) {
            $stores[$sellerId] = ($stores[$sellerId] ?? 0) + $tax;
        }

        arsort($stores);

        return $stores;
    }

    private function adminAnalysis(array $modules, array $current): array
    {
        $total = $current['payers'][OrderTaxAnalyticsService::PAYER_ADMIN];

        return [
            'total' => $this->fullMoney(usdAmount: $total),
            'rows' => array_map(fn (string $key): array => [
                'key' => $key,
                'label' => $this->moduleLabels()[$key] ?? $key,
                'value' => $this->compactMoney(usdAmount: $current['admin_by_module'][$key] ?? 0.0),
                'full_value' => $this->fullMoney(usdAmount: $current['admin_by_module'][$key] ?? 0.0),
                'share' => $this->sharePercent(part: $current['admin_by_module'][$key] ?? 0.0, total: $total),
            ], $modules),
        ];
    }

    private function vendorAnalysis(array $period, ?string $module, string $scope, ?array $auctionStores): array
    {
        $isInHouseOnly = $scope === AnalyticsPeriod::SCOPE_ADMIN;
        $stores = $isInHouseOnly ? [] : $this->storesWithAuctionTax(stores: $this->vendorStores(stores: $this->orderTaxAnalyticsService->getCollectedTaxByStore(from: $period['start'], to: $period['end'], businessModule: $module)), auctionStores: $auctionStores['current'] ?? []);
        $previousStores = $isInHouseOnly ? [] : $this->storesWithAuctionTax(stores: $this->vendorStores(stores: $this->orderTaxAnalyticsService->getCollectedTaxByStore(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module)), auctionStores: $auctionStores['previous'] ?? []);
        $storeNames = $this->shopAnalyticsService->getShopNamesByOwner();
        $total = array_sum($stores);
        $top = array_slice($stores, 0, self::TOP_STORE_LIMIT, true);
        $rows = [];

        foreach ($top as $storeKey => $amount) {
            $rows[] = [
                'label' => $storeNames[$storeKey] ?? translate('Unknown store'),
                'value' => $this->compactMoney(usdAmount: $amount),
                'full_value' => $this->fullMoney(usdAmount: $amount),
                'share' => $this->sharePercent(part: $amount, total: $total),
                'growth' => $this->taxGrowthBadge(current: $amount, previous: $previousStores[$storeKey] ?? 0.0),
            ];
        }

        $others = $total - array_sum($top);
        if ($others > 0.000001) {
            $previousOthers = array_sum(array_diff_key($previousStores, $top));
            $rows[] = [
                'label' => translate('Others'),
                'value' => $this->compactMoney(usdAmount: $others),
                'full_value' => $this->fullMoney(usdAmount: $others),
                'share' => $this->sharePercent(part: $others, total: $total),
                'growth' => $this->taxGrowthBadge(current: $others, previous: $previousOthers),
            ];
        }

        return ['total' => $this->fullMoney(usdAmount: $total), 'rows' => $rows];
    }

    private function vendorStores(array $stores): array
    {
        return array_filter($stores, fn (string|int $storeKey): bool => (string) $storeKey !== OrderTaxAnalyticsService::PAYER_ADMIN, ARRAY_FILTER_USE_KEY);
    }

    private function customerTax(array $current, array $previous, bool $auctionAvailable): array
    {
        return [
            'available' => $auctionAvailable,
            'value' => $this->compactMoney(usdAmount: $current['payers'][self::PAYER_CUSTOMER]),
            'full_value' => $this->fullMoney(usdAmount: $current['payers'][self::PAYER_CUSTOMER]),
            'share' => $this->sharePercent(part: $current['payers'][self::PAYER_CUSTOMER], total: $current['total']),
            'growth' => $this->taxGrowthBadge(current: $current['payers'][self::PAYER_CUSTOMER], previous: $previous['payers'][self::PAYER_CUSTOMER]),
            'module' => $this->moduleLabels()[BusinessModule::AUCTION] ?? BusinessModule::AUCTION,
        ];
    }

    private function guideBreakdowns(array $period, array $modules, array $current, bool $isCustomerTaxCovered, bool $isModuleSplitShown): array
    {
        $payerLabels = [
            OrderTaxAnalyticsService::PAYER_ADMIN => translate('Admin tax'),
            OrderTaxAnalyticsService::PAYER_VENDOR => translate('Vendor tax'),
        ];

        if ($isCustomerTaxCovered) {
            $payerLabels[self::PAYER_CUSTOMER] = translate('Customer tax');
        }
        $payerLines = [];

        foreach ($payerLabels as $payer => $label) {
            $payerLines[] = $this->guideLine(label: $label, value: (float) $current['payers'][$payer], operator: $payerLines === [] ? '' : self::GUIDE_PLUS);
        }

        $payerLines[] = $this->guideRemainder(label: translate('Other payers'), total: (float) $current['total'], sumOfParts: (float) array_sum(array_intersect_key($current['payers'], $payerLabels)));
        $moduleLines = [];
        $moduleSum = 0.0;

        foreach ($modules as $moduleKey) {
            $value = (float) ($current['modules'][$moduleKey] ?? 0.0);
            $moduleSum += $value;
            $moduleLines[] = $this->guideLine(label: $this->moduleLabels()[$moduleKey] ?? $moduleKey, value: $value, operator: $moduleLines === [] ? '' : self::GUIDE_PLUS);
        }

        $moduleLines[] = $this->guideRemainder(label: translate('Other modules'), total: (float) $current['total'], sumOfParts: $moduleSum);

        return [
            $this->guideBreakdown(title: translate('How total tax is made up'), caption: $period['label'], lines: $payerLines, totalLabel: translate('Total tax'), total: (float) $current['total']),
            $isModuleSplitShown ? $this->guideBreakdown(title: translate('How total tax splits by module'), caption: $period['label'], lines: $moduleLines, totalLabel: translate('Total tax'), total: (float) $current['total'], isModuleComparison: true) : null,
        ];
    }

    private function guide(array $breakdowns, bool $isCustomerTaxCovered, bool $isModuleSplitShown): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: array_values(array_filter([
            $this->guideRow(figure: translate('Total tax'), formula: translate('All tax charged on delivered orders in your dates: admin tax plus vendor tax plus customer tax. Example: $120 admin tax, $300 vendor tax and $30 customer tax give $450 total tax.'), note: translate('Admin and vendor tax are counted on the day the tax was charged, and only for orders that are now delivered. Canceled, returned and undelivered orders are left out.')),
            $this->guideRow(figure: translate('Admin tax'), formula: translate('Tax on delivered orders sold by your own in-house store.')),
            $this->guideRow(figure: translate('Comparison with the previous period'), formula: translate('Each figure is compared with the dates shown under the cards. No data last period means no delivered order with tax was recorded then, so there is nothing to compare with.'), note: translate('Only orders whose status is Delivered now are counted.')),
            $this->guideRow(figure: translate('Vendor tax'), formula: translate('Tax on delivered orders sold by vendor stores. Each vendor collects it on their own sales.')),
            $isCustomerTaxCovered ? $this->guideRow(figure: translate('Customer tax'), formula: translate('VAT that winning bidders pay on top of the price when they claim an auction item.'), note: translate('Shown only when the Auction module is turned on.'), modules: [BusinessModule::AUCTION]) : null,
            $isModuleSplitShown ? $this->guideRow(figure: translate('Tax by module'), formula: translate('Total tax split by where the sale happened: retail, wholesale or auction. The percentage is each module\'s share of the total. Example: $90 of $450 is 20%.'), isModuleComparison: true) : null,
            $this->guideRow(figure: translate('Tax trend'), formula: translate('Admin tax or vendor tax for each day, week or month of your dates.')),
            $this->guideRow(figure: translate('Admin tax analysis'), formula: translate('Your in-house store\'s tax split by module, with each module\'s share of total admin tax.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Vendor tax analysis'), formula: translate('The vendor stores that collected the most tax. Your in-house store is left out, because its tax is in Admin tax analysis. All other vendor stores are added together as Others.')),
        ])));
    }
}
