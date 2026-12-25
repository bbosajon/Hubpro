<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Events\AnalyticsAuctionOrderFiguresRequestedEvent;
use App\Exports\Analytics\VendorOrderDetailsExport;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\DeliveryManAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorSalesReportBuilder;
use App\Traits\AnalyticsOrderRowTrait;
use App\Traits\OverviewExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OrderController extends AnalyticsBaseController
{
    use AnalyticsOrderRowTrait;
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'vendor-order-overview';

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const COURIER_MINE = 'mine';

    private const COURIER_ADMIN = 'admin';

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly VendorSalesReportBuilder $salesReportBuilder,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly DeliveryManAnalyticsService $deliveryManAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $auctionOrders = $this->isAuctionReport(module: $module) ? $this->auctionOrderList(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page')) : null;
        $orders = ($auctionOrders?->soldList ?? $this->periodOrderList(request: $request, period: $period, dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page')))->withQueryString();

        return view('vendor-views.analytics.orders', [
            ...$this->overview(request: $request, period: $period, module: $module, auctionOrders: $auctionOrders),
            'pageTitle' => translate('Order overview'),
            'pageSubtitle' => translate('Track your order volume, how customers pay and who delivers.'),
            'filterUrl' => route('vendor.analytics.orders'),
            'exportUrl' => route('vendor.analytics.orders.export', $request->except(['page'])),
            'overviewExportUrl' => route('vendor.analytics.orders.overview-export', $request->except(['page'])),
            'periodLabel' => $period['label'],
            'orders' => $orders,
            'orderRows' => $auctionOrders === null ? $this->orderRows(orders: $orders->items()) : $this->auctionOrderRows(auctions: $orders->items()),
            'sortLinks' => $this->sortLinks(request: $request),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(request: $request, period: $period, module: $module);
        $rates = $overview['auctionRates'] === null
            ? [$this->overviewRow(section: translate('Rates'), metric: translate('Pending orders'), current: number_format($overview['pendingOrders']))]
            : array_map(fn (array $rate): array => $this->overviewRow(section: translate('Rates'), metric: $rate['label'], current: $rate['value'], change: $rate['title'] ?? ''), $overview['auctionRates']);

        return $this->downloadOverviewExport(
            title: translate('Order overview report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)],
            rows: [
                ...$this->kpiExportRows(kpis: $overview['kpis'], isAuctionReport: $overview['isAuctionReport']),
                ...$rates,
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(FilterRequest $request, array $period, ?string $module, ?AnalyticsAuctionOrderFiguresRequestedEvent $auctionOrders = null): array
    {
        $sellerId = $this->sellerId();
        $statusFigures = $this->salesReportBuilder->orderStatusFigures(sellerId: $sellerId, period: $period, module: $module);
        $currentStatuses = $statusFigures['bucketCounts'];
        $orderStatus = $statusFigures['current'];
        $isAuctionReport = $this->isAuctionReport(module: $module);
        $auctionOrders ??= $this->coversAuctionOrders(module: $module) ? $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId) : null;
        $auctionStatus = $isAuctionReport ? $this->auctionStatusWithoutCanceled(statusCounts: $auctionOrders->statusCounts['current']) : null;
        $paymentCounts = $this->paymentCounts(period: $period, module: $module);
        $deliveryCounts = $this->deliveryCounts(period: $period, module: $module);

        return [
            'guide' => $this->guide(breakdowns: [
                $isAuctionReport
                    ? $this->statusCountBreakdown(statusCounts: array_column($auctionStatus['buckets'], 'count'), statusBuckets: $auctionStatus, caption: $period['label'], totalLabel: translate('Total auctions'))
                    : $this->statusCountBreakdown(statusCounts: $currentStatuses, statusBuckets: $orderStatus, caption: $period['label'], totalLabel: translate('Total orders')),
                $this->splitBreakdown(title: translate('How delivered orders are split'), counts: $deliveryCounts, labels: $this->courierLabels(), total: (float) $orderStatus['buckets'][self::STATUS_BUCKET_DELIVERED]['count'], totalLabel: translate('Delivered'), caption: $period['label']),
                $this->splitBreakdown(title: translate('How orders are split by payment method'), counts: $paymentCounts, labels: $this->paymentGroupLabels(), total: (float) $orderStatus['total'], totalLabel: translate('Total orders'), caption: $period['label']),
            ]),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'kpis' => $isAuctionReport ? $this->auctionKpiCards(auctionStatus: $auctionStatus, previousStatus: $this->auctionStatusWithoutCanceled(statusCounts: $auctionOrders->statusCounts['previous'])) : $this->kpiCards(orderStatus: $orderStatus, previousStatus: $statusFigures['previous']),
            'isAuctionReport' => $isAuctionReport,
            'auctionRates' => $isAuctionReport ? $this->auctionUnsoldRateTiles(statusCounts: $auctionOrders->statusCounts['current']) : null,
            'pendingOrders' => $this->orderAnalyticsService->countPendingOrders(businessModule: $module, sellerId: $sellerId),
            'pendingOrdersUrl' => $this->workListUrls(module: $module)[self::WORK_LIST_PENDING_ORDERS],
            'trend' => $this->trend(period: $period, module: $module, soldTrend: $auctionOrders?->soldTrend),
            'paymentSplit' => $this->splitRows(counts: $paymentCounts, labels: $this->paymentGroupLabels()),
            'deliverySplit' => $this->splitRows(counts: $deliveryCounts, labels: $this->courierLabels()),
            'statusBuckets' => $this->bucketsWithFullValues(buckets: $auctionStatus['buckets'] ?? $orderStatus['buckets']),
        ];
    }

    private function kpiExportRows(array $kpis, bool $isAuctionReport): array
    {
        $section = translate('Order KPIs');
        $shareOfTotal = fn (array $card): string => translate(':percent% of total', ['percent' => number_format($card['share'], 1)]);
        $rows = [
            $this->overviewRow(section: $section, metric: translate('Total orders'), current: $kpis['total']['value'], previous: $kpis['total']['full_previous'], change: $this->overviewChange(growth: $kpis['total']['growth'])),
            $this->overviewRow(section: $section, metric: $isAuctionReport ? translate('Ready to delivery') : translate('In progress'), current: number_format($kpis['in_progress']['count']), change: $shareOfTotal($kpis['in_progress'])),
            $this->overviewRow(section: $section, metric: $isAuctionReport ? translate('Unsold auctions') : translate('Returned orders'), current: number_format($kpis['returned']['count']), change: $this->overviewChange(growth: $kpis['returned']['growth'])),
            $this->overviewRow(section: $section, metric: translate('Delivered orders'), current: number_format($kpis['delivered']['count']), change: $shareOfTotal($kpis['delivered'])),
        ];

        if (isset($kpis['canceled'])) {
            $rows[] = $this->overviewRow(section: $section, metric: translate('Canceled orders'), current: number_format($kpis['canceled']['count']), change: $shareOfTotal($kpis['canceled']));
        }

        return $rows;
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);
        $isAuction = $this->isAuctionReport(module: $request->businessModule());
        $orders = $isAuction
            ? $this->auctionOrderList(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT, page: null)->soldList
            : $this->periodOrderList(request: $request, period: $period, dataLimit: self::EXPORT_ROW_LIMIT, page: null);
        $rows = $isAuction ? $this->auctionOrderRows(auctions: $orders->items()) : $this->orderRows(orders: $orders->items());

        return Excel::download(new VendorOrderDetailsExport(rows: $rows, filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule())], searchValue: $request->validated('search'))), Analytics::VENDOR_ORDER_DETAILS);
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
            sellerId: $this->sellerId(),
        );
    }

    private function auctionOrderList(FilterRequest $request, array $period, int $dataLimit, ?int $page): AnalyticsAuctionOrderFiguresRequestedEvent
    {
        return $this->requestAuctionOrderFigures(
            period: $period,
            sellerId: $this->sellerId(),
            needsSoldList: true,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: $dataLimit,
            page: $page,
        );
    }

    private function auctionOrderRows(array $auctions): array
    {
        $paymentLabels = $this->paymentGroupLabels();

        return array_map(function (array $auction) use ($paymentLabels): array {
            $status = $this->auctionOrderStatus(status: $auction['status']);

            return [
                'id' => $auction['id'],
                'url' => Route::has('vendor.auction.products.view') ? route('vendor.auction.products.view', ['id' => $auction['id']]) : null,
                'date' => date('d M Y', strtotime($auction['sold_at'])),
                'customer' => $auction['customer'] !== '' ? $auction['customer'] : translate('Customer'),
                'module' => BusinessModule::AUCTION,
                'module_label' => $this->moduleLabels()[BusinessModule::AUCTION] ?? BusinessModule::AUCTION,
                'payment_label' => $paymentLabels[$this->paymentGroup(paymentMethod: $auction['payment_method'])] ?? '—',
                'delivered_by' => '—',
                'amount' => $this->fullMoney(usdAmount: $auction['amount']),
                'status' => $status['key'],
                'status_label' => $status['label'],
            ];
        }, $auctions);
    }

    private function auctionKpiCards(array $auctionStatus, array $previousStatus): array
    {
        $buckets = $auctionStatus['buckets'];
        $previousBuckets = $previousStatus['buckets'];
        $sold = fn (array $statusBuckets): int => $statusBuckets[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_READY_TO_DELIVERY]['count'] + $statusBuckets[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_DELIVERED]['count'];
        $current = $sold($buckets);
        $previous = $sold($previousBuckets);
        $difference = $current - $previous;
        $count = ($difference >= 0 ? '+' : '').number_format($difference);

        return [
            'total' => [
                'value' => number_format($current),
                'full_previous' => number_format($previous),
                'growth' => $this->growthBadge(current: $current, previous: $previous),
                'note' => isSingularCount($count) ? translate(':count order against the previous period', ['count' => $count]) : translate(':count orders against the previous period', ['count' => $count]),
            ],
            'in_progress' => $buckets[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_READY_TO_DELIVERY] + ['note' => translate('Sold and not yet delivered')],
            'returned' => $buckets[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_UNSOLD] + [
                'growth' => $this->growthBadge(current: $buckets[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_UNSOLD]['count'], previous: $previousBuckets[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_UNSOLD]['count'], higherIsBetter: false),
            ],
            'delivered' => $buckets[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_DELIVERED],
        ];
    }

    private function kpiCards(array $orderStatus, array $previousStatus): array
    {
        $current = (int) $orderStatus['total'];
        $previous = (int) $previousStatus['total'];
        $difference = $current - $previous;
        $buckets = $orderStatus['buckets'];
        $returned = $buckets[self::STATUS_BUCKET_RETURNED];

        return [
            'total' => [
                'value' => number_format($current),
                'full_previous' => number_format($previous),
                'growth' => $this->growthBadge(current: $current, previous: $previous),
                'note' => (isSingularCount(($difference >= 0 ? '+' : '').number_format($difference)) ? translate(':count order against the previous period', ['count' => ($difference >= 0 ? '+' : '').number_format($difference)]) : translate(':count orders against the previous period', ['count' => ($difference >= 0 ? '+' : '').number_format($difference)])),
            ],
            'in_progress' => $buckets[self::STATUS_BUCKET_IN_PROGRESS] + [
                'note' => translate('Confirmed, processing and out for delivery'),
            ],
            'returned' => $returned + [
                'growth' => $this->growthBadge(current: $returned['count'], previous: $previousStatus['buckets'][self::STATUS_BUCKET_RETURNED]['count'], higherIsBetter: false),
            ],
            'delivered' => $buckets[self::STATUS_BUCKET_DELIVERED],
            'canceled' => $buckets[self::STATUS_BUCKET_CANCELED],
        ];
    }

    private function trend(array $period, ?string $module, ?array $soldTrend): array
    {
        $sellerId = $this->sellerId();
        $series = $this->compareSeries(
            period: $period,
            current: $this->orderTrendWithAuctions(orderTrend: $this->orderDailySummaryAnalyticsService->getOrderCountTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerId: $sellerId), soldTrend: $soldTrend['current'] ?? []),
            previous: $this->orderTrendWithAuctions(orderTrend: $this->orderDailySummaryAnalyticsService->getOrderCountTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module, sellerId: $sellerId), soldTrend: $soldTrend['previous'] ?? []),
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

    private function paymentCounts(array $period, ?string $module): array
    {
        $counts = array_fill_keys(array_keys($this->paymentGroupLabels()), 0);

        foreach ($this->orderAnalyticsService->getOrderCountsByPaymentMethod(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $this->sellerId()) as $paymentMethod => $count) {
            $counts[$this->paymentGroup(paymentMethod: (string) $paymentMethod)] += $count;
        }

        return $counts;
    }

    private function deliveryCounts(array $period, ?string $module): array
    {
        $couriers = $this->orderAnalyticsService->getDeliveredOrderCountsByCourier(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $this->sellerId());
        $owners = $this->deliveryManAnalyticsService->getOwnerSellerIdsByIds(ids: array_keys($couriers['delivery_men']));
        $counts = [self::COURIER_MINE => 0, self::COURIER_ADMIN => 0, OrderAnalyticsService::COURIER_THIRD_PARTY => $couriers[OrderAnalyticsService::COURIER_THIRD_PARTY], OrderAnalyticsService::COURIER_VENDOR_THIRD_PARTY => $couriers[OrderAnalyticsService::COURIER_VENDOR_THIRD_PARTY]];

        foreach ($couriers['delivery_men'] as $deliveryManId => $count) {
            $counts[($owners[$deliveryManId] ?? 0) === $this->sellerId() ? self::COURIER_MINE : self::COURIER_ADMIN] += $count;
        }

        if ($couriers[OrderAnalyticsService::COURIER_UNASSIGNED] > 0) {
            $counts[OrderAnalyticsService::COURIER_UNASSIGNED] = $couriers[OrderAnalyticsService::COURIER_UNASSIGNED];
        }

        return $counts;
    }

    private function splitBreakdown(string $title, array $counts, array $labels, float $total, string $totalLabel, string $caption): array
    {
        $lines = [];

        foreach ($counts as $key => $count) {
            $lines[] = $this->guideLine(label: $labels[$key], value: (float) $count, operator: $lines === [] ? '' : self::GUIDE_PLUS, isMoney: false);
        }

        $lines[] = $this->guideRemainder(label: translate('Other orders'), total: $total, sumOfParts: (float) array_sum($counts), isMoney: false);

        return $this->guideBreakdown(
            title: $title,
            caption: $caption,
            isMoney: false,
            lines: $lines,
            totalLabel: $totalLabel,
            total: $total,
        );
    }

    private function courierLabels(): array
    {
        return [
            self::COURIER_MINE => translate('My delivery men'),
            self::COURIER_ADMIN => translate('Admin delivery men'),
            OrderAnalyticsService::COURIER_THIRD_PARTY => translate('Admin third-party courier'),
            OrderAnalyticsService::COURIER_VENDOR_THIRD_PARTY => translate('My third-party courier'),
            OrderAnalyticsService::COURIER_UNASSIGNED => translate('No delivery man recorded'),
        ];
    }

    private function splitRows(array $counts, array $labels): array
    {
        $total = array_sum($counts);

        if ($total === 0) {
            return [];
        }

        arsort($counts);

        return array_values(array_map(fn (string $key, int $count): array => [
            'label' => $labels[$key],
            'full_value' => (isSingularCount(number_format($count)) ? translate(':count order', ['count' => number_format($count)]) : translate(':count orders', ['count' => number_format($count)])),
            'value' => (isSingularCount($this->compactNumber(value: $count)) ? translate(':count order', ['count' => $this->compactNumber(value: $count)]) : translate(':count orders', ['count' => $this->compactNumber(value: $count)])),
            'share' => $this->sharePercent(part: $count, total: $total),
        ], array_keys($counts), $counts));
    }

    private function orderRows(array $orders): array
    {
        $deliveryManIds = array_values(array_unique(array_filter(array_map(fn (Model $order): int => (int) $order->delivery_man_id, $orders))));
        $owners = $this->deliveryManAnalyticsService->getOwnerSellerIdsByIds(ids: $deliveryManIds);
        $paymentLabels = $this->paymentGroupLabels();
        $statusLabels = $this->orderStatusLabels();

        return array_map(fn (Model $order): array => [
            'id' => $order->id,
            'url' => $this->vendorOrderUrl(order: $order),
            'date' => $order->created_at?->format('d M Y'),
            'customer' => $this->orderCustomerName(order: $order),
            'module' => $order->business_module,
            'module_label' => $this->moduleLabels()[$order->business_module] ?? $order->business_module,
            'payment_label' => $paymentLabels[$this->paymentGroup(paymentMethod: $order->payment_method)],
            'delivered_by' => $this->deliveredBy(order: $order, owners: $owners),
            'amount' => $this->fullMoney(usdAmount: (float) $order->order_amount),
            'status' => $order->order_status,
            'status_label' => $statusLabels[$order->order_status] ?? $order->order_status,
        ], $orders);
    }

    private function deliveredBy(Model $order, array $owners): string
    {
        if ($order->delivery_type === OrderAnalyticsService::DELIVERY_TYPE_THIRD_PARTY) {
            return translate('Third-party courier');
        }

        if ((int) $order->delivery_man_id === 0) {
            return '—';
        }

        return ($owners[$order->delivery_man_id] ?? 0) === $this->sellerId() ? translate('My delivery man') : translate('Admin delivery man');
    }

    private function sortLinks(FilterRequest $request): array
    {
        $links = [];

        foreach (array_keys(OrderAnalyticsService::LIST_SORT_COLUMNS) as $column) {
            $isActive = $request->validated('sort') === $column || ($request->validated('sort') === null && $column === 'date');
            $direction = $isActive && $request->sortDirection() === AnalyticsPeriod::SORT_DESC ? AnalyticsPeriod::SORT_ASC : AnalyticsPeriod::SORT_DESC;
            $links[$column] = [
                'url' => route('vendor.analytics.orders', array_merge($request->query(), ['sort' => $column, 'direction' => $direction, 'page' => 1])),
                'active' => $isActive,
                'direction' => $isActive ? $request->sortDirection() : null,
            ];
        }

        return $links;
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total orders'), formula: translate('Every order placed in your dates, whatever happened to it afterwards, plus sold auctions. Example: 8 delivered, 1 canceled and 1 still pending make 10 orders.'), note: translate('With the Auction filter, this counts your sold auctions only.')),
            $this->guideRow(figure: translate('In progress'), formula: translate('Orders that are confirmed, being processed or out for delivery, with their share of total orders.')),
            $this->guideRow(figure: translate('Returned orders'), formula: translate('Orders the customer sent back, with the change against the previous period. Fewer returns is better.')),
            $this->guideRow(figure: translate('Delivered orders'), formula: translate('Orders that reached the customer, with their share of total orders. Example: 30 delivered out of 40 orders is 75%.')),
            $this->guideRow(figure: translate('Canceled orders'), formula: translate('Orders canceled before delivery, with their share of total orders.')),
            $this->guideRow(figure: translate('Pending orders'), formula: translate('Orders waiting for you to accept them right now.'), note: translate('This count does not follow the selected dates.')),
            $this->guideRow(figure: translate('Payment method'), formula: translate('Your orders in the selected dates grouped by how the customer paid, such as cash on delivery, digital payment, wallet or offline payment.')),
            $this->guideRow(figure: translate('Delivered by'), formula: translate('Your delivered orders grouped by who delivered them: your own delivery men, the admin\'s delivery men, or a courier company.')),
            $this->guideRow(figure: translate('Order status'), formula: translate('All your orders in the selected dates grouped by their current status, with each group\'s share of the total.'), note: translate('Sold auctions are counted as delivered when the Auction module is on.'), noteModules: [BusinessModule::AUCTION]),
        ]);
    }
}
