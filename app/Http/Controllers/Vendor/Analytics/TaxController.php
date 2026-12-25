<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Http\Requests\Vendor\Report\Vat\FilterRequest as VatFilterRequest;
use App\Services\New\Analytics\Vendor\VendorTaxReportBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

class TaxController extends AnalyticsBaseController
{
    private const DETAIL_PAGE_SIZE = 10;

    private const TOP_TAX_ROW_LIMIT = 4;

    private const TREND_COLOR = '#3b82f5';

    private const EXPORT_DATE_FORMAT = 'm/d/Y';

    private const EXPORT_DATE_SEPARATOR = ' - ';

    private const ORDER_DETAIL_ROUTES = [BusinessModule::RETAIL => 'vendor.retail.orders.details', BusinessModule::WHOLESALE => 'vendor.wholesale.orders.details'];

    private const TAX_TYPE_TONES = [VendorTaxReportBuilder::TYPE_ADDED_AT_CHECKOUT => 'blue', VendorTaxReportBuilder::TYPE_INCLUDED_IN_PRICE => 'violet'];

    public function __construct(
        private readonly VendorTaxReportBuilder $taxReportBuilder,
    ) {}

    private function pageSubtitle(?string $module, bool $hasPosSales): string
    {
        return match ($module) {
            BusinessModule::RETAIL => $hasPosSales ? translate('Tax on your delivered retail orders and POS sales') : translate('Tax on your delivered retail orders'),
            BusinessModule::WHOLESALE => translate('Tax on your delivered wholesale orders'),
            BusinessModule::AUCTION => translate('Tax on your claimed auctions'),
            default => $hasPosSales ? translate('Tax on your delivered orders and POS sales across modules') : translate('Tax on your delivered orders across modules'),
        };
    }

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        ['delivered' => $delivered, 'collected' => $collected] = $this->taxReportBuilder->periodFigures(sellerId: $this->sellerId(), period: $period, module: $module);
        $modules = $module === null ? array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules())) : [$module];
        $orders = $this->taxedOrderPage(rows: $delivered['current'], searchValue: $request->validated('search'), sortBy: $request->validated('sort'), direction: $request->sortDirection(), page: (int) ($request->validated('page') ?? 1));
        $taxTypeTotals = $this->taxReportBuilder->taxTypeTotals(sellerId: $this->sellerId(), period: $period, module: $module, rows: $delivered['current'], collected: $collected);
        $categoryFigures = $this->taxReportBuilder->categoryTax(sellerId: $this->sellerId(), period: $period, module: $module, delivered: $delivered, collected: $collected);

        return view('vendor-views.analytics.tax', [
            'guide' => $this->guide(breakdowns: $this->taxBreakdowns(modules: $modules, collected: $collected['current'], deliveredSales: $this->taxReportBuilder->salesSplit(rows: $delivered['current']), taxTypeTotals: $taxTypeTotals, caption: $period['label'])),
            'pageTitle' => translate('Tax report'),
            'pageSubtitle' => $this->pageSubtitle(module: $module, hasPosSales: $this->taxReportBuilder->hasPosSales(rows: $delivered['current'])),
            'filterUrl' => route('vendor.analytics.tax'),
            'actionLink' => ['url' => route('vendor.analytics.tax-report'), 'label' => translate('Generate tax report')],
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'summary' => $this->summary(collected: $collected, delivered: $delivered),
            'moduleTax' => $this->moduleTax(modules: $modules, collected: $collected),
            'trend' => $this->trend(period: $period, delivered: $delivered),
            'taxType' => $this->taxType(totals: $taxTypeTotals),
            'categoryTax' => $this->categoryTax(categoryTax: $categoryFigures),
            'setupTypeTax' => $this->setupTypeTax(period: $period, module: $module, delivered: $delivered, collected: $collected),
            'topItems' => $this->topItems(period: $period, module: $module, delivered: $delivered),
            'topCategories' => $this->topCategories(rows: $categoryFigures['rows']),
            'sortLinks' => $this->sortLinks(request: $request),
            'returns' => $this->returns(period: $period, module: $module),
            'orders' => $orders,
            'orderRows' => $this->orderRows(orders: $orders),
            'vatExportUrl' => route('vendor.report.retail.get-vat-report-export', [
                'dates' => $period['start']->format(self::EXPORT_DATE_FORMAT).self::EXPORT_DATE_SEPARATOR.$period['end']->format(self::EXPORT_DATE_FORMAT),
                'export_type' => VatFilterRequest::EXPORT_EXCEL,
            ]),
        ]);
    }

    private function taxedOrderPage(array $rows, ?string $searchValue, ?string $sortBy, string $direction, int $page): LengthAwarePaginator
    {
        $taxed = $this->taxReportBuilder->sortTaxedRows(rows: $this->taxReportBuilder->taxedRows(rows: $rows, searchValue: $searchValue), sortBy: $sortBy, direction: $direction);

        return (new Paginator(
            items: array_map(fn (array $row): object => (object) $row, array_slice($taxed, ($page - 1) * self::DETAIL_PAGE_SIZE, self::DETAIL_PAGE_SIZE)),
            total: count($taxed),
            perPage: self::DETAIL_PAGE_SIZE,
            currentPage: $page,
            options: ['path' => route('vendor.analytics.tax')],
        ))->withQueryString();
    }

    private function summary(array $collected, array $delivered): array
    {
        return array_map(fn (array $card): array => [
            'label' => $card['label'],
            'value' => $card['is_money'] ? $this->kpiMoney(usdAmount: $card['value']) : number_format($card['value']),
            'full_value' => $card['is_money'] ? $this->fullMoney(usdAmount: $card['value']) : number_format($card['value']),
            'tone' => $card['tone'],
            'growth' => $card['growth'],
            'note' => $card['note'],
        ], $this->taxReportBuilder->summaryCards(collected: $collected, delivered: $delivered));
    }

    private function moduleTax(array $modules, array $collected): array
    {
        $total = array_sum(array_map(fn (string $key): float => $collected['current']['modules'][$key] ?? 0.0, $modules));

        return [
            'total' => $this->cardMoney(usdAmount: $total),
            'full_total' => $this->fullMoney(usdAmount: $total),
            'rows' => array_map(fn (string $key): array => [
                'key' => $key,
                'label' => $this->moduleLabels()[$key] ?? $key,
                'value' => $this->cardMoney(usdAmount: $collected['current']['modules'][$key] ?? 0.0),
                'full_value' => $this->fullMoney(usdAmount: $collected['current']['modules'][$key] ?? 0.0),
                'share' => $this->sharePercent(part: $collected['current']['modules'][$key] ?? 0.0, total: $total),
                'growth' => $this->growthBadge(current: $collected['current']['modules'][$key] ?? 0.0, previous: $collected['previous']['modules'][$key] ?? 0.0),
            ], $modules),
        ];
    }

    private function trend(array $period, array $delivered): array
    {
        $bucketTax = function (array $rows) use ($period): array {
            $buckets = [];

            foreach ($rows as $row) {
                $bucket = $this->intervalKey(date: Carbon::parse($row['counted_at']), interval: $period['interval']);
                $buckets[$bucket] = ($buckets[$bucket] ?? 0.0) + $row['tax'];
            }

            return $buckets;
        };
        $compared = $this->compareSeries(period: $period, current: $bucketTax($delivered['current']), previous: $bucketTax($delivered['previous']), value: fn (?float $tax): float => $this->chartMoney(usdAmount: $tax ?? 0.0));

        return [
            'type' => 'area',
            'tab' => 'tax',
            'labels' => $compared['labels'],
            'series' => ['tax' => ['current' => $compared['current'], 'previous' => $compared['previous']]],
            'money' => ['tax' => true],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'color' => self::TREND_COLOR,
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function taxType(array $totals): array
    {
        $taxType = $this->taxReportBuilder->taxType(totals: $totals);

        return [
            'total' => $this->compactMoney(usdAmount: $taxType['total']),
            'rows' => array_map(fn (array $row): array => [
                'label' => $row['label'],
                'tone' => $row['tone'],
                'value' => $this->compactMoney(usdAmount: $row['amount']),
                'share' => $row['share'],
            ], $taxType['rows']),
        ];
    }

    private function categoryTax(array $categoryTax): array
    {
        return [
            'total' => $this->compactMoney(usdAmount: $categoryTax['total']),
            'rows' => array_map(fn (array $row): array => [
                'name' => $row['name'],
                'rate' => $row['rate'],
                'value' => $this->compactMoney(usdAmount: $row['amount']),
                'share' => $row['share'],
                'growth' => $row['growth'],
            ], $categoryTax['rows']),
        ];
    }

    private function setupTypeTax(array $period, ?string $module, array $delivered, array $collected): array
    {
        $setupTypeTax = $this->taxReportBuilder->setupTypeTax(sellerId: $this->sellerId(), period: $period, module: $module, delivered: $delivered, collected: $collected);

        return [
            'total' => $this->compactMoney(usdAmount: $setupTypeTax['total']),
            'full_total' => $this->fullMoney(usdAmount: $setupTypeTax['total']),
            'growth' => $setupTypeTax['growth'],
            'rows' => array_map(fn (array $row): array => [
                'key' => $row['key'],
                'label' => $row['label'],
                'value' => $this->compactMoney(usdAmount: $row['amount']),
                'full_value' => $this->fullMoney(usdAmount: $row['amount']),
            ], $setupTypeTax['rows']),
        ];
    }

    private function topItems(array $period, ?string $module, array $delivered): array
    {
        return $this->topTaxRows(rows: $this->taxReportBuilder->topTaxedItems(sellerId: $this->sellerId(), period: $period, module: $module, delivered: $delivered, limit: self::TOP_TAX_ROW_LIMIT));
    }

    private function topCategories(array $rows): array
    {
        return $this->topTaxRows(rows: $this->taxReportBuilder->topTaxedCategories(rows: $rows, limit: self::TOP_TAX_ROW_LIMIT));
    }

    private function topTaxRows(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'value' => $this->compactMoney(usdAmount: $row['amount']),
            'full_value' => $this->fullMoney(usdAmount: $row['amount']),
            'image' => $row['image'],
        ], $rows);
    }

    private function sortLinks(FilterRequest $request): array
    {
        $links = [];

        foreach (VendorTaxReportBuilder::ORDER_SORT_COLUMNS as $column) {
            $isActive = $request->validated('sort') === $column || ($request->validated('sort') === null && $column === VendorTaxReportBuilder::ORDER_SORT_DATE);
            $direction = $isActive && $request->sortDirection() === AnalyticsPeriod::SORT_DESC ? AnalyticsPeriod::SORT_ASC : AnalyticsPeriod::SORT_DESC;
            $links[$column] = [
                'url' => route('vendor.analytics.tax', array_merge($request->query(), ['sort' => $column, 'direction' => $direction, 'page' => 1])),
                'active' => $isActive,
                'direction' => $isActive ? $request->sortDirection() : null,
            ];
        }

        return $links;
    }

    private function returns(array $period, ?string $module): array
    {
        $returns = $this->taxReportBuilder->returns(sellerId: $this->sellerId(), period: $period, module: $module);

        return [
            'tax' => $this->compactMoney(usdAmount: $returns['tax']),
            'full_tax' => $this->fullMoney(usdAmount: $returns['tax']),
            'products' => number_format($returns['products']),
            'growth' => $returns['growth'],
            'module' => $returns['module'],
        ];
    }

    private function orderRows(LengthAwarePaginator $orders): array
    {
        $rows = $orders->getCollection()->map(fn (object $row): array => (array) $row)->all();

        return array_map(function (array $row): array {
            $detailRoute = self::ORDER_DETAIL_ROUTES[$row['business_module']] ?? null;

            return [
                'id' => $row['order_id'],
                'url' => $detailRoute !== null && Route::has($detailRoute) ? route($detailRoute, ['id' => $row['order_id']]) : null,
                'date' => $row['date'],
                'module' => $row['business_module'],
                'module_label' => $row['module_label'],
                'order_amount' => $this->fullMoney(usdAmount: $row['order_amount']),
                'taxable_amount' => $this->fullMoney(usdAmount: $row['taxable_amount']),
                'tax' => $this->fullMoney(usdAmount: $row['tax']),
                'basis_label' => $row['tax_basis_label'],
                'type_label' => $row['tax_type_label'],
                'type_tone' => self::TAX_TYPE_TONES[$row['tax_type']] ?? 'neutral',
            ];
        }, $this->taxReportBuilder->orderRows(rows: $rows));
    }

    private function taxBreakdowns(array $modules, array $collected, array $deliveredSales, array $taxTypeTotals, string $caption): array
    {
        $moduleLines = [];

        foreach (array_replace(array_fill_keys($modules, 0.0), $collected['modules']) as $key => $tax) {
            $moduleLines[] = $this->guideLine(label: $this->moduleLabels()[$key] ?? translate('Other modules'), value: (float) $tax, operator: $moduleLines === [] ? '' : self::GUIDE_PLUS);
        }

        $taxable = (float) $deliveredSales['taxable_sales'];
        $sales = (float) $deliveredSales['sales'];

        return [
            $this->guideBreakdown(
                title: translate('How tax collected is made up'),
                caption: $caption,
                lines: $moduleLines,
                totalLabel: translate('Tax collected'),
                total: (float) $collected['total'],
                isModuleComparison: true,
            ),
            $this->guideBreakdown(
                title: translate('How delivered sales split by tax'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Taxable sales'), value: $taxable, operator: ''),
                    $this->guideLine(label: translate('Non-taxed sales'), value: $sales - $taxable),
                ],
                totalLabel: translate('Delivered sales'),
                total: $sales,
            ),
            $this->guideBreakdown(
                title: translate('How tax on items is charged'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Added at checkout'), value: (float) $taxTypeTotals['added_tax'], operator: ''),
                    $this->guideLine(label: translate('Included in price'), value: (float) $taxTypeTotals['included_tax']),
                    $this->guideRemainder(label: translate('Other item tax'), total: (float) $taxTypeTotals['tax'], sumOfParts: (float) $taxTypeTotals['added_tax'] + (float) $taxTypeTotals['included_tax']),
                ],
                totalLabel: translate('Tax on items'),
                total: (float) $taxTypeTotals['tax'],
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Tax collected'), formula: translate('All tax charged on your delivered orders in the dates you picked, the same rule the admin Tax overview uses for vendor tax. Example: two delivered orders carrying $4 and $6 tax give $10 tax collected.'), note: translate('Tax is counted on the day it was charged, and only for orders that are now delivered. Canceled, returned and undelivered orders are left out. Your Generate tax report and VAT export count settled orders instead, so they can show less until an order is paid out to you.')),
            $this->guideRow(figure: translate('Taxable sales'), formula: translate('The full amount of the delivered orders that carried any tax.')),
            $this->guideRow(figure: translate('Non-taxed sales'), formula: translate('The full amount of the delivered orders that carried no tax. Taxable sales plus non-taxed sales make up all your delivered sales.')),
            $this->guideRow(figure: translate('Orders with tax'), formula: translate('How many delivered orders carried tax, and their share of all your delivered orders.')),
            $this->guideRow(figure: translate('Tax by module'), formula: translate('Tax collected split by where you sold: retail, wholesale or auction. The percentage is each module\'s share of the total.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Tax trend'), formula: translate('Tax on delivered orders for each day, week or month of your dates.')),
            $this->guideRow(figure: translate('Total tax'), formula: translate('Tax on the same delivered orders, grouped by how the tax was set up: per product, per category or per order. Tax on delivery charges is left out here.'), note: translate('Other tax is tax on those orders that is not linked to any product. Auction claim tax is the VAT on your auction items.')),
            $this->guideRow(figure: translate('Top items by tax'), formula: translate('Your products that brought in the most tax on delivered orders.')),
            $this->guideRow(figure: translate('Top categories by tax'), formula: translate('Your categories that brought in the most tax on delivered orders.')),
            $this->guideRow(figure: translate('Tax refunded'), formula: translate('Tax given back to customers on products whose refund was approved, counted on the day of approval. Example: refunding a $50 item that carried $5 tax adds $5 here.')),
            $this->guideRow(figure: translate('Tax type'), formula: translate('How the tax was set up for the order: item wise, category wise or order wise. Below it, added at checkout means the tax was added on top of the price, and included in price means the price already had the tax inside it. Example: a $100 item with 10% tax costs $110 when added at checkout, or $100 with about $9.09 tax inside when included.')),
        ]);
    }
}
