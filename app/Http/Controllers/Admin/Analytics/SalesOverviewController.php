<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Events\AnalyticsAuctionOrderFiguresRequestedEvent;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Exports\Analytics\SalesDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\BrandAnalyticsService;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\SalesOverviewBuilder;
use App\Services\New\Analytics\ShopAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SalesOverviewController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'sales-overview';

    private const TOP_STORE_LIMIT = 5;

    private const TOP_PRODUCT_LIMIT = 5;

    private const BREAKDOWN_LIMIT = 5;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
        private readonly BrandAnalyticsService $brandAnalyticsService,
        private readonly ShopAnalyticsService $shopAnalyticsService,
        private readonly SalesOverviewBuilder $salesOverviewBuilder,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $isAuctionReport = $this->isAuctionReport(module: $module);
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());
        $auctionOrders = $this->coversAuctionOrders(module: $module)
            ? $this->requestAuctionOrderFigures(period: $period, sellerId: null, needsSoldList: $isAuctionReport, searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), sellerIs: $sellerIs)
            : null;
        $storeNames = $this->auctionStoreNames();
        $details = $isAuctionReport
            ? $auctionOrders->soldList->withQueryString()
            : $this->orderDetailAnalyticsService->getSalesDetails(
                from: $period['start'],
                to: $period['end'],
                businessModule: $module,
                searchValue: $request->validated('search'),
                sortBy: $request->validated('sort'),
                direction: $request->sortDirection(),
                dataLimit: self::DETAIL_PAGE_SIZE,
                page: $request->validated('page'),
                sellerIs: $sellerIs,
            )->withQueryString();

        return view('admin-views.analytics.sales', [
            ...$this->overview(request: $request, period: $period, module: $module, auctionOrders: $auctionOrders),
            'pageTitle' => translate('Sales overview'),
            'pageSubtitle' => translate('Understand overall sales performance and identify the key drivers behind sales.'),
            'filterUrl' => route('admin.analytics.sales-overview'),
            'exportUrl' => route('admin.analytics.sales-overview.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.sales-overview.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'details' => $details,
            'detailRows' => $isAuctionReport ? $this->auctionDetailRows(rows: $details->items(), storeNames: $storeNames) : $this->detailRows(rows: $details->items(), storeNames: $storeNames),
            'sortLinks' => $this->sortLinks(request: $request),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        abort_if($module === BusinessModule::AUCTION && ! $this->isAuctionReport(module: BusinessModule::AUCTION), 403);
        $period = $this->reportPeriod(request: $request);
        $auctionOrders = $this->coversAuctionOrders(module: $module) ? $this->requestAuctionOrderFigures(period: $period, sellerId: null, sellerIs: $this->scopeSellerIs(scope: $request->scope())) : null;
        $overview = $this->overview(request: $request, period: $period, module: $module, auctionOrders: $auctionOrders, isWithPreviousRates: true);

        return $this->downloadOverviewExport(
            title: translate('Sales overview report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]],
            rows: $this->overviewExportRows(kpis: $overview['kpis'], rates: $overview['rates'], previousRates: $overview['previousRates']),
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overviewExportRows(array $kpis, array $rates, array $previousRates): array
    {
        $summary = translate('Summary');
        [$totalSales, $salesGrowth, $average, $quantity] = $kpis;

        return [
            $this->overviewRow(section: $summary, metric: $totalSales['label'], current: $totalSales['title'], previous: $totalSales['full_previous'], change: $this->overviewChange(growth: $totalSales['growth'])),
            $this->overviewRow(section: $summary, metric: $salesGrowth['label'], current: $salesGrowth['value'], change: $salesGrowth['note_title']),
            $this->overviewRow(section: $summary, metric: $average['label'], current: $average['title'], previous: $average['full_previous'], change: $this->overviewChange(growth: $average['growth'])),
            $this->overviewRow(section: $summary, metric: $quantity['label'], current: $quantity['value'], previous: $quantity['full_previous'], change: $this->overviewChange(growth: $quantity['growth'])),
            ...array_map(fn (array $rate, ?array $previousRate): array => $this->overviewRow(section: translate('Rates'), metric: $rate['label'], current: $rate['value'], previous: $previousRate['value'] ?? '', change: $rate['title'] ?? ''), $rates, $previousRates),
        ];
    }

    private function overview(FilterRequest $request, array $period, ?string $module, ?AnalyticsAuctionOrderFiguresRequestedEvent $auctionOrders, bool $isWithPreviousRates = false): array
    {
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());
        $moduleFigures = $this->moduleFigures(period: $period, module: $module, sellerIs: $sellerIs);
        $current = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $previous = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs);
        $auction = $moduleFigures->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION] ?? null;

        if ($auction !== null) {
            $current = ['total_sales' => $current['total_sales'] + $auction['current']['sales'], 'total_orders' => $current['total_orders'] + $auction['current']['orders']];
            $previous = ['total_sales' => $previous['total_sales'] + $auction['previous']['sales'], 'total_orders' => $previous['total_orders'] + $auction['previous']['orders']];
        }

        $isAuctionReport = $this->isAuctionReport(module: $module);
        $auctionProducts = $isAuctionReport ? $this->auctionProductFigures(request: $request, period: $period, sellerId: null, dataLimit: 1, topLimit: self::TOP_PRODUCT_LIMIT, sellerIs: $sellerIs)->figures : null;
        $storeNames = $this->auctionStoreNames();
        $productFigures = $this->salesOverviewBuilder->getProductFigures(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs, ranking: $request->ranking(), topLimit: self::TOP_PRODUCT_LIMIT, groupLimit: self::BREAKDOWN_LIMIT, needsGroups: ! $isAuctionReport);

        $previousRates = $isWithPreviousRates
            ? ['previousRates' => $isAuctionReport ? $this->auctionRateTiles(statusCounts: $auctionOrders->statusCounts['previous']) : $this->rates(period: ['start' => $period['previous_start'], 'end' => $period['previous_end']], module: $module, sellerIs: $sellerIs, totalOrders: $previous['total_orders'])]
            : [];

        return [
            ...$previousRates,
            'guide' => $this->guide(breakdowns: [$this->salesBridge(period: $period, module: $module, sellerIs: $sellerIs, productSales: $productFigures['product_sales'], totalSales: $current['total_sales'], auction: $auction), ...$this->ordersBreakdowns(period: $period, current: $current, auction: $auction)]),
            'kpis' => $this->kpiCards(period: $period, module: $module, sellerIs: $sellerIs, current: $current, previous: $previous, soldAuctions: ['current' => (int) ($auction['current']['orders'] ?? 0), 'previous' => (int) ($auction['previous']['orders'] ?? 0)]),
            'trend' => $this->trend(period: $period, module: $module, sellerIs: $sellerIs, auctionTrend: $auctionOrders?->salesTrend),
            'rates' => $isAuctionReport ? $this->auctionRateTiles(statusCounts: $auctionOrders->statusCounts['current']) : $this->rates(period: $period, module: $module, sellerIs: $sellerIs, totalOrders: $current['total_orders']),
            'moduleSales' => $this->moduleSales(period: $period, module: $module, sellerIs: $sellerIs, auction: $auction),
            'topStores' => $isAuctionReport ? $this->auctionTopStores(storeSales: $auctionOrders->storeSales, storeNames: $storeNames) : $this->topStores(period: $period, module: $module, sellerIs: $sellerIs, storeNames: $storeNames),
            'topProducts' => $isAuctionReport ? $this->auctionTopProducts(top: $auctionProducts['current']['top']['sales'] ?? [], storeNames: $storeNames) : $this->topProducts(top: $productFigures['top'], storeNames: $storeNames),
            'categories' => $isAuctionReport ? $this->auctionBreakdown(totals: $auctionProducts['category_sales'] ?? [], names: $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_keys($auctionProducts['category_sales'] ?? []))), emptyLabel: translate('Uncategorized')) : $this->breakdown(groups: $productFigures[SalesOverviewBuilder::GROUP_CATEGORY], attribute: SalesOverviewBuilder::GROUP_CATEGORY, names: $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_keys($productFigures[SalesOverviewBuilder::GROUP_CATEGORY]['top'])))),
            'brands' => $isAuctionReport ? $this->auctionBreakdown(totals: $auctionProducts['brand_sales'] ?? [], names: $this->brandAnalyticsService->getNamesByIds(ids: array_filter(array_keys($auctionProducts['brand_sales'] ?? []))), emptyLabel: translate('No brand')) : $this->breakdown(groups: $productFigures[SalesOverviewBuilder::GROUP_BRAND], attribute: SalesOverviewBuilder::GROUP_BRAND, names: $this->brandAnalyticsService->getNamesByIds(ids: array_filter(array_keys($productFigures[SalesOverviewBuilder::GROUP_BRAND]['top'])))),
        ];
    }

    private function auctionStoreNames(): array
    {
        return $this->shopAnalyticsService->getShopNamesByOwner() + [AnalyticsAuctionOrderFiguresRequestedEvent::STORE_KEY_CUSTOMER => translate('Customer')];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        abort_if($request->businessModule() === BusinessModule::AUCTION && ! $this->isAuctionReport(module: BusinessModule::AUCTION), 403);

        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_SALES_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        $period = $this->reportPeriod(request: $request);

        if ($this->isAuctionReport(module: $request->businessModule())) {
            return min(self::EXPORT_ROW_LIMIT, $this->soldAuctionList(request: $request, period: $period, dataLimit: 1)->total());
        }

        return min(self::EXPORT_ROW_LIMIT, $this->orderDetailAnalyticsService->getSalesDetails(from: $period['start'], to: $period['end'], businessModule: $request->businessModule(), searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), dataLimit: 1, sellerIs: $this->scopeSellerIs(scope: $request->scope()))->total());
    }

    public function exportDetails(FilterRequest $request): SalesDetailsExport
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);

        if ($this->isAuctionReport(module: $module)) {
            $sold = $this->soldAuctionList(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT)->items();

            return new SalesDetailsExport(
                rows: $this->auctionDetailRows(rows: $sold, storeNames: $this->auctionStoreNames()),
                filters: $this->exportFilters(criteria: $this->exportCriteria(request: $request, period: $period, module: $module), searchValue: $request->validated('search')),
                total: ['quantity' => count($sold), 'amount' => $this->fullMoney(usdAmount: array_sum(array_column($sold, 'amount')))],
            );
        }

        $rows = $this->orderDetailAnalyticsService->getSalesDetails(
            from: $period['start'],
            to: $period['end'],
            businessModule: $module,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: self::EXPORT_ROW_LIMIT,
            sellerIs: $this->scopeSellerIs(scope: $request->scope()),
        )->items();

        return new SalesDetailsExport(
            rows: $this->detailRows(rows: $rows, storeNames: $this->shopAnalyticsService->getShopNamesByOwner()),
            filters: $this->exportFilters(criteria: $this->exportCriteria(request: $request, period: $period, module: $module), searchValue: $request->validated('search')),
            total: [
                'quantity' => array_sum(array_map(fn (object $row): int => (int) $row->qty, $rows)),
                'amount' => $this->fullMoney(usdAmount: array_sum(array_map(fn (object $row): float => (float) $row->line_amount, $rows))),
            ],
        );
    }

    private function soldAuctionList(FilterRequest $request, array $period, int $dataLimit): LengthAwarePaginator
    {
        return $this->requestAuctionOrderFigures(period: $period, sellerId: null, needsSoldList: true, searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), dataLimit: $dataLimit, sellerIs: $this->scopeSellerIs(scope: $request->scope()))->soldList;
    }

    private function exportCriteria(FilterRequest $request, array $period, ?string $module): array
    {
        return [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]];
    }

    private function auctionTopStores(array $storeSales, array $storeNames): array
    {
        $total = array_sum(array_column($storeSales['current'], 'sales'));

        return array_map(fn (string $storeKey): array => [
            'name' => $storeNames[$storeKey] ?? translate('Unknown store'),
            'value' => $this->compactMoney(usdAmount: $storeSales['current'][$storeKey]['sales']),
            'full_value' => $this->fullMoney(usdAmount: $storeSales['current'][$storeKey]['sales']),
            'share' => $this->sharePercent(part: $storeSales['current'][$storeKey]['sales'], total: $total),
            'growth' => $this->growthBadge(current: $storeSales['current'][$storeKey]['sales'], previous: $storeSales['previous'][$storeKey]['sales'] ?? 0),
        ], array_slice(array_map('strval', array_keys($storeSales['current'])), 0, self::TOP_STORE_LIMIT));
    }

    private function auctionTopProducts(array $top, array $storeNames): array
    {
        return array_map(fn (array $auction): array => [
            'name' => $auction['name'],
            'store' => $storeNames[$this->auctionStoreKey(auction: $auction)] ?? '—',
            'quantity' => number_format($auction['quantity']),
            'sales' => $this->compactMoney(usdAmount: $auction['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $auction['sales']),
        ], array_values($top));
    }

    private function auctionBreakdown(array $totals, array $names, string $emptyLabel): array
    {
        uasort($totals, fn (array $first, array $second): int => $second['sales'] <=> $first['sales']);
        $total = array_sum(array_column($totals, 'sales'));
        $top = array_slice(array_filter($totals, fn (array $group): bool => round($group['sales'], 2) > 0), 0, self::BREAKDOWN_LIMIT, true);
        $maxSales = max(array_column($top, 'sales') ?: [0]);

        return array_map(fn (int $groupId, array $group): array => [
            'name' => $groupId === 0 ? $emptyLabel : ($names[$groupId] ?? translate('Removed')),
            'share' => $this->sharePercent(part: $group['sales'], total: $total),
            'orders' => number_format($group['quantity']),
            'value' => $this->compactMoney(usdAmount: $group['sales']),
            'full_value' => $this->fullMoney(usdAmount: $group['sales']),
            'bar' => $this->sharePercent(part: $group['sales'], total: $maxSales),
        ], array_keys($top), $top);
    }

    private function auctionDetailRows(array $rows, array $storeNames): array
    {
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($rows, 'category_id'))));
        $brandNames = $this->brandAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($rows, 'brand_id'))));

        return array_map(fn (array $auction): array => [
            'product' => $auction['name'],
            'store' => $storeNames[$this->auctionStoreKey(auction: $auction)] ?? '—',
            'module' => BusinessModule::AUCTION,
            'module_label' => $this->moduleLabels()[BusinessModule::AUCTION] ?? BusinessModule::AUCTION,
            'category' => $categoryNames[$auction['category_id']] ?? '—',
            'brand' => $brandNames[$auction['brand_id']] ?? '—',
            'quantity' => 1,
            'amount' => $this->fullMoney(usdAmount: $auction['amount']),
            'date' => date('d M Y', strtotime($auction['sold_at'])),
        ], $rows);
    }

    private function salesBridge(array $period, ?string $module, ?string $sellerIs, float $productSales, float $totalSales, ?array $auction): array
    {
        $refundedItems = $this->orderDailySummaryAnalyticsService->getAcceptedRefundLineAmount(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $orderParts = $this->orderDailySummaryAnalyticsService->getSalesAmountParts(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $refundedTaxAndShipping = $orderParts['refunds'] - $refundedItems;
        $auctionSales = $auction['current']['sales'] ?? 0.0;
        $explained = $productSales + $orderParts['tax'] + $orderParts['shipping'] - $orderParts['discounts'] - $refundedTaxAndShipping + $auctionSales;

        return $this->guideBreakdown(
            title: translate('How total sales is made up'),
            caption: $period['label'],
            lines: [
                $this->guideLine(label: translate('Items sold'), value: $productSales + $refundedItems, operator: ''),
                $this->guideLine(label: translate('Items with an approved refund'), value: $refundedItems, operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Product sales (as in Sales details)'), value: $productSales, operator: '', isSubtotal: true),
                $this->guideLine(label: translate('Tax'), value: $orderParts['tax']),
                $this->guideLine(label: translate('Shipping'), value: $orderParts['shipping']),
                $this->guideLine(label: translate('Order discounts'), value: $orderParts['discounts'], operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Tax and shipping refunded'), value: $refundedTaxAndShipping, operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Auction sales'), value: $auctionSales, isOptional: true),
                $this->guideRemainder(label: translate('Other adjustments'), total: $totalSales, sumOfParts: $explained),
            ],
            totalLabel: translate('Total sales'),
            total: $totalSales,
        );
    }

    private function ordersBreakdowns(array $period, array $current, ?array $auction): array
    {
        $auctionOrders = (float) ($auction['current']['orders'] ?? 0);

        return [
            $this->guideBreakdown(
                title: translate('How orders are counted'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('Orders placed, not counting canceled, failed or returned ones'), value: $current['total_orders'] - $auctionOrders, operator: '', isMoney: false),
                    $this->guideLine(label: translate('Auction orders'), value: $auctionOrders, isMoney: false, isOptional: true),
                ],
                totalLabel: translate('Orders'),
                total: (float) $current['total_orders'],
            ),
            $this->guideBreakdown(
                title: translate('How the average order value is worked out'),
                caption: $period['label'],
                isFormula: true,
                lines: [
                    $this->guideLine(label: translate('Total sales'), value: $current['total_sales'], operator: ''),
                    $this->guideLine(label: translate('Orders'), value: (float) $current['total_orders'], operator: self::GUIDE_DIVIDE, isMoney: false),
                ],
                totalLabel: translate('Avg. order value'),
                total: $current['total_orders'] > 0 ? $current['total_sales'] / $current['total_orders'] : 0.0,
            ),
        ];
    }

    private function moduleFigures(array $period, ?string $module, ?string $sellerIs): AnalyticsModuleFiguresRequestedEvent
    {
        $event = new AnalyticsModuleFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            businessModule: $module,
            needsLegacyMoney: false,
            sellerIs: $sellerIs,
        );
        event($event);

        return $event;
    }

    private function kpiCards(array $period, ?string $module, ?string $sellerIs, array $current, array $previous, array $soldAuctions): array
    {
        $currentAverage = $current['total_orders'] > 0 ? $current['total_sales'] / $current['total_orders'] : 0;
        $previousAverage = $previous['total_orders'] > 0 ? $previous['total_sales'] / $previous['total_orders'] : 0;
        $currentQuantity = $this->orderDailySummaryAnalyticsService->getQuantitySold(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs) + $soldAuctions['current'];
        $previousQuantity = $this->orderDailySummaryAnalyticsService->getQuantitySold(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs) + $soldAuctions['previous'];
        $growthAmount = $current['total_sales'] - $previous['total_sales'];
        $growthPercent = $this->growthPercent(current: $current['total_sales'], previous: $previous['total_sales']);

        return [
            [
                'label' => translate('Total sales'),
                'value' => $this->kpiMoney(usdAmount: $current['total_sales']),
                'title' => $this->fullMoney(usdAmount: $current['total_sales']),
                'full_previous' => $this->fullMoney(usdAmount: $previous['total_sales']),
                'growth' => $this->growthBadge(current: $current['total_sales'], previous: $previous['total_sales']),
                'compare' => translate('Vs previous period'),
                'note' => translate('Includes tax and shipping, less approved refunds'),
                'accent' => false,
            ],
            [
                'label' => translate('Sales growth'),
                'value' => $this->growthPercentText(percent: $growthPercent),
                'title' => null,
                'growth' => null,
                'compare' => translate(':amount against the previous period', ['amount' => ($growthAmount >= 0 ? '+' : '').$this->kpiMoney(usdAmount: $growthAmount)]),
                'compare_title' => ($growthAmount >= 0 ? '+' : '').$this->fullMoney(usdAmount: $growthAmount),
                'note' => $this->kpiMoney(usdAmount: $previous['total_sales']).' → '.$this->kpiMoney(usdAmount: $current['total_sales']),
                'note_title' => $this->fullMoney(usdAmount: $previous['total_sales']).' → '.$this->fullMoney(usdAmount: $current['total_sales']),
                'accent' => $growthAmount >= 0,
            ],
            [
                'label' => translate('Avg. order value'),
                'value' => $this->kpiMoney(usdAmount: $currentAverage),
                'title' => $this->fullMoney(usdAmount: $currentAverage),
                'full_previous' => $this->fullMoney(usdAmount: $previousAverage),
                'growth' => $this->growthBadge(current: $currentAverage, previous: $previousAverage),
                'compare' => translate('Vs previous period'),
                'note' => (isSingularCount(number_format($current['total_orders'])) ? translate(':count order', ['count' => number_format($current['total_orders'])]) : translate(':count orders', ['count' => number_format($current['total_orders'])])),
                'accent' => false,
            ],
            [
                'label' => translate('Total qty sold'),
                'value' => number_format($currentQuantity),
                'title' => null,
                'full_previous' => number_format($previousQuantity),
                'growth' => $this->growthBadge(current: $currentQuantity, previous: $previousQuantity),
                'compare' => translate('Vs previous period'),
                'note' => $module === null ? translate('Across all modules') : ($this->moduleLabels()[$module] ?? ''),
                'accent' => false,
            ],
        ];
    }

    private function trend(array $period, ?string $module, ?string $sellerIs, ?array $auctionTrend): array
    {
        $series = $this->compareSeries(
            period: $period,
            current: $this->salesTrendWithAuctions(salesTrend: $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs), auctionTrend: $auctionTrend['current'] ?? []),
            previous: $this->salesTrendWithAuctions(salesTrend: $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs), auctionTrend: $auctionTrend['previous'] ?? []),
            value: fn (?array $bucket): float => $this->chartMoney(usdAmount: $bucket['sales'] ?? 0),
        );

        return [
            'type' => 'area',
            'tab' => 'sales',
            'labels' => $series['labels'],
            'series' => ['sales' => ['current' => $series['current'], 'previous' => $series['previous']]],
            'money' => ['sales' => true],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function rates(array $period, ?string $module, ?string $sellerIs, int $totalOrders): array
    {
        $statusCounts = $this->orderDailySummaryAnalyticsService->getStatusCountsBetween(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $allOrders = array_sum($statusCounts);
        $refundedOrders = $this->orderDailySummaryAnalyticsService->getAcceptedRefundSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs)['orders'];

        return [
            ['label' => translate('Order refund rate'), 'value' => number_format($this->sharePercent(part: $refundedOrders, total: max($allOrders, $totalOrders)), 1).'%', 'title' => (isSingularCount($refundedOrders) ? translate(':count refunded order', ['count' => $refundedOrders]) : translate(':count refunded orders', ['count' => $refundedOrders])), 'alert' => false],
            ['label' => translate('Order cancellation rate'), 'value' => number_format($this->sharePercent(part: $statusCounts[OrderAnalyticsService::STATUS_CANCELED] ?? 0, total: $allOrders), 1).'%', 'title' => (isSingularCount($statusCounts[OrderAnalyticsService::STATUS_CANCELED] ?? 0) ? translate(':count canceled order', ['count' => $statusCounts[OrderAnalyticsService::STATUS_CANCELED] ?? 0]) : translate(':count canceled orders', ['count' => $statusCounts[OrderAnalyticsService::STATUS_CANCELED] ?? 0])), 'alert' => true],
        ];
    }

    private function moduleSales(array $period, ?string $module, ?string $sellerIs, ?array $auction): array
    {
        $current = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['start'], to: $period['end'], sellerIs: $sellerIs);
        $previous = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['previous_start'], to: $period['previous_end'], sellerIs: $sellerIs);

        if ($auction !== null) {
            $current[BusinessModule::AUCTION] = $auction['current'];
            $previous[BusinessModule::AUCTION] = $auction['previous'];
        }

        $modules = $module === null ? array_keys($this->reportFiltersModules()) : [$module];
        $total = array_sum(array_map(fn (string $key): float => $current[$key]['sales'] ?? 0, $modules));

        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => $this->moduleLabels()[$key] ?? $key,
            'value' => $this->compactMoney(usdAmount: $current[$key]['sales'] ?? 0),
            'full_value' => $this->fullMoney(usdAmount: $current[$key]['sales'] ?? 0),
            'share' => $this->sharePercent(part: $current[$key]['sales'] ?? 0, total: $total),
            'growth' => $this->growthBadge(current: $current[$key]['sales'] ?? 0, previous: $previous[$key]['sales'] ?? 0),
        ], $modules);
    }

    private function reportFiltersModules(): array
    {
        return array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules());
    }

    private function topStores(array $period, ?string $module, ?string $sellerIs, array $storeNames): array
    {
        $current = $this->orderDailySummaryAnalyticsService->getSalesByStore(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $previous = $this->orderDailySummaryAnalyticsService->getSalesByStore(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs);
        $total = array_sum(array_column($current, 'sales'));

        return array_map(fn (string $storeKey): array => [
            'name' => $storeNames[$storeKey] ?? translate('Unknown store'),
            'value' => $this->compactMoney(usdAmount: $current[$storeKey]['sales']),
            'full_value' => $this->fullMoney(usdAmount: $current[$storeKey]['sales']),
            'share' => $this->sharePercent(part: $current[$storeKey]['sales'], total: $total),
            'growth' => $this->growthBadge(current: $current[$storeKey]['sales'], previous: $previous[$storeKey]['sales'] ?? 0),
        ], array_slice(array_keys($current), 0, self::TOP_STORE_LIMIT));
    }

    private function topProducts(array $top, array $storeNames): array
    {
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_keys($top));

        return array_map(fn (array $product): array => [
            'name' => $this->productDisplayName(catalog: $catalog, productId: $product['product_id'], savedName: $product['name']),
            'store' => $storeNames[$product['store_key']] ?? '—',
            'quantity' => number_format($product['quantity']),
            'sales' => $this->compactMoney(usdAmount: $product['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $product['sales']),
        ], array_values($top));
    }

    private function breakdown(array $groups, string $attribute, array $names): array
    {
        ['total' => $total, 'top' => $top] = $groups;
        $maxSales = max(array_column($top, 'sales') ?: [0]);

        return array_map(fn (int $groupId, array $group): array => [
            'name' => $groupId === SalesOverviewBuilder::NO_GROUP ? ($attribute === SalesOverviewBuilder::GROUP_BRAND ? translate('No brand') : translate('Uncategorized')) : ($names[$groupId] ?? translate('Removed')),
            'share' => $this->sharePercent(part: $group['sales'], total: $total),
            'orders' => number_format($group['orders']),
            'value' => $this->compactMoney(usdAmount: $group['sales']),
            'full_value' => $this->fullMoney(usdAmount: $group['sales']),
            'bar' => $this->sharePercent(part: $group['sales'], total: $maxSales),
        ], array_keys($top), $top);
    }

    private function detailRows(array $rows, array $storeNames): array
    {
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_unique(array_map(fn (object $row): int => (int) $row->product_id, $rows)));
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalog, 'category_id'))));
        $brandNames = $this->brandAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalog, 'brand_id'))));

        return array_map(function (object $row) use ($catalog, $categoryNames, $brandNames, $storeNames): array {
            $product = $catalog[$row->product_id] ?? [];

            return [
                'product' => $this->productDisplayName(catalog: $catalog, productId: $row->product_id, savedName: $row->product_name),
                'store' => $storeNames[$row->seller_is === 'admin' ? 'admin' : (string) $row->seller_id] ?? '—',
                'module' => $row->business_module,
                'module_label' => $this->moduleLabels()[$row->business_module] ?? $row->business_module,
                'category' => $categoryNames[$product['category_id'] ?? 0] ?? '—',
                'brand' => $brandNames[$product['brand_id'] ?? 0] ?? '—',
                'quantity' => (int) $row->qty,
                'amount' => $this->fullMoney(usdAmount: (float) $row->line_amount),
                'date' => date('d M Y', strtotime($row->ordered_at)),
            ];
        }, $rows);
    }

    private function sortLinks(FilterRequest $request): array
    {
        $links = [];

        foreach (array_keys(OrderDetailAnalyticsService::DETAIL_SORT_COLUMNS) as $column) {
            $isActive = $request->validated('sort') === $column || ($request->validated('sort') === null && $column === 'date');
            $direction = $isActive && $request->sortDirection() === AnalyticsPeriod::SORT_DESC ? AnalyticsPeriod::SORT_ASC : AnalyticsPeriod::SORT_DESC;
            $links[$column] = [
                'url' => route('admin.analytics.sales-overview', array_merge($request->query(), ['sort' => $column, 'direction' => $direction, 'page' => 1])),
                'active' => $isActive,
                'direction' => $isActive ? $request->sortDirection() : null,
            ];
        }

        return $links;
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total sales'), formula: translate('The money customers paid for orders in your dates, including tax and shipping and after discounts. Approved refunds are taken off. Example: orders of $50 and $30 with a $10 refund give total sales of $70.'), note: translate('Sold auctions are added when the Auction module is on. The box below shows how the total is made up.')),
            $this->guideRow(figure: translate('Sales growth'), formula: translate('How much total sales went up or down against the previous period, as a percentage and as an amount. Example: $800 last period and $1,000 now is +25%, or +$200.')),
            $this->guideRow(figure: translate('Avg. order value'), formula: translate('Total sales divided by the number of orders. Example: 2 orders of $50 and $30 give an average order value of $40.')),
            $this->guideRow(figure: translate('Total qty sold'), formula: translate('The number of items sold in those orders. Items with an approved refund are not counted, and each sold auction counts as one item.'), note: translate('Because of auctions, this can be higher than the item count in the Sales details download when all modules are shown.')),
            $this->guideRow(figure: translate('Order refund rate'), formula: translate('The share of orders that had a refund approved. Example: 2 refunded orders out of 50 is 4%.')),
            $this->guideRow(figure: translate('Order cancellation rate'), formula: translate('The share of orders that were canceled. Example: 5 canceled orders out of 100 is 5%.')),
            $this->guideRow(figure: translate('Sales by module'), formula: translate('Total sales split between Retail, Wholesale and Auction, with each one\'s share of the whole.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Top performing stores'), formula: translate('The stores with the highest total sales in your dates, with each store\'s share of all sales.')),
            $this->guideRow(figure: translate('Top selling products'), formula: translate('What each product earned: its price times the quantity sold, minus any item discount. Tax and shipping are not included. Example: 3 shirts at $20 with a $5 discount give $55.')),
            $this->guideRow(figure: translate('Category performance'), formula: translate('Product sales added up per category, with the number of orders that had a product from it.'), note: translate('The product\'s current category and brand are used, even if they changed after the sale.')),
            $this->guideRow(figure: translate('Brand performance'), formula: translate('Product sales added up per brand, with the number of orders that had a product from it. Products without a brand appear as No brand.')),
            $this->guideRow(figure: translate('Sales details'), formula: translate('One line for each product sold, with its quantity, amount and date. Items with an approved refund are left out.')),
        ]);
    }
}
