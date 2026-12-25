<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\ProductPortfolioCountService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;

class ModulePerformanceController extends Controller
{
    use AnalyticsPresentationTrait;

    private const MODULE_COLORS = [BusinessModule::RETAIL => '#1d9bf0', BusinessModule::WHOLESALE => '#8b5cf6', BusinessModule::AUCTION => '#f59e0b'];

    private const TRENDED_MODULES = [BusinessModule::RETAIL, BusinessModule::WHOLESALE];

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly ProductPortfolioCountService $productPortfolioCountService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $scope = $request->scope();
        $period = $this->reportPeriod(request: $request);
        $permitted = array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules()));
        $modules = $module === null ? $permitted : array_values(array_intersect($permitted, [$module]));
        $figures = $this->moduleFigures(period: $period, modules: $modules, scope: $scope);
        $total = array_sum(array_column($figures, 'sales'));
        $previousTotal = array_sum(array_column($figures, 'previous_sales'));
        $orders = array_sum(array_column($figures, 'orders'));
        $leader = $figures === [] ? null : array_reduce(array_keys($figures), fn (?string $carry, string $key): string => $carry === null || $figures[$key]['orders'] > $figures[$carry]['orders'] ? $key : $carry);

        return view('admin-views.analytics.modules', [
            'guide' => $this->guide(breakdowns: [
                $this->moduleTotalBreakdown(title: translate('How total sales is made up'), figures: $figures, column: 'sales', totalLabel: translate('Total sales'), total: $total, caption: $period['label'], isMoney: true),
                $this->moduleTotalBreakdown(title: translate('How total orders are made up'), figures: $figures, column: 'orders', totalLabel: translate('Total orders'), total: $orders, caption: $period['label'], isMoney: false),
            ]),
            'pageTitle' => translate('Module performance'),
            'pageSubtitle' => translate('Compare sales, orders and activity across the enabled business modules.'),
            'filterUrl' => route('admin.analytics.module-performance'),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'summary' => [
                'sales' => $this->kpiMoney(usdAmount: $total),
                'full_sales' => $this->fullMoney(usdAmount: $total),
                'sales_growth' => $this->growthBadge(current: $total, previous: $previousTotal),
                'previous_sales' => translate('Previous period :amount', ['amount' => $this->kpiMoney(usdAmount: $previousTotal)]),
                'full_previous_sales' => translate('Previous period :amount', ['amount' => $this->fullMoney(usdAmount: $previousTotal)]),
                'sales_bar' => $this->sharePercent(part: $total, total: max($total, $previousTotal)),
                'orders' => $this->compactNumber(value: $orders),
                'full_orders' => number_format($orders),
                'orders_note' => (isSingularCount(count($figures)) ? translate('Across :count module', ['count' => count($figures)]) : translate('Across :count modules', ['count' => count($figures)])),
                'orders_bar' => $leader === null ? 0.0 : $this->sharePercent(part: $figures[$leader]['orders'], total: $orders),
                'leader' => $leader === null ? null : (isSingularCount($this->compactNumber(value: $figures[$leader]['orders'])) ? translate('Leading: :module (:count order)', ['module' => $this->moduleLabels()[$leader], 'count' => $this->compactNumber(value: $figures[$leader]['orders'])]) : translate('Leading: :module (:count orders)', ['module' => $this->moduleLabels()[$leader], 'count' => $this->compactNumber(value: $figures[$leader]['orders'])])),
                'full_leader' => $leader === null ? null : (isSingularCount(number_format($figures[$leader]['orders'])) ? translate('Leading: :module (:count order)', ['module' => $this->moduleLabels()[$leader], 'count' => number_format($figures[$leader]['orders'])]) : translate('Leading: :module (:count orders)', ['module' => $this->moduleLabels()[$leader], 'count' => number_format($figures[$leader]['orders'])])),
                'is_active_shown' => $module === null,
                'active' => count($permitted),
                'available' => count($this->moduleLabels()),
                'active_labels' => array_map(fn (string $key): array => ['key' => $key, 'label' => $this->moduleLabels()[$key]], $permitted),
            ],
            'rows' => $this->rows(figures: $figures, total: $total, scope: $scope),
            'trend' => $this->trend(period: $period, modules: $modules, sellerIs: $this->scopeSellerIs(scope: $scope)),
            'hasAuction' => in_array(BusinessModule::AUCTION, $modules, true),
        ]);
    }

    private function moduleFigures(array $period, array $modules, string $scope): array
    {
        $sellerIs = $this->scopeSellerIs(scope: $scope);
        $addedBy = $this->scopeProductAddedBy(scope: $scope);
        $isInHouse = $scope === AnalyticsPeriod::SCOPE_ADMIN;
        $current = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['start'], to: $period['end'], sellerIs: $sellerIs);
        $previous = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['previous_start'], to: $period['previous_end'], sellerIs: $sellerIs);
        $placedOrders = fn (string $key, CarbonInterface $from, CarbonInterface $to): int => array_sum($this->orderDailySummaryAnalyticsService->getStatusCountsBetween(from: $from, to: $to, businessModule: $key, sellerIs: $sellerIs));
        $auction = in_array(BusinessModule::AUCTION, $modules, true) ? $this->auctionFigures(period: $period, sellerIs: $sellerIs) : null;
        $figures = [];

        foreach ($modules as $key) {
            $isAuction = $key === BusinessModule::AUCTION;
            $figures[$key] = [
                'sales' => $isAuction ? (float) ($auction['current']['sales'] ?? 0) : ($current[$key]['sales'] ?? 0.0),
                'orders' => $isAuction ? (int) ($auction['current']['orders'] ?? 0) : $placedOrders($key, $period['start'], $period['end']),
                'previous_sales' => $isAuction ? (float) ($auction['previous']['sales'] ?? 0) : ($previous[$key]['sales'] ?? 0.0),
                'previous_orders' => $isAuction ? (int) ($auction['previous']['orders'] ?? 0) : $placedOrders($key, $period['previous_start'], $period['previous_end']),
                'vendors' => $isInHouse ? 0 : ($isAuction ? (int) ($auction['current']['vendors'] ?? 0) : $this->orderAnalyticsService->countActiveParticipants(from: $period['start'], to: $period['end'], businessModule: $key)['vendors']),
                'products' => $isAuction ? (int) ($auction['current']['products'] ?? 0) : $this->productPortfolioCountService->getCounts(businessModule: $key, addedBy: $addedBy)['active'] ?? 0,
            ];
        }

        return $figures;
    }

    private function auctionFigures(array $period, ?string $sellerIs): ?array
    {
        $event = new AnalyticsModuleFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            businessModule: BusinessModule::AUCTION,
            needsLegacyMoney: false,
            sellerIs: $sellerIs,
        );
        event($event);

        return $event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION] ?? null;
    }

    private function moduleTotalBreakdown(string $title, array $figures, string $column, string $totalLabel, float $total, string $caption, bool $isMoney): array
    {
        $lines = [];

        foreach ($figures as $key => $figure) {
            $lines[] = $this->guideLine(label: $this->moduleLabels()[$key], value: $figure[$column], isMoney: $isMoney, isOptional: true);
        }

        return $this->guideBreakdown(title: $title, caption: $caption, lines: $lines, totalLabel: $totalLabel, total: $total, isMoney: $isMoney);
    }

    private function rows(array $figures, float $total, string $scope): array
    {
        $ranked = $figures;
        uasort($ranked, fn (array $first, array $second): int => $second['sales'] <=> $first['sales']);
        $rank = 0;
        $largest = max(array_merge([1], array_column($figures, 'sales'), array_column($figures, 'previous_sales')));
        $rows = [];

        foreach ($ranked as $key => $figure) {
            $rows[] = [
                'key' => $key,
                'rank' => ++$rank,
                'label' => $this->moduleLabels()[$key],
                'sales' => $this->compactMoney(usdAmount: $figure['sales']),
                'full_sales' => $this->fullMoney(usdAmount: $figure['sales']),
                'previous_sales' => $this->compactMoney(usdAmount: $figure['previous_sales']),
                'full_previous_sales' => $this->fullMoney(usdAmount: $figure['previous_sales']),
                'growth' => $this->growthBadge(current: $figure['sales'], previous: $figure['previous_sales']),
                'share' => $this->sharePercent(part: $figure['sales'], total: $total),
                'bar' => $this->sharePercent(part: $figure['sales'], total: $largest),
                'previous_bar' => $this->sharePercent(part: $figure['previous_sales'], total: $largest),
                'orders' => $this->compactNumber(value: $figure['orders']),
                'full_orders' => number_format($figure['orders']),
                'vendors' => $figure['vendors'] === null ? '—' : $this->compactNumber(value: $figure['vendors']),
                'full_vendors' => $figure['vendors'] === null ? null : number_format($figure['vendors']),
                'products' => $figure['products'] === null ? '—' : $this->compactNumber(value: $figure['products']),
                'full_products' => $figure['products'] === null ? null : number_format($figure['products']),
                'url' => route('admin.analytics.business-overview', ['business_module' => $key, 'scope' => $scope]),
            ];
        }

        return $rows;
    }

    private function trend(array $period, array $modules, ?string $sellerIs): array
    {
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $lines = [];
        $colors = [];

        foreach (array_intersect($modules, self::TRENDED_MODULES) as $key) {
            $sales = $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $key, sellerIs: $sellerIs);
            $lines[] = ['name' => $this->moduleLabels()[$key], 'data' => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $sales[$bucket]['sales'] ?? 0), array_keys($buckets))];
            $colors[] = self::MODULE_COLORS[$key];
        }

        return [
            'type' => 'bar-lines',
            'labels' => array_values($buckets),
            'lines' => $lines,
            'colors' => $colors,
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'isMoney' => true,
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total sales'), formula: translate('The money customers paid for orders in your dates, including tax and shipping and after discounts, with approved refunds taken off. For auctions, the winning bids of auctions sold in your dates. Example: Retail $700, Wholesale $250 and Auction $50 give $1,000.'), note: translate('The line under the amount shows the same figure for the previous period.')),
            $this->guideRow(figure: translate('Total orders'), formula: translate('Every order placed in your dates, added up across modules, including canceled, failed and returned ones. For auctions, each sold auction counts as one order.')),
            $this->guideRow(figure: translate('Leading'), formula: translate('The module with the most orders in your dates. The bar under Total orders shows its share of all orders. Example: Retail with 900 of 1,245 orders fills 72.3% of the bar.')),
            $this->guideRow(figure: translate('Active modules'), formula: translate('The business modules currently enabled for your marketplace are selected from the available modules.')),
            $this->guideRow(figure: translate('Sales share by module'), formula: translate('Each module\'s part of total sales. Example: $250 of $1,000 is 25%.')),
            $this->guideRow(figure: translate('Sales ranking'), formula: translate('Modules ordered from the highest to the lowest sales, with the change against the previous period.')),
            $this->guideRow(figure: translate('Module performance trend'), formula: translate('Retail and wholesale sales over time. Auction is counted in the totals but not drawn on this chart.')),
            $this->guideRow(figure: translate('Ownership'), formula: translate('All shows the whole marketplace. In-house keeps your own store\'s orders, products and admin auctions; Vendors keeps vendor orders, vendor products and vendor and customer auctions.'), note: translate('Active vendors show 0 under In-house.')),
            $this->guideRow(figure: translate('Active vendors'), formula: translate('Vendors who received at least one order in the module during your dates.'), note: translate('For auctions, vendors who sold at least one auction in your dates.')),
            $this->guideRow(figure: translate('Active products'), formula: translate('Products that are approved and switched on in the module today.'), note: translate('This number ignores the dates you picked. For auctions, approved and switched-on auction listings.')),
        ]);
    }
}
