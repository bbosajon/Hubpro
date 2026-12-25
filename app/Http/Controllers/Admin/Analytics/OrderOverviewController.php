<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Events\AnalyticsAuctionOrderFiguresRequestedEvent;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Exports\Analytics\OrderDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\ShopAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OrderOverviewController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'order-overview';

    private const TOP_STORE_LIMIT = 3;

    private const DETAIL_PAGE_SIZE = 10;

    private const ORDER_DETAIL_ROUTES = [
        BusinessModule::RETAIL => 'admin.retail.orders.details',
        BusinessModule::WHOLESALE => 'admin.wholesale.orders.details',
    ];

    private const EXPORT_ROW_LIMIT = 100000;

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly ShopAnalyticsService $shopAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $storeNames = $this->orderStoreNames();
        $auctionOrders = $this->isAuctionReport(module: $module) ? $this->auctionOrderList(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page')) : null;
        $orders = ($auctionOrders?->soldList ?? $this->periodOrderList(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page')))->withQueryString();

        return view('admin-views.analytics.orders', [
            ...$this->overview(period: $period, module: $module, sellerIs: $this->scopeSellerIs(scope: $request->scope()), storeNames: $storeNames, auctionOrders: $auctionOrders),
            'pageTitle' => translate('Order overview'),
            'pageSubtitle' => translate('Track order volume, fulfilment and where orders come from.'),
            'filterUrl' => route('admin.analytics.order-overview'),
            'exportUrl' => route('admin.analytics.order-overview.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.order-overview.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'orders' => $orders,
            'orderRows' => $this->detailRows(items: $orders->items(), storeNames: $storeNames, isAuction: $auctionOrders !== null),
            'sortLinks' => $this->sortLinks(request: $request),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(period: $period, module: $module, sellerIs: $this->scopeSellerIs(scope: $request->scope()), storeNames: $this->shopAnalyticsService->getShopNamesByOwner(), isWithPreviousFigures: true);
        $kpis = $overview['kpis'];
        $previous = $overview['previousFigures'];
        $summary = translate('Order KPIs');

        return $this->downloadOverviewExport(
            title: translate('Order overview report'),
            filters: $this->exportCriteria(request: $request, period: $period, module: $module),
            rows: [
                $this->overviewRow(section: $summary, metric: translate('Total orders'), current: $kpis['total']['value'], previous: $kpis['total']['full_previous'], change: $this->overviewChange(growth: $kpis['total']['growth'])),
                $this->overviewRow(section: $summary, metric: translate('Order growth'), current: $kpis['growth']['value'], change: $kpis['growth']['note']),
                $this->overviewRow(section: $summary, metric: translate('Avg. order value'), current: $kpis['average']['title'], previous: $kpis['average']['full_previous'], change: $this->overviewChange(growth: $kpis['average']['growth'])),
                $this->overviewRow(section: $summary, metric: translate('Completed orders'), current: number_format($kpis['completed']['count']), previous: number_format($previous['completed']), change: $kpis['completed']['share'].'%'),
                ...($kpis['cancelled'] === null ? [] : [$this->overviewRow(section: $summary, metric: translate('Cancelled orders'), current: number_format($kpis['cancelled']['count']), previous: number_format($previous['cancelled']), change: $kpis['cancelled']['share'].'%')]),
                ...($overview['auctionRates'] === null
                    ? [$this->overviewRow(section: translate('Rates'), metric: translate('Order pending'), current: number_format($overview['pendingOrders']))]
                    : array_map(fn (array $rate, ?array $previousRate): array => $this->overviewRow(section: translate('Rates'), metric: $rate['label'], current: $rate['value'], previous: $previousRate['value'] ?? '', change: $rate['title'] ?? ''), $overview['auctionRates'], $previous['auctionRates'])),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(array $period, ?string $module, ?string $sellerIs, array $storeNames, bool $isWithPreviousFigures = false, ?AnalyticsAuctionOrderFiguresRequestedEvent $auctionOrders = null): array
    {
        $auction = $this->auctionFigures(period: $period, module: $module, sellerIs: $sellerIs);
        $isAuctionReport = $this->isAuctionReport(module: $module);
        $auctionOrders ??= $this->coversAuctionOrders(module: $module) ? $this->requestAuctionOrderFigures(period: $period, sellerId: null, sellerIs: $sellerIs, needsStoreSales: true) : null;
        $currentStatuses = $this->orderDailySummaryAnalyticsService->getStatusCountsBetween(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $previousStatuses = $this->orderDailySummaryAnalyticsService->getStatusCountsBetween(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs);
        $currentTotal = array_sum($currentStatuses) + ($auction['current']['orders'] ?? 0);
        $previousTotal = array_sum($previousStatuses) + ($auction['previous']['orders'] ?? 0);
        $sales = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $previousSales = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs);
        $buckets = $this->statusBuckets(statusCounts: $currentStatuses, soldAuctions: (int) ($auction['current']['orders'] ?? 0));
        $auctionStatus = $isAuctionReport ? $this->auctionStatusBuckets(statusCounts: $auctionOrders->statusCounts['current']) : null;
        $averageSales = $this->salesWithAuctions(sales: $sales, auction: $auction['current'] ?? null);
        $previousFigures = $isWithPreviousFigures ? ['previousFigures' => $this->previousExportFigures(previousStatuses: $previousStatuses, previousTotal: $previousTotal, previousSoldAuctions: (int) ($auction['previous']['orders'] ?? 0), auctionOrders: $isAuctionReport ? $auctionOrders : null)] : [];

        return [
            ...$previousFigures,
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, statusCounts: $currentStatuses, buckets: $isAuctionReport ? [] : $buckets, auction: $auction, total: (float) $currentTotal, sales: $sales, averageSales: $averageSales, isAuctionReport: $isAuctionReport)),
            'kpis' => $this->kpiCards(currentTotal: $currentTotal, previousTotal: $previousTotal, sales: $averageSales, previousSales: $this->salesWithAuctions(sales: $previousSales, auction: $auction['previous'] ?? null), buckets: $auctionStatus === null ? $buckets : $this->auctionKpiBuckets(auctionStatus: $auctionStatus, soldAuctions: $currentTotal)),
            'pendingOrders' => $this->orderAnalyticsService->countPendingOrders(businessModule: $module, sellerIs: $sellerIs),
            'pendingOrdersUrl' => $this->pendingOrdersUrl(module: $module),
            'auctionRates' => $isAuctionReport ? $this->auctionRateTiles(statusCounts: $auctionOrders->statusCounts['current']) : null,
            'trend' => $this->trend(period: $period, module: $module, sellerIs: $sellerIs, soldTrend: $auctionOrders?->soldTrend),
            'moduleOrders' => $this->moduleOrders(period: $period, module: $module, sellerIs: $sellerIs, auction: $auction),
            'topStores' => $this->topStores(period: $period, module: $module, sellerIs: $sellerIs, storeNames: $storeNames, auctionStoreSales: $auctionOrders?->storeSales['current'] ?? []),
            'statusBuckets' => $this->withFullCounts(buckets: $auctionStatus['buckets'] ?? $buckets),
            'statusTotal' => $auctionStatus === null
                ? ['label' => translate('Total orders'), 'count' => $currentTotal, 'value' => $this->compactNumber(value: $currentTotal), 'full_value' => number_format($currentTotal), 'share' => $this->sharePercent(part: $currentTotal, total: $currentTotal)]
                : ['label' => translate('Total auctions'), 'count' => $auctionStatus['total'], 'value' => $this->compactNumber(value: $auctionStatus['total']), 'full_value' => number_format($auctionStatus['total']), 'share' => $this->sharePercent(part: $auctionStatus['total'], total: $auctionStatus['total'])],
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_ORDER_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        $period = $this->reportPeriod(request: $request);
        $list = $this->isAuctionReport(module: $request->businessModule())
            ? $this->auctionOrderList(request: $request, period: $period, dataLimit: 1, page: null)->soldList
            : $this->periodOrderList(request: $request, period: $period, dataLimit: 1, page: null);

        return min(self::EXPORT_ROW_LIMIT, $list->total());
    }

    public function exportDetails(FilterRequest $request): OrderDetailsExport
    {
        $period = $this->reportPeriod(request: $request);
        $isAuction = $this->isAuctionReport(module: $request->businessModule());
        $orders = $isAuction
            ? $this->auctionOrderList(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT, page: null)->soldList
            : $this->periodOrderList(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT, page: null);

        return new OrderDetailsExport(rows: $this->detailRows(items: $orders->items(), storeNames: $this->orderStoreNames(), isAuction: $isAuction), filters: $this->exportFilters(criteria: $this->exportCriteria(request: $request, period: $period, module: $request->businessModule()), searchValue: $request->validated('search')));
    }

    private function periodOrderList(FilterRequest $request, array $period, int $dataLimit, ?int $page): LengthAwarePaginator
    {
        return $this->orderAnalyticsService->getPeriodOrderList(
            from: $period['start'],
            to: $period['end'],
            businessModule: $request->businessModule(),
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: $dataLimit,
            page: $page,
            sellerIs: $this->scopeSellerIs(scope: $request->scope()),
        );
    }

    private function auctionOrderList(FilterRequest $request, array $period, int $dataLimit, ?int $page): AnalyticsAuctionOrderFiguresRequestedEvent
    {
        return $this->requestAuctionOrderFigures(
            period: $period,
            sellerId: null,
            needsSoldList: true,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: $dataLimit,
            page: $page,
            sellerIs: $this->scopeSellerIs(scope: $request->scope()),
        );
    }

    private function orderStoreNames(): array
    {
        return $this->shopAnalyticsService->getShopNamesByOwner() + [AnalyticsAuctionOrderFiguresRequestedEvent::STORE_KEY_CUSTOMER => translate('Customer')];
    }

    private function detailRows(array $items, array $storeNames, bool $isAuction): array
    {
        return $isAuction ? $this->auctionOrderRows(auctions: $items, storeNames: $storeNames) : $this->orderRows(orders: $items, storeNames: $storeNames);
    }

    private function auctionOrderRows(array $auctions, array $storeNames): array
    {
        return array_map(function (array $auction) use ($storeNames): array {
            $status = $this->auctionOrderStatus(status: $auction['status']);

            return [
                'id' => $auction['id'],
                'url' => Route::has('admin.auction.products.view') ? route('admin.auction.products.view', ['id' => $auction['id']]) : null,
                'date' => date('d M Y', strtotime($auction['sold_at'])),
                'customer' => $auction['customer'] !== '' ? $auction['customer'] : translate('Customer'),
                'customer_url' => null,
                'store' => $storeNames[$this->auctionStoreKey(auction: $auction)] ?? '—',
                'store_url' => null,
                'module' => BusinessModule::AUCTION,
                'module_label' => $this->moduleLabels()[BusinessModule::AUCTION] ?? BusinessModule::AUCTION,
                'status' => $status['key'],
                'status_label' => $status['label'],
                'amount' => $this->fullMoney(usdAmount: $auction['amount']),
            ];
        }, $auctions);
    }

    private function exportCriteria(FilterRequest $request, array $period, ?string $module): array
    {
        return [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]];
    }

    private function auctionFigures(array $period, ?string $module, ?string $sellerIs): ?array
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

        return $event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION] ?? null;
    }

    private function kpiCards(int $currentTotal, int $previousTotal, array $sales, array $previousSales, array $buckets): array
    {
        $difference = $currentTotal - $previousTotal;
        $growth = $this->growthPercent(current: $currentTotal, previous: $previousTotal);
        $average = $sales['total_orders'] > 0 ? $sales['total_sales'] / $sales['total_orders'] : 0;
        $previousAverage = $previousSales['total_orders'] > 0 ? $previousSales['total_sales'] / $previousSales['total_orders'] : 0;

        return [
            'total' => [
                'value' => number_format($currentTotal),
                'full_previous' => number_format($previousTotal),
                'growth' => $this->growthBadge(current: $currentTotal, previous: $previousTotal),
                'note' => (isSingularCount(($difference >= 0 ? '+' : '').number_format($difference)) ? translate(':count order against the previous period', ['count' => ($difference >= 0 ? '+' : '').number_format($difference)]) : translate(':count orders against the previous period', ['count' => ($difference >= 0 ? '+' : '').number_format($difference)])),
            ],
            'growth' => [
                'value' => $this->growthPercentText(percent: $growth),
                'positive' => $difference >= 0,
                'note' => number_format($previousTotal).' → '.number_format($currentTotal),
            ],
            'average' => [
                'value' => $this->kpiMoney(usdAmount: $average),
                'title' => $this->fullMoney(usdAmount: $average),
                'full_previous' => $this->fullMoney(usdAmount: $previousAverage),
                'growth' => $this->growthBadge(current: $average, previous: $previousAverage),
            ],
            'completed' => $buckets['completed'],
            'cancelled' => $buckets['cancelled'],
        ];
    }

    private function previousExportFigures(array $previousStatuses, int $previousTotal, int $previousSoldAuctions, ?AnalyticsAuctionOrderFiguresRequestedEvent $auctionOrders): array
    {
        $buckets = $auctionOrders === null
            ? $this->statusBuckets(statusCounts: $previousStatuses, soldAuctions: $previousSoldAuctions)
            : $this->auctionKpiBuckets(auctionStatus: $this->auctionStatusBuckets(statusCounts: $auctionOrders->statusCounts['previous']), soldAuctions: $previousTotal);

        return [
            'completed' => $buckets['completed']['count'],
            'cancelled' => $buckets['cancelled']['count'] ?? null,
            'auctionRates' => $auctionOrders === null ? [] : $this->auctionRateTiles(statusCounts: $auctionOrders->statusCounts['previous']),
        ];
    }

    private function salesWithAuctions(array $sales, ?array $auction): array
    {
        return $auction === null ? $sales : ['total_sales' => $sales['total_sales'] + $auction['sales'], 'total_orders' => $sales['total_orders'] + $auction['orders']];
    }

    private function auctionKpiBuckets(array $auctionStatus, int $soldAuctions): array
    {
        $share = $this->sharePercent(part: $soldAuctions, total: $auctionStatus['total']);

        return [
            'completed' => [
                'key' => 'completed',
                'label' => translate('Completed'),
                'count' => $soldAuctions,
                'value' => $this->compactNumber(value: $soldAuctions),
                'share' => $share,
                'of_total' => translate(':percent% of :total', ['percent' => $share, 'total' => $this->compactNumber(value: $auctionStatus['total'])]),
            ],
            'cancelled' => null,
        ];
    }

    private function statusBuckets(array $statusCounts, int $soldAuctions = 0): array
    {
        $statusCounts[OrderAnalyticsService::STATUS_DELIVERED] = ($statusCounts[OrderAnalyticsService::STATUS_DELIVERED] ?? 0) + $soldAuctions;
        $total = array_sum($statusCounts);
        $labels = [
            OrderAnalyticsService::STATUS_BUCKET_COMPLETED => translate('Completed'),
            OrderAnalyticsService::STATUS_BUCKET_IN_PROGRESS => translate('In Progress'),
            OrderAnalyticsService::STATUS_BUCKET_PENDING => translate('Pending'),
            OrderAnalyticsService::STATUS_BUCKET_CANCELED => translate('Cancelled'),
            OrderAnalyticsService::STATUS_BUCKET_RETURNED => translate('Returned'),
            OrderAnalyticsService::STATUS_BUCKET_FAILED => translate('Failed to deliver'),
        ];
        $buckets = [];

        foreach (OrderAnalyticsService::STATUS_BUCKETS as $key => $statuses) {
            $count = array_sum(array_intersect_key($statusCounts, array_flip($statuses)));
            $buckets[$key] = [
                'key' => $key,
                'label' => $labels[$key],
                'count' => $count,
                'value' => $this->compactNumber(value: $count),
                'share' => $this->sharePercent(part: $count, total: $total),
                'of_total' => translate(':percent% of :total', ['percent' => $this->sharePercent(part: $count, total: $total), 'total' => $this->compactNumber(value: $total)]),
            ];
        }

        return $buckets;
    }

    private function withFullCounts(array $buckets): array
    {
        $total = array_sum(array_column($buckets, 'count'));

        return array_map(fn (array $bucket): array => [
            ...$bucket,
            'full_value' => number_format($bucket['count']),
            'full_of_total' => translate(':percent% of :total', ['percent' => $bucket['share'], 'total' => number_format($total)]),
        ], $buckets);
    }

    private function orderCountLabel(string $count): string
    {
        return isSingularCount($count) ? translate(':count order', ['count' => $count]) : translate(':count orders', ['count' => $count]);
    }

    private function trend(array $period, ?string $module, ?string $sellerIs, ?array $soldTrend): array
    {
        $series = $this->compareSeries(
            period: $period,
            current: $this->orderTrendWithAuctions(orderTrend: $this->orderDailySummaryAnalyticsService->getOrderCountTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs), soldTrend: $soldTrend['current'] ?? []),
            previous: $this->orderTrendWithAuctions(orderTrend: $this->orderDailySummaryAnalyticsService->getOrderCountTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs), soldTrend: $soldTrend['previous'] ?? []),
            value: fn (?int $count): int => (int) $count,
        );

        return [
            'type' => 'area',
            'tab' => 'orders',
            'color' => '#6366f1',
            'labels' => $series['labels'],
            'series' => ['orders' => ['current' => $series['current'], 'previous' => $series['previous']]],
            'money' => ['orders' => false],
            'currency' => '',
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function moduleOrders(array $period, ?string $module, ?string $sellerIs, ?array $auction): array
    {
        $counts = $this->orderDailySummaryAnalyticsService->getOrderCountsByModule(from: $period['start'], to: $period['end'], sellerIs: $sellerIs);

        if ($auction !== null) {
            $counts[BusinessModule::AUCTION] = $auction['current']['orders'];
        }

        $modules = $module === null ? array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules())) : [$module];
        $total = array_sum(array_map(fn (string $key): int => $counts[$key] ?? 0, $modules));

        return array_map(fn (string $key): array => [
            'label' => $this->moduleLabels()[$key] ?? $key,
            'count' => (int) ($counts[$key] ?? 0),
            'value' => (isSingularCount($this->compactNumber(value: $counts[$key] ?? 0)) ? translate(':count order', ['count' => $this->compactNumber(value: $counts[$key] ?? 0)]) : translate(':count orders', ['count' => $this->compactNumber(value: $counts[$key] ?? 0)])),
            'full_value' => $this->orderCountLabel(count: number_format($counts[$key] ?? 0)),
            'share' => $this->sharePercent(part: $counts[$key] ?? 0, total: $total),
        ], $modules);
    }

    private function topStores(array $period, ?string $module, ?string $sellerIs, array $storeNames, array $auctionStoreSales): array
    {
        $counts = $this->orderDailySummaryAnalyticsService->getOrderCountsByStore(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);

        foreach ($auctionStoreSales as $storeKey => $figures) {
            $counts[$storeKey] = ($counts[$storeKey] ?? 0) + $figures['orders'];
        }

        arsort($counts);
        $total = array_sum($counts);

        return array_map(fn (string $storeKey): array => [
            'label' => $storeNames[$storeKey] ?? translate('Unknown store'),
            'count' => (int) $counts[$storeKey],
            'value' => (isSingularCount($this->compactNumber(value: $counts[$storeKey])) ? translate(':count order', ['count' => $this->compactNumber(value: $counts[$storeKey])]) : translate(':count orders', ['count' => $this->compactNumber(value: $counts[$storeKey])])),
            'full_value' => $this->orderCountLabel(count: number_format($counts[$storeKey])),
            'share' => $this->sharePercent(part: $counts[$storeKey], total: $total),
        ], array_slice(array_keys($counts), 0, self::TOP_STORE_LIMIT));
    }

    private function orderRows(array $orders, array $storeNames): array
    {
        $statusLabels = [
            OrderAnalyticsService::STATUS_PENDING => translate('Pending'),
            OrderAnalyticsService::STATUS_CONFIRMED => translate('Confirmed'),
            OrderAnalyticsService::STATUS_PROCESSING => translate('Processing'),
            OrderAnalyticsService::STATUS_OUT_FOR_DELIVERY => translate('Out for delivery'),
            OrderAnalyticsService::STATUS_DELIVERED => translate('Completed'),
            OrderAnalyticsService::STATUS_RETURNED => translate('Returned'),
            OrderAnalyticsService::STATUS_FAILED => translate('Failed to deliver'),
            OrderAnalyticsService::STATUS_CANCELED => translate('Cancelled'),
        ];

        return array_map(fn (Model $order): array => [
            'id' => $order->id,
            'url' => $this->orderDetailsUrl(order: $order),
            'date' => $order->created_at?->format('d M Y'),
            'customer' => $this->customerName(order: $order),
            'customer_url' => $this->customerUrl(order: $order),
            'store' => $storeNames[$this->storeKey(order: $order)] ?? '—',
            'store_url' => $this->storeUrl(order: $order, storeNames: $storeNames),
            'module' => $order->business_module,
            'module_label' => $this->moduleLabels()[$order->business_module] ?? $order->business_module,
            'status' => $order->order_status,
            'status_label' => $statusLabels[$order->order_status] ?? $order->order_status,
            'amount' => $this->fullMoney(usdAmount: (float) $order->order_amount),
        ], $orders);
    }

    private function customerName(Model $order): string
    {
        if ($order->is_guest) {
            return translate('Guest customer');
        }

        if ($order->customer === null) {
            return translate('Walk-in customer');
        }

        return trim($order->customer->f_name.' '.$order->customer->l_name);
    }

    private function customerUrl(Model $order): ?string
    {
        if ($order->is_guest || $order->customer === null) {
            return null;
        }

        return route('admin.people.customer.view', ['user_id' => $order->customer->id]);
    }

    private function storeKey(Model $order): string
    {
        return $order->seller_is === 'admin' ? 'admin' : (string) $order->seller_id;
    }

    private function storeUrl(Model $order, array $storeNames): ?string
    {
        if (! isset($storeNames[$this->storeKey(order: $order)])) {
            return null;
        }

        return $order->seller_is === 'admin'
            ? route('admin.settings.business-settings.inhouse-shop')
            : route('admin.people.vendors.view', ['id' => $order->seller_id]);
    }

    private function pendingOrdersUrl(?string $module): ?string
    {
        return match ($module) {
            BusinessModule::RETAIL => route('admin.retail.orders.list', ['status' => OrderAnalyticsService::STATUS_PENDING]),
            BusinessModule::WHOLESALE => Route::has('admin.wholesale.orders.list') ? route('admin.wholesale.orders.list', ['status' => OrderAnalyticsService::STATUS_PENDING]) : null,
            default => null,
        };
    }

    private function orderDetailsUrl(Model $order): ?string
    {
        $route = self::ORDER_DETAIL_ROUTES[$order->business_module] ?? null;

        return $route !== null && Route::has($route) ? route($route, ['id' => $order->id]) : null;
    }

    private function sortLinks(FilterRequest $request): array
    {
        $links = [];

        foreach (array_keys(OrderAnalyticsService::LIST_SORT_COLUMNS) as $column) {
            $isActive = $request->validated('sort') === $column || ($request->validated('sort') === null && $column === 'date');
            $direction = $isActive && $request->sortDirection() === AnalyticsPeriod::SORT_DESC ? AnalyticsPeriod::SORT_ASC : AnalyticsPeriod::SORT_DESC;
            $links[$column] = [
                'url' => route('admin.analytics.order-overview', array_merge($request->query(), ['sort' => $column, 'direction' => $direction, 'page' => 1])),
                'active' => $isActive,
                'direction' => $isActive ? $request->sortDirection() : null,
            ];
        }

        return $links;
    }

    private function guideBreakdowns(array $period, array $statusCounts, array $buckets, ?array $auction, float $total, array $sales, array $averageSales, bool $isAuctionReport): array
    {
        $auctionOrders = (float) ($auction['current']['orders'] ?? 0);
        $bucketLines = array_map(fn (array $bucket): ?array => $this->guideLine(label: $bucket['label'], value: (float) $bucket['count'], isMoney: false), array_values($buckets));
        $allOrders = (float) array_sum($statusCounts);
        $excluded = [
            OrderAnalyticsService::STATUS_CANCELED => translate('Cancelled'),
            OrderAnalyticsService::STATUS_RETURNED => translate('Returned'),
            OrderAnalyticsService::STATUS_FAILED => translate('Failed to deliver'),
        ];
        $excludedLines = [];
        $excludedTotal = 0.0;

        foreach ($excluded as $status => $label) {
            $count = (float) ($statusCounts[$status] ?? 0);
            $excludedTotal += $count;
            $excludedLines[] = $this->guideLine(label: $label, value: $count, operator: self::GUIDE_MINUS, isMoney: false);
        }

        return [
            $this->guideBreakdown(
                title: translate('How total orders is made up'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    ...$bucketLines,
                    ...($isAuctionReport ? [$this->guideLine(label: translate('Auction orders'), value: $auctionOrders, isMoney: false, isOptional: true)] : []),
                    $this->guideRemainder(label: translate('Other statuses'), total: $total, sumOfParts: array_sum(array_column($buckets, 'count')) + ($isAuctionReport ? $auctionOrders : 0), isMoney: false),
                ],
                totalLabel: translate('Total orders'),
                total: $total,
            ),
            $this->guideBreakdown(
                title: translate('Orders counted in sales'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('All orders placed'), value: $allOrders, operator: '', isMoney: false),
                    ...$excludedLines,
                    $this->guideRemainder(label: translate('Other difference'), total: (float) $sales['total_orders'], sumOfParts: $allOrders - $excludedTotal, isMoney: false),
                ],
                totalLabel: translate('Orders counted in sales'),
                total: (float) $sales['total_orders'],
            ),
            $this->guideBreakdown(
                title: translate('How the average order value is worked out'),
                caption: $period['label'],
                isFormula: true,
                lines: [
                    $this->guideLine(label: translate('Total sales'), value: (float) $averageSales['total_sales'], operator: ''),
                    $this->guideLine(label: translate('Orders counted in sales'), value: (float) $averageSales['total_orders'], operator: self::GUIDE_DIVIDE, isMoney: false),
                ],
                totalLabel: translate('Avg. order value'),
                total: $averageSales['total_orders'] > 0 ? $averageSales['total_sales'] / $averageSales['total_orders'] : 0.0,
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total orders'), formula: translate('Every order placed in your dates, whatever happened to it afterwards, plus sold auctions. Example: 8 delivered, 1 canceled and 1 still pending make 10 orders.')),
            $this->guideRow(figure: translate('Order growth'), formula: translate('How much the number of orders went up or down against the previous period. Example: 80 orders last period and 100 now is +25%.')),
            $this->guideRow(figure: translate('Avg. order value'), formula: translate('Total sales divided by the orders that count as sales. Example: 2 orders of $50 and $30 give an average of $40.'), note: translate('Canceled, failed and returned orders are left out here, so this uses fewer orders than Total orders.')),
            $this->guideRow(figure: translate('Completed orders'), formula: translate('Orders that reached the customer, plus sold auctions, with their share of all orders. Example: 45 completed out of 50 orders is 90%.')),
            $this->guideRow(figure: translate('Cancelled orders'), formula: translate('Orders that were canceled, with their share of all orders. Example: 5 canceled out of 50 orders is 10%.'), note: translate('Canceled auctions are not counted, and the card is not shown for auctions.')),
            $this->guideRow(figure: translate('Order pending'), formula: translate('Orders waiting for you to accept them right now.'), note: translate('This number ignores the dates you picked, so you always see what needs attention today.')),
            $this->guideRow(figure: translate('Orders by module'), formula: translate('Total orders split between Retail, Wholesale and Auction, with each one\'s share of the whole.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Top performing stores'), formula: translate('The stores that received the most orders in your dates, plus sold auctions of in-house, vendor and customer stores, with each store\'s share of all orders.')),
            $this->guideRow(figure: translate('Order status'), formula: translate('How your orders are spread across their current stage. In progress means confirmed, being packed or on the way to the customer.')),
            $this->guideRow(figure: translate('Order details'), formula: translate('One line for each order in your dates, with its customer, store, current stage and amount.')),
        ]);
    }
}
