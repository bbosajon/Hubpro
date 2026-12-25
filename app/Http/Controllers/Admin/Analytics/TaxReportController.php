<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Events\AnalyticsAuctionEntryFeeRequestedEvent;
use App\Events\AnalyticsCustomerTaxRequestedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Analytics\TaxReportRequest;
use App\Services\New\ShopService;
use App\Services\New\TaxReportService;
use App\Traits\AnalyticsPresentationTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Modules\TaxModule\app\Services\New\TaxService;

class TaxReportController extends Controller
{
    use AnalyticsPresentationTrait;

    private const VENDOR_PAGE_SIZE = 10;

    private const EXPORT_TYPE_EXCEL = 'excel';

    private const TAX_ON_DELIVERY_CHARGE = 'tax_on_delivery_charge';

    private const CUSTOMER_EXPORT_ROUTE = 'admin.report.auction.customer-wise-tax-export';

    public function __construct(
        private readonly TaxReportService $taxReportService,
        private readonly TaxService $taxService,
        private readonly ShopService $shopService,
    ) {}

    public function index(TaxReportRequest $request): View
    {
        $type = $request->reportType();
        [$from, $to] = $request->dateRange();
        $customerTax = $type === TaxReportRequest::TYPE_CUSTOMER ? $this->customerTax(request: $request) : null;
        $hasCustomerTax = Route::has(self::CUSTOMER_EXPORT_ROUTE);
        $periodLabel = $this->periodLabel(start: $from, end: $to);
        $hasAuctionEntryFee = $type === TaxReportRequest::TYPE_ADMIN && $this->isAuctionPermitted();
        $result = $request->isGenerating() ? $this->result(type: $type, request: $request, customerTax: $customerTax, periodLabel: $periodLabel) : null;

        return view('admin-views.analytics.tax-report', [
            'guide' => $this->guide(breakdowns: $result['breakdowns'] ?? []),
            'pageTitle' => translate('Generate tax report'),
            'pageSubtitle' => translate('Select the tax report type and required information to generate the report.'),
            'type' => $type,
            'tabs' => $this->tabs(hasCustomerTax: $hasCustomerTax),
            'form' => [
                'date_range_type' => $request->dateRangeType(),
                'from' => $from->format('Y-m-d'),
                'to' => $to->copy()->min(Carbon::now())->format('Y-m-d'),
                'calculate_tax_on' => $request->calculateTaxOn(),
                'tax_rate' => $request->taxRateIds(),
                'tax_on_order_commission' => $request->orderCommissionTaxIds(),
                'tax_on_delivery_charge_commission' => $request->deliveryChargeTaxIds(),
                'tax_on_entry_fee' => $request->entryFeeTaxIds(),
                'shop_id' => $request->validated('shop_id') ?? TaxReportRequest::SHOP_ALL,
                'customer_id' => $request->customerId(),
            ],
            'dateRangeTypes' => [TaxReportService::DATE_RANGE_THIS_FISCAL_YEAR => translate('This fiscal year'), TaxReportService::DATE_RANGE_CUSTOM => translate('Custom date')],
            'calculateOptions' => [TaxReportService::CALCULATE_ON_ALL_SOURCE => translate('Same tax for all income sources'), TaxReportService::CALCULATE_ON_INDIVIDUAL_SOURCE => translate('Different tax for each income source')],
            'taxOptions' => $type === TaxReportRequest::TYPE_ADMIN ? $this->taxOptions(businessModule: BusinessModule::RETAIL) : [],
            'hasAuctionEntryFee' => $hasAuctionEntryFee,
            'entryFeeTaxOptions' => $hasAuctionEntryFee ? $this->taxOptions(businessModule: BusinessModule::AUCTION) : [],
            'shopOptions' => $type === TaxReportRequest::TYPE_VENDOR ? $this->shopOptions() : [],
            'selectedShop' => $type === TaxReportRequest::TYPE_VENDOR ? $this->selectedShop(shopId: $request->shopId()) : null,
            'customerOptions' => $customerTax['customers'] ?? [],
            'periodLabel' => $periodLabel,
            'result' => $result,
        ]);
    }

