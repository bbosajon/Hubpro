<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Exports\Analytics\CustomerDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\CustomerAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CustomerReportController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'customer-report-overview';

    private const TOP_CUSTOMER_LIMIT = 10;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const BEGINNING_OF_TIME = '1970-01-01 00:00:00';

    private const ORDER_ACTIVITY_MAX_COLUMN_WIDTH = 48;

    private const ORDER_STATUSES = [
        OrderAnalyticsService::STATUS_PENDING,
        OrderAnalyticsService::STATUS_CONFIRMED,
        OrderAnalyticsService::STATUS_PROCESSING,
        OrderAnalyticsService::STATUS_OUT_FOR_DELIVERY,
        OrderAnalyticsService::STATUS_DELIVERED,
        OrderAnalyticsService::STATUS_RETURNED,
        OrderAnalyticsService::STATUS_FAILED,
        OrderAnalyticsService::STATUS_CANCELED,
    ];

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly CustomerAnalyticsService $customerAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $orderStatus = $this->orderStatus(request: $request);
        $customers = $this->customerAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), filters: [CustomerAnalyticsService::FILTER_EXCLUDE_WALKING_CUSTOMER => true])->withQueryString();

        return view('admin-views.analytics.customers', [
            ...$this->overview(request: $request, period: $period, module: $module, orderStatus: $orderStatus, customerCount: $request->validated('search') ? null : $customers->total()),
            'pageTitle' => translate('Customer report'),
            'pageSubtitle' => translate('Understand the customer base, growth, ordering activity and customer records.'),
            'filterUrl' => route('admin.analytics.customer-report'),
            'exportUrl' => route('admin.analytics.customer-report.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.customer-report.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'statusOptions' => $this->statusOptions(),
            'orderStatus' => $orderStatus,
            'hasStatusFilter' => ! $this->isAuctionReport(module: $module),
            'searchQuery' => $this->carriedQuery(request: $request, except: ['search', 'page']),
            'statusQuery' => $this->carriedQuery(request: $request, except: ['status', 'page']),
            'customers' => $customers,
            'customerRows' => $this->customerRows(customers: $customers->items(), period: $period, module: $module, orderStatus: $orderStatus),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $orderStatus = $this->orderStatus(request: $request);
        $overview = $this->overview(request: $request, period: $period, module: $module, orderStatus: $orderStatus);

        return $this->downloadOverviewExport(
            title: translate('Customer report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Order status') => $overview['orderStatusLabel']],
            rows: [
                ...$this->overviewKpiRows(section: translate('Customer base'), cards: $overview['base']),
                $this->overviewRow(section: translate('Customer order activity'), metric: $overview['orderStatusLabel'], current: $overview['orderActivity']['total'], previous: $overview['orderActivity']['previous_total'], change: $this->overviewChange(growth: $overview['orderActivity']['growth'])),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(FilterRequest $request, array $period, ?string $module, ?string $orderStatus, ?int $customerCount = null): array
    {
        $baseFigures = $this->baseFigures(period: $period, module: $module, customerCount: $customerCount);
        $orderStatusLabel = match (true) {
            $this->isAuctionReport(module: $module) => translate('Won auctions'),
            $orderStatus === null => translate('All orders'),
            default => $this->statusOptions()[$orderStatus],
        };

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, figures: $baseFigures)),
            'base' => $this->base(figures: $baseFigures),
            'growthTrend' => $this->growthTrend(period: $period),
            'orderActivity' => $this->orderActivity(period: $period, module: $module, orderStatus: $orderStatus, orderStatusLabel: $orderStatusLabel),
            'orderStatusLabel' => $orderStatusLabel,
            'topCustomers' => $this->topCustomers(period: $period, module: $module, rankBySpend: $request->ranking() === AnalyticsPeriod::RANK_BY_SALES, orderStatus: $orderStatus),
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_CUSTOMER_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        return min(self::EXPORT_ROW_LIMIT, $this->customerAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: 1, filters: [CustomerAnalyticsService::FILTER_EXCLUDE_WALKING_CUSTOMER => true])->total());
    }

    public function exportDetails(FilterRequest $request): CustomerDetailsExport
    {
        $period = $this->reportPeriod(request: $request);
        $module = $request->businessModule();
        $orderStatus = $this->orderStatus(request: $request);
        $customers = $this->customerAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: self::EXPORT_ROW_LIMIT, filters: [CustomerAnalyticsService::FILTER_EXCLUDE_WALKING_CUSTOMER => true]);
        $criteria = [
            translate('Date range') => $period['label'],
            translate('Module') => $this->exportModuleLabel(module: $module),
            translate('Order status') => $orderStatus === null ? translate('All statuses') : $this->statusOptions()[$orderStatus],
        ];

        return new CustomerDetailsExport(rows: $this->customerRows(customers: $customers->items(), period: $period, module: $module, orderStatus: $orderStatus), filters: $this->exportFilters(criteria: $criteria, searchValue: $request->validated('search')));
    }

    private function orderStatus(FilterRequest $request): ?string
    {
        if ($this->isAuctionReport(module: $request->businessModule())) {
            return null;
        }

        return in_array($request->validated('status'), self::ORDER_STATUSES, true) ? $request->validated('status') : null;
    }

    private function baseFigures(array $period, ?string $module, ?int $customerCount = null): array
    {
        [$total, $previousTotal, $totalBeforePrevious] = $this->customerAnalyticsService->countJoinedUntil(since: self::BEGINNING_OF_TIME, untils: [$period['end'], $period['previous_end'], $period['previous_start']->copy()->subSecond()], customerCount: $customerCount);
        $new = $total - $previousTotal;
        $previousNew = $previousTotal - $totalBeforePrevious;
        $active = $this->orderAnalyticsService->countActiveParticipants(from: $period['start'], to: $period['end'], businessModule: $module)['customers'];
        $previousActive = $this->orderAnalyticsService->countActiveParticipants(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module)['customers'];
        $growth = $previousTotal > 0 ? round($new / $previousTotal * 100, 1) : 0.0;

        return [
            'total' => $total,
            'previous_total' => $previousTotal,
            'new' => $new,
            'previous_new' => $previousNew,
            'active' => $active,
            'previous_active' => $previousActive,
            'growth' => $growth,
        ];
    }

    private function base(array $figures): array
    {
        ['total' => $total, 'previous_total' => $previousTotal, 'new' => $new, 'previous_new' => $previousNew, 'active' => $active, 'previous_active' => $previousActive, 'growth' => $growth] = $figures;

        return [
            ['label' => translate('Total customers'), 'value' => number_format($total), 'full_previous' => number_format($previousTotal), 'growth' => $this->growthBadge(current: $total, previous: $previousTotal), 'note' => translate('Vs previous period'), 'tone' => 'neutral'],
            ['label' => translate('New customers'), 'value' => number_format($new), 'full_previous' => number_format($previousNew), 'growth' => $this->growthBadge(current: $new, previous: $previousNew), 'note' => translate('Joined in this period'), 'tone' => 'neutral'],
            ['label' => translate('Active customers'), 'value' => number_format($active), 'full_previous' => number_format($previousActive), 'growth' => $this->growthBadge(current: $active, previous: $previousActive), 'note' => translate(':percent% of total customers placed an order', ['percent' => $this->sharePercent(part: $active, total: $total)]), 'tone' => 'good'],
            ['label' => translate('Customer growth'), 'value' => $this->growthPercentText(percent: $growth), 'growth' => null, 'note' => (isSingularCount(number_format($new)) ? translate(':count new registration', ['count' => number_format($new)]) : translate(':count new registrations', ['count' => number_format($new)])), 'tone' => 'violet'],
        ];
    }

    private function growthTrend(array $period): array
    {
        $series = $this->compareSeries(
            period: $period,
            current: $this->customerAnalyticsService->getSignupTrend(from: $period['start'], to: $period['end'], interval: $period['interval']),
            previous: $this->customerAnalyticsService->getSignupTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval']),
            value: fn (?int $count): int => (int) $count,
        );

        return [
            'type' => 'area',
            'tab' => 'customers',
            'color' => '#8b5cf6',
            'labels' => $series['labels'],
            'series' => ['customers' => ['current' => $series['current'], 'previous' => $series['previous']]],
            'money' => ['customers' => false],
            'currency' => '',
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function orderActivity(array $period, ?string $module, ?string $orderStatus, string $orderStatusLabel): array
    {
        [$current, $previous] = $this->isAuctionReport(module: $module)
            ? $this->wonAuctionTrend(period: $period)
            : [
                $this->orderDailySummaryAnalyticsService->getCustomerOrderTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, orderStatus: $orderStatus),
                $this->orderDailySummaryAnalyticsService->getCustomerOrderTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module, orderStatus: $orderStatus),
            ];
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);

        return [
            'total' => number_format(array_sum($current)),
            'previous_total' => number_format(array_sum($previous)),
            'growth' => $this->growthBadge(current: array_sum($current), previous: array_sum($previous)),
            'chart' => [
                'type' => 'bar',
                'labels' => array_values($buckets),
                'bars' => [['name' => $orderStatusLabel, 'data' => array_map(fn (string $bucket): int => $current[$bucket] ?? 0, array_keys($buckets))]],
                'colors' => ['#38bdf8'],
                'legend' => true,
                'currency' => '',
                'isMoney' => false,
                'maxColumnWidth' => self::ORDER_ACTIVITY_MAX_COLUMN_WIDTH,
            ],
        ];
    }

    private function wonAuctionTrend(array $period): array
    {
        $soldTrend = $this->requestAuctionOrderFigures(period: $period, sellerId: null)->soldTrend;

        return [array_map('intval', $soldTrend['current'] ?? []), array_map('intval', $soldTrend['previous'] ?? [])];
    }

    private function statusOptions(): array
    {
        return [
            OrderAnalyticsService::STATUS_PENDING => translate('Pending'),
            OrderAnalyticsService::STATUS_CONFIRMED => translate('Confirmed'),
            OrderAnalyticsService::STATUS_PROCESSING => translate('Processing'),
            OrderAnalyticsService::STATUS_OUT_FOR_DELIVERY => translate('Out for delivery'),
            OrderAnalyticsService::STATUS_DELIVERED => translate('Delivered'),
            OrderAnalyticsService::STATUS_RETURNED => translate('Returned'),
            OrderAnalyticsService::STATUS_FAILED => translate('Failed to deliver'),
            OrderAnalyticsService::STATUS_CANCELED => translate('Cancelled'),
        ];
    }

    private function topCustomers(array $period, ?string $module, bool $rankBySpend, ?string $orderStatus): array
    {
        $top = $this->orderAnalyticsService->getTopCustomers(from: $period['start'], to: $period['end'], rankBySpend: $rankBySpend, limit: self::TOP_CUSTOMER_LIMIT, businessModule: $module, orderStatus: $orderStatus);

        if ($top === []) {
            return [];
        }

        $names = $this->customerAnalyticsService->getList(dataLimit: 'all', filters: ['id' => array_keys($top)])->keyBy('id');
        $leader = max(array_column($top, $rankBySpend ? 'spend' : 'orders')) ?: 1;
        $rows = [];

        foreach ($top as $customerId => $figures) {
            $customer = $names->get($customerId);
            $rows[] = [
                'rank' => count($rows) + 1,
                'name' => $customer ? trim($customer->f_name.' '.$customer->l_name) : translate('Removed customer'),
                'orders' => (isSingularCount(number_format($figures['orders'])) ? translate(':count order', ['count' => number_format($figures['orders'])]) : translate(':count orders', ['count' => number_format($figures['orders'])])),
                'spend' => $this->fullMoney(usdAmount: $figures['spend']),
                'bar' => $this->sharePercent(part: $rankBySpend ? $figures['spend'] : $figures['orders'], total: $leader),
            ];
        }

        return $rows;
    }

    private function customerRows(array $customers, array $period, ?string $module, ?string $orderStatus): array
    {
        $orderFigures = $this->orderAnalyticsService->getOrderFiguresByCustomer(customerIds: array_map(fn (Model $customer): int => (int) $customer->id, $customers), from: $period['start'], to: $period['end'], businessModule: $module, orderStatus: $orderStatus);

        return array_map(fn (Model $customer): array => [
            'url' => route('admin.people.customer.view', ['user_id' => $customer->id]),
            'name' => trim($customer->f_name.' '.$customer->l_name),
            'email' => $customer->email ?? '—',
            'phone' => $customer->phone ?? '—',
            'status' => $customer->is_active ? ['completed', translate('Active')] : ['failed', translate('Inactive')],
            'joined' => $customer->created_at?->format('d M Y') ?? '—',
            'orders' => number_format($orderFigures[$customer->id]['orders'] ?? 0),
            'last_order' => isset($orderFigures[$customer->id]) ? Carbon::parse($orderFigures[$customer->id]['last_order_at'])->format('d M Y') : '—',
        ], $customers);
    }

    private function guideBreakdowns(array $period, array $figures): array
    {
        return [
            $this->guideBreakdown(
                title: translate('How total customers is made up'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('Customers at the end of the previous period'), value: (float) $figures['previous_total'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('New customers'), value: (float) $figures['new'], operator: self::GUIDE_PLUS, isMoney: false),
                ],
                totalLabel: translate('Total customers'),
                total: (float) $figures['total'],
            ),
            $figures['previous_total'] > 0 ? $this->guideBreakdown(
                title: translate('How customer growth is worked out'),
                caption: $period['label'],
                isMoney: false,
                isFormula: true,
                lines: [
                    $this->guideLine(label: translate('New customers'), value: (float) $figures['new'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Customers at the end of the previous period'), value: (float) $figures['previous_total'], operator: self::GUIDE_DIVIDE, isMoney: false),
                    $this->guideLine(label: translate('Percent'), value: 100, operator: self::GUIDE_TIMES, isMoney: false),
                ],
                totalLabel: translate('Customer growth (%)'),
                total: (float) $figures['growth'],
            ) : null,
            $figures['total'] > 0 ? $this->guideBreakdown(
                title: translate('How the active customer share is worked out'),
                caption: $period['label'],
                isMoney: false,
                isFormula: true,
                lines: [
                    $this->guideLine(label: translate('Active customers'), value: (float) $figures['active'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Total customers'), value: (float) $figures['total'], operator: self::GUIDE_DIVIDE, isMoney: false),
                    $this->guideLine(label: translate('Percent'), value: 100, operator: self::GUIDE_TIMES, isMoney: false),
                ],
                totalLabel: translate('Active customer share (%)'),
                total: $this->sharePercent(part: $figures['active'], total: $figures['total']),
            ) : null,
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total customers'), formula: translate('Every customer with an account on your marketplace by the last day of your dates.'), note: translate('Walk-in customers from the point of sale have no account, so they are not counted.')),
            $this->guideRow(figure: translate('New customers'), formula: translate('Customers who created an account during your dates. Example: 500 customers today against 470 at the end of the previous period means 30 new customers.')),
            $this->guideRow(figure: translate('Active customers'), formula: translate('Customers who placed at least one order or bid in an auction during your dates. Each customer is counted once, however many orders they placed.'), note: translate('Canceled, failed and returned orders do not make a customer active. The share under the number is active customers out of all customers.')),
            $this->guideRow(figure: translate('Customer growth'), formula: translate('New customers compared with how many customers you had at the end of the previous period. Example: 30 new customers on top of 470 gives a growth of 6.4%.'), note: translate('It shows 0% when there were no customers before your dates.')),
            $this->guideRow(figure: translate('Customer order activity'), formula: translate('How many orders customers with an account placed in your dates, shown over time. Choose an order status to count only orders in that status, for example only delivered orders.'), note: translate('Guest orders are not counted. With the Auction module selected, it counts won auctions on the day they sold, and the order status filter is hidden.')),
            $this->guideRow(figure: translate('Top customers'), formula: translate('Your best customers in your dates. By spend ranks them by how much they paid after refunds; by orders ranks them by how many orders they placed.'), note: translate('With all statuses, canceled, failed and returned orders are left out. With an order status chosen, only orders in that status are ranked.')),
            $this->guideRow(figure: translate('Customer details'), formula: translate('Every customer with their contact details and account status. Orders and last order cover only your dates, the module and the order status you picked.')),
        ]);
    }
}
