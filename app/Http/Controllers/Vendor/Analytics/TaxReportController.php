<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Exports\Analytics\VendorTaxReportExport;
use App\Http\Requests\Vendor\Analytics\TaxReportRequest;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderTaxAnalyticsService;
use App\Services\New\ShopService;
use App\Services\New\TaxReportService;
use App\Services\New\VendorTaxReportService;
use App\Traits\PdfGenerator;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TaxReportController extends AnalyticsBaseController
{
    use PdfGenerator;

    private const EARLIER_REPORT_PAGE_SIZE = 5;

    private const EARLIER_REPORT_PAGE_NAME = 'reports_page';

    private const DATE_FORMAT = 'Y-m-d';

    private const MONTH_START_FORMAT = 'Y-m-d';

    private const MONTH_START_DAY = '-01';

    private const MONTH_KEY_FORMAT = 'Y-m';

    private const ROUNDING_TOLERANCE = 0.005;

    private const TAX_ON_DELIVERY_CHARGE = 'tax_on_delivery_charge';

    private const NO_VALUE = '—';

    public function __construct(
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly OrderTaxAnalyticsService $orderTaxAnalyticsService,
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
        private readonly ShopService $shopService,
        private readonly VendorTaxReportService $vendorTaxReportService,
    ) {}

    public function index(TaxReportRequest $request): View
    {
        [$from, $to] = $request->dateRange();
        $module = $request->businessModule();
        $groupBy = $request->groupBy();
        $moduleOptions = $this->moduleOptions();
        $groupOptions = [OrderDetailAnalyticsService::TAX_GROUP_MONTH => translate('Month'), OrderDetailAnalyticsService::TAX_GROUP_CATEGORY => translate('Category')];
        $periodLabel = $this->periodLabel(start: $from, end: $to);
        $result = $request->isGenerating() ? $this->result(from: $from, to: $to, module: $module, groupBy: $groupBy) : null;
        $totals = $result['totals'] ?? null;
        unset($result['totals']);

        if ($result !== null) {
            $this->vendorTaxReportService->updateOrInsert(
                params: ['seller_id' => $this->sellerId(), 'from_date' => $from->format(self::DATE_FORMAT), 'to_date' => $to->format(self::DATE_FORMAT), 'business_module' => $module ?? AnalyticsPeriod::ALL_MODULES, 'group_by' => $groupBy],
                data: [],
            );
        }

        $earlierReports = $this->vendorTaxReportService->getList(dataLimit: self::EARLIER_REPORT_PAGE_SIZE, page: $request->validated(self::EARLIER_REPORT_PAGE_NAME), filters: ['seller_id' => $this->sellerId()])
            ->setPageName(self::EARLIER_REPORT_PAGE_NAME)
            ->withQueryString();

        return view('vendor-views.analytics.tax-report', [
            'guide' => $this->guide(breakdowns: $totals === null ? [] : $this->totalsBreakdowns(totals: $totals, caption: $periodLabel)),
            'pageTitle' => translate('Generate tax report'),
            'pageSubtitle' => translate('Pick a date range and module, then generate. Tax is summed from what is already stored on your settled orders, so no tax rate is needed.'),
            'form' => [
                'date_range_type' => $request->dateRangeType(),
                'from' => $from->format('Y-m-d'),
                'to' => $to->copy()->min(Carbon::now())->format('Y-m-d'),
                'business_module' => $module ?? AnalyticsPeriod::ALL_MODULES,
                'group_by' => $groupBy,
            ],
            'dateRangeTypes' => [TaxReportService::DATE_RANGE_THIS_FISCAL_YEAR => translate('This fiscal year'), TaxReportService::DATE_RANGE_CUSTOM => translate('Custom date')],
            'moduleOptions' => $moduleOptions,
            'hasModuleChoice' => $request->hasModuleChoice(),
            'groupOptions' => $groupOptions,
            'periodLabel' => $periodLabel,
            'reportLabel' => implode(' · ', [$periodLabel, $moduleOptions[$module ?? AnalyticsPeriod::ALL_MODULES] ?? '', translate('By :group', ['group' => $groupOptions[$groupBy]])]),
            'result' => $result,
            'earlierReports' => $earlierReports,
            'earlierReportRows' => $this->earlierReportRows(reports: $earlierReports->items(), moduleOptions: $moduleOptions, groupOptions: $groupOptions),
        ]);
    }

    public function destroy(int $id): RedirectResponse
    {
        $report = $this->vendorTaxReportService->findBy(params: ['id' => $id, 'seller_id' => $this->sellerId()]);

        abort_if($report === null, 404);

        $isShownOnPreviousPage = $this->isGeneratedOnPreviousPage(reportId: $report->id);

        $this->vendorTaxReportService->delete(id: $report->id);

        ToastMagic::success(translate('Report deleted'));

        return $isShownOnPreviousPage ? redirect()->route('vendor.analytics.tax-report') : back();
    }

    public function destroyAll(): RedirectResponse
    {
        $this->vendorTaxReportService->deleteBy(params: ['seller_id' => $this->sellerId()]);

        ToastMagic::success(translate('All reports deleted'));

        return redirect()->route('vendor.analytics.tax-report');
    }

    private function isGeneratedOnPreviousPage(int $reportId): bool
    {
        parse_str((string) parse_url(url()->previous(), PHP_URL_QUERY), $previousQuery);

        if (empty($previousQuery['generate'])) {
            return false;
        }

        $latestReport = $this->vendorTaxReportService->getList(dataLimit: 1, filters: ['seller_id' => $this->sellerId()])->first();

        return $latestReport?->id === $reportId;
    }

    public function exportPdf(TaxReportRequest $request): void
    {
        [$from, $to] = $request->dateRange();
        $module = $request->businessModule();
        $groupBy = $request->groupBy();
        $groupOptions = [OrderDetailAnalyticsService::TAX_GROUP_MONTH => translate('Month'), OrderDetailAnalyticsService::TAX_GROUP_CATEGORY => translate('Category')];

        $this->generatePdf(
            view: view('vendor-views.analytics.tax-report-pdf', [
                'result' => $this->result(from: $from, to: $to, module: $module, groupBy: $groupBy),
                'filters' => [
                    translate('Date range') => $this->periodLabel(start: $from, end: $to),
                    translate('Module') => $this->exportModuleLabel(module: $module),
                    translate('Group by') => $groupOptions[$groupBy],
                ],
            ]),
            filePrefix: 'tax_report_',
            filePostfix: $from->format(self::DATE_FORMAT).'_'.$to->format(self::DATE_FORMAT),
        );
    }

    private function earlierReportRows(array $reports, array $moduleOptions, array $groupOptions): array
    {
        return array_map(function (Model $report) use ($moduleOptions, $groupOptions): array {
            $module = $report->business_module === AnalyticsPeriod::ALL_MODULES ? null : $report->business_module;
            $parameters = $this->reportParameters(from: $report->from_date, to: $report->to_date, module: $module, groupBy: $report->group_by);

            return [
                'title' => $this->reportTitle(from: $report->from_date, to: $report->to_date, module: $report->business_module, groupBy: $report->group_by, moduleOptions: $moduleOptions, groupOptions: $groupOptions),
                'date_range' => $report->from_date->format('M d').' – '.$report->to_date->format('M d, Y'),
                'module' => $moduleOptions[$report->business_module] ?? $this->exportModuleLabel(module: $module),
                'group_by' => $groupOptions[$report->group_by] ?? $report->group_by,
                'generated_on' => $report->updated_at?->format('M d, Y'),
                'pdf_url' => route('vendor.analytics.tax-report.pdf', $parameters),
                'excel_url' => route('vendor.analytics.tax-report.export', $parameters),
                'delete_url' => route('vendor.analytics.tax-report.destroy', $report->id),
            ];
        }, $reports);
    }

    private function reportTitle(Carbon $from, Carbon $to, string $module, string $groupBy, array $moduleOptions, array $groupOptions): string
    {
        $isSameYear = $from->year === $to->year;
        $isWholeMonths = $from->isSameDay($from->copy()->startOfMonth()) && $to->isSameDay($to->copy()->endOfMonth());
        $months = $isSameYear && $isWholeMonths ? $to->month - $from->month + 1 : 0;
        $period = match (true) {
            $months === 12 => (string) $from->year,
            $months === 6 && $from->month === 1 => 'H1 '.$from->year,
            $months === 6 && $from->month === 7 => 'H2 '.$from->year,
            $months === 3 && $from->month % 3 === 1 => 'Q'.$from->quarter.' '.$from->year,
            default => $from->format('M d').' – '.$to->format('M d, Y'),
        };

        if ($module === AnalyticsPeriod::ALL_MODULES && $groupBy === OrderDetailAnalyticsService::TAX_GROUP_MONTH) {
            return translate(':period tax report', ['period' => $period]);
        }

        return $period.' · '.translate(':module by :group', ['module' => $moduleOptions[$module] ?? $module, 'group' => mb_strtolower($groupOptions[$groupBy] ?? $groupBy)]);
    }

    public function exportList(TaxReportRequest $request): BinaryFileResponse
    {
        [$from, $to] = $request->dateRange();
        $module = $request->businessModule();
        $groupBy = $request->groupBy();
        $result = $this->result(from: $from, to: $to, module: $module, groupBy: $groupBy);
        $groupOptions = [OrderDetailAnalyticsService::TAX_GROUP_MONTH => translate('Month'), OrderDetailAnalyticsService::TAX_GROUP_CATEGORY => translate('Category')];

        return Excel::download(new VendorTaxReportExport(
            title: $result['title'],
            columns: $result['columns'],
            rows: array_column($result['rows'], 'cells'),
            total: $result['rows'] === [] ? null : $result['total']['cells'],
            filters: [
                translate('Date range') => $this->periodLabel(start: $from, end: $to),
                translate('Module') => $this->exportModuleLabel(module: $module),
                translate('Group by') => $groupOptions[$groupBy],
            ],
        ), Analytics::VENDOR_TAX_REPORT);
    }

    private function moduleOptions(): array
    {
        $permitted = array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules(), array_flip(TaxReportRequest::MODULES));

        return [AnalyticsPeriod::ALL_MODULES => translate('All modules')] + $permitted;
    }

    private function result(Carbon $from, Carbon $to, ?string $module, string $groupBy): array
    {
        $sellerId = $this->sellerId();
        $shop = $this->shopService->findBy(params: ['seller_id' => $sellerId]);
        $settledRows = $this->settledRows(from: $from, to: $to, module: $module);
        $refunds = $this->orderDetailAnalyticsService->getAcceptedRefundLineTax(from: $from, to: $to, groupBy: $groupBy, businessModule: $module, sellerId: $sellerId);
        $settled = $this->settledTaxByMonth(from: $from, to: $to, rows: $settledRows);
        $totals = [
            'orders' => array_sum(array_column($settled, 'orders')),
            'sales' => array_sum(array_column($settled, 'sales')),
            'taxable_sales' => array_sum(array_column($settled, 'taxable_sales')),
            'collected' => array_sum(array_column($settled, 'tax')),
            'refunded' => array_sum(array_column($refunds, 'tax')),
        ];
        $totals['net'] = $totals['collected'] - $totals['refunded'];
        $rows = $groupBy === OrderDetailAnalyticsService::TAX_GROUP_CATEGORY
            ? $this->categoryRows(sales: $this->settledSalesByCategory(from: $from, to: $to, module: $module, settledRows: $settledRows), refunds: $refunds, totals: $totals)
            : $this->monthRows(settled: $settled, refunds: $refunds, taxLines: $this->taxLinesByMonth(settled: $settled, sellerId: $sellerId));

        return [
            'totals' => $totals,
            'cards' => [
                ['label' => translate('Total orders'), 'value' => number_format($totals['orders']), 'full_value' => number_format($totals['orders']), 'text_tone' => 'navy'],
                ['label' => translate('Total order amount'), 'value' => $this->kpiMoney(usdAmount: $totals['sales']), 'full_value' => $this->fullMoney(usdAmount: $totals['sales']), 'text_tone' => 'navy'],
                ['label' => translate('Total tax'), 'value' => $this->kpiMoney(usdAmount: $totals['collected']), 'full_value' => $this->fullMoney(usdAmount: $totals['collected']), 'text_tone' => 'navy', 'tone' => 'good', 'bar' => $this->sharePercent(part: $totals['collected'], total: max($totals['sales'], 0.000001))],
                ['label' => translate('Tax refunded'), 'value' => $this->kpiMoney(usdAmount: $totals['refunded']), 'full_value' => $this->fullMoney(usdAmount: $totals['refunded']), 'text_tone' => 'bad'],
                ['label' => translate('Net tax'), 'value' => $this->kpiMoney(usdAmount: $totals['net']), 'full_value' => $this->fullMoney(usdAmount: $totals['net']), 'text_tone' => 'good'],
            ],
            'title' => $groupBy === OrderDetailAnalyticsService::TAX_GROUP_CATEGORY ? translate('Tax report by category') : translate('Tax report by month'),
            'caption' => $shop?->name,
            'note' => $groupBy === OrderDetailAnalyticsService::TAX_GROUP_CATEGORY
                ? translate('Category rows use the item sales and tax stored on your settled orders. Delivery charges and tax recorded on the order rather than an item have their own row, so the total matches the summary.')
                : translate('Orders are counted in the month they were settled, the same as your VAT report.'),
            'columns' => [
                $groupBy === OrderDetailAnalyticsService::TAX_GROUP_CATEGORY ? translate('Category') : translate('Period'),
                translate('Total orders'),
                translate('Total order amount'),
                translate('Taxable sales'),
                translate('Tax collected'),
                translate('Tax refunded'),
                translate('Net tax'),
            ],
            'rows' => $rows,
            'total' => $this->rowCells(label: translate('Total'), orders: $totals['orders'], sales: $totals['sales'], taxableSales: $totals['taxable_sales'], collected: $totals['collected'], refunded: $totals['refunded']),
            'generatedAt' => translate('Generated :date · Sums the tax already stored on your orders', ['date' => Carbon::now()->format('d M Y')]),
            'export_url' => route('vendor.analytics.tax-report.export', $this->reportParameters(from: $from, to: $to, module: $module, groupBy: $groupBy)),
            'pdf_url' => route('vendor.analytics.tax-report.pdf', $this->reportParameters(from: $from, to: $to, module: $module, groupBy: $groupBy)),
        ];
    }

    private function reportParameters(Carbon $from, Carbon $to, ?string $module, string $groupBy): array
    {
        return [
            'date_range_type' => TaxReportService::DATE_RANGE_CUSTOM,
            'from' => $from->format(self::DATE_FORMAT),
            'to' => $to->format(self::DATE_FORMAT),
            'business_module' => $module ?? AnalyticsPeriod::ALL_MODULES,
            'group_by' => $groupBy,
        ];
    }

    private function settledRows(Carbon $from, Carbon $to, ?string $module): array
    {
        $event = $this->moduleFigures(period: ['start' => $from, 'end' => $to, 'previous_start' => $from, 'previous_end' => $to], module: $module, needsTax: true);

        return $this->settledTax(event: $event, period: ['start' => $from, 'end' => $to], module: $module)['current'];
    }

    private function settledSalesByCategory(Carbon $from, Carbon $to, ?string $module, array $settledRows): array
    {
        $taxedRows = array_filter($settledRows, fn (array $row): bool => $row['tax'] > 0);
        $sales = $this->categorySales(from: $from, to: $to, module: $module, settledRows: $settledRows);
        $taxedOrderSales = $this->categorySales(from: $from, to: $to, module: $module, settledRows: $taxedRows);

        foreach (array_keys($sales) as $categoryId) {
            $sales[$categoryId]['taxable_sales'] = $taxedOrderSales[$categoryId]['sales'] ?? 0.0;
        }

        return $sales;
    }

    private function categorySales(Carbon $from, Carbon $to, ?string $module, array $settledRows): array
    {
        if ($settledRows === []) {
            return [];
        }

        return $this->orderDetailAnalyticsService->getTaxableSalesBreakdown(
            from: $from,
            to: $to,
            groupBy: OrderDetailAnalyticsService::TAX_GROUP_CATEGORY,
            businessModule: $module,
            sellerId: $this->sellerId(),
            orderIds: array_values(array_unique(array_column($settledRows, 'order_id'))),
        );
    }

    private function settledTaxByMonth(Carbon $from, Carbon $to, array $rows): array
    {
        $months = array_fill_keys(array_keys($this->intervalBuckets(start: $from, end: $to, interval: AnalyticsPeriod::INTERVAL_MONTHLY)), ['orders' => 0, 'order_ids' => [], 'sales' => 0.0, 'taxable_sales' => 0.0, 'tax' => 0.0]);

        foreach ($rows as $row) {
            $month = Carbon::parse($row['settled_at'])->format(self::MONTH_KEY_FORMAT);

            if (! isset($months[$month])) {
                continue;
            }

            $months[$month]['orders']++;
            $months[$month]['order_ids'][] = $row['order_id'];
            $months[$month]['sales'] += $row['order_amount'];
            $months[$month]['taxable_sales'] += $row['tax'] > 0 ? $row['order_amount'] : 0.0;
            $months[$month]['tax'] += $row['tax'];
        }

        return $months;
    }

    private function monthRows(array $settled, array $refunds, array $taxLines): array
    {
        $rows = [];

        foreach ($settled as $month => $figures) {
            $rows[] = $this->rowCells(
                label: Carbon::createFromFormat(self::MONTH_START_FORMAT, $month.self::MONTH_START_DAY)->format('F Y'),
                orders: $figures['orders'],
                sales: $figures['sales'],
                taxableSales: $figures['taxable_sales'],
                collected: $figures['tax'],
                refunded: $refunds[$month]['tax'] ?? 0.0,
                breakdown: $taxLines[$month] ?? [],
            );
        }

        return $rows;
    }

    private function taxLinesByMonth(array $settled, int $sellerId): array
    {
        $linesByOrder = $this->orderTaxAnalyticsService->getTaxLinesByOrder(orderIds: array_values(array_unique(array_merge(...array_column($settled, 'order_ids')))), sellerId: $sellerId);
        $groupLabels = [self::TAX_ON_DELIVERY_CHARGE => translate('Tax on delivery charge')];
        $breakdown = [];

        foreach ($settled as $month => $figures) {
            $amounts = [];

            foreach (array_unique($figures['order_ids']) as $orderId) {
                foreach ($linesByOrder[$orderId] ?? [] as $line) {
                    $label = ($groupLabels[$line['tax_on']] ?? translate('Order tax')).' · '.$line['tax_name'];
                    $amounts[$label] = ($amounts[$label] ?? 0.0) + $line['tax'];
                }
            }

            $breakdown[$month] = array_map(fn (string $label, float $amount): string => $label.': '.$this->fullMoney(usdAmount: $amount), array_keys($amounts), $amounts);
        }

        return $breakdown;
    }

    private function categoryRows(array $sales, array $refunds, array $totals): array
    {
        $categoryIds = array_unique([...array_keys($sales), ...array_keys($refunds)]);
        usort($categoryIds, fn (int|string $first, int|string $second): int => ($sales[$second]['tax'] ?? 0) <=> ($sales[$first]['tax'] ?? 0));
        $names = $this->categoryAnalyticsService->getNamesByIds(ids: array_values(array_filter(array_map('intval', $categoryIds))));
        $rows = array_map(fn (int|string $categoryId): array => $this->rowCells(
            label: $names[(int) $categoryId] ?? translate('Uncategorized'),
            orders: $sales[$categoryId]['orders'] ?? 0,
            sales: $sales[$categoryId]['sales'] ?? 0.0,
            taxableSales: $sales[$categoryId]['taxable_sales'] ?? 0.0,
            collected: $sales[$categoryId]['tax'] ?? 0.0,
            refunded: $refunds[$categoryId]['tax'] ?? 0.0,
        ), $categoryIds);
        $orderLevel = [
            'sales' => $totals['sales'] - array_sum(array_column($sales, 'sales')),
            'taxable_sales' => $totals['taxable_sales'] - array_sum(array_column($sales, 'taxable_sales')),
            'collected' => $totals['collected'] - array_sum(array_column($sales, 'tax')),
            'refunded' => $totals['refunded'] - array_sum(array_column($refunds, 'tax')),
        ];

        if (max(array_map('abs', $orderLevel)) > self::ROUNDING_TOLERANCE) {
            $rows[] = $this->rowCells(label: translate('Delivery charges and order-level tax'), orders: null, sales: $orderLevel['sales'], taxableSales: $orderLevel['taxable_sales'], collected: $orderLevel['collected'], refunded: $orderLevel['refunded']);
        }

        return $rows;
    }

    private function rowCells(string $label, ?int $orders, float $sales, float $taxableSales, float $collected, float $refunded, array $breakdown = []): array
    {
        return [
            'breakdown' => $breakdown,
            'cells' => [
                $label,
                $orders === null ? self::NO_VALUE : number_format($orders),
                $this->fullMoney(usdAmount: $sales),
                $this->fullMoney(usdAmount: $taxableSales),
                $this->fullMoney(usdAmount: $collected),
                $this->fullMoney(usdAmount: $refunded),
                $this->fullMoney(usdAmount: $collected - $refunded),
            ],
        ];
    }

    private function totalsBreakdowns(array $totals, string $caption): array
    {
        return [
            $this->guideBreakdown(
                title: translate('How net tax is worked out'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Tax collected'), value: (float) $totals['collected'], operator: ''),
                    $this->guideLine(label: translate('Tax refunded'), value: (float) $totals['refunded'], operator: self::GUIDE_MINUS),
                ],
                totalLabel: translate('Net tax'),
                total: (float) $totals['net'],
            ),
            $this->guideBreakdown(
                title: translate('How the total order amount splits by tax'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Taxable sales'), value: (float) $totals['taxable_sales'], operator: ''),
                    $this->guideLine(label: translate('Non-taxed sales'), value: (float) ($totals['sales'] - $totals['taxable_sales'])),
                ],
                totalLabel: translate('Total order amount'),
                total: (float) $totals['sales'],
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total orders'), formula: translate('How many of your orders were settled in the dates you picked, POS sales included. An order is settled once it is delivered and its money has been paid out to you.'), note: translate('Online orders count in the month they were settled, POS sales in the month of the sale. Your Tax report page counts delivered orders instead, so it can show more until an order is paid out to you.')),
            $this->guideRow(figure: translate('Total order amount'), formula: translate('The full amount of those settled orders and POS sales. By category, it is the item sales of each category.')),
            $this->guideRow(figure: translate('Taxable sales'), formula: translate('The part of the total order amount that comes from orders carrying any tax. The rest was sold without tax.')),
            $this->guideRow(figure: translate('Total tax'), formula: translate('The tax already charged on those orders, added together. No tax rate is needed because the report uses the tax saved on each order. Rates on a month row lists it by tax name.')),
            $this->guideRow(figure: translate('Tax refunded'), formula: translate('Tax given back to customers on products whose refund was approved, counted on the day of approval.')),
            $this->guideRow(figure: translate('Net tax'), formula: translate('Tax collected minus tax refunded. Example: $200 collected and $15 refunded leave $185 net tax.')),
        ]);
    }
}
