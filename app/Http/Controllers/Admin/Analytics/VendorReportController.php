<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Exports\Analytics\VendorDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\VendorAnalyticsService;
use App\Services\New\Analytics\VendorWalletAnalyticsService;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class VendorReportController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'vendor-report-overview';

    private const TOP_VENDOR_LIMIT = 5;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const ADMIN_STORE_KEY = 'admin';

    private const BEGINNING_OF_TIME = '1970-01-01 00:00:00';

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly VendorAnalyticsService $vendorAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly WithdrawRequestAnalyticsService $withdrawRequestAnalyticsService,
        private readonly VendorWalletAnalyticsService $vendorWalletAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $currentSales = $this->vendorSales(from: $period['start'], to: $period['end'], module: $module);
        $vendors = $this->vendorAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), relations: ['shop'])->withQueryString();

        return view('admin-views.analytics.vendors', [
            ...$this->overview(period: $period, module: $module, currentSales: $currentSales),
            'pageTitle' => translate('Vendor report'),
            'pageSubtitle' => translate('Track vendor onboarding, sales performance and vendor records.'),
            'filterUrl' => route('admin.analytics.vendor-report'),
            'exportUrl' => route('admin.analytics.vendor-report.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.vendor-report.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'vendors' => $vendors,
            'vendorRows' => $this->vendorRows(vendors: $vendors->items(), sales: $currentSales, period: $period, module: $module),
            'searchQuery' => $this->carriedQuery(request: $request, except: ['search', 'page']),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(period: $period, module: $module, currentSales: $this->vendorSales(from: $period['start'], to: $period['end'], module: $module));

        return $this->downloadOverviewExport(
            title: translate('Vendor report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)],
            rows: [
                ...$this->overviewKpiRows(section: translate('Vendor base analytics'), cards: $overview['base']),
                $this->overviewRow(section: translate('Vendor payouts'), metric: translate('Vendor payout requests pending'), current: $overview['strip']['pending_payouts']),
                $this->overviewRow(section: translate('Vendor payouts'), metric: translate('Vendor wallet balance'), current: $overview['strip']['wallet_balance']),
                ...$this->overviewKpiRows(section: translate('Vendor sales performance'), cards: $overview['sales']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(array $period, ?string $module, array $currentSales): array
    {
        $previousSales = $this->vendorSales(from: $period['previous_start'], to: $period['previous_end'], module: $module);
        $baseCounts = $this->baseCounts(period: $period);
        $topVendors = $this->topVendors(sales: $currentSales);

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, sales: $currentSales, topVendors: $topVendors, counts: $baseCounts)),
            'base' => $this->baseFigures(counts: $baseCounts),
            'strip' => [
                'pending_payouts' => number_format($this->withdrawRequestAnalyticsService->countPendingRequests(recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR)),
                'wallet_balance' => $this->fullMoney(usdAmount: $this->vendorWalletAnalyticsService->getTotalWithdrawableBalance()),
            ],
            'onboardingTrend' => $this->onboardingTrend(period: $period),
            'sales' => $this->salesFigures(current: $currentSales, previous: $previousSales, period: $period),
            'salesComparison' => $this->salesComparison(period: $period, module: $module),
            'topVendors' => $topVendors,
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_VENDOR_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        return min(self::EXPORT_ROW_LIMIT, $this->vendorAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: 1)->total());
    }

    public function exportDetails(FilterRequest $request): VendorDetailsExport
    {
        $period = $this->reportPeriod(request: $request);
        $vendors = $this->vendorAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: self::EXPORT_ROW_LIMIT, relations: ['shop']);
        $sales = $this->vendorSales(from: $period['start'], to: $period['end'], module: $request->businessModule());

        return new VendorDetailsExport(rows: $this->vendorRows(vendors: $vendors->items(), sales: $sales, period: $period, module: $request->businessModule()), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule())], searchValue: $request->validated('search')));
    }

    private function vendorSales(CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        $sales = $this->orderDailySummaryAnalyticsService->getSalesByStore(from: $from, to: $to, businessModule: $module);
        unset($sales[self::ADMIN_STORE_KEY]);

        return $sales;
    }

    private function baseCounts(array $period): array
    {
        $totalAt = fn (CarbonInterface $until): int => $this->vendorAnalyticsService->count(filters: [VendorAnalyticsService::FILTER_JOINED_BETWEEN => [self::BEGINNING_OF_TIME, $until]]);
        $total = $totalAt($period['end']);
        $previousTotal = $totalAt($period['previous_end']);
        $totalBeforePrevious = $totalAt($period['previous_start']->copy()->subSecond());

        return [
            'total' => $total,
            'previous_total' => $previousTotal,
            'total_before_previous' => $totalBeforePrevious,
            'new' => $total - $previousTotal,
        ];
    }

    private function baseFigures(array $counts): array
    {
        ['total' => $total, 'previous_total' => $previousTotal, 'total_before_previous' => $totalBeforePrevious, 'new' => $new] = $counts;
        $previousNew = $previousTotal - $totalBeforePrevious;
        $rate = $previousTotal > 0 ? round($new / $previousTotal * 100, 1) : 0.0;

        return [
            ['label' => translate('Total vendors'), 'value' => number_format($total), 'full_previous' => number_format($previousTotal), 'growth' => $this->growthBadge(current: $total, previous: $previousTotal), 'note' => translate('Vs previous period')],
            ['label' => translate('New vendors'), 'value' => number_format($new), 'full_previous' => number_format($previousNew), 'growth' => $this->growthBadge(current: $new, previous: $previousNew), 'note' => translate('Joined in this period')],
            ['label' => translate('Growth rate'), 'value' => $this->growthPercentText(percent: $rate), 'growth' => null, 'note' => translate('Vendor base growth in this period')],
        ];
    }

    private function onboardingTrend(array $period): array
    {
        $series = $this->compareSeries(
            period: $period,
            current: $this->vendorAnalyticsService->getSignupTrend(from: $period['start'], to: $period['end'], interval: $period['interval']),
            previous: $this->vendorAnalyticsService->getSignupTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval']),
            value: fn (?int $count): int => (int) $count,
        );

        return [
            'type' => 'area',
            'tab' => 'vendors',
            'color' => '#8b5cf6',
            'labels' => $series['labels'],
            'series' => ['vendors' => ['current' => $series['current'], 'previous' => $series['previous']]],
            'money' => ['vendors' => false],
            'currency' => '',
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function salesFigures(array $current, array $previous, array $period): array
    {
        $total = array_sum(array_column($current, 'sales'));
        $previousTotal = array_sum(array_column($previous, 'sales'));
        $average = count($current) > 0 ? $total / count($current) : 0.0;
        $previousAverage = count($previous) > 0 ? $previousTotal / count($previous) : 0.0;
        $growth = $this->growthPercent(current: $total, previous: $previousTotal);

        return [
            ['label' => translate('Total vendor sales'), 'value' => $this->kpiMoney(usdAmount: $total), 'full_value' => $this->fullMoney(usdAmount: $total), 'value_title' => $this->fullMoney(usdAmount: $total), 'full_previous' => $this->fullMoney(usdAmount: $previousTotal), 'growth' => $this->growthBadge(current: $total, previous: $previousTotal), 'note' => translate('Sales by vendor stores')],
            ['label' => translate('Average sales per vendor'), 'value' => $this->kpiMoney(usdAmount: $average), 'full_value' => $this->fullMoney(usdAmount: $average), 'value_title' => $this->fullMoney(usdAmount: $average), 'full_previous' => $this->fullMoney(usdAmount: $previousAverage), 'growth' => $this->growthBadge(current: $average, previous: $previousAverage), 'note' => (isSingularCount(number_format(count($current))) ? translate(':count vendor with sales', ['count' => number_format(count($current))]) : translate(':count vendors with sales', ['count' => number_format(count($current))]))],
            ['label' => translate('Sales growth'), 'value' => $this->growthPercentText(percent: $growth), 'growth' => null, 'note' => $this->previousAmountNote(period: $period, amount: $this->kpiMoney(usdAmount: $previousTotal)), 'note_title' => $this->previousAmountNote(period: $period, amount: $this->fullMoney(usdAmount: $previousTotal))],
        ];
    }

    private function salesComparison(array $period, ?string $module): array
    {
        $series = $this->compareSeries(
            period: $period,
            current: $this->orderDailySummaryAnalyticsService->getVendorSalesTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module),
            previous: $this->orderDailySummaryAnalyticsService->getVendorSalesTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module),
            value: fn (?float $sales): float => $this->chartMoney(usdAmount: (float) $sales),
        );

        return [
            'type' => 'area',
            'tab' => 'sales',
            'labels' => $series['labels'],
            'series' => ['sales' => ['current' => $series['current'], 'previous' => $series['previous']]],
            'money' => ['sales' => true],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function topVendors(array $sales): array
    {
        $top = array_slice($sales, 0, self::TOP_VENDOR_LIMIT, true);

        if ($top === []) {
            return [];
        }

        $vendors = $this->vendorAnalyticsService->getList(dataLimit: 'all', relations: ['shop'], filters: ['id' => array_map('intval', array_keys($top))])->keyBy('id');
        $rows = [];

        foreach ($top as $sellerId => $figures) {
            $vendor = $vendors->get((int) $sellerId);
            $rows[] = [
                'rank' => count($rows) + 1,
                'name' => $vendor ? trim($vendor->f_name.' '.$vendor->l_name) : translate('Removed vendor'),
                'store' => $vendor?->shop?->name ?? '—',
                'sales' => $this->fullMoney(usdAmount: $figures['sales']),
                'orders' => number_format($figures['orders']),
                'joined' => $vendor?->created_at?->format('d M Y') ?? '—',
            ];
        }

        return $rows;
    }

    private function vendorRows(array $vendors, array $sales, array $period, ?string $module): array
    {
        $statusLabels = [
            VendorAnalyticsService::STATUS_APPROVED => ['completed', translate('Active')],
            VendorAnalyticsService::STATUS_PENDING => ['pending', translate('Pending')],
            VendorAnalyticsService::STATUS_SUSPENDED => ['cancelled', translate('Suspended')],
            VendorAnalyticsService::STATUS_REJECTED => ['failed', translate('Rejected')],
        ];
        $lastOrders = $this->orderAnalyticsService->getLastOrderDatesBySeller(sellerIds: array_map(fn (Model $vendor): int => (int) $vendor->id, $vendors), from: $period['start'], to: $period['end'], businessModule: $module);

        return array_map(fn (Model $vendor): array => [
            'url' => route('admin.people.vendors.view', ['id' => $vendor->id]),
            'name' => trim($vendor->f_name.' '.$vendor->l_name),
            'store' => $vendor->shop?->name ?? '—',
            'email' => $vendor->email ?: '—',
            'phone' => $vendor->phone ?: '—',
            'status' => $statusLabels[$vendor->status] ?? ['failed', (string) $vendor->status],
            'joined' => $vendor->created_at?->format('d M Y') ?? '—',
            'sales' => $this->fullMoney(usdAmount: $sales[(string) $vendor->id]['sales'] ?? 0),
            'last_order' => isset($lastOrders[$vendor->id]) ? Carbon::parse($lastOrders[$vendor->id])->format('d M Y') : '—',
        ], $vendors);
    }

    private function guideBreakdowns(array $period, array $sales, array $topVendors, array $counts): array
    {
        $total = (float) array_sum(array_column($sales, 'sales'));
        $topSales = array_values(array_slice($sales, 0, self::TOP_VENDOR_LIMIT, true));
        $salesLines = [];

        foreach ($topVendors as $index => $row) {
            $salesLines[] = $this->guideLine(label: $row['store'] !== '—' ? $row['store'] : $row['name'], value: (float) $topSales[$index]['sales'], operator: $salesLines === [] ? '' : self::GUIDE_PLUS);
        }

        $salesLines[] = $this->guideRemainder(label: translate('Other vendors'), total: $total, sumOfParts: (float) array_sum(array_column($topSales, 'sales')));

        return [
            $sales === [] ? null : $this->guideBreakdown(
                title: translate('How total vendor sales is made up'),
                caption: $period['label'],
                lines: $salesLines,
                totalLabel: translate('Total vendor sales'),
                total: $total,
            ),
            $sales === [] ? null : $this->guideBreakdown(
                title: translate('How the average sales per vendor is worked out'),
                caption: $period['label'],
                isFormula: true,
                lines: [
                    $this->guideLine(label: translate('Total vendor sales'), value: $total, operator: ''),
                    $this->guideLine(label: translate('Vendors with sales'), value: (float) count($sales), operator: self::GUIDE_DIVIDE, isMoney: false),
                ],
                totalLabel: translate('Average sales per vendor'),
                total: $total / count($sales),
            ),
            $this->guideBreakdown(
                title: translate('How total vendors is made up'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('Vendors at the end of the previous period'), value: (float) $counts['previous_total'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('New vendors'), value: (float) $counts['new'], operator: self::GUIDE_PLUS, isMoney: false),
                ],
                totalLabel: translate('Total vendors'),
                total: (float) $counts['total'],
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total vendors'), formula: translate('Every vendor registered on your marketplace by the last day of your dates, whatever their status.'), note: translate('Vendors are not tied to one module, so the module filter changes only the sales figures.')),
            $this->guideRow(figure: translate('New vendors'), formula: translate('Vendors who joined during your dates. Example: 40 vendors today against 36 at the end of the previous period means 4 new vendors.')),
            $this->guideRow(figure: translate('Growth rate'), formula: translate('New vendors compared with how many vendors you had at the end of the previous period. Example: 4 new vendors on top of 36 gives a growth rate of 11.1%.'), note: translate('It shows 0% when there were no vendors before your dates.')),
            $this->guideRow(figure: translate('Vendor payout requests pending'), formula: translate('Withdrawal requests from vendors that are still waiting for you to approve or deny them.'), note: translate('This shows today\'s figure and ignores the dates you picked.')),
            $this->guideRow(figure: translate('Vendor wallet balance'), formula: translate('The money all vendors together can withdraw right now from their wallets.'), note: translate('This shows today\'s figure and ignores the dates you picked.')),
            $this->guideRow(figure: translate('Total vendor sales'), formula: translate('What customers paid for orders from vendor stores in your dates, including auction sales. Your own in-house store is left out.'), note: translate('Canceled, failed and returned orders are not counted, and approved refunds are taken off.')),
            $this->guideRow(figure: translate('Average sales per vendor'), formula: translate('Total vendor sales shared equally among the vendors who sold something. Example: $900 of sales made by 3 vendors gives $300 per vendor.'), note: translate('Vendors with no sales in your dates are not part of the average.')),
            $this->guideRow(figure: translate('Sales growth'), formula: translate('How much total vendor sales went up or down against the previous period, as a percentage. Example: $1,200 now against $1,000 before is a growth of 20%.')),
            $this->guideRow(figure: translate('Top performing vendors'), formula: translate('The five vendors with the highest sales in your dates, with how many orders each one received.')),
            $this->guideRow(figure: translate('Vendor details'), formula: translate('Every vendor with their contact details and status. Total sales and last order cover only your dates and the module you picked.')),
        ]);
    }
}