    private function tabs(bool $hasCustomerTax): array
    {
        $tabs = [
            TaxReportRequest::TYPE_ADMIN => translate('Admin tax'),
            TaxReportRequest::TYPE_VENDOR => translate('Vendor tax'),
        ];

        if ($hasCustomerTax) {
            $tabs[TaxReportRequest::TYPE_CUSTOMER] = translate('Customer tax');
        }

        return array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'url' => route('admin.analytics.tax-report', ['type' => $key])], array_keys($tabs), $tabs);
    }

    private function taxOptions(string $businessModule): array
    {
        return $this->taxService->getList(dataLimit: 'all', filters: ['business_module' => $businessModule], sortBy: TaxService::SORT_OLDEST_ID)
            ->mapWithKeys(fn (Model $tax): array => [$tax->id => $tax->name.' '.rtrim(rtrim(number_format((float) $tax->tax_rate, 2), '0'), '.').'%'])
            ->all();
    }

    private function shopOptions(): array
    {
        $inHouse = getInHouseShopConfig();

        return [TaxReportRequest::SHOP_ALL => translate('All vendors and stores'), $inHouse->id => $inHouse->name];
    }

    private function selectedShop(?int $shopId): ?Model
    {
        return $shopId === null || $shopId === (int) getInHouseShopConfig()->id ? null : $this->shopService->find(id: $shopId);
    }

    private function customerTax(TaxReportRequest $request): ?array
    {
        [$from, $to] = $request->dateRange();
        $event = new AnalyticsCustomerTaxRequestedEvent(from: $from, to: $to, customerId: $request->customerId(), dates: $request->datesParameter());
        event($event);

        return $event->report;
    }

    private function result(string $type, TaxReportRequest $request, ?array $customerTax, string $periodLabel): ?array
    {
        return match ($type) {
            TaxReportRequest::TYPE_VENDOR => $this->vendorResult(request: $request, periodLabel: $periodLabel),
            TaxReportRequest::TYPE_CUSTOMER => $customerTax === null ? null : $this->customerResult(customerTax: $customerTax, periodLabel: $periodLabel),
            default => $this->adminResult(request: $request, periodLabel: $periodLabel),
        };
    }

    private function adminResult(TaxReportRequest $request, string $periodLabel): array
    {
        [$from, $to] = $request->dateRange();
        $taxes = $this->taxService->getList(dataLimit: 'all', filters: ['business_module' => BusinessModule::RETAIL, 'id' => $request->selectedTaxIds()], sortBy: TaxService::SORT_OLDEST_ID);
        $rates = $this->taxReportService->groupTaxRatesBySource(
            taxes: $taxes,
            calculateTaxOn: $request->calculateTaxOn(),
            taxRateIds: $request->taxRateIds(),
            orderCommissionTaxIds: $request->orderCommissionTaxIds(),
            deliveryChargeTaxIds: $request->deliveryChargeTaxIds(),
        );
        $rows = $this->taxReportService->getAdminTaxSummary(from: $from, to: $to, sourceTaxRates: $rates);
        $labels = [
            TaxReportService::SOURCE_ADMIN_COMMISSION => translate('Admin commission'),
            TaxReportService::SOURCE_DELIVERY_CHARGE => translate('Delivery charge'),
            TaxReportService::SOURCE_AUCTION_ENTRY_FEE => translate('Auction entry fee'),
        ];
        $exportQuery = array_filter([
            'date_range_type' => $request->dateRangeType() === TaxReportService::DATE_RANGE_CUSTOM ? TaxReportService::DATE_RANGE_CUSTOM : TaxReportService::DATE_RANGE_THIS_FISCAL_YEAR,
            'dates' => $request->datesParameter(),
            'calculate_tax_on' => $request->calculateTaxOn(),
            'tax_rate' => $request->taxRateIds(),
            'tax_on_order_commission' => $request->orderCommissionTaxIds(),
            'tax_on_delivery_charge_commission' => $request->deliveryChargeTaxIds(),
            'export_type' => self::EXPORT_TYPE_EXCEL,
        ]);
        $links = array_map(fn (array $row): array => [
            'details_url' => route('admin.report.retail.get-tax-details', $exportQuery + ['source' => $row['type'], 'totalTaxAmount' => $row['total_tax_amount']]),
            'export_url' => route('admin.report.retail.get-tax-details-export', $exportQuery + ['source' => $row['type']]),
        ], $rows);
        $entryFee = $this->auctionEntryFee(from: $from, to: $to, exportQuery: $exportQuery, entryFeeTaxIds: $request->entryFeeTaxIds());

        if ($entryFee !== null) {
            $entryFeeTaxes = $this->taxService->getList(dataLimit: 'all', filters: ['business_module' => BusinessModule::AUCTION, 'id' => $request->entryFeeTaxIds()], sortBy: TaxService::SORT_OLDEST_ID);
            $rows[] = $this->taxReportService->buildSourceTaxRow(source: TaxReportService::SOURCE_AUCTION_ENTRY_FEE, amount: $entryFee['amount'], taxRates: $entryFeeTaxes);
            $links[] = ['details_url' => $entryFee['details_url'], 'export_url' => $entryFee['export_url']];
        }

        $totalIncome = array_sum(array_column($rows, 'amount'));
        $totalTax = array_sum(array_column($rows, 'total_tax_amount'));

        return [
            'title' => translate('Admin tax report'),
            'caption' => translate('Tax on admin income for the selected period'),
            'cards' => [
                ['label' => translate('Total income'), 'value' => $this->kpiMoney(usdAmount: $totalIncome), 'full_value' => $this->fullMoney(usdAmount: $totalIncome)],
                ['label' => translate('Total tax'), 'value' => $this->kpiMoney(usdAmount: $totalTax), 'full_value' => $this->fullMoney(usdAmount: $totalTax), 'tone' => 'good', 'bar' => $this->sharePercent(part: $totalTax, total: max($totalIncome, 0.000001))],
            ],
            'columns' => [translate('Income source'), translate('Total income'), translate('Tax amount')],
            'rows' => array_map(fn (array $row, array $link): array => [
                'cells' => [$labels[$row['type']] ?? $row['type'], $this->fullMoney(usdAmount: $row['amount']), $this->fullMoney(usdAmount: $row['total_tax_amount'])],
                'breakdown' => array_map(fn (array $tax): string => $tax['name'].' ('.$tax['tax_rate'].'%): '.$this->fullMoney(usdAmount: $tax['applicable_amount']), $row['taxes']),
                'details_url' => $link['details_url'],
                'export_url' => $link['export_url'],
            ], $rows, $links),
            'export_url' => route('admin.report.retail.admin-tax-report-export', $exportQuery),
            'note' => $request->selectedTaxIds() === [] ? translate('Select at least one tax rate to calculate tax on admin income.') : null,
            'breakdowns' => $this->adminBreakdowns(rows: $rows, labels: $labels, totalIncome: $totalIncome, totalTax: $totalTax, periodLabel: $periodLabel),
        ];
    }

    private function isAuctionPermitted(): bool
    {
        return isset(businessModuleManager()->permittedBusinessModules()[BusinessModule::AUCTION]);
    }

    private function auctionEntryFee(Carbon $from, Carbon $to, array $exportQuery, array $entryFeeTaxIds): ?array
    {
        if (! $this->isAuctionPermitted()) {
            return null;
        }

        $event = new AnalyticsAuctionEntryFeeRequestedEvent(
            from: $from,
            to: $to,
            reportQuery: array_intersect_key($exportQuery, array_flip(['date_range_type', 'dates', 'calculate_tax_on', 'export_type'])) + array_filter(['tax_on_entry_fee' => $entryFeeTaxIds]),
        );
        event($event);

        return $event->entryFee;
    }

    private function adminBreakdowns(array $rows, array $labels, float $totalIncome, float $totalTax, string $periodLabel): array
    {
        $incomeLines = [];
        $taxLines = [];
        $breakdowns = [];

        foreach ($rows as $row) {
            $label = $labels[$row['type']] ?? $row['type'];
            $incomeLines[] = $this->guideLine(label: $label, value: (float) $row['amount'], operator: $incomeLines === [] ? '' : self::GUIDE_PLUS);
            $taxLines[] = $this->guideLine(label: $label, value: (float) $row['total_tax_amount'], operator: $taxLines === [] ? '' : self::GUIDE_PLUS);

            if ($row['taxes'] === []) {
                continue;
            }

            $rateLines = array_map(fn (array $tax, int $index): ?array => $this->guideLine(
                label: $tax['name'].' ('.$tax['tax_rate'].'%) × '.$this->fullMoney(usdAmount: (float) $row['amount']),
                value: (float) $tax['applicable_amount'],
                operator: $index === 0 ? '' : self::GUIDE_PLUS,
            ), $row['taxes'], array_keys($row['taxes']));
            $breakdowns[] = $this->guideBreakdown(title: translate('How tax on :source is worked out', ['source' => $label]), caption: $periodLabel, lines: $rateLines, totalLabel: translate('Tax amount'), total: (float) $row['total_tax_amount']);
        }

        array_unshift(
            $breakdowns,
            $this->guideBreakdown(title: translate('How total income is made up'), caption: $periodLabel, lines: $incomeLines, totalLabel: translate('Total income'), total: $totalIncome),
            $this->guideBreakdown(title: translate('How total tax is made up'), caption: $periodLabel, lines: $taxLines, totalLabel: translate('Total tax'), total: $totalTax),
        );

        return $breakdowns;
    }

    private function vendorResult(TaxReportRequest $request, string $periodLabel): array
    {
        [$from, $to] = $request->dateRange();
        $summary = $this->taxReportService->getVendorTaxSummary(from: $from, to: $to, shopId: $request->shopId());
        $list = $this->taxReportService->getVendorTaxShopList(from: $from, to: $to, shopId: $request->shopId(), searchValue: $request->searchValue(), dataLimit: self::VENDOR_PAGE_SIZE, page: $request->validated('page'))->withQueryString();
        $shopIds = $list->getCollection()->pluck('shop_id')->filter()->values()->all();
        $inHouse = getInHouseShopConfig();
        $names = [$inHouse->id => $inHouse->name] + $this->shopService->getList(dataLimit: 'all', filters: ['id' => $shopIds])->pluck('name', 'id')->all();
        $breakdown = $this->taxReportService->getVendorTaxBreakdownByShop(from: $from, to: $to, shopIds: $shopIds);
        $exportQuery = array_filter(['dates' => $request->datesParameter(), 'shop_id' => $request->shopId(), 'export_type' => self::EXPORT_TYPE_EXCEL]);

        return [
            'title' => translate('Vendor tax report'),
            'caption' => translate('Tax collected by each store on delivered orders'),
            'cards' => [
                ['label' => translate('Total orders'), 'value' => number_format($summary['total_orders']), 'tone' => 'navy', 'bar' => 100],
                ['label' => translate('Total order amount'), 'value' => $this->kpiMoney(usdAmount: $summary['total_order_amount']), 'full_value' => $this->fullMoney(usdAmount: $summary['total_order_amount']), 'tone' => 'navy', 'bar' => 100],
                ['label' => translate('Total tax'), 'value' => $this->kpiMoney(usdAmount: $summary['total_tax']), 'full_value' => $this->fullMoney(usdAmount: $summary['total_tax']), 'tone' => 'good', 'bar' => $this->sharePercent(part: $summary['total_tax'], total: max($summary['total_order_amount'], 0.000001))],
            ],
            'columns' => [translate('Vendor or store'), translate('Total orders'), translate('Total order amount'), translate('Tax amount')],
            'rows' => $list->getCollection()->map(fn (array $row): array => [
                'cells' => [$names[$row['shop_id']] ?? translate('Removed store'), number_format((int) $row['total_orders']), $this->fullMoney(usdAmount: (float) $row['total_order_amount']), $this->fullMoney(usdAmount: (float) $row['total_tax'])],
                'breakdown' => $this->vendorBreakdown(groups: $breakdown[$row['shop_id']] ?? []),
                'export_url' => $row['shop_id'] === null ? null : route('admin.report.retail.vendor-tax-export', ['dates' => $request->datesParameter(), 'shop_id' => $row['shop_id'], 'export_type' => self::EXPORT_TYPE_EXCEL]),
            ])->all(),
            'paginator' => $list,
            'search' => [
                'url' => route('admin.analytics.tax-report'),
                'value' => $request->searchValue(),
                'hidden' => array_filter([
                    'type' => TaxReportRequest::TYPE_VENDOR,
                    'generate' => 1,
                    'date_range_type' => $request->dateRangeType(),
                    'from' => $request->validated('from'),
                    'to' => $request->validated('to'),
                    'shop_id' => $request->validated('shop_id'),
                ], fn (mixed $value): bool => $value !== null && $value !== ''),
            ],
            'export_url' => route('admin.report.retail.vendor-wise-tax-export', $exportQuery),
            'note' => null,
            'breakdowns' => $this->vendorBreakdowns(rows: $list->getCollection()->all(), names: $names, summary: $summary, periodLabel: $periodLabel),
        ];
    }

    private function vendorBreakdowns(array $rows, array $names, array $summary, string $periodLabel): array
    {
        $metrics = [
            'total_tax' => [translate('How total tax is made up'), translate('Total tax')],
            'total_order_amount' => [translate('How the total order amount is made up'), translate('Total order amount')],
        ];
        $breakdowns = [];

        foreach ($metrics as $key => [$title, $totalLabel]) {
            $lines = [];

            foreach ($rows as $row) {
                $lines[] = $this->guideLine(label: $names[$row['shop_id']] ?? translate('Removed store'), value: (float) $row[$key], operator: $lines === [] ? '' : self::GUIDE_PLUS);
            }

            $lines[] = $this->guideRemainder(label: translate('Other stores'), total: (float) $summary[$key], sumOfParts: (float) array_sum(array_column($rows, $key)));
            $breakdowns[] = $this->guideBreakdown(title: $title, caption: $periodLabel, lines: $lines, totalLabel: $totalLabel, total: (float) $summary[$key]);
        }

        return $breakdowns;
    }

    private function vendorBreakdown(array $groups): array
    {
        $groupLabels = [self::TAX_ON_DELIVERY_CHARGE => translate('Tax on delivery charge')];
        $lines = [];

        foreach ($groups as $taxOn => $taxes) {
            foreach ($taxes as $name => $amount) {
                $lines[] = ($groupLabels[$taxOn] ?? translate('Order tax')).' · '.$name.': '.$this->fullMoney(usdAmount: (float) $amount);
            }
        }

        return $lines;
    }

    private function customerResult(array $customerTax, string $periodLabel): array
    {
        $totals = $customerTax['totals'];

        return [
            'title' => translate('Customer tax report'),
            'caption' => translate('Tax paid by customers on auction claims'),
            'cards' => [
                ['label' => translate('Total orders'), 'value' => number_format($totals['orders']), 'tone' => 'navy', 'bar' => 100],
                ['label' => translate('Total order amount'), 'value' => $this->kpiMoney(usdAmount: $totals['order_amount']), 'full_value' => $this->fullMoney(usdAmount: $totals['order_amount']), 'tone' => 'navy', 'bar' => 100],
                ['label' => translate('Total tax'), 'value' => $this->kpiMoney(usdAmount: $totals['tax']), 'full_value' => $this->fullMoney(usdAmount: $totals['tax']), 'tone' => 'good', 'bar' => $this->sharePercent(part: $totals['tax'], total: max($totals['order_amount'], 0.000001))],
            ],
            'columns' => [translate('Customer'), translate('Total orders'), translate('Total order amount'), translate('Tax amount')],
            'rows' => array_map(fn (array $row): array => [
                'cells' => [$row['customer'], number_format($row['orders']), $this->fullMoney(usdAmount: $row['order_amount']), $this->fullMoney(usdAmount: $row['tax'])],
                'breakdown' => [],
                'export_url' => null,
            ], $customerTax['rows']),
            'export_url' => $customerTax['export_url'],
            'note' => null,
            'breakdowns' => $this->customerBreakdowns(rows: $customerTax['rows'], totals: $totals, periodLabel: $periodLabel),
        ];
    }

    private function customerBreakdowns(array $rows, array $totals, string $periodLabel): array
    {
        $lines = [];

        foreach ($rows as $row) {
            $lines[] = $this->guideLine(label: (string) $row['customer'], value: (float) $row['tax'], operator: $lines === [] ? '' : self::GUIDE_PLUS);
        }

        $lines[] = $this->guideRemainder(label: translate('Other customers'), total: (float) $totals['tax'], sumOfParts: (float) array_sum(array_column($rows, 'tax')));

        return [$this->guideBreakdown(title: translate('How total tax is made up'), caption: $periodLabel, lines: $lines, totalLabel: translate('Total tax'), total: (float) $totals['tax'])];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Admin tax report'), formula: translate('Works out the tax owed on what the marketplace earned: the commission taken from vendor sales and the delivery charges you collected yourself. You pick the tax rates, and each rate is applied to that income. Example: $2,000 commission at 5% gives $100 tax.'), note: translate('Only delivered orders whose money has been paid out are counted, on the day they were paid out. Delivery charges count only when your in-house team handled the delivery.')),
            $this->guideRow(figure: translate('Total income'), formula: translate('Commission plus delivery charges from those paid-out orders, before any tax.')),
            $this->guideRow(figure: translate('Vendor tax report'), formula: translate('For each store, the number of delivered and paid-out orders, what they were worth and the tax that was charged on them. Example: a store with 3 orders of $100 that each carried $5 tax shows $300 and $15.')),
            $this->guideRow(figure: translate('Total orders'), formula: translate('How many orders are included in the report.')),
            $this->guideRow(figure: translate('Total order amount'), formula: translate('What customers paid for those orders, added together.')),
            $this->guideRow(figure: translate('Total tax'), formula: translate('All tax in the report added together. The bar shows it as a share of the total income or order amount.')),
            $this->guideRow(figure: translate('Customer tax report'), formula: translate('VAT that winning bidders paid when they claimed auction items, shown per customer.'), modules: [BusinessModule::AUCTION]),
        ]);
    }
}
