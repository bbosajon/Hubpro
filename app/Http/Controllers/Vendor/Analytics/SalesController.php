<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Events\AnalyticsAuctionOrderFiguresRequestedEvent;
use App\Exports\Analytics\VendorSalesDetailsExport;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorSalesReportBuilder;
use App\Traits\AnalyticsOrderRowTrait;
use App\Traits\OverviewExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SalesController extends AnalyticsBaseController
{
    use AnalyticsOrderRowTrait;
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'vendor-sales-overview';

    private const TOP_PRODUCT_LIMIT = 5;

    private const CATEGORY_LIMIT = 6;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const UNCATEGORIZED = 0;

    public function __construct(
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly VendorSalesReportBuilder $salesReportBuilder,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $sellerId = $this->sellerId();
        $details = $this->orderAnalyticsService->getPeriodOrderList(
            from: $period['start'],
            to: $period['end'],
            businessModule: $module,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: self::DETAIL_PAGE_SIZE,
            page: $request->validated('page'),
            sellerId: $sellerId,
        )->withQueryString();

        $isAuctionReport = $this->isAuctionReport(module: $module);
        $auctionOrders = $isAuctionReport
            ? $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId, needsSoldList: true, searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'))
            : null;
        $details = $isAuctionReport ? $auctionOrders->soldList->withQueryString() : $details;
        $detailRows = $isAuctionReport ? $this->auctionDetailRows(rows: $details->items()) : $this->detailRows(orders: $details->items());

        if ($this->listsSoldAuctionsWithOrders(module: $module)) {
            ['details' => $details, 'rows' => $detailRows] = $this->ordersWithSoldAuctions(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: (int) ($request->validated('page') ?? 1));
        }

        return view('vendor-views.analytics.sales', [
            ...$this->overview(request: $request, period: $period, module: $module),
            'pageTitle' => translate('Sales overview'),
            'pageSubtitle' => translate('Your store’s sales, best sellers and where they come from.'),
            'filterUrl' => route('vendor.analytics.sales'),
            'exportUrl' => route('vendor.analytics.sales.export', $request->except(['page'])),
            'overviewExportUrl' => route('vendor.analytics.sales.overview-export', $request->except(['page'])),
            'periodLabel' => $period['label'],
            'details' => $details,
            'detailRows' => $detailRows,
            'sortLinks' => $this->sortLinks(request: $request),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(request: $request, period: $period, module: $module);

        return $this->downloadOverviewExport(
            title: translate('Sales overview report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)],
            rows: $this->overviewKpiRows(section: translate('Summary'), cards: $overview['kpis']),
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(FilterRequest $request, array $period, ?string $module): array
    {
        $sellerId = $this->sellerId();
        $filters = $this->reportFilters(request: $request, period: $period, module: $module);
        $sales = $this->salesReportBuilder->salesFigures(sellerId: $sellerId, period: $period, module: $module);
        ['auction' => $auction, 'current' => $current, 'refunds' => $refunds] = $sales;
        $productTotals = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);
        $previousProductTotals = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerId: $sellerId);
        $catalogGroups = $this->productAnalyticsService->getCatalogGroupIds(productIds: array_unique(array_merge(array_keys($productTotals), array_keys($previousProductTotals))));
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalogGroups, 'category_id'))));
        $isAuctionReport = $this->isAuctionReport(module: $module);
        $auctionProducts = $isAuctionReport ? $this->auctionProductFigures(request: $request, period: $period, sellerId: $sellerId, dataLimit: 1, topLimit: self::TOP_PRODUCT_LIMIT)->figures : null;

        return [
            'guide' => $this->guide(breakdowns: $this->salesBreakdowns(current: $current, auctionSales: (float) ($auction['current']['sales'] ?? 0), refunds: $refunds, caption: $period['label'])),
            'filters' => $filters,
            'kpis' => $this->kpiCards(sales: $sales, module: $module),
            'trend' => $this->trend(period: $period, module: $module),
            'moduleSales' => $this->moduleSales(period: $period, module: $module, auction: $auction, modules: array_keys(array_diff_key($filters['modules'], [AnalyticsPeriod::ALL_MODULES => true]))),
            'categories' => $isAuctionReport ? $this->auctionCategories(figures: $auctionProducts) : $this->categories(current: $productTotals, previous: $previousProductTotals, catalog: $catalogGroups, names: $categoryNames),
            'topProducts' => $isAuctionReport ? $this->auctionTopProducts(figures: $auctionProducts) : $this->topProducts(productTotals: $productTotals, ranking: $request->ranking(), period: $period, module: $module),
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);

        if ($this->isAuctionReport(module: $request->businessModule())) {
            $sold = $this->requestAuctionOrderFigures(period: $period, sellerId: $this->sellerId(), needsSoldList: true, searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), dataLimit: self::EXPORT_ROW_LIMIT)->soldList;

            return Excel::download(new VendorSalesDetailsExport(rows: $this->auctionDetailRows(rows: $sold->items()), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule())], searchValue: $request->validated('search'))), Analytics::VENDOR_SALES_DETAILS);
        }

        if ($this->listsSoldAuctionsWithOrders(module: $request->businessModule())) {
            $rows = $this->ordersWithSoldAuctions(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT, page: 1)['rows'];

            return Excel::download(new VendorSalesDetailsExport(rows: $rows, filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule())], searchValue: $request->validated('search'))), Analytics::VENDOR_SALES_DETAILS);
        }

        $orders = $this->orderAnalyticsService->getPeriodOrderList(
            from: $period['start'],
            to: $period['end'],
            businessModule: $request->businessModule(),
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: self::EXPORT_ROW_LIMIT,
            sellerId: $this->sellerId(),
        );

        return Excel::download(new VendorSalesDetailsExport(rows: $this->detailRows(orders: $orders->items()), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule())], searchValue: $request->validated('search'))), Analytics::VENDOR_SALES_DETAILS);
    }

    private function kpiCards(array $sales, ?string $module): array
    {
        ['current' => $current, 'previous' => $previous, 'average' => $average, 'quantity' => $quantity, 'refunds' => $refunds] = $sales;

        return [
            [
                'label' => translate('Total sales'),
                'value' => $this->kpiMoney(usdAmount: $current['total_sales']),
                'title' => $this->fullMoney(usdAmount: $current['total_sales']),
                'full_previous' => $this->fullMoney(usdAmount: $previous['total_sales']),
                'growth' => $this->growthBadge(current: $current['total_sales'], previous: $previous['total_sales']),
                'compare' => translate('After refunds, compared with the previous period'),
                'note' => translate('Prev. period :amount', ['amount' => $this->kpiMoney(usdAmount: $previous['total_sales'])]),
                'note_title' => translate('Prev. period :amount', ['amount' => $this->fullMoney(usdAmount: $previous['total_sales'])]),
            ],
            [
                'label' => translate('Refunded amount'),
                'value' => $this->kpiMoney(usdAmount: $refunds['amount']),
                'title' => $this->fullMoney(usdAmount: $refunds['amount']),
                'growth' => null,
                'compare' => (isSingularCount(number_format($refunds['refunds'])) ? translate(':count refunded item on this period’s orders', ['count' => number_format($refunds['refunds'])]) : translate(':count refunded items on this period’s orders', ['count' => number_format($refunds['refunds'])])),
                'note' => translate(':percent% of sales before refunds', ['percent' => $this->sharePercent(part: $refunds['amount'], total: $current['total_sales'] + $refunds['amount'])]),
            ],
            [
                'label' => translate('Avg. order value'),
                'value' => $this->kpiMoney(usdAmount: $average['current']),
                'title' => $this->fullMoney(usdAmount: $average['current']),
                'full_previous' => $this->fullMoney(usdAmount: $average['previous']),
                'growth' => $this->growthBadge(current: $average['current'], previous: $average['previous']),
                'compare' => translate('Vs previous period'),
                'note' => (isSingularCount(number_format($current['paid_orders'])) ? translate('Across :count paid order', ['count' => number_format($current['paid_orders'])]) : translate('Across :count paid orders', ['count' => number_format($current['paid_orders'])])),
            ],
            [
                'label' => translate('Units sold'),
                'value' => number_format($quantity['current']),
                'title' => null,
                'full_previous' => number_format($quantity['previous']),
                'growth' => $this->growthBadge(current: $quantity['current'], previous: $quantity['previous']),
                'compare' => translate('Vs previous period'),
                'note' => $module === null ? translate('Across all modules') : ($this->moduleLabels()[$module] ?? ''),
            ],
        ];
    }

    private function trend(array $period, ?string $module): array
    {
        $series = $this->salesReportBuilder->salesTrend(sellerId: $this->sellerId(), period: $period, module: $module);
        $chartValues = fn (array $values): array => array_map(fn (?float $value): ?float => $value === null ? null : $this->chartMoney(usdAmount: $value), $values);

        return [
            'type' => 'area',
            'tab' => 'sales',
            'labels' => $series['labels'],
            'series' => ['sales' => ['current' => $chartValues($series['current']), 'previous' => $chartValues($series['previous'])]],
            'money' => ['sales' => true],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function moduleSales(array $period, ?string $module, ?array $auction, array $modules): array
    {
        $current = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['start'], to: $period['end'], sellerId: $this->sellerId());
        $previous = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['previous_start'], to: $period['previous_end'], sellerId: $this->sellerId());

        if ($auction !== null) {
            $current[BusinessModule::AUCTION] = $auction['current'];
            $previous[BusinessModule::AUCTION] = $auction['previous'];
        }

        $modules = $module === null ? $modules : [$module];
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

    private function categories(array $current, array $previous, array $catalog, array $names): array
    {
        $currentGroups = $this->salesByCategory(productTotals: $current, catalog: $catalog);
        $previousGroups = $this->salesByCategory(productTotals: $previous, catalog: $catalog);
        arsort($currentGroups);
        $total = array_sum($currentGroups);
        $top = array_slice($currentGroups, 0, self::CATEGORY_LIMIT, true);
        $maxSales = max($top ?: [0]);

        return array_map(fn (int $categoryId, float $sales): array => [
            'name' => $categoryId === self::UNCATEGORIZED ? translate('Uncategorized') : ($names[$categoryId] ?? translate('Removed')),
            'share' => $this->sharePercent(part: $sales, total: $total),
            'growth' => $this->growthBadge(current: $sales, previous: $previousGroups[$categoryId] ?? 0),
            'value' => $this->compactMoney(usdAmount: $sales),
            'full_value' => $this->fullMoney(usdAmount: $sales),
            'bar' => $this->sharePercent(part: $sales, total: $maxSales),
        ], array_keys($top), $top);
    }

    private function salesByCategory(array $productTotals, array $catalog): array
    {
        $groups = [];

        foreach ($productTotals as $productId => $product) {
            $categoryId = (int) ($catalog[$productId]['category_id'] ?? self::UNCATEGORIZED);
            $groups[$categoryId] = ($groups[$categoryId] ?? 0) + $product['sales'];
        }

        return $groups;
    }

    private function topProducts(array $productTotals, string $ranking, array $period, ?string $module): array
    {
        $sortKey = $ranking === AnalyticsPeriod::RANK_BY_QUANTITY ? 'quantity' : 'sales';
        uasort($productTotals, fn (array $first, array $second): int => $second[$sortKey] <=> $first[$sortKey]);
        $topProductTotals = array_slice($productTotals, 0, self::TOP_PRODUCT_LIMIT, true);
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_keys($topProductTotals));
        $rows = array_map(fn (array $product): array => [
            'product_id' => $product['product_id'],
            'name' => $this->productDisplayName(catalog: $catalog, productId: $product['product_id'], savedName: $product['name']),
            'category_id' => $catalog[$product['product_id']]['category_id'] ?? null,
            'business_module' => $catalog[$product['product_id']]['business_module'] ?? null,
            'quantity' => $product['quantity'],
            'sales' => $product['sales'],
        ], array_values($topProductTotals));

        if ($module === null) {
            $rows = $this->figureBuilder()->topProductsWithSoldAuctions(products: $rows, period: $period, sellerId: $this->sellerId(), sortKey: $sortKey, limit: self::TOP_PRODUCT_LIMIT);
        }

        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($rows, 'category_id'))));

        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'category' => $categoryNames[$row['category_id'] ?? 0] ?? '—',
            'module' => $this->moduleLabels()[$row['business_module']] ?? '—',
            'quantity' => number_format($row['quantity']),
            'sales' => $this->compactMoney(usdAmount: $row['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $row['sales']),
        ], $rows);
    }

    private function auctionCategories(array $figures): array
    {
        $current = $figures['category_sales'] ?? [];
        $previous = $figures['previous_category_sales'] ?? [];
        $names = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_keys($current)));
        uasort($current, fn (array $first, array $second): int => $second['sales'] <=> $first['sales']);
        $total = array_sum(array_column($current, 'sales'));
        $top = array_slice($current, 0, self::CATEGORY_LIMIT, true);
        $maxSales = max(array_column($top, 'sales') ?: [0]);

        return array_map(fn (int $categoryId, array $group): array => [
            'name' => $categoryId === self::UNCATEGORIZED ? translate('Uncategorized') : ($names[$categoryId] ?? translate('Removed')),
            'share' => $this->sharePercent(part: $group['sales'], total: $total),
            'growth' => $this->growthBadge(current: $group['sales'], previous: $previous[$categoryId]['sales'] ?? 0),
            'value' => $this->compactMoney(usdAmount: $group['sales']),
            'full_value' => $this->fullMoney(usdAmount: $group['sales']),
            'bar' => $this->sharePercent(part: $group['sales'], total: $maxSales),
        ], array_keys($top), $top);
    }

    private function auctionTopProducts(array $figures): array
    {
        $catalog = $figures['catalog'] ?? [];
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalog, 'category_id'))));

        return array_map(fn (array $auction): array => [
            'name' => $auction['name'],
            'category' => $categoryNames[$catalog[$auction['product_id']]['category_id'] ?? 0] ?? '—',
            'module' => $this->moduleLabels()[BusinessModule::AUCTION],
            'quantity' => number_format($auction['quantity']),
            'sales' => $this->compactMoney(usdAmount: $auction['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $auction['sales']),
        ], array_values($figures['current']['top']['sales'] ?? []));
    }

    private function listsSoldAuctionsWithOrders(?string $module): bool
    {
        return $module === null && $this->figureBuilder()->isAuctionAvailable();
    }

    private function ordersWithSoldAuctions(FilterRequest $request, array $period, int $dataLimit, int $page): array
    {
        $window = $dataLimit * max($page, 1);
        $orders = $this->orderAnalyticsService->getPeriodOrderList(
            from: $period['start'],
            to: $period['end'],
            businessModule: null,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: $window,
            page: 1,
            sellerId: $this->sellerId(),
        );
        $auctions = $this->requestAuctionOrderFigures(period: $period, sellerId: $this->sellerId(), needsSoldList: true, searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), dataLimit: $window, page: 1)->soldList;
        $sortKey = array_key_exists((string) $request->validated('sort'), OrderAnalyticsService::LIST_SORT_COLUMNS) ? (string) $request->validated('sort') : 'date';
        $direction = $request->sortDirection() === AnalyticsPeriod::SORT_ASC ? 1 : -1;
        $rows = array_merge($this->detailRows(orders: $orders->items()), $this->auctionDetailRows(rows: $auctions?->items() ?? []));
        usort($rows, fn (array $first, array $second): int => $direction * ($first['sort'][$sortKey] <=> $second['sort'][$sortKey]));
        $pageRows = array_slice($rows, ($page - 1) * $dataLimit, $dataLimit);
        $details = new LengthAwarePaginator(
            items: $pageRows,
            total: $orders->total() + ($auctions?->total() ?? 0),
            perPage: $dataLimit,
            currentPage: $page,
            options: ['path' => route('vendor.analytics.sales'), 'query' => $request->query()],
        );

        return ['details' => $details, 'rows' => $pageRows];
    }

    private function auctionDetailRows(array $rows): array
    {
        $paymentLabels = $this->paymentGroupLabels();
        $isDelivered = fn (array $auction): bool => $auction['status'] === AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_DELIVERED;

        return array_map(fn (array $auction): array => [
            'id' => $auction['id'],
            'url' => Route::has('vendor.auction.products.view') ? route('vendor.auction.products.view', ['id' => $auction['id']]) : null,
            'date' => date('d M Y', strtotime($auction['sold_at'])),
            'customer' => $auction['customer'],
            'items' => 1,
            'payment_label' => $paymentLabels[$this->paymentGroup(paymentMethod: $auction['payment_method'])],
            'amount' => $this->fullMoney(usdAmount: $auction['amount']),
            'status' => $isDelivered($auction) ? OrderAnalyticsService::STATUS_DELIVERED : OrderAnalyticsService::STATUS_PROCESSING,
            'status_label' => $isDelivered($auction) ? translate('Delivered') : translate('Ready to delivery'),
            'module' => $this->moduleLabels()[BusinessModule::AUCTION],
            'sort' => ['id' => $auction['id'], 'date' => strtotime($auction['sold_at']), 'amount' => $auction['amount'], 'status' => $isDelivered($auction) ? OrderAnalyticsService::STATUS_DELIVERED : OrderAnalyticsService::STATUS_PROCESSING],
        ], $rows);
    }

    private function detailRows(array $orders): array
    {
        $itemCounts = $this->orderDetailAnalyticsService->getItemCountsByOrderIds(orderIds: array_map(fn (Model $order): int => (int) $order->id, $orders));
        $paymentLabels = $this->paymentGroupLabels();
        $statusLabels = $this->orderStatusLabels();

        return array_map(fn (Model $order): array => [
            'id' => $order->id,
            'url' => $this->vendorOrderUrl(order: $order),
            'date' => $order->created_at?->format('d M Y'),
            'customer' => $this->orderCustomerName(order: $order),
            'items' => $itemCounts[$order->id] ?? 0,
            'payment_label' => $paymentLabels[$this->paymentGroup(paymentMethod: $order->payment_method)],
            'amount' => $this->fullMoney(usdAmount: (float) $order->order_amount),
            'status' => $order->order_status,
            'status_label' => $statusLabels[$order->order_status] ?? $order->order_status,
            'module' => $this->moduleLabels()[$order->business_module] ?? '—',
            'sort' => ['id' => (int) $order->id, 'date' => $order->created_at?->getTimestamp() ?? 0, 'amount' => (float) $order->order_amount, 'status' => (string) $order->order_status],
        ], $orders);
    }

    private function sortLinks(FilterRequest $request): array
    {
        $links = [];

        foreach (array_keys(OrderAnalyticsService::LIST_SORT_COLUMNS) as $column) {
            $isActive = $request->validated('sort') === $column || ($request->validated('sort') === null && $column === 'date');
            $direction = $isActive && $request->sortDirection() === AnalyticsPeriod::SORT_DESC ? AnalyticsPeriod::SORT_ASC : AnalyticsPeriod::SORT_DESC;
            $links[$column] = [
                'url' => route('vendor.analytics.sales', array_merge($request->query(), ['sort' => $column, 'direction' => $direction, 'page' => 1])),
                'active' => $isActive,
                'direction' => $isActive ? $request->sortDirection() : null,
            ];
        }

        return $links;
    }

    private function salesBreakdowns(array $current, float $auctionSales, array $refunds, string $caption): array
    {
        $totalSales = (float) $current['total_sales'];
        $refunded = (float) $refunds['amount'];
        $orderAmounts = $totalSales - $auctionSales + $refunded;
        $orders = (float) $current['paid_orders'];

        return [
            $this->guideBreakdown(
                title: translate('How total sales is made up'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Order amounts before refunds'), value: $orderAmounts, operator: ''),
                    $this->guideLine(label: translate('Refunded'), value: $refunded, operator: self::GUIDE_MINUS, isOptional: true),
                    $this->guideLine(label: translate('Auction sales'), value: $auctionSales, isOptional: true),
                ],
                totalLabel: translate('Total sales'),
                total: $totalSales,
            ),
            $this->guideBreakdown(
                title: translate('How avg. order value is worked out'),
                caption: $caption,
                isFormula: true,
                lines: [
                    $this->guideLine(label: translate('Total sales'), value: $totalSales, operator: ''),
                    $this->guideLine(label: translate('Paid orders'), value: $orders, operator: self::GUIDE_DIVIDE, isMoney: false),
                ],
                totalLabel: translate('Avg. order value'),
                total: $orders > 0 ? $totalSales / $orders : 0.0,
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total sales'), formula: translate('The money from your orders placed in the selected dates: product prices, tax and delivery charges after discounts. Approved refunds are taken off, and canceled, failed or returned orders are not counted. Example: two orders of $50 and $30 with a $10 refund give total sales of $70.'), note: translate('Sold auctions are added when the Auction module is on.'), noteModules: [BusinessModule::AUCTION]),
            $this->guideRow(figure: translate('Refunded amount'), formula: translate('The money given back to customers for approved refunds on orders placed in the selected dates. The percentage shows how much of your sales, before refunds, was given back.')),
            $this->guideRow(figure: translate('Avg. order value'), formula: translate('Total sales divided by the paid orders counted in it: every order without canceled, failed or returned ones, plus sold auctions. Example: two orders of $50 and $30 give an average order value of $40.')),
            $this->guideRow(figure: translate('Units sold'), formula: translate('How many product items were sold, leaving out items that were refunded. Example: an order of 3 shirts with 1 refunded counts as 2 units.')),
            $this->guideRow(figure: translate('Sales by module'), formula: translate('Your sales split by business module, such as retail and wholesale, with each one\'s share of the total and its change against the previous period.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Top categories'), formula: translate('The item sales of each product category, before delivery charges, tax and coupon discounts, with its share of all item sales.')),
            $this->guideRow(figure: translate('Sales details'), formula: translate('Every order placed in the selected dates, whatever its status, with the full order amount.')),
        ]);
    }
}
