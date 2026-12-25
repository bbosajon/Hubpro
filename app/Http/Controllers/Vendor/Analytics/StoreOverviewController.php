<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\BusinessModule;
use App\Enums\DealType;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\DealOfTheDayAnalyticsService;
use App\Services\New\Analytics\FlashDealAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\StockClearanceProductAnalyticsService;
use App\Services\New\Analytics\StockClearanceSetupAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorStoreOverviewBuilder;
use App\Traits\OverviewExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StoreOverviewController extends AnalyticsBaseController
{
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'store-overview';

    private const CAMPAIGN_STATUS_APPROVED = 'approved';

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly VendorStoreOverviewBuilder $storeOverviewBuilder,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly FlashDealAnalyticsService $flashDealAnalyticsService,
        private readonly DealOfTheDayAnalyticsService $dealOfTheDayAnalyticsService,
        private readonly StockClearanceSetupAnalyticsService $stockClearanceSetupAnalyticsService,
        private readonly StockClearanceProductAnalyticsService $stockClearanceProductAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $report = $this->buildReport(request: $request);
        $figures = $report['guideFigures'];
        unset($report['guideFigures']);

        return view('vendor-views.analytics.store-overview', $report + [
            'guide' => $this->guide(breakdowns: [
                $this->earningsBreakdown(figures: $figures['earnings'], caption: $figures['caption']),
                $this->ordersBreakdown(figures: $figures),
            ]),
            'pageTitle' => translate('Store overview'),
            'pageSubtitle' => translate('See how your store is doing and what needs your attention.'),
            'filterUrl' => route('vendor.analytics.store-overview'),
            'exportUrl' => route('vendor.analytics.store-overview.export', $request->except(['page'])),
        ]);
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $report = $this->buildReport(request: $request);

        return $this->downloadOverviewExport(
            title: translate('Store overview report'),
            filters: [translate('Date range') => $report['periodLabel'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule())],
            rows: [
                ...$this->overviewKpiRows(section: translate('Store KPIs'), cards: $report['kpis']),
                ...array_map(fn (array $item): array => $this->overviewRow(section: translate('Needs attention'), metric: $item['label'], current: number_format($item['count'])), $report['attention']),
                ...array_map(fn (array $item): array => $this->overviewRow(section: translate('Promotion summary'), metric: $item['label'], current: number_format($item['count'])), $report['promotions']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function buildReport(FilterRequest $request): array
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $figures = $this->storeOverviewBuilder->build(sellerId: $this->sellerId(), period: $period, module: $module, ranking: $request->ranking());

        return [
            'guideFigures' => [
                'caption' => $period['label'],
                'earnings' => $figures['earnings']['current'],
                'orders' => (float) $figures['sales']['current']['total_orders'],
                'auctionOrders' => $figures['auctionOrders'],
            ],
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'source' => $figures['earnings']['current']['source'],
            'kpis' => $this->kpiCards(sales: $figures['sales'], earnings: $figures['earnings'], withdrawableBalance: $figures['withdrawableBalance']),
            'attention' => $this->attentionItems(counts: $figures['attention'], urls: $this->workListUrls(module: $module)),
            'trend' => $this->trend(trend: $figures['trend'], period: $period),
            'topProducts' => $this->topProducts(products: $figures['topProducts']),
            'orderStatus' => ['buckets' => $this->bucketsWithFullValues(buckets: $figures['orderStatus']['buckets'])] + $figures['orderStatus'],
            'promotions' => $this->promotionSummary(period: $period, module: $module),
        ];
    }

    private function ordersBreakdown(array $figures): array
    {
        return $this->guideBreakdown(
            title: translate('How total orders are made up'),
            lines: [
                $this->guideLine(label: translate('Orders'), value: $figures['orders'] - $figures['auctionOrders'], isMoney: false),
                $this->guideLine(label: translate('Auction orders'), value: $figures['auctionOrders'], isMoney: false, isOptional: true),
            ],
            totalLabel: translate('Total orders'),
            total: $figures['orders'],
            isMoney: false,
            caption: $figures['caption'],
        );
    }

    private function kpiCards(array $sales, array $earnings, float $withdrawableBalance): array
    {
        return [
            $this->kpi(key: 'sales', label: translate('Total sales'), current: $sales['current']['total_sales'], previous: $sales['previous']['total_sales'], isMoney: true, link: [translate('Sales'), route('vendor.analytics.sales')]),
            $this->kpi(key: 'orders', label: translate('Total orders'), current: $sales['current']['total_orders'], previous: $sales['previous']['total_orders'], isMoney: false, link: [translate('Orders'), route('vendor.analytics.orders')]),
            ['note' => translate('Counted when orders are delivered')] + $this->kpi(key: 'earnings', label: translate('My earnings'), current: $earnings['current']['earnings'], previous: $earnings['previous']['earnings'], isMoney: true, link: [translate('My earnings'), route('vendor.analytics.earnings')]),
            ['note' => translate('Paid to admin :paid · Owed to admin :owed', ['paid' => $this->fullMoney(usdAmount: $earnings['current']['commission_split']['paid']), 'owed' => $this->fullMoney(usdAmount: $earnings['current']['commission_split']['owed'])])] + $this->kpi(key: 'expenses', label: translate('Admin commission'), current: $earnings['current']['commission_split']['total'], previous: $this->figureBuilder()->totalCommission(figures: $earnings['previous']), isMoney: true, link: [null, null], higherIsBetter: false),
            [
                'key' => 'profit',
                'label' => translate('Withdrawable balance'),
                'value' => $this->kpiMoney(usdAmount: $withdrawableBalance),
                'full_value' => $this->fullMoney(usdAmount: $withdrawableBalance),
                'previous' => null,
                'full_previous' => null,
                'growth' => null,
                'is_negative' => false,
                'link_label' => translate('My withdrawals'),
                'link_url' => route('vendor.analytics.withdrawals'),
            ],
        ];
    }

    private function kpi(string $key, string $label, float|int $current, float|int $previous, bool $isMoney, array $link, bool $higherIsBetter = true): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'value' => $isMoney ? $this->kpiMoney(usdAmount: $current) : number_format($current),
            'full_value' => $isMoney ? $this->fullMoney(usdAmount: $current) : number_format($current),
            'previous' => $isMoney ? $this->kpiMoney(usdAmount: $previous) : number_format($previous),
            'full_previous' => $isMoney ? $this->fullMoney(usdAmount: $previous) : number_format($previous),
            'growth' => $this->growthBadge(current: (float) $current, previous: (float) $previous, higherIsBetter: $higherIsBetter),
            'is_negative' => $current < 0,
            'link_label' => $link[0],
            'link_url' => $link[1],
        ];
    }

    private function attentionItems(array $counts, array $urls): array
    {
        $items = [
            VendorStoreOverviewBuilder::ATTENTION_PENDING_ORDERS => ['label' => translate('Pending orders'), 'url' => $urls[self::WORK_LIST_PENDING_ORDERS], 'urgent' => true],
            VendorStoreOverviewBuilder::ATTENTION_PRODUCTS_IN_REVIEW => ['label' => translate('Products in review'), 'url' => $urls[self::WORK_LIST_PRODUCTS_IN_REVIEW], 'urgent' => false],
            VendorStoreOverviewBuilder::ATTENTION_REFUND_REQUESTS => ['label' => translate('Refund requests'), 'url' => $urls[self::WORK_LIST_REFUND_REQUESTS], 'urgent' => false],
            VendorStoreOverviewBuilder::ATTENTION_LOW_STOCK => ['label' => translate('Low stock'), 'url' => $urls[self::WORK_LIST_LOW_STOCK], 'urgent' => false],
            VendorStoreOverviewBuilder::ATTENTION_OUT_OF_STOCK => ['label' => translate('Out of stock'), 'url' => $urls[self::WORK_LIST_OUT_OF_STOCK], 'urgent' => true],
        ];

        return array_values(array_map(fn (string $key): array => ['label' => $items[$key]['label'], 'count' => $counts[$key], 'url' => $items[$key]['url'], 'urgent' => $items[$key]['urgent']], array_keys(array_intersect_key($counts, $items))));
    }

    private function trend(array $trend, array $period): array
    {
        $tabs = [
            VendorStoreOverviewBuilder::TREND_SALES => translate('Sales'),
            VendorStoreOverviewBuilder::TREND_ORDERS => translate('Orders'),
            VendorStoreOverviewBuilder::TREND_EARNINGS => translate('Earnings'),
        ];

        $headline = $this->headlineWithTitles(headline: $trend['headline'], series: $trend['series'], moneyTabs: [VendorStoreOverviewBuilder::TREND_SALES, VendorStoreOverviewBuilder::TREND_EARNINGS]);

        return [
            'tabs' => $tabs,
            'headline' => $headline,
            'chart' => [
                'type' => 'area',
                'tab' => VendorStoreOverviewBuilder::TREND_SALES,
                'labels' => $trend['labels'],
                'series' => $trend['series'],
                'money' => [VendorStoreOverviewBuilder::TREND_SALES => true, VendorStoreOverviewBuilder::TREND_ORDERS => false, VendorStoreOverviewBuilder::TREND_EARNINGS => true],
                'headline' => $headline,
                'tabs' => $tabs,
                'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
                'currentLabel' => $this->comparisonLabels(period: $period)['current'],
            ],
        ];
    }

    private function topProducts(array $products): array
    {
        return array_map(fn (array $product): array => [
            'name' => $product['name'],
            'category' => $product['category'],
            'module' => $this->moduleLabels()[$product['business_module']] ?? '—',
            'quantity' => number_format($product['quantity']),
            'sales' => $this->compactMoney(usdAmount: $product['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $product['sales']),
        ], $products);
    }

    private function promotionSummary(array $period, ?string $module): array
    {
        $sellerId = $this->sellerId();

        return [
            ['label' => translate('Coupon orders'), 'icon' => 'fi-rr-ticket', 'count' => $this->orderDailySummaryAnalyticsService->getCouponRedemptionSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId)['redeemed'], 'url' => route('vendor.analytics.promotions')],
            ['label' => translate('Discounted orders'), 'icon' => 'fi-rr-badge-percent', 'count' => $this->orderAnalyticsService->getDiscountedOrderSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId)['orders'], 'url' => route('vendor.analytics.promotions')],
            ['label' => translate('Products in active deals'), 'icon' => 'fi-rr-box', 'count' => count(array_intersect(array_merge($this->activeDealProductIds(), $this->runningCampaignProductIds(period: $period, module: $module)), $this->productAnalyticsService->getSellerProductIds(sellerId: $sellerId, businessModule: $module))), 'url' => route('vendor.analytics.promotions')],
        ];
    }

    private function activeDealProductIds(): array
    {
        $now = Carbon::now();
        $productIds = [];

        foreach ([DealType::FLASH, DealType::FEATURED] as $dealType) {
            foreach ($this->flashDealAnalyticsService->getReportDeals(from: $now, to: $now, dealType: $dealType) as $deal) {
                if ($deal['is_on']) {
                    array_push($productIds, ...$deal['product_ids']);
                }
            }
        }

        foreach ($this->dealOfTheDayAnalyticsService->getReportDeals() as $deal) {
            if ($deal['is_on']) {
                array_push($productIds, ...$deal['product_ids']);
            }
        }

        $activeSetups = array_filter($this->stockClearanceSetupAnalyticsService->getReportSetups(from: $now, to: $now), fn (array $setup): bool => $setup['is_on']);

        foreach ($this->stockClearanceProductAnalyticsService->getProductIdsBySetup(setupIds: array_column($activeSetups, 'id')) as $setupProductIds) {
            array_push($productIds, ...$setupProductIds);
        }

        return array_values(array_unique($productIds));
    }

    private function runningCampaignProductIds(array $period, ?string $module): array
    {
        if ($module !== null && $module !== BusinessModule::WHOLESALE) {
            return [];
        }

        $now = Carbon::now();
        $campaigns = $this->moduleFigures(period: $period, module: BusinessModule::WHOLESALE, needsCampaigns: true)->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_WHOLESALE]['seller_campaigns'] ?? [];
        $productIds = [];

        foreach ($campaigns as $campaign) {
            $isRunning = $campaign['status'] === self::CAMPAIGN_STATUS_APPROVED
                && $campaign['start_date'] !== '' && Carbon::parse($campaign['start_date'])->startOfDay()->lte($now)
                && $campaign['end_date'] !== '' && Carbon::parse($campaign['end_date'])->endOfDay()->gte($now);

            if ($isRunning) {
                array_push($productIds, ...($campaign['product_ids'] ?? []));
            }
        }

        return array_values(array_unique($productIds));
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(rows: [
            $this->guideRow(figure: translate('Total sales'), formula: translate('The money from your orders placed in the selected dates: product prices, tax and delivery charges after discounts. Approved refunds are taken off, and canceled, failed or returned orders are not counted. Example: two orders of $50 and $30 with a $10 refund give total sales of $70.'), note: translate('Sold auctions are added when the Auction module is on.'), noteModules: [BusinessModule::AUCTION]),
            $this->guideRow(figure: translate('Total orders'), formula: translate('The number of orders placed in your dates, leaving out canceled, failed and returned orders.'), note: translate('Won auctions are counted as orders when the Auction module is on.'), noteModules: [BusinessModule::AUCTION]),
            $this->guideRow(figure: translate('My earnings'), formula: translate('The money you keep from orders delivered in the selected dates: item sales, delivery charges and tax, minus commission, the discounts and coupons you pay for, and refunds, plus auction lots the winner paid for in these dates (winning bid minus auction commission). Example: a delivered order of $100 with $10 commission gives you $90.'), note: translate('For dates before the accounting records started, the amount settled for your orders is used instead.')),
            $this->guideRow(figure: translate('Who pays for a coupon'), formula: translate('If the coupon is yours, its discount is taken from your earnings. If the admin pays for the coupon, the platform covers it and your earnings stay the same.')),
            $this->guideRow(figure: translate('Admin commission'), formula: translate('The commission on your orders delivered and your auction lots paid in the selected dates. Paid to admin is the part already settled; owed to admin is the commission on cash orders you delivered and kept the cash for, which the admin has not collected yet. Example: 10% commission on a $200 order is $20.')),
            $this->guideRow(figure: translate('Withdrawable balance'), formula: translate('The money in your wallet that you can ask to withdraw right now.'), note: translate('This figure does not follow the selected dates.')),
            $this->guideRow(figure: translate('Needs attention'), formula: translate('Things waiting for you right now: pending orders, products waiting for approval, refund requests to answer, and products that are low on stock or out of stock.'), note: translate('These counts do not follow the selected dates.')),
            $this->guideRow(figure: translate('Order status'), formula: translate('All your orders placed in the selected dates, grouped by where they are now, with each group as a share of the total. Example: 10 delivered out of 40 orders is 25%.'), note: translate('Sold auctions are counted as delivered when the Auction module is on.'), noteModules: [BusinessModule::AUCTION]),
            $this->guideRow(figure: translate('Promotion summary'), formula: translate('Coupon orders used a coupon, and discounted orders had a product discount or an extra discount, both in the selected dates. Products in active deals counts your products in a deal or campaign that is running today.')),
        ], breakdowns: $breakdowns);
    }
}
