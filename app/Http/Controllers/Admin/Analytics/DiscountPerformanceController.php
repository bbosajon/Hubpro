<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Exports\Analytics\DiscountDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DiscountPerformanceController extends PromotionBaseController
{
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'discount-performance';

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    public function index(MarketingFilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $products = $this->orderDetailAnalyticsService->getDiscountedProductList(from: $period['start'], to: $period['end'], businessModule: $module, searchValue: $request->validated('search'), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), sellerIs: $this->scopeSellerIs(scope: $request->scope()))->withQueryString();

        return view('admin-views.analytics.discounts', [
            ...$this->overview(request: $request, period: $period),
            'pageTitle' => translate('Discount performance'),
            'pageSubtitle' => translate('Product discounts and order discounts, what they cost and the sales they carried.'),
            'filterUrl' => route('admin.analytics.discount-performance'),
            'exportUrl' => route('admin.analytics.discount-performance.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.discount-performance.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'products' => $products,
            'productRows' => $this->productRows(products: $products->items()),
        ]);
    }

    public function exportOverview(MarketingFilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(request: $request, period: $period);
        $trend = $overview['trend'];

        return $this->downloadOverviewExport(
            title: translate('Discount performance report'),
            filters: $this->overviewExportFilters(request: $request, period: $period),
            rows: [
                ...$this->overviewKpiRows(section: translate('Discount KPIs'), cards: $overview['kpis']),
                $this->overviewRow(section: translate('Discount shift'), metric: translate('Discount value'), current: $trend['full_current'], previous: $trend['full_previous'], change: $this->overviewChange(growth: $trend['value_growth'])),
                $this->overviewRow(section: translate('Discount shift'), metric: translate('Orders generated'), current: $trend['current']['orders'], previous: $trend['previous']['orders'], change: $this->overviewChange(growth: $trend['order_growth'])),
                $this->overviewRow(section: translate('Discount shift'), metric: translate('Value shift'), current: $trend['full_value_shift']),
                $this->overviewRow(section: translate('Discount shift'), metric: translate('Order shift'), current: $trend['order_shift']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(MarketingFilterRequest $request, array $period): array
    {
        $module = $request->businessModule();
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());
        $current = $this->discountFigures(from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs);
        $previous = $this->discountFigures(from: $period['previous_start'], to: $period['previous_end'], module: $module, sellerIs: $sellerIs);

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, current: $current)),
            'kpis' => $this->kpis(current: $current, previous: $previous),
            'types' => $this->typeRows(current: $current),
            'promotionRows' => $this->promotionTypeRows(from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs),
            'trend' => $this->trend(period: $period, module: $module, current: $current, previous: $previous, sellerIs: $sellerIs),
        ];
    }

    public function exportList(MarketingFilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_DISCOUNT_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(MarketingFilterRequest $request): int
    {
        $period = $this->reportPeriod(request: $request);

        return min(self::EXPORT_ROW_LIMIT, $this->orderDetailAnalyticsService->getDiscountedProductList(from: $period['start'], to: $period['end'], businessModule: $request->businessModule(), searchValue: $request->validated('search'), dataLimit: 1, sellerIs: $this->scopeSellerIs(scope: $request->scope()))->total());
    }

    public function exportDetails(MarketingFilterRequest $request): DiscountDetailsExport
    {
        $period = $this->reportPeriod(request: $request);
        $products = $this->orderDetailAnalyticsService->getDiscountedProductList(from: $period['start'], to: $period['end'], businessModule: $request->businessModule(), searchValue: $request->validated('search'), dataLimit: self::EXPORT_ROW_LIMIT, sellerIs: $this->scopeSellerIs(scope: $request->scope()));

        return new DiscountDetailsExport(rows: $this->productRows(products: $products->items()), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule()), translate('Ownership') => $this->scopeLabels()[$request->scope()]], searchValue: $request->validated('search')));
    }

    private function kpis(array $current, array $previous): array
    {
        $average = $current['orders'] > 0 ? $current['discount'] / $current['orders'] : 0.0;
        $previousAverage = $previous['orders'] > 0 ? $previous['discount'] / $previous['orders'] : 0.0;

        return [
            ['label' => translate('Total discount value'), 'icon' => 'fi-rr-percentage', 'value' => $this->kpiMoney(usdAmount: $current['discount']), 'full_value' => $this->fullMoney(usdAmount: $current['discount']), 'full_previous' => $this->fullMoney(usdAmount: $previous['discount']), 'growth' => $this->growthBadge(current: $current['discount'], previous: $previous['discount'], higherIsBetter: false), 'previous' => $this->kpiMoney(usdAmount: $previous['discount'])],
            ['label' => translate('Discounted orders'), 'icon' => 'fi-rr-shopping-cart', 'value' => number_format($current['orders']), 'full_previous' => number_format($previous['orders']), 'growth' => $this->growthBadge(current: $current['orders'], previous: $previous['orders']), 'previous' => number_format($previous['orders'])],
            ['label' => translate('Discounted sales'), 'icon' => 'fi-rr-chart-line-up', 'value' => $this->kpiMoney(usdAmount: $current['sales']), 'full_value' => $this->fullMoney(usdAmount: $current['sales']), 'full_previous' => $this->fullMoney(usdAmount: $previous['sales']), 'growth' => $this->growthBadge(current: $current['sales'], previous: $previous['sales']), 'previous' => $this->kpiMoney(usdAmount: $previous['sales'])],
            ['label' => translate('Average discount'), 'icon' => 'fi-rr-dollar', 'value' => $this->kpiMoney(usdAmount: $average), 'full_value' => $this->fullMoney(usdAmount: $average), 'full_previous' => $this->fullMoney(usdAmount: $previousAverage), 'growth' => $this->growthBadge(current: $average, previous: $previousAverage, higherIsBetter: false), 'previous' => $this->fullMoney(usdAmount: $previousAverage)],
        ];
    }

    private function typeRows(array $current): array
    {
        $labels = $this->discountTypeLabels();
        $maxOrders = max(array_column($current['types'], 'orders') ?: [1]) ?: 1;
        $maxDiscount = max(array_column($current['types'], 'discount') ?: [1]) ?: 1;
        $maxSales = max(array_column($current['types'], 'sales') ?: [1]) ?: 1;

        return array_map(fn (string $type, array $figures): array => [
            'key' => $type,
            'tone' => self::DISCOUNT_TONES[$type],
            'label' => $labels[$type],
            'share' => $this->sharePercent(part: $figures['discount'], total: $current['discount']),
            'orders' => (isSingularCount(number_format($figures['orders'])) ? translate(':count order', ['count' => number_format($figures['orders'])]) : translate(':count orders', ['count' => number_format($figures['orders'])])),
            'full_orders' => number_format($figures['orders']),
            'orders_bar' => $this->sharePercent(part: $figures['orders'], total: $maxOrders),
            'discount' => $this->compactMoney(usdAmount: $figures['discount']),
            'full_discount' => $this->fullMoney(usdAmount: $figures['discount']),
            'discount_bar' => $this->sharePercent(part: $figures['discount'], total: $maxDiscount),
            'sales' => $this->compactMoney(usdAmount: $figures['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $figures['sales']),
            'sales_bar' => $this->sharePercent(part: $figures['sales'], total: $maxSales),
        ], array_keys($current['types']), $current['types']);
    }

    private function trend(array $period, ?string $module, ?string $sellerIs, array $current, array $previous): array
    {
        $freeDeliveryCodes = $this->freeDeliveryCouponCodes(module: $module);
        $merge = function (array ...$sources): array {
            $lines = [];

            foreach ($sources as $source) {
                foreach ($source as $bucket => $figures) {
                    $lines[$bucket] = ['discount' => ($lines[$bucket]['discount'] ?? 0) + $figures['discount']];
                }
            }

            return $lines;
        };
        $discountTrend = fn (CarbonInterface $from, CarbonInterface $to): array => $merge(
            $this->orderDiscountDailySummaryAnalyticsService->getProductDiscountTrend(from: $from, to: $to, interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs),
            $this->orderAnalyticsService->getExtraDiscountTrend(from: $from, to: $to, interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs),
            $this->orderAnalyticsService->getCouponDiscountTrend(from: $from, to: $to, interval: $period['interval'], couponCodes: $freeDeliveryCodes, businessModule: $module, sellerIs: $sellerIs),
        );
        $currentTrend = $discountTrend($period['start'], $period['end']);
        $previousTrend = $discountTrend($period['previous_start'], $period['previous_end']);
        $series = $this->compareSeries(period: $period, current: $currentTrend, previous: $previousTrend, value: fn (?array $bucket): float => $this->chartMoney(usdAmount: $bucket['discount'] ?? 0));
        $valueShift = $current['discount'] - $previous['discount'];
        $orderShift = $current['orders'] - $previous['orders'];

        return [
            'chart' => [
                'type' => 'bar',
                'labels' => $series['labels'],
                'bars' => [
                    ['name' => translate('Current period'), 'data' => $series['current']],
                ],
                'colors' => ['#0ea5e9'],
                'legend' => true,
                'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
                'isMoney' => true,
            ],
            'current' => ['value' => $this->compactMoney(usdAmount: $current['discount']), 'orders' => number_format($current['orders'])],
            'previous' => ['value' => $this->compactMoney(usdAmount: $previous['discount']), 'orders' => number_format($previous['orders'])],
            'full_current' => $this->fullMoney(usdAmount: $current['discount']),
            'full_previous' => $this->fullMoney(usdAmount: $previous['discount']),
            'value_shift' => ($valueShift >= 0 ? '+' : '-').$this->compactMoney(usdAmount: abs($valueShift)),
            'full_value_shift' => ($valueShift >= 0 ? '+' : '-').$this->fullMoney(usdAmount: abs($valueShift)),
            'value_growth' => $this->growthBadge(current: $current['discount'], previous: $previous['discount'], higherIsBetter: false),
            'order_shift' => ($orderShift >= 0 ? '+' : '').number_format($orderShift),
            'order_growth' => $this->growthBadge(current: $current['orders'], previous: $previous['orders']),
        ];
    }

    private function productRows(array $products): array
    {
        $labels = $this->discountTypeLabels();
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_values(array_filter(array_map(fn (object $product): ?int => $product->product_id === null ? null : (int) $product->product_id, $products))));

        return array_map(fn (object $product): array => [
            'name' => $this->productDisplayName(catalog: $catalog, productId: $product->product_id, savedName: $product->product_name),
            'type' => $this->lineDiscountType(kind: $product->discount_kind),
            'type_label' => $labels[$this->lineDiscountType(kind: $product->discount_kind)],
            'discount' => $this->fullMoney(usdAmount: (float) $product->discount),
            'per_unit_discount' => $this->fullMoney(usdAmount: (int) $product->units > 0 ? (float) $product->discount / (int) $product->units : 0.0),
            'orders' => number_format((int) $product->orders),
            'sales' => $this->fullMoney(usdAmount: (float) $product->sales),
        ], $products);
    }

    private function guideBreakdowns(array $period, array $current): array
    {
        $lines = [];

        foreach ($this->discountTypeLabels() as $type => $label) {
            $lines[] = $this->guideLine(label: $label, value: (float) ($current['types'][$type]['discount'] ?? 0), operator: $lines === [] ? '' : self::GUIDE_PLUS);
        }

        $average = $current['orders'] > 0 ? $current['discount'] / $current['orders'] : 0.0;

        return [
            $this->guideBreakdown(title: translate('How the total discount is made up'), lines: $lines, totalLabel: translate('Total discount value'), total: (float) $current['discount'], caption: $period['label']),
            $this->guideBreakdown(
                title: translate('How the average discount is worked out'),
                lines: [
                    $this->guideLine(label: translate('Total discount value'), value: (float) $current['discount'], operator: ''),
                    $this->guideLine(label: translate('Discounted orders'), value: (float) $current['orders'], operator: self::GUIDE_DIVIDE, isMoney: false),
                ],
                totalLabel: translate('Average discount'),
                total: (float) $average,
                caption: $period['label'],
                isFormula: true,
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(rows: [
            $this->guideRow(figure: translate('Total discount value'), formula: translate('Everything taken off prices in the selected dates: discounts set on products, extra discounts given on a whole order, and delivery fees waived by free delivery, from a free delivery coupon or for reaching the free delivery amount. Example: $30 off products plus $20 off orders gives $50.'), note: translate('Other coupon discounts are shown on the Coupon performance page. A rise shows in red because discounts cost you money.')),
            $this->guideRow(figure: translate('Discounted orders'), formula: translate('Orders placed in the selected dates that got at least one of those discounts. Cancelled, failed and returned orders are left out.')),
            $this->guideRow(figure: translate('Discounted sales'), formula: translate('The amount customers paid for those discounted orders, minus any approved refunds.')),
            $this->guideRow(figure: translate('Average discount'), formula: translate('Total discount value divided by discounted orders. Example: $100 of discounts across 20 orders gives $5 per order.')),
            $this->guideRow(figure: translate('Discount type'), formula: translate('Percentage takes a percent off the price, fixed amount takes off a set amount, and free shipping is the delivery fee waived by a free delivery coupon or for reaching the free delivery amount.'), note: translate('An order with more than one kind of discount appears under each kind, so the types can add up to more than the total.')),
            $this->guideRow(figure: translate('Attributed sales'), formula: translate('For product discounts, the value of the discounted items after the discount. For order discounts and free shipping, the amount paid for the order minus approved refunds.')),
            $this->guideRow(figure: translate('Value shift'), formula: translate('The change from the previous period. Example: $300 of discounts now against $250 before gives +$50. Order shift works the same way for orders.')),
            $this->guideRow(figure: translate('Discount details'), formula: translate('Each discounted product sold in the selected dates, with its total discount, the discount per unit sold, its orders and its sales after the discount. Refunded items are left out.')),
        ], breakdowns: $breakdowns);
    }
}
