<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Exports\Analytics\VendorProductDetailsExport;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\ReviewAnalyticsService;
use App\Services\New\Analytics\WishlistAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorSalesReportBuilder;
use App\Services\New\ProductPortfolioCountService;
use App\Traits\OverviewExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductController extends AnalyticsBaseController
{
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'vendor-product-overview';

    private const TOP_PRODUCT_LIMIT = 8;

    private const WISHLIST_LIMIT = 5;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const MAX_RATING = 5;

    private const RANKING_TABS = [AnalyticsPeriod::RANK_BY_SALES => 'sales', AnalyticsPeriod::RANK_BY_QUANTITY => 'quantity'];

    private const AUCTION_PORTFOLIO_KEYS = ['total', 'physical', 'digital', 'pending', 'active', 'inactive', 'denied'];

    public function __construct(
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly ProductPortfolioCountService $productPortfolioCountService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
        private readonly ReviewAnalyticsService $reviewAnalyticsService,
        private readonly WishlistAnalyticsService $wishlistAnalyticsService,
        private readonly VendorSalesReportBuilder $salesReportBuilder,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);

        if ($this->isAuctionReport(module: $module)) {
            return $this->auctionIndex(request: $request, period: $period, module: $module);
        }

        $details = $this->includesAuctionProducts(module: $module)
            ? $this->productsWithAuctions(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: (int) ($request->validated('page') ?? 1))
            : $this->productDetails(request: $request, period: $period, module: $module);

        return view('vendor-views.analytics.products', [
            ...$this->overview(request: $request, period: $period, module: $module),
            ...$this->pageUrls(request: $request),
            'pageTitle' => translate('Product overview'),
            'pageSubtitle' => translate('See how your catalogue performs, which products sell and what customers want.'),
            'periodLabel' => $period['label'],
            'products' => $details['products'],
            'productRows' => $details['rows'],
            'hasModuleColumn' => $module === null,
        ]);
    }

    private function productDetails(FilterRequest $request, array $period, ?string $module): array
    {
        $sellerId = $this->sellerId();
        $products = $this->productAnalyticsService->getReportList(
            businessModule: $module,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: self::DETAIL_PAGE_SIZE,
            page: $request->validated('page'),
            sellerId: $sellerId,
        )->withQueryString();
        $pagePerformance = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId, productIds: array_map(fn (Model $product): int => $product->id, $products->items()));

        return ['products' => $products, 'rows' => $this->productRows(products: $products->items(), performance: $pagePerformance)];
    }

    private function productsWithAuctions(FilterRequest $request, array $period, int $dataLimit, int $page): array
    {
        $sellerId = $this->sellerId();
        $window = $dataLimit * max($page, 1);
        $products = $this->productAnalyticsService->getReportList(
            businessModule: null,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: $window,
            page: 1,
            sellerId: $sellerId,
        );
        $auctions = $this->auctionProductFigures(request: $request, period: $period, sellerId: $sellerId, dataLimit: $window, page: 1, isDetailsOnly: true)->details;
        $productItems = $products->items();
        $auctionItems = $auctions?->items() ?? [];
        $performance = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $period['start'], to: $period['end'], businessModule: null, sellerId: $sellerId, productIds: array_map(fn (Model $product): int => $product->id, $productItems));
        $rows = [
            ...array_map(fn (array $row, Model $product): array => $row + ['sort' => $this->detailSortValues(name: (string) $product->name, stock: $product->product_type === ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL ? (int) $product->current_stock : null, createdAt: $product->created_at)], $this->productRows(products: $productItems, performance: $performance), $productItems),
            ...array_map(fn (array $row, array $auction): array => $row + ['sort' => $this->detailSortValues(name: (string) $auction['name'], stock: null, createdAt: $auction['created_at'])], $this->auctionProductRows(rows: $auctionItems), $auctionItems),
        ];
        $pageRows = $this->detailRowsPage(rows: $rows, sortBy: $request->validated('sort'), direction: $request->sortDirection(), page: $page, dataLimit: $dataLimit);

        return [
            'products' => new LengthAwarePaginator(
                items: $pageRows,
                total: $products->total() + ($auctions?->total() ?? 0),
                perPage: $dataLimit,
                currentPage: max($page, 1),
                options: ['path' => route('vendor.analytics.products'), 'query' => $request->except(['page'])],
            ),
            'rows' => $pageRows,
        ];
    }

    private function auctionIndex(FilterRequest $request, array $period, string $module): View
    {
        $savedTrendStart = $this->interestTrendStart(period: $period);
        $report = $this->auctionProductFigures(
            request: $request,
            period: $period,
            sellerId: $this->sellerId(),
            dataLimit: self::DETAIL_PAGE_SIZE,
            page: $request->validated('page'),
            topLimit: self::TOP_PRODUCT_LIMIT,
            savedLimit: self::WISHLIST_LIMIT,
            savedTrendFrom: $savedTrendStart,
            savedTrendInterval: $period['interval'],
        );
        $products = $report->details->withQueryString();

        return view('vendor-views.analytics.products', [
            ...$this->auctionOverview(request: $request, period: $period, module: $module, figures: $report->figures, savedTrendStart: $savedTrendStart),
            ...$this->pageUrls(request: $request),
            'pageTitle' => translate('Product overview'),
            'pageSubtitle' => translate('See how your catalogue performs, which products sell and what customers want.'),
            'periodLabel' => $period['label'],
            'products' => $products,
            'productRows' => $this->auctionProductRows(rows: $products->items()),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);

        if ($this->isAuctionReport(module: $module)) {
            $savedTrendStart = $this->interestTrendStart(period: $period);
            $figures = $this->auctionProductFigures(request: $request, period: $period, sellerId: $this->sellerId(), dataLimit: 1, topLimit: self::TOP_PRODUCT_LIMIT, savedLimit: self::WISHLIST_LIMIT, savedTrendFrom: $savedTrendStart, savedTrendInterval: $period['interval'])->figures;
            $overview = $this->auctionOverview(request: $request, period: $period, module: $module, figures: $figures, savedTrendStart: $savedTrendStart);
        } else {
            $overview = $this->overview(request: $request, period: $period, module: $module);
        }

        return $this->downloadOverviewExport(
            title: translate('Product overview report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)],
            rows: $this->overviewExportRows(overview: $overview),
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function pageUrls(FilterRequest $request): array
    {
        return [
            'filterUrl' => route('vendor.analytics.products'),
            'exportUrl' => route('vendor.analytics.products.export', $request->except(['page'])),
            'overviewExportUrl' => route('vendor.analytics.products.overview-export', $request->except(['page'])),
        ];
    }

    private function interestTrendStart(array $period): Carbon
    {
        return Carbon::parse($period['start']);
    }

    private function overview(FilterRequest $request, array $period, ?string $module): array
    {
        $sellerId = $this->sellerId();
        $auction = $this->includesAuctionProducts(module: $module)
            ? $this->auctionProductFigures(request: $request, period: $period, sellerId: $sellerId, dataLimit: 1, topLimit: self::TOP_PRODUCT_LIMIT)->figures
            : null;
        $topRows = $this->topProductRows(period: $period, module: $module, sellerId: $sellerId, auctionTop: $auction['current']['top'] ?? null);
        $listedIds = array_keys(array_replace(...array_values($topRows)));
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_values(array_filter($listedIds, 'is_int'))) + $this->auctionKeyedCatalog(catalog: $auction['catalog'] ?? []);
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalog, 'category_id'))));
        $productCounts = $this->productPortfolioCountService->getCounts(businessModule: $module, sellerId: $sellerId);
        $portfolioCounts = $auction === null ? $productCounts : $this->figuresWithAuctions(figures: $productCounts, auctionFigures: $auction['portfolio'], keys: self::AUCTION_PORTFOLIO_KEYS);
        $categoryCounts = $this->productAnalyticsService->getCategoryCounts(businessModule: $module, sellerId: $sellerId);
        $categorySales = $this->orderDetailAnalyticsService->getCategorySalesTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);

        return [
            'guide' => $this->guide(breakdowns: $this->portfolioBreakdowns(counts: $portfolioCounts, hasTypeSplit: $this->hasProductTypeSplit(module: $module))),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'portfolio' => $this->portfolio(period: $period, module: $module, counts: $portfolioCounts, auction: $auction),
            'totals' => $this->totals(period: $period, module: $module),
            'topProducts' => $this->topProducts(rows: $topRows, catalog: $catalog, categoryNames: $categoryNames),
            'ratings' => $this->ratings(period: $period, sellerId: $sellerId, module: $module),
            'wishlist' => $this->wishlist(period: $period, sellerId: $sellerId, request: $request, module: $module),
            'isCombinedInterest' => $this->hasCombinedInterest(module: $module),
            'categories' => $this->categories(
                counts: $auction === null ? $categoryCounts : $this->categoryFiguresWithAuctions(figures: $categoryCounts, auctionFigures: $auction['category_counts']),
                performance: $auction === null ? $categorySales : $this->categoryFiguresWithAuctions(figures: $categorySales, auctionFigures: $auction['category_sales']),
            ),
            'isAuctionReport' => false,
            'productListUrl' => route('vendor.retail.products.list', ['type' => 'all']),
        ];
    }

    private function auctionOverview(FilterRequest $request, array $period, string $module, array $figures, Carbon $savedTrendStart): array
    {
        $counts = $figures['portfolio'];
        $current = $figures['current']['totals'];
        $previous = $figures['previous']['totals'];
        $catalog = $figures['catalog'];
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalog, 'category_id'))));
        $state = fn (int $count): array => ['value' => number_format($count), 'share' => $this->sharePercent(part: $count, total: $counts['total'])];

        return [
            'guide' => $this->auctionGuide(breakdowns: $this->portfolioBreakdowns(counts: $counts, hasTypeSplit: false)),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'portfolio' => [
                'total' => number_format($counts['total']),
                'growth' => $this->growthBadge(current: $figures['created_until']['current'], previous: $figures['created_until']['previous']),
                'physical' => number_format($counts['physical']),
                'digital' => number_format($counts['digital']),
                'has_type_split' => false,
                'sold' => $state($counts['sold']),
                'pending' => $state($counts['pending']) + ['submitted' => number_format($figures['pending_submitted'])],
                'active' => $state($counts['active']),
                'inactive' => $state($counts['inactive']) + ['is_shown' => $counts['inactive'] > 0],
                'denied' => $state($counts['denied']),
            ],
            'totals' => [
                ['label' => translate('Total sales'), 'value' => $this->kpiMoney(usdAmount: $current['sales']), 'full_value' => $this->fullMoney(usdAmount: $current['sales']), 'full_previous' => $this->fullMoney(usdAmount: $previous['sales']), 'growth' => $this->growthBadge(current: $current['sales'], previous: $previous['sales'])],
                ['label' => translate('Total orders'), 'value' => number_format($current['orders']), 'full_previous' => number_format($previous['orders']), 'growth' => $this->growthBadge(current: $current['orders'], previous: $previous['orders'])],
                ['label' => translate('Units sold'), 'value' => number_format($current['orders']), 'full_previous' => number_format($previous['orders']), 'growth' => $this->growthBadge(current: $current['orders'], previous: $previous['orders'])],
            ],
            'topProducts' => $this->topProducts(rows: array_map(fn (string $column): array => $figures['current']['top'][$column], self::RANKING_TABS), catalog: $catalog, categoryNames: $categoryNames),
            'wishlist' => $this->productInterestPanel(
                current: $figures['saved']['current'],
                previous: $figures['saved']['previous'],
                counts: $figures['saved']['trend'],
                top: $figures['saved']['top'],
                catalog: $catalog,
                categoryNames: $categoryNames,
                trendStart: $savedTrendStart,
                end: Carbon::parse($period['end']),
                currentLabel: translate('Saved auctions'),
                interval: $period['interval'],
            ),
            'categories' => $this->categories(counts: $figures['category_counts'], performance: $figures['category_sales']),
            'isAuctionReport' => true,
            'productListUrl' => route('vendor.auction.products.list', ['status' => 'all']),
        ];
    }

    private function overviewExportRows(array $overview): array
    {
        $isAuctionReport = $overview['isAuctionReport'];
        $isCombinedInterest = $overview['isCombinedInterest'] ?? false;
        $interestSection = $isCombinedInterest ? translate('Wishlist/Saved') : ($isAuctionReport ? translate('Saved auctions') : translate('Wishlists'));
        $ratingRows = $isAuctionReport ? [] : array_map(fn (array $card): array => $this->overviewRow(section: translate('Ratings and reviews'), metric: $card['label'], current: $card['value'], change: $this->overviewChange(growth: $card['growth'])), $overview['ratings']['cards']);

        return [
            ...$this->portfolioExportRows(portfolio: $overview['portfolio'], isAuctionReport: $isAuctionReport),
            ...$this->overviewKpiRows(section: translate('Sales, orders and units'), cards: $overview['totals']),
            ...$ratingRows,
            $this->overviewRow(section: $interestSection, metric: translate('In this period'), current: $overview['wishlist']['total'], change: $this->overviewChange(growth: $overview['wishlist']['growth'])),
            ...array_map(fn (array $card): array => $this->overviewRow(section: translate('Categories'), metric: $card['label'], current: $card['value'], change: $card['note']), $overview['categories']['cards']),
        ];
    }

    private function portfolioExportRows(array $portfolio, bool $isAuctionReport): array
    {
        $section = translate('Catalog summary');
        $shareOfTotal = fn (array $state): string => translate(':percent% of total', ['percent' => $state['share']]);
        $rows = [
            $this->overviewRow(section: $section, metric: translate('Total products'), current: $portfolio['total'], change: $this->overviewChange(growth: $portfolio['growth'])),
            ...($portfolio['has_type_split'] ? [
                $this->overviewRow(section: $section, metric: translate('Physical'), current: $portfolio['physical']),
                $this->overviewRow(section: $section, metric: translate('Digital'), current: $portfolio['digital']),
            ] : []),
            $isAuctionReport
                ? $this->overviewRow(section: $section, metric: translate('Sold auctions'), current: $portfolio['sold']['value'], change: $shareOfTotal($portfolio['sold']))
                : $this->overviewRow(section: $section, metric: translate('Average rating'), current: $portfolio['rating']['value'], change: $portfolio['rating']['reviews']),
            $this->overviewRow(section: $section, metric: translate('In review'), current: $portfolio['pending']['value'], change: $shareOfTotal($portfolio['pending'])),
            $this->overviewRow(section: $section, metric: translate('Submitted this period'), current: $portfolio['pending']['submitted']),
            $this->overviewRow(section: $section, metric: translate('Active'), current: $portfolio['active']['value'], change: $shareOfTotal($portfolio['active'])),
        ];

        if ($portfolio['inactive']['is_shown']) {
            $rows[] = $this->overviewRow(section: $section, metric: translate('Inactive'), current: $portfolio['inactive']['value'], change: $shareOfTotal($portfolio['inactive']));
        }

        $rows[] = $this->overviewRow(section: $section, metric: translate('Denied'), current: $portfolio['denied']['value'], change: $shareOfTotal($portfolio['denied']));

        if (! $isAuctionReport && $portfolio['out_of_stock']['is_shown']) {
            $rows[] = $this->overviewRow(section: $section, metric: translate('Out of stock'), current: $portfolio['out_of_stock']['value'], change: translate(':percent% of active', ['percent' => $portfolio['out_of_stock']['share']]));
        }

        return $rows;
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $sellerId = $this->sellerId();
        $exportFilters = $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)], searchValue: $request->validated('search'));

        if ($this->isAuctionReport(module: $module)) {
            $auctions = $this->auctionProductFigures(request: $request, period: $period, sellerId: $sellerId, dataLimit: self::EXPORT_ROW_LIMIT, isDetailsOnly: true)->details;

            return Excel::download(new VendorProductDetailsExport(rows: $this->auctionProductRows(rows: $auctions->items()), filters: $exportFilters, isAuctionReport: true), Analytics::VENDOR_PRODUCT_DETAILS);
        }

        if ($this->includesAuctionProducts(module: $module)) {
            return Excel::download(new VendorProductDetailsExport(rows: $this->productsWithAuctions(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT, page: 1)['rows'], filters: $exportFilters, hasModuleColumn: true), Analytics::VENDOR_PRODUCT_DETAILS);
        }

        $products = $this->productAnalyticsService->getReportList(
            businessModule: $module,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: self::EXPORT_ROW_LIMIT,
            sellerId: $sellerId,
        );
        $performance = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);

        return Excel::download(new VendorProductDetailsExport(rows: $this->productRows(products: $products->items(), performance: $performance), filters: $exportFilters, hasModuleColumn: $module === null), Analytics::VENDOR_PRODUCT_DETAILS);
    }

    private function categoryFiguresWithAuctions(array $figures, array $auctionFigures): array
    {
        foreach ($auctionFigures as $categoryId => $auctionFigure) {
            $figures[$categoryId] = $this->figuresWithAuctions(figures: $figures[$categoryId] ?? [], auctionFigures: $auctionFigure, keys: array_keys($auctionFigure));
        }

        return $figures;
    }

    private function portfolio(array $period, ?string $module, array $counts, ?array $auction = null): array
    {
        $sellerId = $this->sellerId();
        $total = $counts['total'];
        $rating = $this->reviewAnalyticsService->getRatingTotals(productSellerId: $sellerId, productBusinessModule: $module);
        $submitted = $this->productAnalyticsService->countCreatedBetween(
            from: $period['start'],
            to: $period['end'],
            businessModule: $module,
            filters: ['request_status' => ProductAnalyticsService::REQUEST_STATUS_PENDING],
            sellerId: $sellerId,
        ) + (int) ($auction['pending_submitted'] ?? 0);
        $state = fn (int $count): array => ['value' => number_format($count), 'share' => $this->sharePercent(part: $count, total: $total)];

        return [
            'total' => number_format($total),
            'growth' => $this->growthBadge(
                current: $this->productAnalyticsService->countCreatedUntil(until: $period['end'], businessModule: $module, sellerId: $sellerId) + (int) ($auction['created_until']['current'] ?? 0),
                previous: $this->productAnalyticsService->countCreatedUntil(until: $period['previous_end'], businessModule: $module, sellerId: $sellerId) + (int) ($auction['created_until']['previous'] ?? 0),
            ),
            'physical' => number_format($counts['physical']),
            'digital' => number_format($counts['digital']),
            'has_type_split' => $this->hasProductTypeSplit(module: $module),
            'rating' => [
                'value' => number_format($rating['average'], 1),
                'reviews' => translate('From :count reviews', ['count' => number_format($rating['reviews'])]),
                'bar' => $this->sharePercent(part: $rating['average'], total: self::MAX_RATING),
            ],
            'pending' => $state($counts['pending']) + ['submitted' => number_format($submitted)],
            'active' => $state($counts['active']),
            'inactive' => $state($counts['inactive']) + ['is_shown' => $counts['inactive'] > 0],
            'denied' => $state($counts['denied']),
            'out_of_stock' => ['value' => number_format($counts['out_of_stock']), 'share' => $this->sharePercent(part: $counts['out_of_stock'], total: $counts['active']), 'is_shown' => $module !== null],
        ];
    }

    private function totals(array $period, ?string $module): array
    {
        $sellerId = $this->sellerId();
        ['auction' => $auction, 'current' => $current, 'previous' => $previous] = $this->salesReportBuilder->orderTotals(sellerId: $sellerId, period: $period, module: $module);
        $currentUnits = $this->orderDailySummaryAnalyticsService->getQuantitySold(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId) + (int) ($auction['current']['orders'] ?? 0);
        $previousUnits = $this->orderDailySummaryAnalyticsService->getQuantitySold(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerId: $sellerId) + (int) ($auction['previous']['orders'] ?? 0);

        return [
            ['label' => translate('Total sales'), 'value' => $this->kpiMoney(usdAmount: $current['total_sales']), 'full_value' => $this->fullMoney(usdAmount: $current['total_sales']), 'full_previous' => $this->fullMoney(usdAmount: $previous['total_sales']), 'growth' => $this->growthBadge(current: $current['total_sales'], previous: $previous['total_sales'])],
            ['label' => translate('Total orders'), 'value' => number_format($current['total_orders']), 'full_previous' => number_format($previous['total_orders']), 'growth' => $this->growthBadge(current: $current['total_orders'], previous: $previous['total_orders'])],
            ['label' => translate('Units sold'), 'value' => number_format($currentUnits), 'full_previous' => number_format($previousUnits), 'growth' => $this->growthBadge(current: $currentUnits, previous: $previousUnits)],
        ];
    }

    private function topProductRows(array $period, ?string $module, int $sellerId, ?array $auctionTop = null): array
    {
        $leaders = $this->orderProductDailySummaryAnalyticsService->getProductPerformanceSummary(from: $period['start'], to: $period['end'], limit: self::TOP_PRODUCT_LIMIT, businessModule: $module, sellerId: $sellerId)['top'];

        return array_map(
            fn (string $column): array => $auctionTop === null ? $leaders[$column] : $this->topRowsWithAuctions(rows: $leaders[$column], auctionRows: $auctionTop[$column] ?? [], sortKey: $column, limit: self::TOP_PRODUCT_LIMIT),
            self::RANKING_TABS,
        );
    }

    private function topProducts(array $rows, array $catalog, array $categoryNames): array
    {
        $lists = [];

        foreach (self::RANKING_TABS as $tab => $column) {
            $tabRows = $rows[$tab];
            $max = max(array_column($tabRows, $column) ?: [0]);
            $lists[$tab] = array_map(fn (array $product): array => [
                'name' => $this->productDisplayName(catalog: $catalog, productId: $product['product_id'], savedName: $product['name']),
                'category' => $categoryNames[$catalog[$product['product_id']]['category_id'] ?? 0] ?? '—',
                'value' => $column === 'quantity' ? number_format($product['quantity']) : $this->compactMoney(usdAmount: $product['sales']),
                'full_value' => $column === 'quantity' ? number_format($product['quantity']) : $this->fullMoney(usdAmount: $product['sales']),
                'bar' => $this->sharePercent(part: $product[$column], total: $max),
            ], array_values($tabRows));
        }

        return [
            'tabs' => [AnalyticsPeriod::RANK_BY_SALES => translate('Sales'), AnalyticsPeriod::RANK_BY_QUANTITY => translate('Units')],
            'titles' => [AnalyticsPeriod::RANK_BY_SALES => translate('Top products by sales'), AnalyticsPeriod::RANK_BY_QUANTITY => translate('Top products by units sold')],
            'lists' => $lists,
        ];
    }

    private function ratings(array $period, int $sellerId, ?string $module): array
    {
        $current = $this->reviewAnalyticsService->getRatingTotals(from: $period['start'], to: $period['end'], productSellerId: $sellerId, productBusinessModule: $module);
        $previous = $this->reviewAnalyticsService->getRatingTotals(from: $period['previous_start'], to: $period['previous_end'], productSellerId: $sellerId, productBusinessModule: $module);
        $currentCounts = $this->reviewAnalyticsService->getRatingCounts(from: $period['start'], to: $period['end'], productSellerId: $sellerId, productBusinessModule: $module);
        $previousCounts = $this->reviewAnalyticsService->getRatingCounts(from: $period['previous_start'], to: $period['previous_end'], productSellerId: $sellerId, productBusinessModule: $module);
        $currentFiveStar = $this->sharePercent(part: $currentCounts[self::MAX_RATING], total: $current['reviews']);
        $previousFiveStar = $this->sharePercent(part: $previousCounts[self::MAX_RATING], total: $previous['reviews']);
        $labels = [5 => translate('Excellent'), 4 => translate('Good'), 3 => translate('Average'), 2 => translate('Poor'), 1 => translate('Terrible')];
        $max = max($currentCounts ?: [0]);
        $isComparable = $current['reviews'] > 0 && $previous['reviews'] > 0;

        return [
            'cards' => [
                ['label' => translate('Average rating'), 'value' => number_format($current['average'], 1), 'star' => true, 'growth' => $this->pointsBadge(change: $isComparable ? $current['average'] - $previous['average'] : 0, suffix: '')],
                ['label' => translate('Total reviews'), 'value' => number_format($current['reviews']), 'star' => false, 'growth' => $this->growthBadge(current: $current['reviews'], previous: $previous['reviews'])],
                ['label' => translate('Five-star share'), 'value' => $currentFiveStar.'%', 'star' => false, 'growth' => $this->pointsBadge(change: $isComparable ? $currentFiveStar - $previousFiveStar : 0, suffix: '%')],
            ],
            'distribution' => array_map(fn (int $rating): array => [
                'rating' => $rating,
                'label' => $rating === 1 ? translate('1 star') : (isSingularCount($rating) ? translate(':count star', ['count' => $rating]) : translate(':count stars', ['count' => $rating])),
                'caption' => $labels[$rating],
                'count' => number_format($currentCounts[$rating]),
                'bar' => $this->sharePercent(part: $currentCounts[$rating], total: $max),
                'share' => $this->sharePercent(part: $currentCounts[$rating], total: $current['reviews']),
                'change' => $this->pointsBadge(
                    change: $isComparable ? $this->sharePercent(part: $currentCounts[$rating], total: $current['reviews']) - $this->sharePercent(part: $previousCounts[$rating], total: $previous['reviews']) : 0,
                    suffix: '%',
                    higherIsBetter: $rating >= 4,
                ),
            ], ReviewAnalyticsService::RATING_VALUES),
        ];
    }

    private function pointsBadge(float $change, string $suffix, bool $higherIsBetter = true): array
    {
        $change = round($change, 1);
        $direction = $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat');

        return [
            'text' => number_format(abs($change), 1).$suffix,
            'direction' => $direction,
            'tone' => $direction === 'flat' ? 'neutral' : ((($direction === 'up') === $higherIsBetter) ? 'good' : 'bad'),
        ];
    }

    private function wishlist(array $period, int $sellerId, FilterRequest $request, ?string $module): array
    {
        $trendStart = $this->interestTrendStart(period: $period);
        $top = $this->wishlistAnalyticsService->getMostWishlistedProducts(limit: self::WISHLIST_LIMIT, productSellerId: $sellerId, productBusinessModule: $module);
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_keys($top));

        $interest = [
            'current' => $this->wishlistAnalyticsService->countBetween(from: $period['start'], to: $period['end'], productSellerId: $sellerId, productBusinessModule: $module),
            'previous' => $this->wishlistAnalyticsService->countBetween(from: $period['previous_start'], to: $period['previous_end'], productSellerId: $sellerId, productBusinessModule: $module),
            'counts' => $this->wishlistAnalyticsService->getCountTrend(from: $trendStart, to: $period['end'], interval: $period['interval'], productSellerId: $sellerId, productBusinessModule: $module),
            'top' => $top,
            'catalog' => $catalog,
        ];
        $isCombined = $this->hasCombinedInterest(module: $module);
        $interest = $isCombined ? $this->interestWithSavedAuctions(interest: $interest, request: $request, period: $period, sellerId: $this->sellerId(), limit: self::WISHLIST_LIMIT, trendStart: $trendStart, trendInterval: $period['interval']) : $interest;

        return $this->productInterestPanel(
            current: $interest['current'],
            previous: $interest['previous'],
            counts: $interest['counts'],
            top: $interest['top'],
            catalog: $interest['catalog'],
            categoryNames: $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($interest['catalog'], 'category_id')))),
            trendStart: $trendStart,
            end: Carbon::parse($period['end']),
            currentLabel: $isCombined ? translate('Wishlist/Saved') : translate('Wishlists'),
            interval: $period['interval'],
        );
    }

    private function categories(array $counts, array $performance): array
    {
        $names = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_merge(array_keys($counts), array_keys($performance)))));
        $totalSales = array_sum(array_column($performance, 'sales'));
        $rows = [];

        foreach (array_unique(array_merge(array_keys($counts), array_keys($performance))) as $categoryId) {
            $sales = $performance[$categoryId]['sales'] ?? 0;
            $rows[] = [
                'name' => $names[$categoryId] ?? translate('Uncategorized'),
                'products_count' => $counts[$categoryId]['products'] ?? 0,
                'sales_amount' => $sales,
                'products' => number_format($counts[$categoryId]['products'] ?? 0),
                'active' => number_format($counts[$categoryId]['active'] ?? 0),
                'sales' => $this->compactMoney(usdAmount: $sales),
                'full_sales' => $this->fullMoney(usdAmount: $sales),
                'units' => number_format($performance[$categoryId]['quantity'] ?? 0),
                'share' => $this->sharePercent(part: $sales, total: $totalSales),
            ];
        }

        usort($rows, fn (array $first, array $second): int => [$second['sales_amount'], $second['products_count']] <=> [$first['sales_amount'], $first['products_count']]);
        $listed = count(array_filter($counts, fn (array $category): bool => $category['products'] > 0));
        $top = ($rows[0]['sales_amount'] ?? 0) > 0 ? $rows[0] : null;

        return [
            'cards' => [
                ['label' => translate('Categories'), 'value' => number_format($listed), 'note' => translate('With listed products')],
                ['label' => translate('Top category'), 'value' => $top['name'] ?? '—', 'note' => $top ? translate(':percent% of your sales', ['percent' => $top['share']]) : translate('No sales in this period')],
                ['label' => translate('Avg. products per category'), 'value' => $listed > 0 ? number_format(array_sum(array_column($counts, 'products')) / $listed, 1) : '—', 'note' => translate('Per category')],
            ],
            'rows' => $rows,
        ];
    }

    private function productRows(array $products, array $performance): array
    {
        $productIds = array_map(fn (Model $product): int => $product->id, $products);
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_map(fn (Model $product): ?int => $product->category_id, $products))));
        $ratings = $this->reviewAnalyticsService->getAverageRatingsByProduct(productIds: $productIds);

        return array_map(function (Model $product) use ($performance, $categoryNames, $ratings): array {
            $stats = $performance[$product->id] ?? null;
            $isDigital = $product->product_type === ProductAnalyticsService::PRODUCT_TYPE_DIGITAL;

            return [
                'name' => $product->name,
                'module' => $this->moduleLabels()[$product->business_module] ?? '—',
                'category' => $categoryNames[$product->category_id] ?? '—',
                'is_digital' => $isDigital,
                'type' => $isDigital ? translate('Digital') : translate('Physical'),
                'price' => $this->fullMoney(usdAmount: (float) $product->unit_price),
                'stock' => $isDigital ? '—' : number_format($product->current_stock),
                'out_of_stock' => ! $isDigital && $product->current_stock <= 0,
                'units' => number_format($stats['quantity'] ?? 0),
                'sales' => $this->compactMoney(usdAmount: $stats['sales'] ?? 0),
                'full_sales' => $this->fullMoney(usdAmount: $stats['sales'] ?? 0),
                'rating' => isset($ratings[$product->id]) ? number_format($ratings[$product->id], 1) : '—',
                'status' => $this->productStatus(product: $product),
            ];
        }, $products);
    }

    private function auctionProductRows(array $rows): array
    {
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($rows, 'category_id'))));

        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'module' => $this->moduleLabels()[BusinessModule::AUCTION],
            'category' => $categoryNames[$row['category_id']] ?? '—',
            'is_digital' => ! $row['is_physical'],
            'type' => $row['is_physical'] ? translate('Physical') : translate('Digital'),
            'price' => $this->fullMoney(usdAmount: $row['starting_price']),
            'stock' => '—',
            'out_of_stock' => false,
            'units' => number_format($row['orders']),
            'sales' => $this->compactMoney(usdAmount: $row['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $row['sales']),
            'rating' => '—',
            'status' => $this->auctionStatusBadge(status: $row['status']),
        ], $rows);
    }

    private function productStatus(Model $product): array
    {
        return match (true) {
            (int) $product->request_status === ProductAnalyticsService::REQUEST_STATUS_PENDING => ['key' => 'pending', 'label' => translate('In review')],
            (int) $product->request_status === ProductAnalyticsService::REQUEST_STATUS_DENIED => ['key' => 'cancelled', 'label' => translate('Denied')],
            ! $product->status => ['key' => 'failed', 'label' => translate('Inactive')],
            default => ['key' => 'completed', 'label' => translate('Active')],
        };
    }

    private function portfolioBreakdowns(array $counts, bool $hasTypeSplit): array
    {
        $total = (float) $counts['total'];
        $caption = translate('All your products today');

        return [
            $this->guideBreakdown(
                title: translate('How your portfolio is split by status'),
                caption: $caption,
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('Active'), value: (float) $counts['active'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Inactive'), value: (float) $counts['inactive'], isMoney: false),
                    $this->guideLine(label: translate('In review'), value: (float) $counts['pending'], isMoney: false),
                    $this->guideLine(label: translate('Denied'), value: (float) $counts['denied'], isMoney: false),
                    $this->guideRemainder(label: translate('Other statuses'), total: $total, sumOfParts: (float) ($counts['active'] + $counts['inactive'] + $counts['pending'] + $counts['denied']), isMoney: false),
                ],
                totalLabel: translate('Total products'),
                total: $total,
            ),
            ! $hasTypeSplit ? null : $this->guideBreakdown(
                title: translate('How your portfolio is split by type'),
                caption: $caption,
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('Physical'), value: (float) $counts['physical'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Digital'), value: (float) $counts['digital'], isMoney: false),
                    $this->guideRemainder(label: translate('Products with no type'), total: $total, sumOfParts: (float) ($counts['physical'] + $counts['digital']), isMoney: false),
                ],
                totalLabel: translate('Total products'),
                total: $total,
            ),
        ];
    }

    private function auctionGuide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Catalog summary'), formula: translate('Your auctions as they are today, counted by type (physical or digital) and by status: sold, in review, active, inactive and denied.'), note: translate('These counts do not follow the selected dates. The percentage next to the total compares how many auctions you had at the end of the selected dates with the end of the previous period.')),
            $this->guideRow(figure: translate('Total sales'), formula: translate('The winning bids of your auctions sold in the selected dates. Total orders and units sold both count those sold auctions. Example: 3 auctions sold for $40, $60 and $100 give total sales of $200.')),
            $this->guideRow(figure: translate('Top products'), formula: translate('Your best-selling auctions in the selected dates, ranked by winning bid or by number sold.')),
            $this->guideRow(figure: translate('Saved auctions'), formula: translate('How many times customers saved your auctions in the selected dates, and the auctions saved most. The trend follows the selected dates and interval, so its points add up to the number above it.'), note: translate('Removed saves are not kept, so a save that was removed later is not counted.')),
            $this->guideRow(figure: translate('Products by category'), formula: translate('How many auctions you have in each category and how much each category sold in the selected dates.')),
        ]);
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Catalog summary'), formula: translate('Your products as they are today, counted by type (physical or digital) and by status: active, inactive, in review and denied.'), note: translate('These counts do not follow the selected dates. The percentage next to the total compares how many products you had at the end of the selected dates with the end of the previous period.')),
            $this->guideRow(figure: translate('Average rating'), formula: translate('The average star rating customers gave your products in their reviews. Example: reviews of 5, 4 and 3 stars give an average of 4.0.'), note: translate('The card at the top uses all reviews ever written. The ratings and reviews section uses only reviews written in the selected dates.')),
            $this->guideRow(figure: translate('Five-star share'), formula: translate('The share of reviews in the selected dates that gave 5 stars. Example: 6 five-star reviews out of 10 is 60%.')),
            $this->guideRow(figure: translate('Total sales'), formula: translate('Total sales and total orders follow the same rules as the Sales page: orders placed in the selected dates, after discounts and approved refunds, leaving out canceled, failed and returned orders. Units sold is how many product items those orders contained.')),
            $this->guideRow(figure: translate('Top products'), formula: translate('Your best products in the selected dates, ranked by sales amount or by units sold.')),
            $this->guideRow(figure: translate('Wishlist'), formula: translate('How many times customers added your products to their wishlist in the selected dates, and the products wishlisted most. The trend follows the selected dates and interval, so its points add up to the number above it. Example: Today shows each hour of today.'), note: translate('Removed wishlist items are not kept, so an item that was removed later is not counted.')),
            $this->guideRow(figure: translate('Products by category'), formula: translate('How many products you have in each category, how many are active, and how much each category sold in the selected dates.')),
            $this->guideRow(figure: translate('Auctions in All modules'), formula: translate('With All modules, your auctions are counted with your products: in the catalog summary, the top products, the categories and the product details, ranked by winning bid. Total sales, total orders and units sold already include sold auctions.'), modules: [BusinessModule::AUCTION]),
        ]);
    }

    private function hasProductTypeSplit(?string $module): bool
    {
        return $module === BusinessModule::RETAIL;
    }
}
