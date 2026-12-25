<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Events\AnalyticsAuctionProductFiguresRequestedEvent;
use App\Exports\Analytics\ProductDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\BrandAnalyticsService;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\ShopAnalyticsService;
use App\Services\New\Analytics\WishlistAnalyticsService;
use App\Services\New\CustomerService;
use App\Services\New\OrderService;
use App\Services\New\ProductPortfolioCountService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductOverviewController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'product-overview';

    public const TOP_PRODUCT_LIMIT = 10;

    private const TOP_INHOUSE_LIMIT = 5;

    private const TOP_VENDOR_LIMIT = 6;

    private const WISHLIST_LIMIT = 5;

    private const WISHLIST_TREND_MONTHS = 12;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const PERFORMANCE_TABS = ['sales', 'orders'];

    private const AUCTION_TOTAL_KEYS = ['sales', 'distinct_orders', 'inhouse_sales', 'inhouse_orders'];

    private const AUCTION_PORTFOLIO_KEYS = ['total', 'inhouse', 'vendor', 'customer', 'pending', 'active'];

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly ProductPortfolioCountService $productPortfolioCountService,
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
        private readonly BrandAnalyticsService $brandAnalyticsService,
        private readonly ShopAnalyticsService $shopAnalyticsService,
        private readonly WishlistAnalyticsService $wishlistAnalyticsService,
        private readonly CustomerService $customerService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $page = [
            'pageTitle' => translate('Product overview'),
            'pageSubtitle' => translate('See how the catalogue performs, which products sell and what customers want.'),
            'filterUrl' => route('admin.analytics.product-overview'),
            'exportUrl' => route('admin.analytics.product-overview.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.product-overview.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
        ];
        $addedBy = $this->scopeProductAddedBy(scope: $request->scope());

        if ($this->isAuctionReport(module: $module)) {
            $report = $this->auctionReport(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'));
            $products = $report->details->withQueryString();

            return view('admin-views.analytics.products', [
                ...$this->auctionOverview(figures: $report->figures, period: $period),
                ...$page,
                'products' => $products,
                'productRows' => $this->auctionProductRows(rows: $products->items(), storeNames: $this->shopAnalyticsService->getShopNamesByOwner(sellerIds: array_values(array_unique(array_map(fn (array $row): int => (int) $row['store_key'], $products->items()))))),
                'productListUrl' => route('admin.auction.products.list', ['type' => 'inhouse', 'auction_status' => 'all']),
                'vendorProductListUrl' => $this->vendorProductListUrl(module: BusinessModule::AUCTION),
            ]);
        }

        $portfolio = $this->productPortfolioCountService->getCounts(businessModule: $module, addedBy: $addedBy);
        $auction = $this->includesAuctionProducts(module: $module) ? $this->auctionReport(request: $request, period: $period, dataLimit: 1)->figures : null;
        $details = $auction === null
            ? $this->productDetails(request: $request, period: $period, module: $module, knownTotal: $portfolio['total'])
            : $this->productsWithAuctions(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: (int) ($request->validated('page') ?? 1));

        return view('admin-views.analytics.products', [
            ...$this->overview(request: $request, period: $period, module: $module, portfolio: $portfolio, auction: $auction),
            ...$page,
            'products' => $details['products'],
            'productRows' => $details['rows'],
            'hasModuleColumn' => $module === null,
            'productListUrl' => $this->inHouseProductListUrl(module: $module),
            'vendorProductListUrl' => $this->vendorProductListUrl(module: $module),
        ]);
    }

    private function productDetails(FilterRequest $request, array $period, ?string $module, int $knownTotal): array
    {
        $products = $this->productAnalyticsService->getReportList(
            businessModule: $module,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: self::DETAIL_PAGE_SIZE,
            page: $request->validated('page'),
            knownTotal: $knownTotal,
            addedBy: $this->scopeProductAddedBy(scope: $request->scope()),
        )->withQueryString();
        $pagePerformance = $this->orderProductDailySummaryAnalyticsService->getProductPerformance(from: $period['start'], to: $period['end'], businessModule: $module, productIds: array_map(fn (Model $product): int => $product->id, $products->items()));

        return [
            'products' => $products,
            'rows' => $this->productRows(products: $products->items(), performance: $pagePerformance, storeNames: $this->shopAnalyticsService->getShopNamesByOwner(sellerIds: array_values(array_unique(array_map(fn (Model $product): int => (int) $product->user_id, $products->items()))))),
        ];
    }

    private function productsWithAuctions(FilterRequest $request, array $period, int $dataLimit, int $page): array
    {
        $window = $dataLimit * max($page, 1);
        $products = $this->productAnalyticsService->getReportList(
            businessModule: null,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: $window,
            page: 1,
            addedBy: $this->scopeProductAddedBy(scope: $request->scope()),
        );
        $auctions = $this->auctionProductFigures(request: $request, period: $period, sellerId: null, dataLimit: $window, page: 1, isDetailsOnly: true, sellerIs: $this->scopeSellerIs(scope: $request->scope()))->details;
        $productItems = $products->items();
        $auctionItems = $auctions?->items() ?? [];
        $performance = $this->orderProductDailySummaryAnalyticsService->getProductPerformance(from: $period['start'], to: $period['end'], businessModule: null, productIds: array_map(fn (Model $product): int => $product->id, $productItems));
        $storeNames = $this->shopAnalyticsService->getShopNamesByOwner(sellerIds: array_values(array_unique([
            ...array_map(fn (Model $product): int => (int) $product->user_id, $productItems),
            ...array_map(fn (array $row): int => (int) $row['store_key'], $auctionItems),
        ])));
        $rows = [
            ...array_map(fn (array $row, Model $product): array => $row + ['sort' => $this->detailSortValues(name: (string) $product->name, stock: $product->product_type === ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL ? (int) $product->current_stock : null, createdAt: $product->created_at)], $this->productRows(products: $productItems, performance: $performance, storeNames: $storeNames), $productItems),
            ...array_map(fn (array $row, array $auction): array => $row + ['sort' => $this->detailSortValues(name: (string) $auction['name'], stock: null, createdAt: $auction['created_at'])], $this->auctionProductRows(rows: $auctionItems, storeNames: $storeNames), $auctionItems),
        ];
        $pageRows = $this->detailRowsPage(rows: $rows, sortBy: $request->validated('sort'), direction: $request->sortDirection(), page: $page, dataLimit: $dataLimit);

        return [
            'products' => new LengthAwarePaginator(
                items: $pageRows,
                total: $products->total() + ($auctions?->total() ?? 0),
                perPage: $dataLimit,
                currentPage: max($page, 1),
                options: ['path' => route('admin.analytics.product-overview'), 'query' => $request->except(['page'])],
            ),
            'rows' => $pageRows,
        ];
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        abort_if($module === BusinessModule::AUCTION && ! $this->isAuctionReport(module: BusinessModule::AUCTION), 403);
        $period = $this->reportPeriod(request: $request);
        $overview = $this->isAuctionReport(module: $module)
            ? $this->auctionOverview(figures: $this->auctionReport(request: $request, period: $period, dataLimit: 1)->figures, period: $period)
            : $this->overview(
                request: $request,
                period: $period,
                module: $module,
                portfolio: $this->productPortfolioCountService->getCounts(businessModule: $module, addedBy: $this->scopeProductAddedBy(scope: $request->scope())),
                auction: $this->includesAuctionProducts(module: $module) ? $this->auctionReport(request: $request, period: $period, dataLimit: 1)->figures : null,
            );

        return $this->downloadOverviewExport(
            title: translate('Product overview report'),
            filters: $this->exportCriteria(request: $request, period: $period, module: $module),
            rows: [
                ...$this->portfolioOverviewRows(portfolio: $overview['portfolio'], isAuctionReport: $overview['isAuctionReport']),
                ...$this->overviewKpiRows(section: translate('Sales and orders'), cards: $overview['totals']),
                ...$this->overviewKpiRows(section: translate('In-house store performance'), cards: $overview['inhouse']['cards']),
                ...array_map(fn (array $card): array => $this->overviewRow(section: translate('Vendor product performance'), metric: $card['label'], current: $card['value'], change: $card['note']), $overview['vendor']['cards']),
                $this->overviewRow(section: translate('Product interest'), metric: $overview['wishlist']['chart']['currentLabel'], current: $overview['wishlist']['total'], change: $this->overviewChange(growth: $overview['wishlist']['growth'])),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(FilterRequest $request, array $period, ?string $module, array $portfolio, ?array $auction = null): array
    {
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());
        $addedBy = $this->scopeProductAddedBy(scope: $request->scope());
        $summary = $this->orderProductDailySummaryAnalyticsService->getProductPerformanceSummary(from: $period['start'], to: $period['end'], limit: self::TOP_PRODUCT_LIMIT, businessModule: $module, sellerIs: $sellerIs);
        $productCurrent = [
            ...$summary['totals'],
            'distinct_orders' => $this->orderDailySummaryAnalyticsService->countOrdersWithSoldLines(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs),
            ...$this->inhouseOrderFigures(from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs),
        ];
        $productPrevious = [
            ...$this->orderProductDailySummaryAnalyticsService->getProductPerformanceSummary(from: $period['previous_start'], to: $period['previous_end'], limit: self::TOP_PRODUCT_LIMIT, businessModule: $module, sellerIs: $sellerIs)['totals'],
            'distinct_orders' => $this->orderDailySummaryAnalyticsService->countOrdersWithSoldLines(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs),
            ...$this->inhouseOrderFigures(from: $period['previous_start'], to: $period['previous_end'], module: $module, sellerIs: $sellerIs),
        ];
        $current = $auction === null ? $productCurrent : $this->figuresWithAuctions(figures: $productCurrent, auctionFigures: $auction['current']['totals'], keys: self::AUCTION_TOTAL_KEYS);
        $previous = $auction === null ? $productPrevious : $this->figuresWithAuctions(figures: $productPrevious, auctionFigures: $auction['previous']['totals'], keys: self::AUCTION_TOTAL_KEYS);
        $counts = $auction === null ? $portfolio : $this->figuresWithAuctions(figures: $portfolio, auctionFigures: $auction['portfolio'], keys: self::AUCTION_PORTFOLIO_KEYS);
        $top = $this->topRows(top: $summary['top'], auctionTop: $auction['current']['top'] ?? null);
        $performanceRows = array_intersect_key($top, array_flip(self::PERFORMANCE_TABS));
        $inhouseRows = array_slice($top[OrderDetailAnalyticsService::TOP_INHOUSE], 0, self::TOP_INHOUSE_LIMIT, true);
        $vendorRows = array_slice($top[OrderDetailAnalyticsService::TOP_VENDOR], 0, self::TOP_VENDOR_LIMIT, true);
        $listedIds = array_keys(array_replace($inhouseRows, $vendorRows, ...array_values($performanceRows)));
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_values(array_filter($listedIds, 'is_int'))) + $this->auctionKeyedCatalog(catalog: $auction['catalog'] ?? []);
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalog, 'category_id'))));
        $storeNames = $this->shopAnalyticsService->getShopNamesByOwner(sellerIds: $this->vendorOwnerIds(vendorRows: $vendorRows));

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, current: $productCurrent, auctionSales: (float) ($auction['current']['totals']['sales'] ?? 0), portfolio: $counts)),
            'portfolio' => $this->portfolio(portfolio: $counts, period: $period, module: $module, addedBy: $addedBy, auctionCreatedUntil: $auction['created_until'] ?? null),
            'totals' => $this->totals(current: $current, previous: $previous),
            'performance' => $this->performance(rows: $performanceRows, catalog: $catalog, categoryNames: $categoryNames),
            'inhouse' => $this->inhouse(current: $current, previous: $previous, top: $inhouseRows, catalog: $catalog, categoryNames: $categoryNames, marginCurrent: $productCurrent, marginPrevious: $productPrevious),
            'vendor' => $this->vendor(top: $vendorRows, portfolio: $counts, vendors: $this->activeVendorCount(module: $module, addedBy: $addedBy, auction: $auction), catalog: $catalog, categoryNames: $categoryNames, storeNames: $storeNames),
            'wishlist' => $this->wishlist(period: $period, request: $request, module: $module),
            'isCombinedInterest' => $this->hasCombinedInterest(module: $module),
            'isAuctionReport' => false,
        ];
    }

    private function topRows(array $top, ?array $auctionTop): array
    {
        if ($auctionTop === null) {
            return $top;
        }

        $limits = ['sales' => self::TOP_PRODUCT_LIMIT, 'orders' => self::TOP_PRODUCT_LIMIT, OrderDetailAnalyticsService::TOP_INHOUSE => self::TOP_INHOUSE_LIMIT, OrderDetailAnalyticsService::TOP_VENDOR => self::TOP_VENDOR_LIMIT];

        foreach ($limits as $list => $limit) {
            $top[$list] = $this->topRowsWithAuctions(rows: $top[$list] ?? [], auctionRows: $auctionTop[$list] ?? [], sortKey: $list === 'orders' ? 'orders' : 'sales', limit: $limit);
        }

        return $top;
    }

    private function activeVendorCount(?string $module, ?string $addedBy, ?array $auction): int
    {
        if ($addedBy !== null && $addedBy !== ProductAnalyticsService::ADDED_BY_SELLER) {
            return 0;
        }

        if ($auction === null) {
            return $this->productPortfolioCountService->countVendorsWithApprovedProducts(businessModule: $module);
        }

        return count(array_unique([...$this->productPortfolioCountService->getVendorIdsWithApprovedProducts(businessModule: $module), ...$auction['listing_vendor_ids']]));
    }

    private function auctionReport(FilterRequest $request, array $period, int $dataLimit, ?int $page = null): AnalyticsAuctionProductFiguresRequestedEvent
    {
        return $this->auctionProductFigures(
            request: $request,
            period: $period,
            sellerId: null,
            dataLimit: $dataLimit,
            page: $page,
            topLimit: self::TOP_PRODUCT_LIMIT,
            savedLimit: self::WISHLIST_LIMIT,
            savedTrendFrom: $this->interestTrendStart(period: $period),
            sellerIs: $this->scopeSellerIs(scope: $request->scope()),
        );
    }

    private function auctionOverview(array $figures, array $period): array
    {
        $current = $figures['current']['totals'];
        $previous = $figures['previous']['totals'];
        $top = $figures['current']['top'];
        $performanceRows = array_intersect_key($top, array_flip(self::PERFORMANCE_TABS));
        $inhouseRows = array_slice($top[OrderDetailAnalyticsService::TOP_INHOUSE], 0, self::TOP_INHOUSE_LIMIT, true);
        $vendorRows = array_slice($top[OrderDetailAnalyticsService::TOP_VENDOR], 0, self::TOP_VENDOR_LIMIT, true);
        $catalog = $figures['catalog'];
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($catalog, 'category_id'))));
        $portfolio = $figures['portfolio'];
        $storeNames = $this->shopAnalyticsService->getShopNamesByOwner(sellerIds: $this->vendorOwnerIds(vendorRows: $vendorRows));

        return [
            'guide' => $this->auctionGuide(breakdowns: $this->auctionGuideBreakdowns(period: $period, current: $current, portfolio: $portfolio)),
            'portfolio' => $this->auctionPortfolio(portfolio: $portfolio, createdUntil: $figures['created_until']),
            'totals' => $this->totals(current: $current, previous: $previous),
            'performance' => $this->performance(rows: $performanceRows, catalog: $catalog, categoryNames: $categoryNames),
            'inhouse' => $this->inhouse(current: $current, previous: $previous, top: $inhouseRows, catalog: $catalog, categoryNames: $categoryNames),
            'vendor' => $this->vendor(top: $vendorRows, portfolio: $portfolio, vendors: $portfolio['listing_vendors'], catalog: $catalog, categoryNames: $categoryNames, storeNames: $storeNames),
            'wishlist' => $this->productInterestPanel(
                current: $figures['saved']['current'],
                previous: $figures['saved']['previous'],
                counts: $figures['saved']['trend'],
                top: $figures['saved']['top'],
                catalog: $catalog,
                categoryNames: $categoryNames,
                trendStart: $this->interestTrendStart(period: $period),
                end: Carbon::parse($period['end']),
                currentLabel: translate('Saved auctions'),
            ),
            'isAuctionReport' => true,
        ];
    }

    private function interestTrendStart(array $period): Carbon
    {
        return Carbon::parse($period['end'])->subMonths(self::WISHLIST_TREND_MONTHS - 1)->startOfMonth();
    }

    private function vendorOwnerIds(array $vendorRows): array
    {
        return array_values(array_unique(array_map(fn (array $product): int => (int) $product['store_key'], array_values($vendorRows))));
    }

    private function portfolioOverviewRows(array $portfolio, bool $isAuctionReport): array
    {
        $section = translate('Product portfolio');

        return [
            $this->overviewRow(section: $section, metric: translate('Total products'), current: $portfolio['total'], change: $this->overviewChange(growth: $portfolio['growth'])),
            $this->overviewRow(section: $section, metric: translate('In-house products'), current: $portfolio['inhouse']['value'], change: $portfolio['inhouse']['share'].'%'),
            $this->overviewRow(section: $section, metric: translate('Vendor products'), current: $portfolio['vendor']['value'], change: $portfolio['vendor']['share'].'%'),
            $this->overviewRow(section: $section, metric: translate('Product pending request'), current: $portfolio['vendor']['pending']),
            ...(isset($portfolio['customer']) ? [$this->overviewRow(section: $section, metric: translate('Customer'), current: $portfolio['customer']['value'])] : []),
            $this->overviewRow(section: $section, metric: translate('Active'), current: $portfolio['active']['value'], change: $portfolio['active']['share'].'%'),
            $this->overviewRow(section: $section, metric: translate('Inactive'), current: $portfolio['inactive']['value'], change: $portfolio['inactive']['share'].'%'),
            ...($isAuctionReport ? [$this->overviewRow(section: $section, metric: translate('Sold auctions'), current: $portfolio['sold']['value'], change: $portfolio['sold']['share'].'%')] : []),
            ...(! $isAuctionReport && $portfolio['out_of_stock']['is_shown'] ? [$this->overviewRow(section: $section, metric: translate('Out of stock'), current: $portfolio['out_of_stock']['value'], change: translate(':percent% of active', ['percent' => $portfolio['out_of_stock']['share']]))] : []),
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        abort_if($request->businessModule() === BusinessModule::AUCTION && ! $this->isAuctionReport(module: BusinessModule::AUCTION), 403);

        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_PRODUCT_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        $module = $request->businessModule();
        $auctionCount = fn (): int => $this->auctionProductFigures(request: $request, period: $this->reportPeriod(request: $request), sellerId: null, dataLimit: 1, isDetailsOnly: true, sellerIs: $this->scopeSellerIs(scope: $request->scope()))->details?->total() ?? 0;

        if ($this->isAuctionReport(module: $module)) {
            return min(self::EXPORT_ROW_LIMIT, $auctionCount());
        }

        $productCount = $this->productAnalyticsService->getReportList(businessModule: $module, searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), dataLimit: 1, addedBy: $this->scopeProductAddedBy(scope: $request->scope()))->total();

        return min(self::EXPORT_ROW_LIMIT, $productCount + ($this->includesAuctionProducts(module: $module) ? $auctionCount() : 0));
    }

    public function exportDetails(FilterRequest $request): ProductDetailsExport
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $exportFilters = $this->exportFilters(criteria: $this->exportCriteria(request: $request, period: $period, module: $module), searchValue: $request->validated('search'));

        if ($this->isAuctionReport(module: $module)) {
            $auctions = $this->auctionProductFigures(request: $request, period: $period, sellerId: null, dataLimit: self::EXPORT_ROW_LIMIT, isDetailsOnly: true, sellerIs: $this->scopeSellerIs(scope: $request->scope()))->details;

            return new ProductDetailsExport(rows: $this->auctionProductRows(rows: $auctions->items(), storeNames: $this->shopAnalyticsService->getShopNamesByOwner()), filters: $exportFilters, isAuctionReport: true);
        }

        if ($this->includesAuctionProducts(module: $module)) {
            return new ProductDetailsExport(rows: $this->productsWithAuctions(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT, page: 1)['rows'], filters: $exportFilters, hasModuleColumn: true);
        }

        $products = $this->productAnalyticsService->getReportList(
            businessModule: $module,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: self::EXPORT_ROW_LIMIT,
            addedBy: $this->scopeProductAddedBy(scope: $request->scope()),
        );
        $performance = $this->orderProductDailySummaryAnalyticsService->getProductPerformance(from: $period['start'], to: $period['end'], businessModule: $module);

        return new ProductDetailsExport(rows: $this->productRows(products: $products->items(), performance: $performance, storeNames: $this->shopAnalyticsService->getShopNamesByOwner()), filters: $exportFilters, hasModuleColumn: $module === null);
    }

    private function exportCriteria(FilterRequest $request, array $period, ?string $module): array
    {
        return [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]];
    }

    private function portfolio(array $portfolio, array $period, ?string $module, ?string $addedBy, ?array $auctionCreatedUntil = null): array
    {
        $previousTotal = $this->productAnalyticsService->countCreatedUntil(until: $period['previous_end'], businessModule: $module, addedBy: $addedBy) + (int) ($auctionCreatedUntil['previous'] ?? 0);
        $total = $portfolio['total'];
        $inactive = max($total - $portfolio['active'] - $portfolio['pending'], 0);

        return [
            'total' => number_format($total),
            'growth' => $this->growthBadge(current: $this->productAnalyticsService->countCreatedUntil(until: $period['end'], businessModule: $module, addedBy: $addedBy) + (int) ($auctionCreatedUntil['current'] ?? 0), previous: $previousTotal),
            'inhouse' => ['value' => number_format($portfolio['inhouse']), 'share' => $this->sharePercent(part: $portfolio['inhouse'], total: $total)],
            'vendor' => ['value' => number_format($portfolio['vendor']), 'share' => $this->sharePercent(part: $portfolio['vendor'], total: $total), 'pending' => number_format($portfolio['pending'])],
            ...(isset($portfolio['customer']) ? ['customer' => ['value' => number_format($portfolio['customer'])]] : []),
            'active' => ['value' => number_format($portfolio['active']), 'share' => $this->sharePercent(part: $portfolio['active'], total: $total)],
            'inactive' => ['value' => number_format($inactive), 'share' => $this->sharePercent(part: $inactive, total: $total)],
            'out_of_stock' => ['value' => number_format($portfolio['out_of_stock']), 'share' => $this->sharePercent(part: $portfolio['out_of_stock'], total: $portfolio['active']), 'is_shown' => $module !== null],
        ];
    }

    private function auctionPortfolio(array $portfolio, array $createdUntil): array
    {
        $total = $portfolio['total'];
        $inactive = max($total - $portfolio['active'] - $portfolio['pending'], 0);

        return [
            'total' => number_format($total),
            'growth' => $this->growthBadge(current: $createdUntil['current'], previous: $createdUntil['previous']),
            'inhouse' => ['value' => number_format($portfolio['inhouse']), 'share' => $this->sharePercent(part: $portfolio['inhouse'], total: $total)],
            'vendor' => ['value' => number_format($portfolio['vendor']), 'share' => $this->sharePercent(part: $portfolio['vendor'], total: $total), 'pending' => number_format($portfolio['pending'])],
            'customer' => ['value' => number_format($portfolio['customer'])],
            'active' => ['value' => number_format($portfolio['active']), 'share' => $this->sharePercent(part: $portfolio['active'], total: $total)],
            'inactive' => ['value' => number_format($inactive), 'share' => $this->sharePercent(part: $inactive, total: $total)],
            'sold' => ['value' => number_format($portfolio['sold']), 'share' => $this->sharePercent(part: $portfolio['sold'], total: $total)],
        ];
    }

    private function totals(array $current, array $previous): array
    {
        return [
            ['label' => translate('Total sales'), 'value' => $this->kpiMoney(usdAmount: $current['sales']), 'full_value' => $this->fullMoney(usdAmount: $current['sales']), 'full_previous' => $this->fullMoney(usdAmount: $previous['sales']), 'growth' => $this->growthBadge(current: $current['sales'], previous: $previous['sales'])],
            ['label' => translate('Total orders'), 'value' => number_format($current['distinct_orders']), 'full_value' => number_format($current['distinct_orders']), 'full_previous' => number_format($previous['distinct_orders']), 'growth' => $this->growthBadge(current: $current['distinct_orders'], previous: $previous['distinct_orders']), 'title' => translate('Distinct orders placed in the period')],
        ];
    }

    private function performance(array $rows, array $catalog, array $categoryNames): array
    {
        $lists = [];

        foreach (self::PERFORMANCE_TABS as $tab) {
            $tabRows = $rows[$tab];
            $listedTotal = array_sum(array_column($tabRows, $tab));
            $lists[$tab] = array_map(fn (array $product): array => [
                'name' => $this->productName(product: $product, catalog: $catalog),
                'category' => $categoryNames[$catalog[$product['product_id']]['category_id'] ?? 0] ?? '—',
                'value' => $tab === 'orders' ? number_format($product['orders']) : $this->compactMoney(usdAmount: $product[$tab]),
                'full_value' => $tab === 'orders' ? number_format($product['orders']) : $this->fullMoney(usdAmount: $product[$tab]),
                'share' => $this->sharePercent(part: $product[$tab], total: $listedTotal),
                'inhouse' => $product['is_inhouse'],
                'owner_label' => $this->productOwnerLabel(isInhouse: $product['is_inhouse'], isCustomer: $product['is_customer'] ?? false),
            ], array_values($tabRows));
        }

        return [
            'tabs' => ['sales' => translate('Sales'), 'orders' => translate('Orders')],
            'lists' => $lists,
        ];
    }

    private function inhouseOrderFigures(Carbon $from, Carbon $to, ?string $module, ?string $sellerIs): array
    {
        if ($sellerIs === OrderService::SELLER_IS_SELLER) {
            return ['inhouse_orders' => 0, 'inhouse_order_discounts' => 0.0];
        }

        return [
            'inhouse_orders' => $this->orderDailySummaryAnalyticsService->countOrdersWithSoldLines(from: $from, to: $to, businessModule: $module, sellerIs: OrderService::SELLER_IS_ADMIN),
            'inhouse_order_discounts' => $this->orderDailySummaryAnalyticsService->getSalesAmountParts(from: $from, to: $to, businessModule: $module, sellerIs: OrderService::SELLER_IS_ADMIN)['discounts'],
        ];
    }

    private function inhouseMargin(array $totals): float
    {
        $pricedShare = $totals['inhouse_sales'] > 0 ? $totals['inhouse_priced_sales'] / $totals['inhouse_sales'] : 0.0;

        return $totals['inhouse_priced_sales'] - $totals['inhouse_cost'] - $totals['inhouse_order_discounts'] * $pricedShare;
    }

    private function inhouseSalesAndMarginCards(array $current, array $previous, array $marginCurrent, array $marginPrevious): array
    {
        $unpriced = (int) $marginCurrent['inhouse_unpriced_products'];

        return [
            ['label' => translate('In-house item sales'), 'value' => $this->kpiMoney(usdAmount: $current['inhouse_sales']), 'full_value' => $this->fullMoney(usdAmount: $current['inhouse_sales']), 'full_previous' => $this->fullMoney(usdAmount: $previous['inhouse_sales']), 'growth' => $this->growthBadge(current: $current['inhouse_sales'], previous: $previous['inhouse_sales']), 'note' => translate('Before tax and shipping')],
            ['label' => translate('In-house margin'), 'value' => $this->kpiMoney(usdAmount: $this->inhouseMargin(totals: $marginCurrent)), 'full_value' => $this->fullMoney(usdAmount: $this->inhouseMargin(totals: $marginCurrent)), 'full_previous' => $this->fullMoney(usdAmount: $this->inhouseMargin(totals: $marginPrevious)), 'growth' => $this->growthBadge(current: $this->inhouseMargin(totals: $marginCurrent), previous: $this->inhouseMargin(totals: $marginPrevious)), 'title' => translate('Item sales minus the purchase price and order discounts'), 'note' => $unpriced === 0 ? null : (isSingularCount($unpriced) ? translate(':count product has no purchase price and is left out', ['count' => number_format($unpriced)]) : translate(':count products have no purchase price and are left out', ['count' => number_format($unpriced)]))],
        ];
    }

    private function inhouse(array $current, array $previous, array $top, array $catalog, array $categoryNames, ?array $marginCurrent = null, ?array $marginPrevious = null): array
    {
        $listedSales = array_sum(array_column($top, 'sales'));

        return [
            'cards' => [
                ['label' => translate('In-house orders'), 'value' => number_format($current['inhouse_orders']), 'full_previous' => number_format($previous['inhouse_orders']), 'growth' => $this->growthBadge(current: $current['inhouse_orders'], previous: $previous['inhouse_orders'])],
                ...($marginCurrent !== null ? $this->inhouseSalesAndMarginCards(current: $current, previous: $previous, marginCurrent: $marginCurrent, marginPrevious: $marginPrevious ?? $marginCurrent) : []),
            ],
            'top' => array_map(fn (array $product): array => [
                'name' => $this->productName(product: $product, catalog: $catalog),
                'category' => $categoryNames[$catalog[$product['product_id']]['category_id'] ?? 0] ?? '—',
                'sales' => $this->compactMoney(usdAmount: $product['sales']),
                'full_sales' => $this->fullMoney(usdAmount: $product['sales']),
                'orders' => number_format($product['orders']),
                'share' => $this->sharePercent(part: $product['sales'], total: $listedSales),
            ], array_values($top)),
        ];
    }

    private function vendor(array $top, array $portfolio, int $vendors, array $catalog, array $categoryNames, array $storeNames): array
    {
        return [
            'cards' => [
                ['label' => translate('Active vendors'), 'value' => number_format($vendors), 'note' => translate('With listed products')],
                ['label' => translate('Vendor products'), 'value' => number_format($portfolio['vendor']), 'note' => translate(':percent% of all products', ['percent' => $this->sharePercent(part: $portfolio['vendor'], total: $portfolio['total'])])],
                ['label' => translate('Avg. products per vendor'), 'value' => $vendors > 0 ? number_format($portfolio['vendor'] / $vendors, 1) : '0', 'note' => translate('Per active vendor')],
            ],
            'top' => array_map(fn (array $product): array => [
                'name' => $this->productName(product: $product, catalog: $catalog),
                'store' => $storeNames[$product['store_key']] ?? '—',
                'category' => $categoryNames[$catalog[$product['product_id']]['category_id'] ?? 0] ?? '—',
                'sales' => $this->compactMoney(usdAmount: $product['sales']),
                'full_sales' => $this->fullMoney(usdAmount: $product['sales']),
                'orders' => number_format($product['orders']),
            ], array_values($top)),
        ];
    }

    private function wishlist(array $period, FilterRequest $request, ?string $module): array
    {
        $trendStart = $this->interestTrendStart(period: $period);
        $addedBy = $this->scopeProductAddedBy(scope: $request->scope());
        $top = $this->productAnalyticsService->getMostWishlisted(limit: self::WISHLIST_LIMIT, addedBy: $addedBy);
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_keys($top));

        $interest = [
            'current' => $this->wishlistAnalyticsService->countBetween(from: $period['start'], to: $period['end'], productAddedBy: $addedBy),
            'previous' => $this->wishlistAnalyticsService->countBetween(from: $period['previous_start'], to: $period['previous_end'], productAddedBy: $addedBy),
            'counts' => $this->wishlistAnalyticsService->getCountTrend(from: $trendStart, to: $period['end'], interval: AnalyticsPeriod::INTERVAL_MONTHLY, productAddedBy: $addedBy),
            'top' => $top,
            'catalog' => $catalog,
        ];
        $isCombined = $this->hasCombinedInterest(module: $module);
        $interest = $isCombined ? $this->interestWithSavedAuctions(interest: $interest, request: $request, period: $period, sellerId: null, limit: self::WISHLIST_LIMIT, trendStart: $trendStart, sellerIs: $this->scopeSellerIs(scope: $request->scope())) : $interest;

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
        );
    }

    private function productRows(array $products, array $performance, array $storeNames): array
    {
        $productIds = array_map(fn (Model $product): int => $product->id, $products);
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_map(fn (Model $product): ?int => $product->category_id, $products))));
        $brandNames = $this->brandAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_map(fn (Model $product): ?int => $product->brand_id, $products))));
        $wishlists = $this->wishlistAnalyticsService->getCountsByProduct(productIds: $productIds);

        return array_map(function (Model $product) use ($performance, $storeNames, $categoryNames, $brandNames, $wishlists): array {
            $stats = $performance[$product->id] ?? null;
            $isInhouse = $product->added_by === ProductAnalyticsService::ADDED_BY_ADMIN;
            $isOutOfStock = $product->product_type === ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL && $product->current_stock <= 0;

            return [
                'name' => $product->name,
                'url' => $this->productUrl(product: $product, isInhouse: $isInhouse),
                'store_url' => $this->storeUrl(isInhouse: $isInhouse, sellerId: (int) $product->user_id, storeNames: $storeNames),
                'inhouse' => $isInhouse,
                'owner_label' => $this->productOwnerLabel(isInhouse: $isInhouse),
                'module' => $this->moduleLabels()[$product->business_module] ?? '—',
                'store' => $storeNames[$isInhouse ? ProductAnalyticsService::ADDED_BY_ADMIN : (string) $product->user_id] ?? '—',
                'category' => $categoryNames[$product->category_id] ?? '—',
                'brand' => $brandNames[$product->brand_id] ?? '—',
                'sales' => $this->compactMoney(usdAmount: $stats['sales'] ?? 0),
                'full_sales' => $this->fullMoney(usdAmount: $stats['sales'] ?? 0),
                'orders' => number_format($stats['orders'] ?? 0),
                'stock' => $product->product_type === ProductAnalyticsService::PRODUCT_TYPE_DIGITAL ? '—' : number_format($product->current_stock),
                'out_of_stock' => $isOutOfStock,
                'wishlist' => number_format($wishlists[$product->id] ?? 0),
                'status' => $this->productStatus(product: $product, isOutOfStock: $isOutOfStock),
            ];
        }, $products);
    }

    private function productUrl(Model $product, bool $isInhouse): ?string
    {
        if ($product->business_module === BusinessModule::WHOLESALE) {
            return Route::has('admin.wholesale.products.view.overview') ? route('admin.wholesale.products.view.overview', ['id' => $product->id]) : null;
        }

        return route('admin.retail.products.view', ['addedBy' => $isInhouse ? 'in-house' : 'vendor', 'id' => $product->id]);
    }

    private function storeUrl(bool $isInhouse, int $sellerId, array $storeNames): ?string
    {
        if ($isInhouse) {
            return isset($storeNames[ProductAnalyticsService::ADDED_BY_ADMIN]) ? route('admin.settings.business-settings.inhouse-shop') : null;
        }

        return isset($storeNames[(string) $sellerId]) ? route('admin.people.vendors.view', ['id' => $sellerId]) : null;
    }

    private function auctionProductRows(array $rows, array $storeNames): array
    {
        $categoryNames = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($rows, 'category_id'))));
        $brandNames = $this->brandAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($rows, 'brand_id'))));
        $customerNames = $this->customerService->getNamesByIds(ids: $this->auctionCustomerOwnerIds(rows: $rows));

        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'url' => Route::has('admin.auction.products.view') ? route('admin.auction.products.view', ['id' => $row['id']]) : null,
            'store_url' => $row['is_customer'] ? $this->customerUrl(customerId: (int) $row['store_key'], customerNames: $customerNames) : $this->storeUrl(isInhouse: $row['is_inhouse'], sellerId: (int) $row['store_key'], storeNames: $storeNames),
            'inhouse' => $row['is_inhouse'],
            'owner_label' => $this->productOwnerLabel(isInhouse: $row['is_inhouse'], isCustomer: $row['is_customer']),
            'module' => $this->moduleLabels()[BusinessModule::AUCTION],
            'store' => $row['is_customer'] ? ($customerNames[$row['store_key']] ?? '—') : ($storeNames[$row['is_inhouse'] ? ProductAnalyticsService::ADDED_BY_ADMIN : $row['store_key']] ?? '—'),
            'category' => $categoryNames[$row['category_id']] ?? '—',
            'brand' => $brandNames[$row['brand_id']] ?? '—',
            'sales' => $this->compactMoney(usdAmount: $row['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $row['sales']),
            'orders' => number_format($row['orders']),
            'stock' => '—',
            'out_of_stock' => false,
            'wishlist' => number_format($row['saved']),
            'status' => $this->auctionStatusBadge(status: $row['status']),
        ], $rows);
    }

    private function auctionCustomerOwnerIds(array $rows): array
    {
        $customerRows = array_filter($rows, fn (array $row): bool => $row['is_customer']);

        return array_values(array_unique(array_map(fn (array $row): int => (int) $row['store_key'], $customerRows)));
    }

    private function customerUrl(int $customerId, array $customerNames): ?string
    {
        return isset($customerNames[(string) $customerId]) ? route('admin.people.customer.view', ['user_id' => $customerId]) : null;
    }

    private function productStatus(Model $product, bool $isOutOfStock): array
    {
        return match (true) {
            (int) $product->request_status === ProductAnalyticsService::REQUEST_STATUS_PENDING => ['key' => 'pending', 'label' => translate('In review')],
            (int) $product->request_status === ProductAnalyticsService::REQUEST_STATUS_DENIED => ['key' => 'cancelled', 'label' => translate('Denied')],
            ! $product->status => ['key' => 'failed', 'label' => translate('Inactive')],
            $isOutOfStock => ['key' => 'pending', 'label' => translate('Out of stock')],
            default => ['key' => 'completed', 'label' => translate('Active')],
        };
    }

    private function productName(array $product, array $catalog): string
    {
        return $this->productDisplayName(catalog: $catalog, productId: $product['product_id'], savedName: $product['name']);
    }

    private function guideBreakdowns(array $period, array $current, float $auctionSales, array $portfolio): array
    {
        $inhouseSales = (float) $current['inhouse_sales'];
        $vendorSales = (float) $current['sales'] - $inhouseSales;
        $customer = (float) ($portfolio['customer'] ?? 0);
        $total = (float) $portfolio['total'];
        $inactive = (float) max($portfolio['total'] - $portfolio['active'] - $portfolio['pending'], 0);

        return [
            $this->guideBreakdown(
                title: translate('How total sales is made up'),
                lines: [
                    $this->guideLine(label: translate('In-house product sales'), value: $inhouseSales, operator: ''),
                    $this->guideLine(label: translate('Vendor product sales'), value: $vendorSales),
                    $this->guideLine(label: translate('Auction sales'), value: $auctionSales, isOptional: true),
                ],
                totalLabel: translate('Total sales'),
                total: (float) $current['sales'] + $auctionSales,
                caption: $period['label'],
            ),
            $this->guideBreakdown(
                title: translate('How the product count is made up'),
                lines: [
                    $this->guideLine(label: translate('Active'), value: (float) $portfolio['active'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Waiting for review'), value: (float) $portfolio['pending'], isMoney: false),
                    $this->guideLine(label: translate('Inactive'), value: $inactive, isMoney: false),
                    $this->guideRemainder(label: translate('Other statuses'), total: $total, sumOfParts: $portfolio['active'] + $portfolio['pending'] + $inactive, isMoney: false),
                ],
                totalLabel: translate('Total products'),
                total: $total,
                isMoney: false,
            ),
            $this->guideBreakdown(
                title: translate('Products by owner'),
                lines: [
                    $this->guideLine(label: translate('In-house'), value: (float) $portfolio['inhouse'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Vendor'), value: (float) $portfolio['vendor'], isMoney: false),
                    $this->guideLine(label: translate('Customer'), value: $customer, isMoney: false, isOptional: true),
                    $this->guideRemainder(label: translate('Other owners'), total: $total, sumOfParts: $portfolio['inhouse'] + $portfolio['vendor'] + $customer, isMoney: false),
                ],
                totalLabel: translate('Total products'),
                total: $total,
                isMoney: false,
            ),
        ];
    }

    private function auctionGuideBreakdowns(array $period, array $current, array $portfolio): array
    {
        $total = (float) $portfolio['total'];
        $inactive = (float) max($portfolio['total'] - $portfolio['active'] - $portfolio['pending'], 0);

        return [
            $this->guideBreakdown(
                title: translate('How total sales is made up'),
                lines: [
                    $this->guideLine(label: translate('In-house auction sales'), value: $current['inhouse_sales'], operator: ''),
                    $this->guideLine(label: translate('Vendor auction sales'), value: $current['vendor_sales']),
                    $this->guideLine(label: translate('Customer auction sales'), value: $current['customer_sales']),
                ],
                totalLabel: translate('Total sales'),
                total: $current['sales'],
                caption: $period['label'],
            ),
            $this->guideBreakdown(
                title: translate('How the product count is made up'),
                lines: [
                    $this->guideLine(label: translate('Active'), value: (float) $portfolio['active'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Waiting for review'), value: (float) $portfolio['pending'], isMoney: false),
                    $this->guideLine(label: translate('Inactive'), value: $inactive, isMoney: false),
                ],
                totalLabel: translate('Total products'),
                total: $total,
                isMoney: false,
            ),
            $this->guideBreakdown(
                title: translate('Products by owner'),
                lines: [
                    $this->guideLine(label: translate('In-house'), value: (float) $portfolio['inhouse'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Vendor'), value: (float) $portfolio['vendor'], isMoney: false),
                    $this->guideLine(label: translate('Customer'), value: (float) $portfolio['customer'], isMoney: false),
                ],
                totalLabel: translate('Total products'),
                total: $total,
                isMoney: false,
            ),
        ];
    }

    private function auctionGuide(array $breakdowns): array
    {
        return $this->guidePanel(rows: [
            $this->guideRow(figure: translate('Total products'), formula: translate('All auctions on the marketplace today, split into in-house, vendor and customer auctions.'), note: translate('The percentage compares auctions added up to the end of your dates with those added up to the end of the previous period.')),
            $this->guideRow(figure: translate('Product pending request'), formula: translate('Vendor auctions waiting for you to approve them.')),
            $this->guideRow(figure: translate('Active'), formula: translate('Approved auctions that are switched on, with their share of all auctions.')),
            $this->guideRow(figure: translate('Inactive'), formula: translate('Auctions that are switched off or were not approved. Example: 100 auctions with 80 active and 5 waiting for review leave 15 inactive.')),
            $this->guideRow(figure: translate('Sold auctions'), formula: translate('Auctions that ended with a winner, with their share of all auctions.')),
            $this->guideRow(figure: translate('Total sales'), formula: translate('The winning bids of auctions sold in your dates. Example: two auctions won at $120 and $80 give $200.')),
            $this->guideRow(figure: translate('Total orders'), formula: translate('The number of auctions sold in your dates. Each sold auction counts as one order.')),
            $this->guideRow(figure: translate('In-house orders'), formula: translate('Sold auctions that belong to your own store.')),
            $this->guideRow(figure: translate('Active vendors'), formula: translate('Vendors with at least one approved auction.')),
            $this->guideRow(figure: translate('Avg. products per vendor'), formula: translate('Vendor auctions divided by active vendors. Example: 30 auctions from 10 vendors give 3.')),
            $this->guideRow(figure: translate('Saved auctions'), formula: translate('How many times customers saved an auction in your dates.'), note: translate('Most saved auctions counts every save ever made, not only those in your dates.')),
        ], breakdowns: $breakdowns);
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(rows: [
            $this->guideRow(figure: translate('Total products'), formula: translate('All products in your catalogue today, from your own store and from vendors.'), note: translate('The percentage compares products added up to the end of your dates with those added up to the end of the previous period.')),
            $this->guideRow(figure: translate('Auctions in All modules'), formula: translate('With All modules, auctions are counted with the products: in the product counts, total sales (winning bids), total orders (each sold auction is one order), the top lists and the product details. Auctions listed by customers show under Customer.'), modules: [BusinessModule::AUCTION]),
            $this->guideRow(figure: translate('Product pending request'), formula: translate('Vendor products waiting for you to approve them.')),
            $this->guideRow(figure: translate('Active'), formula: translate('Approved products that are switched on and can be bought, with their share of all products.')),
            $this->guideRow(figure: translate('Inactive'), formula: translate('Products that are switched off or were not approved. Example: 100 products with 80 active and 5 waiting for review leave 15 inactive.')),
            $this->guideRow(figure: translate('Out of stock'), formula: translate('Active physical products with no stock left, as a share of active products.'), note: translate('Shown only when one module is selected. Digital products never run out.')),
            $this->guideRow(figure: translate('Total sales'), formula: translate('What products earned in your dates: price times quantity, minus any item discount. Tax and shipping are not included. Example: 3 shirts at $20 with a $5 discount give $55.')),
            $this->guideRow(figure: translate('Total orders'), formula: translate('The number of orders in your dates that had at least one product sold. An order with three products counts once.')),
            $this->guideRow(figure: translate('Top products by sales'), formula: translate('Products ranked by what they earned, or by how many orders they appeared in when you switch to Orders.')),
            $this->guideRow(figure: translate('In-house orders'), formula: translate('Orders in your dates that had at least one product from your own store. An order with two of your products counts once.')),
            $this->guideRow(figure: translate('In-house item sales'), formula: translate('What your own products earned: price times quantity, minus any item discount. Tax and shipping are not included, so this is lower than in-house sales on Sales overview, which uses the full order amount.')),
            $this->guideRow(figure: translate('In-house margin'), formula: translate('Item sales of your own products, minus what you paid for them and the order discounts and coupons on those orders. Example: 2 items sold at $30 that cost you $20 each, with a $5 coupon, give a margin of $15.'), note: translate('Products without a purchase price are left out of the margin, so a missing price never makes it look higher.')),
            $this->guideRow(figure: translate('Active vendors'), formula: translate('Vendors with at least one approved product.')),
            $this->guideRow(figure: translate('Avg. products per vendor'), formula: translate('Vendor products divided by active vendors. Example: 30 products from 10 vendors give 3.')),
            $this->guideRow(figure: translate('Top performing vendor products'), formula: translate('Vendor products ranked by what they earned in your dates.')),
            $this->guideRow(figure: translate('Wishlist trend'), formula: translate('How many times customers added a product to their wishlist, month by month.'), note: translate('Most wishlisted products counts every wishlist ever made, not only those in your dates.')),
            $this->guideRow(figure: translate('Product details'), formula: translate('Every product with its sales and orders in your dates. Stock and wishlist counts are as they are today.')),
        ], breakdowns: $breakdowns);
    }
}
