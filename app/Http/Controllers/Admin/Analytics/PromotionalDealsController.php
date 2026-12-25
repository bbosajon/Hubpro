<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Exports\Analytics\PromotionalDealsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PromotionalDealsController extends PromotionBaseController
{
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'promotional-deals';

    private const DETAIL_PAGE_SIZE = 10;

    private const CLEARANCE_TOP_PRODUCTS = 5;

    private const EXPORT_ROW_LIMIT = 100000;

    private const TYPE_TONES = [self::TYPE_FLASH => 'violet', self::TYPE_DEAL_OF_DAY => 'retail', self::TYPE_FEATURED => 'amber', self::TYPE_CLEARANCE => 'good'];

    public function index(MarketingFilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);

        return view('admin-views.analytics.deals', [
            ...$this->overview(period: $period, module: $module, sellerIs: $this->scopeSellerIs(scope: $request->scope())),
            'pageTitle' => translate('Promotional deals'),
            'pageSubtitle' => translate('Analyse promotional deal activity and measurable business impact across modules.'),
            'filterUrl' => route('admin.analytics.promotional-deals'),
            'exportUrl' => route('admin.analytics.promotional-deals.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.promotional-deals.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'deals' => $this->dealList(request: $request, promotions: $this->promotions(from: $period['start'], to: $period['end'], module: $module), period: $period, module: $module, sellerIs: $this->scopeSellerIs(scope: $request->scope())),
        ]);
    }

    public function exportOverview(MarketingFilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(period: $period, module: $request->businessModule(), sellerIs: $this->scopeSellerIs(scope: $request->scope()));
        $overall = $overview['overall'];
        $campaigns = $overview['campaigns'];
        $sectionRows = fn (string $section, array $figures): array => [
            $this->overviewRow(section: $section, metric: translate('Orders'), current: $figures['orders']),
            $this->overviewRow(section: $section, metric: translate('Sales'), current: $figures['full_sales']),
        ];

        return $this->downloadOverviewExport(
            title: translate('Promotional deals report'),
            filters: $this->overviewExportFilters(request: $request, period: $period),
            rows: [
                $this->overviewRow(section: translate('Promotional deal performance'), metric: translate('Promotional orders'), current: $overall['full_orders']),
                $this->overviewRow(section: translate('Promotional deal performance'), metric: translate('Promotional sales'), current: $overall['full_sales']),
                ...($campaigns === null ? [] : [
                    $this->overviewRow(section: translate('Wholesale campaign performance'), metric: translate('Active'), current: $campaigns['active']),
                    $this->overviewRow(section: translate('Wholesale campaign performance'), metric: translate('Scheduled'), current: $campaigns['scheduled']),
                    $this->overviewRow(section: translate('Wholesale campaign performance'), metric: translate('Completed'), current: $campaigns['completed']),
                    $this->overviewRow(section: translate('Wholesale campaign performance'), metric: translate('Orders'), current: $campaigns['orders']),
                    $this->overviewRow(section: translate('Wholesale campaign performance'), metric: translate('Sales'), current: $campaigns['full_sales']),
                ]),
                ...$sectionRows(section: translate('Flash sale performance'), figures: $overview['flash']),
                ...$sectionRows(section: translate('Deal of the day'), figures: $overview['dealOfDay']),
                ...$sectionRows(section: translate('Clearance performance'), figures: $overview['clearance']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(array $period, ?string $module, ?string $sellerIs): array
    {
        $byType = [];

        foreach (array_keys($this->promotionTypeLabels()) as $type) {
            $byType[$type] = $this->typeTotals(type: $type, from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs);
        }

        $overallTotals = $this->dealTotals(from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs);

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, byType: $byType, overallTotals: $overallTotals)),
            'overall' => $this->overall(totals: $overallTotals, byType: $byType, period: $period, module: $module, sellerIs: $sellerIs),
            'campaigns' => $this->campaigns(period: $period, module: $module, sellerIs: $sellerIs),
            'flash' => $this->flash(period: $period, module: $module, totals: $byType[self::TYPE_FLASH], sellerIs: $sellerIs),
            'dealOfDay' => $this->dealOfDay(period: $period, module: $module, totals: $byType[self::TYPE_DEAL_OF_DAY], sellerIs: $sellerIs),
            'clearance' => $this->clearance(period: $period, module: $module, totals: $byType[self::TYPE_CLEARANCE], sellerIs: $sellerIs),
        ];
    }

    public function exportList(MarketingFilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_PROMOTIONAL_DEALS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(MarketingFilterRequest $request): int
    {
        return min(self::EXPORT_ROW_LIMIT, count($this->exportRows(request: $request)));
    }

    public function exportDetails(MarketingFilterRequest $request): PromotionalDealsExport
    {
        $period = $this->reportPeriod(request: $request);
        $module = $request->businessModule();
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());

        return new PromotionalDealsExport(rows: array_slice($this->exportRows(request: $request), 0, self::EXPORT_ROW_LIMIT), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]], searchValue: $request->validated('search')));
    }

    private function exportRows(MarketingFilterRequest $request): array
    {
        $period = $this->reportPeriod(request: $request);
        $module = $request->businessModule();
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());

        return $this->matchingDealRows(request: $request, promotions: $this->promotions(from: $period['start'], to: $period['end'], module: $module), period: $period, module: $module, sellerIs: $sellerIs);
    }

    private function overall(array $totals, array $byType, array $period, ?string $module, ?string $sellerIs): array
    {
        $labels = $this->promotionTypeLabels();
        $typesTotal = array_sum(array_column($byType, 'sales'));
        $unattributed = $this->orderDetailAnalyticsService->getUnattributedDiscountTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);

        return [
            'orders' => $this->compactNumber(value: $totals['orders']),
            'full_orders' => number_format($totals['orders']),
            'sales' => $this->compactMoney(usdAmount: $totals['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $totals['sales']),
            'unattributed' => ['orders' => number_format($unattributed['orders']), 'sales' => $this->compactMoney(usdAmount: $unattributed['sales'])],
            'types' => array_map(fn (string $type, array $figures): array => [
                'label' => $labels[$type],
                'tone' => self::TYPE_TONES[$type],
                'uses' => (isSingularCount(number_format($figures['units'])) ? translate(':count use', ['count' => number_format($figures['units'])]) : translate(':count uses', ['count' => number_format($figures['units'])])),
                'orders' => (isSingularCount(number_format($figures['orders'])) ? translate(':count order', ['count' => number_format($figures['orders'])]) : translate(':count orders', ['count' => number_format($figures['orders'])])),
                'full_uses' => number_format($figures['units']),
                'full_orders' => number_format($figures['orders']),
                'sales' => $this->compactMoney(usdAmount: $figures['sales']),
                'full_sales' => $this->fullMoney(usdAmount: $figures['sales']),
                'bar' => $this->sharePercent(part: $figures['sales'], total: $typesTotal),
                'share' => number_format($this->sharePercent(part: $figures['sales'], total: $typesTotal), 1).'%',
            ], array_keys($byType), $byType),
        ];
    }

    private function campaigns(array $period, ?string $module, ?string $sellerIs): ?array
    {
        $figures = $this->campaignFigures(period: $period, module: $module, sellerIs: $sellerIs);

        if ($figures === null) {
            return null;
        }

        $totals = $this->orderDetailAnalyticsService->getCampaignOrderTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $lifecycle = $figures['lifecycle'];

        return [
            'active' => number_format($lifecycle['active']),
            'scheduled' => number_format($lifecycle['scheduled']),
            'completed' => number_format($lifecycle['completed']),
            'active_share' => $this->sharePercent(part: $lifecycle['active'], total: max($lifecycle['all'], 1)),
            'orders' => number_format($totals['orders']),
            'sales' => $this->compactMoney(usdAmount: $totals['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $totals['sales']),
        ];
    }

    private function flash(array $period, ?string $module, ?string $sellerIs, array $totals): array
    {
        return [
            'orders' => number_format($totals['orders']),
            'sales' => $this->compactMoney(usdAmount: $totals['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $totals['sales']),
            'chart' => $this->orderChart(period: $period, module: $module, type: self::TYPE_FLASH, chartType: 'bar-lines', color: '#8b5cf6', sellerIs: $sellerIs),
        ];
    }

    private function dealOfDay(array $period, ?string $module, ?string $sellerIs, array $totals): array
    {
        return [
            'orders' => number_format($totals['orders']),
            'sales' => $this->compactMoney(usdAmount: $totals['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $totals['sales']),
            'chart' => $this->orderChart(period: $period, module: $module, type: self::TYPE_DEAL_OF_DAY, chartType: 'bar', color: '#0ea5e9', sellerIs: $sellerIs),
        ];
    }

    private function clearance(array $period, ?string $module, ?string $sellerIs, array $totals): array
    {
        $products = $this->orderDetailAnalyticsService->getAttributionSalesByProduct(from: $period['start'], to: $period['end'], dimension: OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION, type: self::TYPE_CLEARANCE, limit: self::CLEARANCE_TOP_PRODUCTS, businessModule: $module, sellerIs: $sellerIs);
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_filter(array_column($products, 'product_id')));

        return [
            'orders' => number_format($totals['orders']),
            'sales' => $this->compactMoney(usdAmount: $totals['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $totals['sales']),
            'products' => array_map(fn (array $product): array => ['name' => $this->productDisplayName(catalog: $catalog, productId: $product['product_id'] ?? null, savedName: $product['name']), 'sales' => $this->compactMoney(usdAmount: $product['sales']), 'full_sales' => $this->fullMoney(usdAmount: $product['sales']), 'bar' => $this->sharePercent(part: $product['sales'], total: $totals['sales']), 'share' => number_format($this->sharePercent(part: $product['sales'], total: $totals['sales']), 1).'%'], $products),
        ];
    }

    private function orderChart(array $period, ?string $module, ?string $sellerIs, string $type, string $chartType, string $color): array
    {
        $trend = $this->orderDetailAnalyticsService->getAttributionTrend(from: $period['start'], to: $period['end'], dimension: $this->attributionDimension(type: $type), interval: $period['interval'], types: [$type], businessModule: $module, sellerIs: $sellerIs);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $series = [['name' => translate('Orders'), 'data' => array_map(fn (string $bucket): int => $trend[$bucket]['orders'] ?? 0, array_keys($buckets))]];

        return [
            'type' => $chartType,
            'labels' => array_values($buckets),
            $chartType === 'bar' ? 'bars' : 'lines' => $series,
            'colors' => [$color],
            'currency' => '',
            'isMoney' => false,
        ];
    }

    private function dealList(MarketingFilterRequest $request, array $promotions, array $period, ?string $module, ?string $sellerIs): LengthAwarePaginator
    {
        $matching = $this->matchingDealRows(request: $request, promotions: $promotions, period: $period, module: $module, sellerIs: $sellerIs);
        $page = max((int) $request->validated('page'), 1);

        return (new LengthAwarePaginator(items: array_slice($matching, ($page - 1) * self::DETAIL_PAGE_SIZE, self::DETAIL_PAGE_SIZE), total: count($matching), perPage: self::DETAIL_PAGE_SIZE, currentPage: $page, options: ['path' => $request->url()]))->withQueryString();
    }

    private function matchingDealRows(MarketingFilterRequest $request, array $promotions, array $period, ?string $module, ?string $sellerIs): array
    {
        $search = mb_strtolower((string) $request->validated('search'));

        return array_values(array_filter(
            $this->dealRows(promotions: $promotions, figures: $this->attributedFigures(from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs), sellerIs: $sellerIs),
            fn (array $row): bool => $search === '' || str_contains(mb_strtolower((string) $row['title']), $search),
        ));
    }

    private function dealRows(array $promotions, array $figures, ?string $sellerIs): array
    {
        $typeLabels = $this->promotionTypeLabels();
        $statusLabels = $this->promotionStatusLabels();
        $ownedKeys = array_flip(array_map(fn (array $promotion): string => $this->promotionKey(promotion: $promotion), $this->ownedPromotions(promotions: $promotions, sellerIs: $sellerIs)));
        $rows = [];

        foreach ($promotions as $promotion) {
            $key = $this->promotionKey(promotion: $promotion);

            if (! isset($ownedKeys[$key]) && ! isset($figures[$key])) {
                continue;
            }

            if ($this->isIdleDealOfTheDay(promotion: $promotion, figures: $figures[$key] ?? null)) {
                continue;
            }

            $rows[] = $this->dealRow(title: $promotion['title'], type: $promotion['type'], typeLabel: $typeLabels[$promotion['type']], products: (isSingularCount(count($promotion['product_ids'])) ? translate(':count product', ['count' => count($promotion['product_ids'])]) : translate(':count products', ['count' => count($promotion['product_ids'])])), figures: $figures[$key] ?? null, status: $statusLabels[$promotion['status']]);
            unset($figures[$key]);
        }

        foreach ($figures as $figure) {
            if (isset($typeLabels[$figure['type']])) {
                $rows[] = $this->dealRow(title: $figure['title'] ?? $typeLabels[$figure['type']], type: $figure['type'], typeLabel: $typeLabels[$figure['type']], products: '—', figures: $figure, status: $statusLabels[self::STATUS_EXPIRED]);
            }
        }

        usort($rows, fn (array $first, array $second): int => $second['sales_amount'] <=> $first['sales_amount']);

        return $rows;
    }

    private function isIdleDealOfTheDay(array $promotion, ?array $figures): bool
    {
        return $promotion['type'] === self::TYPE_DEAL_OF_DAY && $promotion['status'] !== self::STATUS_ACTIVE && (float) ($figures['sales'] ?? 0) <= 0;
    }

    private function promotionKey(array $promotion): string
    {
        return $promotion['type'].':'.$promotion['id'];
    }

    private function dealRow(?string $title, string $type, string $typeLabel, string $products, ?array $figures, array $status): array
    {
        $figures ??= ['orders' => 0, 'customers' => 0, 'units' => 0, 'discount' => 0.0, 'sales' => 0.0];
        $perDiscountDollar = $this->salesPerDiscountDollar(sales: $figures['sales'], discount: $figures['discount']);

        return [
            'title' => $title,
            'type' => $type,
            'type_label' => $typeLabel,
            'products' => $products,
            'orders' => number_format($figures['orders']),
            'units' => number_format($figures['units']),
            'customers' => number_format($figures['customers']),
            'discount' => $this->fullMoney(usdAmount: $figures['discount']),
            'sales' => $this->fullMoney(usdAmount: $figures['sales']),
            'sales_amount' => $figures['sales'],
            'sales_per_discount' => $perDiscountDollar === null ? '—' : number_format($perDiscountDollar, 2),
            'status' => $status,
        ];
    }

    private function guideBreakdowns(array $period, array $byType, array $overallTotals): array
    {
        $breakdowns = [];
        $titles = [
            'sales' => [translate('How deal sales are made up'), translate('Deal sales'), true],
            'units' => [translate('How deal uses are counted'), translate('Deal uses'), false],
        ];

        foreach ($titles as $key => [$title, $totalLabel, $isMoney]) {
            $lines = [];

            foreach ($this->promotionTypeLabels() as $type => $label) {
                $lines[] = $this->guideLine(label: $label, value: (float) ($byType[$type][$key] ?? 0), operator: $lines === [] ? '' : self::GUIDE_PLUS, isMoney: $isMoney);
            }

            $lines[] = $this->guideRemainder(label: translate('Counted in more than one deal type'), total: (float) $overallTotals[$key], sumOfParts: (float) array_sum(array_column($byType, $key)), isMoney: $isMoney);
            $breakdowns[] = $this->guideBreakdown(title: $title, caption: $period['label'], isMoney: $isMoney, lines: $lines, totalLabel: $totalLabel, total: (float) $overallTotals[$key]);
        }

        return $breakdowns;
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('How a sale is linked to a deal'), formula: translate('When a customer buys a product while it is in a flash sale, featured deal, deal of the day or clearance sale, that sale is counted for the deal. It stays counted even after the deal ends. Linked orders are the orders that have at least one such product.'), note: translate('Orders placed before your shop was updated to version 16.7 are not counted here, because older orders did not record which deal a product was bought under.')),
            $this->guideRow(figure: translate('Promotional orders'), formula: translate('Orders placed in the selected dates with at least one item sold under a deal or clearance sale. An order with items from several deals is counted once. Cancelled, failed and returned orders are left out.')),
            $this->guideRow(figure: translate('Promotional sales'), formula: translate('The value of the deal items only: price times quantity, minus the item discount. Other items in the same order and refunded items are left out. Example: 3 units at $20 with a $5 discount add $55.')),
            $this->guideRow(figure: translate('Uses'), formula: translate('The number of units sold under each deal type. Example: one order of 3 units counts as 3 uses.'), note: translate('An item can sit in more than one deal type at once, so the types can add up to more than the total.')),
            $this->guideRow(figure: translate('Wholesale campaign performance'), formula: translate('How many wholesale campaigns are active, scheduled or completed, and the orders and sales of items bought through a campaign. These are kept apart from the deals above.'), modules: [BusinessModule::WHOLESALE]),
            $this->guideRow(figure: translate('Deal details'), formula: translate('Each flash sale, featured deal, deal of the day and clearance sale with its products, orders, units, customers, discount and sales in the selected dates. Sales per discount dollar is sales divided by discount. A deal of the day is listed only when it had sales in these dates or is on now. A deal that is no longer on the deal list but still had sales in these dates is shown as expired.'), note: translate('Wholesale campaigns have their own panel above and are not listed here.'), noteModules: [BusinessModule::WHOLESALE]),
            $this->guideRow(figure: translate('Sales per discount dollar'), formula: translate('Deal sales divided by the discount given on those items, shown in the export. Example: $500 of sales with $50 of discount gives 10. It shows sales for each unit of discount, not extra sales the deal caused.')),
        ]);
    }
}
