<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Exports\Analytics\StockDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\LowStockConditionResolver;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\ShopAnalyticsService;
use App\Services\New\BusinessSettingService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StockHealthController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'stock-health';

    private const ATTENTION_LIMIT = 9;

    private const RISK_VENDOR_LIMIT = 6;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const WHOLESALE_PRODUCT_ROUTE = 'admin.wholesale.products.view.overview';

    public function __construct(
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly ShopAnalyticsService $shopAnalyticsService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly LowStockConditionResolver $lowStockConditionResolver,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $stockLimit = $this->stockLimit();
        $moduleLowStockConditions = $this->lowStockConditionResolver->getModuleConditions(businessModule: $module);
        $shownStockLimit = $this->shownStockLimit(module: $module);
        $filters = $this->reportFilters(request: $request, period: $period, module: $module);
        unset($filters['modules'][BusinessModule::AUCTION]);
        $filters['has_module_choice'] = count(array_diff($request->permittedModules(), [BusinessModule::AUCTION])) > 1;
        $storeNames = $this->shopAnalyticsService->getShopNamesByOwner();
        $addedBy = $this->scopeProductAddedBy(scope: $request->scope());
        $products = $this->productAnalyticsService->getStockList(businessModule: $module, searchValue: $request->validated('search'), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), addedBy: $addedBy, stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions)->withQueryString();

        return view('admin-views.analytics.stock', [
            ...$this->overview(module: $module, addedBy: $addedBy, stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions, shownStockLimit: $shownStockLimit, storeNames: $storeNames),
            'pageTitle' => translate('Stock health'),
            'pageSubtitle' => translate('Current stock levels of physical products across the marketplace.'),
            'filterUrl' => route('admin.analytics.stock-health'),
            'exportUrl' => route('admin.analytics.stock-health.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.stock-health.overview-export', $request->query()),
            'showPeriodFilter' => false,
            'filters' => $filters,
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => translate('Stock as of :time · low stock limit :limit units', ['time' => Carbon::now()->format('d M Y, H:i'), 'limit' => $shownStockLimit]),
            'products' => $products,
            'productRows' => $this->detailRows(products: $products->items(), storeNames: $storeNames),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $shownStockLimit = $this->shownStockLimit(module: $module);
        $overview = $this->overview(module: $module, addedBy: $this->scopeProductAddedBy(scope: $request->scope()), stockLimit: $this->stockLimit(), moduleLowStockConditions: $this->lowStockConditionResolver->getModuleConditions(businessModule: $module), shownStockLimit: $shownStockLimit, storeNames: $this->shopAnalyticsService->getShopNamesByOwner());
        $summary = $overview['overview'];
        $vendorSummary = $overview['vendorSummary'];
        $overviewSection = translate('Stock health overview');
        $vendorSection = translate('Vendor stock summary');

        return $this->downloadOverviewExport(
            title: translate('Stock health report'),
            filters: [translate('Stock as of') => Carbon::now()->format('d M Y, H:i'), translate('Low stock limit') => number_format($shownStockLimit), translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]],
            rows: [
                $this->overviewRow(section: $overviewSection, metric: translate('Total stock'), current: $summary['units'], change: $summary['products']),
                $this->overviewRow(section: $overviewSection, metric: translate('Healthy'), current: $summary['healthy_products'], change: $summary['healthy_share'].'%'),
                $this->overviewRow(section: $overviewSection, metric: translate('Low stock'), current: $summary['low'], change: $summary['low_share'].'%'),
                $this->overviewRow(section: $overviewSection, metric: translate('Out of stock'), current: $summary['out'], change: $summary['out_share'].'%'),
                $this->overviewRow(section: translate('In-house stock'), metric: translate('In-house products'), current: $summary['in_house_products']),
                $this->overviewRow(section: $vendorSection, metric: translate('Vendors with listed products'), current: $vendorSummary['active']),
                $this->overviewRow(section: $vendorSection, metric: translate('Vendors with low stock'), current: $vendorSummary['with_low'], change: $vendorSummary['with_low_share'].'%'),
                $this->overviewRow(section: $vendorSection, metric: translate('Vendors with out-of-stock products'), current: $vendorSummary['with_out'], change: $vendorSummary['with_out_share'].'%'),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(?string $module, ?string $addedBy, int $stockLimit, array $moduleLowStockConditions, int $shownStockLimit, array $storeNames): array
    {
        $overall = $this->productAnalyticsService->getStockHealthSummary(stockLimit: $stockLimit, businessModule: $module, addedBy: $addedBy, moduleLowStockConditions: $moduleLowStockConditions);
        $isInHouseShown = $this->isOwnerInScope(addedBy: $addedBy, owner: ProductAnalyticsService::ADDED_BY_ADMIN);
        $inHouse = $isInHouseShown
            ? $this->productAnalyticsService->getStockHealthSummary(stockLimit: $stockLimit, businessModule: $module, addedBy: ProductAnalyticsService::ADDED_BY_ADMIN, moduleLowStockConditions: $moduleLowStockConditions)
            : ['products' => 0, 'units' => 0, ProductAnalyticsService::STOCK_BAND_OUT => 0, ProductAnalyticsService::STOCK_BAND_LOW => 0, ProductAnalyticsService::STOCK_BAND_HEALTHY => 0];

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(overall: $overall, inHouse: $inHouse, stockLimit: $shownStockLimit)),
            'overview' => $this->stockSummary(overall: $overall, inHouse: $inHouse),
            'inHouse' => $this->bands(summary: $inHouse),
            'attention' => $isInHouseShown ? $this->attention(stockLimit: $stockLimit, module: $module, moduleLowStockConditions: $moduleLowStockConditions) : [],
            'vendorSummary' => $this->vendorSummary(stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions, module: $module, storeNames: $storeNames, isShown: $this->isOwnerInScope(addedBy: $addedBy, owner: ProductAnalyticsService::ADDED_BY_SELLER)),
        ];
    }

    private function isOwnerInScope(?string $addedBy, string $owner): bool
    {
        return $addedBy === null || $addedBy === $owner;
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_STOCK_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        return min(self::EXPORT_ROW_LIMIT, $this->productAnalyticsService->getStockList(businessModule: $request->businessModule(), searchValue: $request->validated('search'), dataLimit: 1, addedBy: $this->scopeProductAddedBy(scope: $request->scope()))->total());
    }

    public function exportDetails(FilterRequest $request): StockDetailsExport
    {
        $products = $this->productAnalyticsService->getStockList(businessModule: $request->businessModule(), searchValue: $request->validated('search'), dataLimit: self::EXPORT_ROW_LIMIT, addedBy: $this->scopeProductAddedBy(scope: $request->scope()), stockLimit: $this->stockLimit(), moduleLowStockConditions: $this->lowStockConditionResolver->getModuleConditions(businessModule: $request->businessModule()));

        return new StockDetailsExport(rows: $this->detailRows(products: $products->items(), storeNames: $this->shopAnalyticsService->getShopNamesByOwner()), filters: $this->exportFilters(criteria: [translate('Stock as of') => Carbon::now()->format('d M Y, H:i'), translate('Module') => $this->exportModuleLabel(module: $request->businessModule()), translate('Ownership') => $this->scopeLabels()[$request->scope()]], searchValue: $request->validated('search')));
    }

    private function stockLimit(): int
    {
        return $this->businessSettingService->getStockLimit();
    }

    private function shownStockLimit(?string $module): int
    {
        return $module === BusinessModule::WHOLESALE
            ? ($this->lowStockConditionResolver->getModuleStockLimit(businessModule: BusinessModule::WHOLESALE) ?? $this->stockLimit())
            : $this->stockLimit();
    }

    private function bandLabels(): array
    {
        return [
            ProductAnalyticsService::STOCK_BAND_HEALTHY => translate('Healthy'),
            ProductAnalyticsService::STOCK_BAND_LOW => translate('Low stock'),
            ProductAnalyticsService::STOCK_BAND_OUT => translate('Out of stock'),
        ];
    }

    private function stockSummary(array $overall, array $inHouse): array
    {
        return [
            'units' => number_format($overall['units']),
            'products' => (isSingularCount(number_format($overall['products'])) ? translate('Units across :count product', ['count' => number_format($overall['products'])]) : translate('Units across :count products', ['count' => number_format($overall['products'])])),
            'healthy' => (isSingularCount(number_format($overall[ProductAnalyticsService::STOCK_BAND_HEALTHY])) ? translate(':count product with healthy stock', ['count' => number_format($overall[ProductAnalyticsService::STOCK_BAND_HEALTHY])]) : translate(':count products with healthy stock', ['count' => number_format($overall[ProductAnalyticsService::STOCK_BAND_HEALTHY])])),
            'healthy_products' => number_format($overall[ProductAnalyticsService::STOCK_BAND_HEALTHY]),
            'healthy_share' => $this->sharePercent(part: $overall[ProductAnalyticsService::STOCK_BAND_HEALTHY], total: $overall['products']),
            'low' => number_format($overall[ProductAnalyticsService::STOCK_BAND_LOW]),
            'low_share' => $this->sharePercent(part: $overall[ProductAnalyticsService::STOCK_BAND_LOW], total: $overall['products']),
            'out' => number_format($overall[ProductAnalyticsService::STOCK_BAND_OUT]),
            'out_share' => $this->sharePercent(part: $overall[ProductAnalyticsService::STOCK_BAND_OUT], total: $overall['products']),
            'in_house_products' => number_format($inHouse['products']),
        ];
    }

    private function bands(array $summary): array
    {
        return array_map(fn (string $band, string $label): array => [
            'key' => $band,
            'label' => $label,
            'products' => number_format($summary[$band]),
            'count' => (isSingularCount(number_format($summary[$band])) ? translate(':count product', ['count' => number_format($summary[$band])]) : translate(':count products', ['count' => number_format($summary[$band])])),
            'share' => $this->sharePercent(part: $summary[$band], total: $summary['products']),
        ], array_keys($this->bandLabels()), $this->bandLabels());
    }

    private function attention(int $stockLimit, ?string $module, array $moduleLowStockConditions): array
    {
        return $this->productAnalyticsService->getStockAttentionProducts(stockLimit: $stockLimit, limit: self::ATTENTION_LIMIT, businessModule: $module, moduleLowStockConditions: $moduleLowStockConditions)
            ->map(fn (Model $product): array => [
                'name' => $product->name,
                'category' => $product->category?->name ?? '—',
                'units' => number_format((int) $product->current_stock),
                'band' => $this->productAnalyticsService->stockBand(product: $product),
            ])
            ->all();
    }

    private function vendorSummary(int $stockLimit, array $moduleLowStockConditions, ?string $module, array $storeNames, bool $isShown): array
    {
        $vendors = $isShown ? $this->productAnalyticsService->getStockRiskByVendor(stockLimit: $stockLimit, businessModule: $module, moduleLowStockConditions: $moduleLowStockConditions) : [];
        $withLow = count(array_filter($vendors, fn (array $vendor): bool => $vendor[ProductAnalyticsService::STOCK_BAND_LOW] > 0));
        $withOut = count(array_filter($vendors, fn (array $vendor): bool => $vendor[ProductAnalyticsService::STOCK_BAND_OUT] > 0));
        $atRisk = array_filter($vendors, fn (array $vendor): bool => $vendor[ProductAnalyticsService::STOCK_BAND_LOW] + $vendor[ProductAnalyticsService::STOCK_BAND_OUT] > 0);
        uasort($atRisk, fn (array $first, array $second): int => [$second[ProductAnalyticsService::STOCK_BAND_OUT], $second[ProductAnalyticsService::STOCK_BAND_LOW]] <=> [$first[ProductAnalyticsService::STOCK_BAND_OUT], $first[ProductAnalyticsService::STOCK_BAND_LOW]]);
        $atRisk = array_slice($atRisk, 0, self::RISK_VENDOR_LIMIT, true);
        $maxCount = max(array_merge([1], array_column($atRisk, ProductAnalyticsService::STOCK_BAND_LOW), array_column($atRisk, ProductAnalyticsService::STOCK_BAND_OUT)));
        $rows = [];

        foreach ($atRisk as $sellerId => $vendor) {
            $rows[] = [
                'rank' => count($rows) + 1,
                'name' => $storeNames[$sellerId] ?? translate('Unknown store'),
                'listed' => (isSingularCount(number_format($vendor['listed'])) ? translate(':count product listed', ['count' => number_format($vendor['listed'])]) : translate(':count products listed', ['count' => number_format($vendor['listed'])])),
                'low' => translate(':count low stock', ['count' => number_format($vendor[ProductAnalyticsService::STOCK_BAND_LOW])]),
                'low_bar' => $this->sharePercent(part: $vendor[ProductAnalyticsService::STOCK_BAND_LOW], total: $maxCount),
                'out' => translate(':count out of stock', ['count' => number_format($vendor[ProductAnalyticsService::STOCK_BAND_OUT])]),
                'out_bar' => $this->sharePercent(part: $vendor[ProductAnalyticsService::STOCK_BAND_OUT], total: $maxCount),
            ];
        }

        return [
            'active' => number_format(count($vendors)),
            'with_low' => number_format($withLow),
            'with_low_share' => $this->sharePercent(part: $withLow, total: count($vendors)),
            'with_out' => number_format($withOut),
            'with_out_share' => $this->sharePercent(part: $withOut, total: count($vendors)),
            'rows' => $rows,
        ];
    }

    private function detailRows(array $products, array $storeNames): array
    {
        $labels = $this->bandLabels();

        return array_map(function (Model $product) use ($labels, $storeNames): array {
            $isInHouse = $product->added_by === ProductAnalyticsService::ADDED_BY_ADMIN;
            $band = $this->productAnalyticsService->stockBand(product: $product);

            return [
                'name' => $product->name,
                'url' => $this->productUrl(product: $product, isInHouse: $isInHouse),
                'is_in_house' => $isInHouse,
                'ownership' => $isInHouse ? translate('In-house') : translate('Vendor'),
                'vendor' => $storeNames[$isInHouse ? ProductAnalyticsService::ADDED_BY_ADMIN : (string) $product->user_id] ?? '—',
                'category' => $product->category?->name ?? '—',
                'units' => number_format((int) $product->current_stock),
                'band' => $band,
                'band_label' => $labels[$band],
            ];
        }, $products);
    }

    private function productUrl(Model $product, bool $isInHouse): ?string
    {
        if ($product->business_module !== BusinessModule::WHOLESALE) {
            return route('admin.retail.products.view', ['addedBy' => $isInHouse ? 'in-house' : 'vendor', 'id' => $product->id]);
        }

        return Route::has(self::WHOLESALE_PRODUCT_ROUTE) ? route(self::WHOLESALE_PRODUCT_ROUTE, ['id' => $product->id]) : null;
    }

    private function guideBreakdowns(array $overall, array $inHouse, int|float $stockLimit): array
    {
        $caption = translate('Stock as of :time · low stock limit :limit units', ['time' => Carbon::now()->format('d M Y, H:i'), 'limit' => $stockLimit]);

        return [
            $this->guideBreakdown(
                title: translate('How the product count is made up'),
                lines: [
                    $this->guideLine(label: translate('Healthy stock'), value: (float) $overall['healthy'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Low stock'), value: (float) $overall['low'], isMoney: false),
                    $this->guideLine(label: translate('Out of stock'), value: (float) $overall['out'], isMoney: false),
                ],
                totalLabel: translate('Physical products'),
                total: (float) $overall['products'],
                isMoney: false,
                caption: $caption,
            ),
            $this->guideBreakdown(
                title: translate('How units in stock are made up'),
                lines: [
                    $this->guideLine(label: translate('In-house units'), value: (float) $inHouse['units'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Vendor units'), value: (float) $overall['units'] - (float) $inHouse['units'], isMoney: false),
                ],
                totalLabel: translate('Units in stock'),
                total: (float) $overall['units'],
                isMoney: false,
                caption: $caption,
            ),
            $this->guideBreakdown(
                title: translate('Products by owner'),
                lines: [
                    $this->guideLine(label: translate('In-house'), value: (float) $inHouse['products'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Vendor'), value: (float) $overall['products'] - (float) $inHouse['products'], isMoney: false),
                ],
                totalLabel: translate('Physical products'),
                total: (float) $overall['products'],
                isMoney: false,
                caption: $caption,
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(rows: [
            $this->guideRow(figure: translate('Total stock'), formula: translate('All units you have in stock right now, added up across every physical product. Example: 3 products with 10, 5 and 0 units give 15 units.'), note: translate('Stock is always shown as it is now, so the dates you pick do not change this page. Digital products have no stock and are left out.')),
            $this->guideRow(figure: translate('Low stock'), formula: translate('Products that still have stock but are at or under the low stock limit. Example: with a limit of 5, a product with 3 units is low stock.'), note: translate('A product with variations is also low stock when any one variation is at or under the limit. Vendor products use the vendor\'s own limit when they have set one, otherwise your low stock limit. Wholesale products use their re-order level first, then the vendor\'s wholesale re-order level, then the wholesale stock limit.')),
            $this->guideRow(figure: translate('Out of stock'), formula: translate('Products with no units left, so customers cannot buy them until you restock.')),
            $this->guideRow(figure: translate('Healthy'), formula: translate('Products with more units than the low stock limit. Example: with a limit of 5, a product with 6 units is healthy.')),
            $this->guideRow(figure: translate('In-house stock'), formula: translate('The same healthy, low and out of stock split, for your own store\'s products only.')),
            $this->guideRow(figure: translate('In-house products requiring attention'), formula: translate('Your own products that are low or out of stock, with the fewest units first.')),
            $this->guideRow(figure: translate('Vendors with listed products'), formula: translate('Vendors who have at least one physical product in the catalogue.')),
            $this->guideRow(figure: translate('Vendors with low stock'), formula: translate('Vendors with at least one product that is low on stock, as a share of vendors with listed products.')),
            $this->guideRow(figure: translate('Vendors with out-of-stock products'), formula: translate('Vendors with at least one product that has run out, as a share of vendors with listed products.')),
            $this->guideRow(figure: translate('Vendors with inventory risk'), formula: translate('The vendors with the most out of stock products, then the most low stock products.')),
            $this->guideRow(figure: translate('Stock details'), formula: translate('Every physical product with its units in stock and whether it is healthy, low or out of stock.')),
        ], breakdowns: $breakdowns);
    }
}
