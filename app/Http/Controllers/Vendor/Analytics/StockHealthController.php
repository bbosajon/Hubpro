<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\BusinessModule;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Exports\Analytics\VendorStockDetailsExport;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\RestockProductAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorStockHealthBuilder;
use App\Traits\OverviewExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StockHealthController extends AnalyticsBaseController
{
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'vendor-stock-health';

    private const ATTENTION_LIMIT = 9;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const WHOLESALE_PRODUCT_ROUTE = 'vendor.wholesale.products.view.overview';

    public function __construct(
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
        private readonly RestockProductAnalyticsService $restockProductAnalyticsService,
        private readonly VendorStockHealthBuilder $stockHealthBuilder,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $overview = $this->overview(request: $request, module: $module, stockLimit: $this->stockLimit(module: $module));
        $products = $this->stockHealthBuilder->getStockList(sellerId: $this->sellerId(), module: $module, searchValue: $request->validated('search'), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'))->withQueryString();

        return view('vendor-views.analytics.stock-health', [
            ...array_diff_key($overview, ['restockRequests' => true]),
            'pageTitle' => translate('Stock health'),
            'pageSubtitle' => translate('Current stock levels of your physical products.'),
            'filterUrl' => route('vendor.analytics.stock-health'),
            'exportUrl' => route('vendor.analytics.stock-health.export', $request->except(['page'])),
            'overviewExportUrl' => route('vendor.analytics.stock-health.overview-export', $request->except(['page'])),
            'showPeriodFilter' => false,
            'products' => $products,
            'productRows' => $this->detailRows(products: $products->items(), restockRequests: $overview['restockRequests']),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $overview = $this->overview(request: $request, module: $module, stockLimit: $this->stockLimit(module: $module));
        $snapshot = $overview['snapshot'];
        $snapshotSection = translate('Stock snapshot');
        $shareOfPhysical = fn (float $share): string => translate(':percent% of physical products', ['percent' => $share]);

        return $this->downloadOverviewExport(
            title: translate('Stock health report'),
            filters: [translate('Stock as of') => Carbon::now()->format('d M Y, H:i'), translate('Module') => $this->exportModuleLabel(module: $module)],
            rows: [
                $this->overviewRow(section: $snapshotSection, metric: translate('Stock units'), current: $snapshot['units'], change: $snapshot['products']),
                $this->overviewRow(section: $snapshotSection, metric: translate('Low stock'), current: $snapshot['low'], change: $shareOfPhysical($snapshot['low_share'])),
                $this->overviewRow(section: $snapshotSection, metric: translate('Out of stock'), current: $snapshot['out'], change: $shareOfPhysical($snapshot['out_share'])),
                ...($overview['hasRestockRequests'] ? [$this->overviewRow(section: $snapshotSection, metric: translate('Waiting for restock'), current: $snapshot['restock_requests'], change: $snapshot['restock_products'])] : []),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(FilterRequest $request, ?string $module, int $stockLimit): array
    {
        $sellerId = $this->sellerId();
        $period = $this->reportPeriod(request: $request);
        $filters = $this->reportFilters(request: $request, period: $period, module: $module);
        unset($filters['modules'][BusinessModule::AUCTION]);
        $filters['has_module_choice'] = count(array_diff($request->permittedModules(), [BusinessModule::AUCTION])) > 1;
        $summary = $this->stockHealthBuilder->stockHealthSummary(sellerId: $sellerId, module: $module);
        $restockRequests = $this->restockProductAnalyticsService->getRequestCountsByProduct(productSellerId: $sellerId, productBusinessModule: $module);
        $periodLabel = translate('Stock as of :time · low stock limit :limit units', ['time' => Carbon::now()->format('d M Y, H:i'), 'limit' => $stockLimit]);

        return [
            'guide' => $this->guide(breakdowns: [$this->bandBreakdown(summary: $summary, caption: $periodLabel)]),
            'filters' => $filters,
            'periodLabel' => $periodLabel,
            'snapshot' => $this->snapshot(summary: $summary, stockLimit: $stockLimit, restockRequests: $restockRequests),
            'bands' => $this->bands(summary: $summary),
            'attention' => $this->attention(module: $module),
            'restockRequests' => $restockRequests,
            'hasRestockRequests' => $module === BusinessModule::RETAIL,
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $sellerId = $this->sellerId();
        $products = $this->stockHealthBuilder->getStockList(sellerId: $sellerId, module: $module, searchValue: $request->validated('search'), dataLimit: self::EXPORT_ROW_LIMIT);
        $restockRequests = $this->restockProductAnalyticsService->getRequestCountsByProduct(productIds: array_map(fn (Model $product): int => $product->id, $products->items()));

        return Excel::download(new VendorStockDetailsExport(rows: $this->detailRows(products: $products->items(), restockRequests: $restockRequests), filters: $this->exportFilters(criteria: [translate('Stock as of') => Carbon::now()->format('d M Y, H:i'), translate('Module') => $this->exportModuleLabel(module: $module)], searchValue: $request->validated('search'))), Analytics::VENDOR_STOCK_DETAILS);
    }

    private function stockLimit(?string $module): int
    {
        return $this->stockHealthBuilder->stockLimit(sellerId: $this->sellerId(), module: $module);
    }

    private function bandLabels(): array
    {
        return $this->stockHealthBuilder->bandLabels();
    }

    private function snapshot(array $summary, int $stockLimit, array $restockRequests): array
    {
        return [
            'units' => number_format($summary['units']),
            'products' => (isSingularCount(number_format($summary['products'])) ? translate('Total units across :count physical product', ['count' => number_format($summary['products'])]) : translate('Total units across :count physical products', ['count' => number_format($summary['products'])])),
            'healthy' => (isSingularCount(number_format($summary[ProductAnalyticsService::STOCK_BAND_HEALTHY])) ? translate(':count product in healthy stock', ['count' => number_format($summary[ProductAnalyticsService::STOCK_BAND_HEALTHY])]) : translate(':count products in healthy stock', ['count' => number_format($summary[ProductAnalyticsService::STOCK_BAND_HEALTHY])])),
            'low' => number_format($summary[ProductAnalyticsService::STOCK_BAND_LOW]),
            'low_note' => $this->stockHealthBuilder->lowStockNote(stockLimit: $stockLimit),
            'low_share' => $this->sharePercent(part: $summary[ProductAnalyticsService::STOCK_BAND_LOW], total: $summary['products']),
            'out' => number_format($summary[ProductAnalyticsService::STOCK_BAND_OUT]),
            'out_share' => $this->sharePercent(part: $summary[ProductAnalyticsService::STOCK_BAND_OUT], total: $summary['products']),
            'restock_requests' => number_format(array_sum($restockRequests)),
            'restock_products' => (isSingularCount(number_format(count($restockRequests))) ? translate('On :count product', ['count' => number_format(count($restockRequests))]) : translate('On :count products', ['count' => number_format(count($restockRequests))])),
            'total_products' => number_format($summary['products']),
        ];
    }

    private function bands(array $summary): array
    {
        return array_map(fn (string $band, string $label): array => [
            'key' => $band,
            'label' => $label,
            'count' => (isSingularCount(number_format($summary[$band])) ? translate(':count product', ['count' => number_format($summary[$band])]) : translate(':count products', ['count' => number_format($summary[$band])])),
            'share' => $this->sharePercent(part: $summary[$band], total: $summary['products']),
        ], array_keys($this->bandLabels()), $this->bandLabels());
    }

    private function attention(?string $module): array
    {
        return $this->stockHealthBuilder->attentionProducts(sellerId: $this->sellerId(), module: $module, limit: self::ATTENTION_LIMIT)
            ->map(fn (Model $product): array => [
                'name' => $product->name,
                'category' => $product->category?->name ?? '—',
                'units' => number_format((int) $product->current_stock),
                'band' => $this->stockHealthBuilder->stockBand(product: $product),
            ])
            ->all();
    }

    private function detailRows(array $products, array $restockRequests): array
    {
        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'url' => $this->productUrl(productId: $row['id'], businessModule: $row['business_module']),
            'category' => $row['category'] ?? '—',
            'variants_out' => $row['variants_out'] ?? '—',
            'units' => number_format($row['units']),
            'restock_requests' => number_format($row['restock_requests']),
            'band' => $row['band'],
            'band_label' => $row['band_label'],
        ], $this->stockHealthBuilder->productFigures(products: $products, restockRequests: $restockRequests));
    }

    private function productUrl(int $productId, ?string $businessModule): ?string
    {
        if ($businessModule !== BusinessModule::WHOLESALE) {
            return route('vendor.retail.products.view', ['id' => $productId]);
        }

        return Route::has(self::WHOLESALE_PRODUCT_ROUTE) ? route(self::WHOLESALE_PRODUCT_ROUTE, ['id' => $productId]) : null;
    }

    private function bandBreakdown(array $summary, string $caption): array
    {
        $lines = [];

        foreach ($this->bandLabels() as $band => $label) {
            $lines[] = $this->guideLine(label: $label, value: (float) $summary[$band], operator: $lines === [] ? '' : self::GUIDE_PLUS, isMoney: false);
        }

        $lines[] = $this->guideRemainder(label: translate('Other products'), total: (float) $summary['products'], sumOfParts: (float) array_sum(array_map(fn (string $band): int => (int) $summary[$band], array_keys($this->bandLabels()))), isMoney: false);

        return $this->guideBreakdown(
            title: translate('How your products are split by stock'),
            caption: $caption,
            isMoney: false,
            lines: $lines,
            totalLabel: translate('Physical products'),
            total: (float) $summary['products'],
        );
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Stock condition'), formula: translate('Each physical product is placed in one group. Out of stock means no units are left in total. Low stock means the units left, or the units of any one variation, are at or under the product\'s low stock limit: a wholesale product\'s re-order level first, then your own limit, then the system limit. Every other product is healthy. Example: with a limit of 5, a product with 3 units is low stock.'), note: translate('Stock figures show your stock right now and do not follow the selected dates. Digital products are not counted.')),
            $this->guideRow(figure: translate('Stock units'), formula: translate('All units you have in stock, added up across your physical products. Example: 10 shirts and 5 caps make 15 units.')),
            $this->guideRow(figure: translate('Waiting for restock'), formula: translate('How many times customers asked to be told when one of your products is back in stock, and on how many products.')),
            $this->guideRow(figure: translate('Products requiring attention'), formula: translate('Your products that are low or out of stock, with the fewest units first.')),
        ]);
    }
}
