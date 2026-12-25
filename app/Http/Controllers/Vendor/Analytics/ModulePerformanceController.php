<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\BusinessModule;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\OrderService;
use App\Traits\OverviewExportTrait;
use Illuminate\Contracts\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ModulePerformanceController extends AnalyticsBaseController
{
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'store-module-performance';

    private const MODULE_COLORS = [BusinessModule::RETAIL => '#1d9bf0', BusinessModule::WHOLESALE => '#8b5cf6', BusinessModule::AUCTION => '#f59e0b'];

    private const ORDER_MODULES = [BusinessModule::RETAIL, BusinessModule::WHOLESALE];

    private const TREND_TABS = ['sales', 'orders', 'earnings'];

    private const SHARE_PRECISION = 1;

    public function __construct(
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $report = $this->buildReport(request: $request);
        $guideFigures = $report['guideFigures'];
        unset($report['guideFigures']);

        return view('vendor-views.analytics.modules', $report + [
            'guide' => $this->guide(breakdowns: [
                $this->moduleSumBreakdown(title: translate('How sales add up across modules'), figures: $guideFigures['modules'], metric: 'sales', totalLabel: translate('Sales'), caption: $guideFigures['caption']),
                $this->moduleSumBreakdown(title: translate('How earnings add up across modules'), figures: $guideFigures['modules'], metric: 'earnings', totalLabel: translate('Earnings across modules'), caption: $guideFigures['caption']),
            ]),
            'pageTitle' => translate('Module performance'),
            'pageSubtitle' => translate('Your business modules side by side: what each one sells, earns and returns.'),
            'filterUrl' => route('vendor.analytics.module-performance'),
            'exportUrl' => route('vendor.analytics.module-performance.export', $request->except(['page'])),
        ]);
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $report = $this->buildReport(request: $request);
        $total = $report['comparison']['total'];
        $section = translate('All modules');

        return $this->downloadOverviewExport(
            title: translate('Module performance report'),
            filters: [translate('Date range') => $report['periodLabel'], translate('Modules') => $report['moduleNames']],
            rows: [
                $this->overviewRow(section: $section, metric: translate('Orders / sold'), current: $total['orders']),
                $this->overviewRow(section: $section, metric: translate('Sales'), current: $total['sales'], change: $this->overviewChange(growth: $total['growth'])),
                $this->overviewRow(section: $section, metric: translate('Commission paid'), current: $total['commission']),
                $this->overviewRow(section: $section, metric: translate('My earnings'), current: $total['earnings']),
                $this->overviewRow(section: $section, metric: translate('Average order'), current: $total['average']),
                $this->overviewRow(section: $section, metric: translate('Returned orders'), current: $total['returned']),
                $this->overviewRow(section: $section, metric: translate('Return rate'), current: $total['return_rate']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function buildReport(FilterRequest $request): array
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $filters = $this->reportFilters(request: $request, period: $period, module: $module);
        $modules = array_values(array_intersect(array_keys($this->moduleLabels()), array_keys($filters['modules']), $module === null ? array_keys($this->moduleLabels()) : [$module]));
        $figures = $this->moduleFigureRows(period: $period, modules: $modules);

        return [
            'filters' => $filters,
            'periodLabel' => $period['label'],
            'moduleNames' => implode(', ', array_map(fn (string $module): string => $this->moduleLabels()[$module], $modules)),
            'source' => $this->earningSource(figures: $figures),
            'cards' => $this->cards(figures: $figures),
            'cardColumns' => intdiv(12, max(count($figures), 1)),
            'trend' => $this->trend(period: $period, modules: $modules),
            'returnRates' => $this->returnRates(figures: $figures),
            'shares' => count($figures) > 1 ? [
                $this->shareCard(title: translate('Share of sales'), figures: $figures, metric: 'sales', negativeNote: translate('Modules with negative sales show — and are left out of the shares')),
                $this->shareCard(title: translate('Share of earnings'), figures: $figures, metric: 'earnings', negativeNote: translate('Modules with negative earnings show — and are left out of the shares')),
            ] : [],
            'comparison' => $this->comparison(figures: $figures),
            'hasAuction' => in_array(BusinessModule::AUCTION, $modules, true),
            'guideFigures' => ['caption' => $period['label'], 'modules' => $figures],
        ];
    }

    private function moduleFigureRows(array $period, array $modules): array
    {
        $sellerId = $this->sellerId();
        $current = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['start'], to: $period['end'], sellerId: $sellerId);
        $previous = $this->orderDailySummaryAnalyticsService->getSalesByModule(from: $period['previous_start'], to: $period['previous_end'], sellerId: $sellerId);
        $hasAuction = in_array(BusinessModule::AUCTION, $modules, true);
        $auction = $hasAuction ? $this->auctionFigures(event: $this->moduleFigures(period: $period, module: BusinessModule::AUCTION)) : null;
        $figures = [];

        foreach ($modules as $module) {
            $figures[$module] = $module === BusinessModule::AUCTION
                ? $this->auctionRow(auction: $auction, topLot: $this->topLotName(period: $period))
                : $this->orderModuleRow(period: $period, module: $module, current: $current[$module] ?? ['sales' => 0.0, 'orders' => 0], previous: $previous[$module] ?? ['sales' => 0.0, 'orders' => 0]);
        }

        return $figures;
    }

    private function orderModuleRow(array $period, string $module, array $current, array $previous): array
    {
        $sellerId = $this->sellerId();
        $earnings = $this->earningFigures(from: $period['start'], to: $period['end'], module: $module);
        $previousEarnings = $this->earningFigures(from: $period['previous_start'], to: $period['previous_end'], module: $module);
        $statusCounts = $this->orderDailySummaryAnalyticsService->getStatusCountsBetween(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);

        return [
            'is_auction' => false,
            'sales' => (float) $current['sales'],
            'previous_sales' => (float) $previous['sales'],
            'orders' => array_sum($statusCounts),
            'paid_orders' => (int) $current['orders'],
            'earnings' => (float) $earnings['earnings'],
            'previous_earnings' => (float) $previousEarnings['earnings'],
            'commission' => (float) $earnings['components']['commission'],
            'source' => $earnings['source'],
            'top_product' => $this->topProductName(period: $period, module: $module),
            'delivered' => (int) ($statusCounts[OrderService::STATUS_DELIVERED] ?? 0),
            'returned' => (int) ($statusCounts[OrderService::STATUS_RETURNED] ?? 0),
            'ended' => null,
        ];
    }

    private function auctionRow(?array $auction, ?string $topLot): array
    {
        $sold = (int) ($auction['current']['orders'] ?? 0);
        $unsold = (int) ($auction['outcomes']['unsold'] ?? 0);

        return [
            'is_auction' => true,
            'sales' => (float) ($auction['current']['sales'] ?? 0),
            'previous_sales' => (float) ($auction['previous']['sales'] ?? 0),
            'orders' => $sold,
            'paid_orders' => $sold,
            'earnings' => (float) ($auction['current']['earnings'] ?? 0),
            'previous_earnings' => (float) ($auction['previous']['earnings'] ?? 0),
            'commission' => (float) ($auction['current']['commission'] ?? 0),
            'source' => null,
            'top_product' => $topLot,
            'delivered' => null,
            'returned' => null,
            'ended' => $sold + $unsold,
            'unsold' => $unsold,
        ];
    }

    private function topLotName(array $period): ?string
    {
        $topLots = $this->figureBuilder()->topProductsWithSoldAuctions(products: [], period: $period, sellerId: $this->sellerId(), sortKey: 'sales', limit: 1);

        return $topLots[0]['name'] ?? null;
    }

    private function topProductName(array $period, string $module): ?string
    {
        $totals = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $this->sellerId());

        if ($totals === []) {
            return null;
        }

        uasort($totals, fn (array $first, array $second): int => $second['sales'] <=> $first['sales']);
        $top = reset($totals);

        return $this->productDisplayName(catalog: $this->productAnalyticsService->getCatalogAttributes(productIds: [$top['product_id']]), productId: $top['product_id'], savedName: $top['name']);
    }

    private function earningSource(array $figures): ?string
    {
        $earning = array_filter($figures, fn (array $figure): bool => $figure['source'] !== null && $figure['earnings'] != 0);
        $sources = array_column($earning === [] ? array_filter($figures, fn (array $figure): bool => $figure['source'] !== null) : $earning, 'source');

        if ($sources === []) {
            return null;
        }

        return in_array(self::SOURCE_LEGACY, $sources, true) ? self::SOURCE_LEGACY : self::SOURCE_LEDGER;
    }

    private function cards(array $figures): array
    {
        $cards = [];

        foreach ($figures as $module => $figure) {
            $average = $figure['paid_orders'] > 0 ? $figure['sales'] / $figure['paid_orders'] : 0.0;
            $earningsLine = [translate('My earnings'), $this->kpiMoney(usdAmount: $figure['earnings']), $this->fullMoney(usdAmount: $figure['earnings'])];
            $cards[] = [
                'key' => $module,
                'label' => $this->moduleLabels()[$module],
                'sales' => $this->kpiMoney(usdAmount: $figure['sales']),
                'full_sales' => $this->fullMoney(usdAmount: $figure['sales']),
                'growth' => $this->growthBadge(current: $figure['sales'], previous: $figure['previous_sales']),
                'growth_note' => $figure['is_auction'] ? translate('Paid winning bids against the previous period') : translate('Sales against the previous period'),
                'lines' => $figure['is_auction']
                    ? [
                        [translate('Auctions sold'), translate('Sold :sold of :ended ended', ['sold' => number_format($figure['orders']), 'ended' => number_format($figure['ended'])]), translate('Ended auctions are the sold and unsold auctions of the period')],
                        [translate('Unsold auctions'), number_format($figure['unsold']), null],
                        [$earningsLine[0], $earningsLine[1], translate('After commission: :amount', ['amount' => $earningsLine[2]])],
                        [translate('Average winning bid'), $this->kpiMoney(usdAmount: $average), $this->fullMoney(usdAmount: $average)],
                        [translate('Top lot'), $figure['top_product'] ?? '—', null],
                    ]
                    : [
                        [translate('Orders'), number_format($figure['orders']), null],
                        $earningsLine,
                        [translate('Average order value'), $this->kpiMoney(usdAmount: $average), $this->fullMoney(usdAmount: $average)],
                        [translate('Top product'), $figure['top_product'] ?? '—', null],
                    ],
            ];
        }

        return $cards;
    }

    private function trend(array $period, array $modules): array
    {
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $charts = array_fill_keys(self::TREND_TABS, ['lines' => [], 'colors' => []]);

        foreach (array_intersect($modules, self::ORDER_MODULES) as $module) {
            $sales = $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerId: $this->sellerId());
            $earnings = $this->earningTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], module: $module);
            $series = [
                'sales' => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $sales[$bucket]['sales'] ?? 0), array_keys($buckets)),
                'orders' => array_map(fn (string $bucket): int => $sales[$bucket]['orders'] ?? 0, array_keys($buckets)),
                'earnings' => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $earnings[$bucket] ?? 0), array_keys($buckets)),
            ];

            foreach (self::TREND_TABS as $tab) {
                $charts[$tab]['lines'][] = ['name' => $this->moduleLabels()[$module], 'data' => $series[$tab]];
                $charts[$tab]['colors'][] = self::MODULE_COLORS[$module];
            }
        }

        $tabs = ['sales' => translate('Sales'), 'orders' => translate('Orders'), 'earnings' => translate('Earnings')];

        return [
            'tabs' => $tabs,
            'charts' => array_map(fn (string $tab): array => [
                'type' => 'bar-lines',
                'labels' => array_values($buckets),
                'lines' => $charts[$tab]['lines'],
                'colors' => $charts[$tab]['colors'],
                'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
                'isMoney' => $tab !== 'orders',
            ], array_combine(self::TREND_TABS, self::TREND_TABS)),
        ];
    }

    private function returnRates(array $figures): array
    {
        $rates = [];

        foreach ($figures as $module => $figure) {
            if (! $figure['is_auction']) {
                $rates[] = ['module' => $this->moduleLabels()[$module], 'label' => translate('Return rate in :module', ['module' => $this->moduleLabels()[$module]]), 'value' => $this->returnRate(figure: $figure), 'note' => translate('Returned :returned of :delivered delivered orders', ['returned' => number_format($figure['returned']), 'delivered' => number_format($figure['delivered'] + $figure['returned'])])];
            }
        }

        return $rates;
    }

    private function returnRate(array $figure): string
    {
        if ($figure['is_auction']) {
            return '0%';
        }

        return $this->sharePercent(part: $figure['returned'], total: $figure['delivered'] + $figure['returned']).'%';
    }

    private function sharesOfTotal(array $values): array
    {
        $total = array_sum($values);

        if ($total <= 0) {
            return array_map(fn (): float => 0.0, $values);
        }

        $scale = 10 ** self::SHARE_PRECISION;
        $units = array_map(fn (float $value): float => $value / $total * 100 * $scale, $values);
        $shares = array_map(fn (float $unit): int => (int) floor($unit), $units);
        $remainders = array_map(fn (float $unit, int $share): float => $unit - $share, $units, $shares);
        $remainders = array_combine(array_keys($units), $remainders);
        arsort($remainders);

        foreach (array_slice(array_keys($remainders), 0, (int) (100 * $scale - array_sum($shares))) as $key) {
            $shares[$key]++;
        }

        return array_map(fn (int $share): float => $share / $scale, $shares);
    }

    private function shareCard(string $title, array $figures, string $metric, string $negativeNote): array
    {
        $shares = $this->sharesOfTotal(values: array_map(fn (array $figure): float => max($figure[$metric], 0.0), $figures));
        $hasNegative = array_filter($figures, fn (array $figure): bool => $figure[$metric] < 0) !== [];
        $rows = [];

        foreach ($figures as $module => $figure) {
            $isNegative = $figure[$metric] < 0;
            $rows[] = [
                'key' => $module,
                'label' => $this->moduleLabels()[$module],
                'share' => $isNegative ? null : $shares[$module],
                'share_label' => $isNegative ? '—' : $shares[$module].'%',
                'slice_title' => $this->moduleLabels()[$module].' · '.$shares[$module].'%',
                'amount' => $this->cardMoney(usdAmount: $figure[$metric]),
                'full_amount' => $this->fullMoney(usdAmount: $figure[$metric]),
                'growth' => $this->growthBadge(current: $figure[$metric], previous: $figure['previous_'.$metric]),
            ];
        }

        usort($rows, fn (array $first, array $second): int => ($second['share'] ?? -1) <=> ($first['share'] ?? -1));

        return ['title' => $title, 'rows' => $rows, 'note' => $hasNegative ? $negativeNote : null];
    }

    private function comparison(array $figures): array
    {
        $rows = [];

        foreach ($figures as $module => $figure) {
            $rows[] = [
                'key' => $module,
                'label' => $this->moduleLabels()[$module],
                'orders' => number_format($figure['orders']),
                'sales' => $this->fullMoney(usdAmount: $figure['sales']),
                'commission' => $this->fullMoney(usdAmount: $figure['commission']),
                'earnings' => $this->fullMoney(usdAmount: $figure['earnings']),
                'average' => $this->fullMoney(usdAmount: $figure['paid_orders'] > 0 ? $figure['sales'] / $figure['paid_orders'] : 0.0),
                'returned' => $figure['is_auction'] ? '0' : number_format($figure['returned']),
                'return_rate' => $this->returnRate(figure: $figure),
                'growth' => $this->growthBadge(current: $figure['sales'], previous: $figure['previous_sales']),
                'top_product' => $figure['top_product'] ?? '—',
                'top_product_label' => $figure['is_auction'] ? translate('Top lot') : translate('Top product'),
                'unsold' => isset($figure['unsold']) ? number_format($figure['unsold']) : null,
            ];
        }

        $orderModules = array_filter($figures, fn (array $figure): bool => ! $figure['is_auction']);
        $hasAuction = count($orderModules) < count($figures);
        $sales = array_sum(array_column($figures, 'sales'));
        $orders = array_sum(array_column($figures, 'orders'));
        $paidOrders = array_sum(array_column($figures, 'paid_orders'));
        $deliveredAndReturned = array_sum(array_column($orderModules, 'delivered')) + array_sum(array_column($orderModules, 'returned'));

        return [
            'rows' => $rows,
            'total' => [
                'orders' => number_format($orders),
                'sales' => $this->fullMoney(usdAmount: $sales),
                'commission' => $this->fullMoney(usdAmount: array_sum(array_column($figures, 'commission'))),
                'earnings' => $this->fullMoney(usdAmount: array_sum(array_column($figures, 'earnings'))),
                'average' => $this->fullMoney(usdAmount: $paidOrders > 0 ? $sales / $paidOrders : 0.0),
                'returned' => $orderModules === [] ? '0' : number_format(array_sum(array_column($orderModules, 'returned'))),
                'return_rate' => $orderModules === [] ? '0%' : $this->sharePercent(part: array_sum(array_column($orderModules, 'returned')), total: $deliveredAndReturned).'%',
                'growth' => $this->growthBadge(current: $sales, previous: array_sum(array_column($figures, 'previous_sales'))),
            ],
            'count' => count($figures),
        ];
    }

    private function moduleSumBreakdown(string $title, array $figures, string $metric, string $totalLabel, string $caption): array
    {
        $lines = [];

        foreach ($figures as $module => $figure) {
            $lines[] = $this->guideLine(label: $this->moduleLabels()[$module], value: (float) $figure[$metric], operator: $lines === [] ? '' : self::GUIDE_PLUS);
        }

        return $this->guideBreakdown(
            title: $title,
            caption: $caption,
            lines: $lines,
            totalLabel: $totalLabel,
            total: (float) array_sum(array_column($figures, $metric)),
        );
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Sales'), formula: translate('The money from your orders in each module: product prices, tax and delivery charges after discounts, minus approved refunds. Canceled, failed and returned orders are not counted. Auction sales are the winning bids that have been paid.'), note: translate('Only your store\'s orders are counted.')),
            $this->guideRow(figure: translate('My earnings'), formula: translate('The money you keep in each module after the commission the platform takes. Auction earnings are the winning bids minus commission. Example: an auction won and paid at $100 with $10 commission earns you $90.'), note: translate('For dates before the accounting records started, the amount settled for your orders is used instead.')),
            $this->guideRow(figure: translate('Commission paid'), formula: translate('The commission the platform kept from your orders in each module.')),
            $this->guideRow(figure: translate('Average order value'), formula: translate('Sales divided by the paid orders in the module, leaving out canceled, failed and returned orders. For auctions, it is the average winning bid. In the total row, all sales are divided by all paid orders and sold lots. Example: $300 of sales from 6 orders gives $50.')),
            $this->guideRow(figure: translate('Return rate'), formula: translate('Returned orders out of delivered and returned orders in the module. Example: 2 returned and 38 delivered orders give a return rate of 5%.')),
            $this->guideRow(figure: translate('Returned orders'), formula: translate('Orders in the module that were returned in your dates.'), note: translate('Auctions show 0, as a sold auction cannot be returned.')),
            $this->guideRow(figure: translate('Auctions sold'), formula: translate('Sold auctions are counted on the day they sold, and unsold auctions on the day they ended. Ended auctions are the two together. Example: 8 sold and 2 unsold make 10 ended.')),
            $this->guideRow(figure: translate('Share of sales and earnings'), formula: translate('Each module as a share of your combined total, so the shares add up to 100%. A module with a negative amount is left out of the shares.')),
        ]);
    }
}
