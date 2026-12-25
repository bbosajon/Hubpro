<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Exports\Analytics\ReportOverviewExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\CustomerAnalyticsService;
use App\Services\New\Analytics\DealOfTheDayAnalyticsService;
use App\Services\New\Analytics\FlashDealAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\RefundRequestAnalyticsService;
use App\Services\New\Analytics\VendorAnalyticsService;
use App\Services\New\Analytics\VendorEarningBuilder;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Services\New\EarningReportService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\ProductService;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BusinessOverviewController extends FinancialBaseController
{
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const PRODUCT_REQUEST_PENDING = 0;

    private const ATTENTION_PENDING_ORDERS = 'pending_orders';

    private const ATTENTION_PRODUCT_REQUESTS = 'product_requests';

    private const ATTENTION_REFUND_REQUESTS = 'refund_requests';

    private const TREND_TABS = ['sales', 'orders', 'profit'];

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly RefundRequestAnalyticsService $refundRequestAnalyticsService,
        private readonly WithdrawRequestAnalyticsService $withdrawRequestAnalyticsService,
        private readonly CustomerAnalyticsService $customerAnalyticsService,
        private readonly VendorAnalyticsService $vendorAnalyticsService,
        private readonly FlashDealAnalyticsService $flashDealAnalyticsService,
        private readonly DealOfTheDayAnalyticsService $dealOfTheDayAnalyticsService,
        private readonly VendorEarningBuilder $vendorEarningBuilder,
        LedgerPostingService $ledgerPostingService,
        LedgerReportService $ledgerReportService,
        EarningReportService $earningReportService,
        ExpenseTransactionReportService $expenseTransactionReportService,
        LedgerDailySummaryService $ledgerDailySummaryService,
    ) {
        parent::__construct(
            ledgerPostingService: $ledgerPostingService,
            ledgerReportService: $ledgerReportService,
            earningReportService: $earningReportService,
            expenseTransactionReportService: $expenseTransactionReportService,
            orderService: $orderAnalyticsService,
            refundRequestService: $refundRequestAnalyticsService,
            ledgerDailySummaryService: $ledgerDailySummaryService,
        );
    }

    public function index(FilterRequest $request): View
    {
        $report = $this->buildReport(request: $request);

        return view('admin-views.analytics.business', $report + [
            'guide' => $this->guide(breakdowns: [
                ...$this->salesBreakdowns(sales: $report['figures']['sales'], caption: $report['periodLabel']),
                $this->platformEarningsBreakdown(adminEarnings: $report['figures']['money']['current']['earnings'], vendorEarnings: $report['figures']['vendor_earnings']['current'], caption: $report['periodLabel']),
                $this->earningsBreakdown(window: $report['figures']['money']['current'], caption: $report['periodLabel'], title: translate('How admin earnings are made up'), totalLabel: translate('Admin earnings')),
                $this->expensesBreakdown(window: $report['figures']['money']['current'], caption: $report['periodLabel']),
                $this->profitBreakdown(window: $report['figures']['money']['current'], caption: $report['periodLabel'], totalLabel: translate('Profit / loss')),
            ]),
            'pageTitle' => translate('Business overview'),
            'pageSubtitle' => translate('Get a quick view of overall business performance and key movements.'),
            'filterUrl' => route('admin.analytics.business-overview'),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'exportUrl' => route('admin.analytics.business-overview.export', $request->except(['page'])),
        ]);
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_BUSINESS_OVERVIEW,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        return 0;
    }

    public function exportDetails(FilterRequest $request): ReportOverviewExport
    {
        $report = $this->buildReport(request: $request);

        return new ReportOverviewExport(
            title: translate('Business overview report'),
            filters: [
                translate('Date range') => $report['periodLabel'],
                translate('Module') => $report['filters']['modules'][$report['filters']['business_module']] ?? '',
                translate('Ownership') => $this->scopeLabels()[$request->scope()],
            ],
            rows: [
                ...$this->overviewKpiRows(section: translate('Business KPIs'), cards: $report['kpis']),
                ...array_map(fn (array $item): array => $this->overviewRow(section: translate('Needs attention'), metric: $item['label'], current: number_format($item['count'])), $report['attention']),
                ...array_map(fn (array $item): array => $this->overviewRow(section: translate('Marketplace summary'), metric: $item['label'], current: $item['value']), $report['marketplace']),
                ...array_map(fn (array $row): array => $this->overviewRow(section: translate('Financial summary'), metric: $row['label'], current: $row['full_value'], previous: $row['full_previous'], change: $this->overviewChange(growth: $row['growth'])), $report['financial']),
                ...array_merge(...array_map(fn (array $card): array => array_map(fn (array $stat): array => $this->overviewRow(section: translate('Marketing summary'), metric: $card['title'].' · '.$stat[0], current: $stat[2] ?? $stat[1]), $card['stats']), $report['marketing'])),
            ],
        );
    }

    private function buildReport(FilterRequest $request): array
    {
        $module = $request->businessModule();
        $scope = $request->scope();
        $sellerIs = $this->scopeSellerIs(scope: $scope);
        $period = $this->reportPeriod(request: $request);
        $interval = $period['interval'];
        $ownerScope = $this->ownerScope(request: $request);
        $money = $this->moneyFigures(period: $period, module: $module, ownerScope: $ownerScope);
        $usesLedger = $money['source'] === self::SOURCE_LEDGER;
        $moneyScopeNote = $sellerIs !== null && ! $usesLedger ? translate('Not split by ownership for these dates') : null;
        $vendorEarnings = $this->vendorEarnings(period: $period, module: $module, scope: $scope, isLedger: $usesLedger);

        $moduleFigures = new AnalyticsModuleFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            businessModule: $module,
            needsLegacyMoney: false,
            needsCampaigns: true,
            sellerIs: $sellerIs,
        );
        event($moduleFigures);

        $sales = $this->salesFigures(period: $period, module: $module, sellerIs: $sellerIs, auction: $moduleFigures->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION] ?? null);

        return [
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'kpis' => $this->kpiCards(sales: $sales, money: $money, vendorEarnings: $vendorEarnings, moneyScopeNote: $moneyScopeNote, scope: $scope),
            'attention' => $this->attentionItems(module: $module, scope: $scope),
            'trend' => $this->trend(period: $period, module: $module, interval: $interval, usesLedger: $usesLedger, sellerIs: $sellerIs, ownerScope: $ownerScope),
            'marketplace' => $this->marketplaceSummary(module: $module, scope: $scope),
            'financial' => $this->financialSummary(money: $money, vendorEarnings: $vendorEarnings),
            'moneyScopeNote' => $moneyScopeNote,
            'marketing' => $this->isAuctionReport(module: $module) ? [] : $this->marketingSummary(period: $period, module: $module, scope: $scope, wholesale: $moduleFigures->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_WHOLESALE] ?? null),
            'periodLabel' => $period['label'],
            'figures' => ['money' => $money, 'sales' => $sales, 'vendor_earnings' => $vendorEarnings],
        ];
    }

    private function salesFigures(array $period, ?string $module, ?string $sellerIs, ?array $auction): array
    {
        $current = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $previous = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs);
        $orderSales = $current;

        if ($auction !== null) {
            $current = ['total_sales' => $current['total_sales'] + $auction['current']['sales'], 'total_orders' => $current['total_orders'] + $auction['current']['orders']];
            $previous = ['total_sales' => $previous['total_sales'] + $auction['previous']['sales'], 'total_orders' => $previous['total_orders'] + $auction['previous']['orders']];
        }

        return ['current' => $current, 'previous' => $previous, 'order_sales' => $orderSales, 'auction' => $auction['current'] ?? null];
    }

    private function vendorEarnings(array $period, ?string $module, string $scope, bool $isLedger): array
    {
        if ($scope === AnalyticsPeriod::SCOPE_ADMIN) {
            return ['current' => 0.0, 'previous' => 0.0];
        }

        return [
            'current' => $this->vendorEarningBuilder->getVendorEarningTotal(from: $period['start'], to: $period['end'], businessModule: $module, isLedger: $isLedger),
            'previous' => $this->vendorEarningBuilder->getVendorEarningTotal(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, isLedger: $isLedger),
        ];
    }

    private function platformEarningsNote(string $scope): string
    {
        return match ($scope) {
            AnalyticsPeriod::SCOPE_ADMIN => translate('Admin earnings from in-house sales'),
            AnalyticsPeriod::SCOPE_VENDOR => translate('Admin plus vendor earnings from vendor sales'),
            default => translate('Admin plus vendor earnings'),
        };
    }

    private function platformEarningsBreakdown(float $adminEarnings, float $vendorEarnings, string $caption): array
    {
        return $this->guideBreakdown(
            title: translate('How platform earnings are made up'),
            caption: $caption,
            lines: [
                $this->guideLine(label: translate('Admin earnings'), value: $adminEarnings),
                $this->guideLine(label: translate('Vendor earnings'), value: $vendorEarnings),
            ],
            totalLabel: translate('Platform earnings'),
            total: $adminEarnings + $vendorEarnings,
        );
    }

    private function salesBreakdowns(array $sales, string $caption): array
    {
        return [
            $this->guideBreakdown(
                title: translate('How total sales is made up'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Order sales'), value: $sales['order_sales']['total_sales']),
                    $this->guideLine(label: translate('Auction sales'), value: $sales['auction']['sales'] ?? 0, isOptional: true),
                ],
                totalLabel: translate('Total sales'),
                total: $sales['current']['total_sales'],
            ),
            $this->guideBreakdown(
                title: translate('How total orders are made up'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Orders'), value: $sales['order_sales']['total_orders'], isMoney: false),
                    $this->guideLine(label: translate('Auction orders'), value: $sales['auction']['orders'] ?? 0, isMoney: false, isOptional: true),
                ],
                totalLabel: translate('Total orders'),
                total: $sales['current']['total_orders'],
                isMoney: false,
            ),
        ];
    }

    private function kpiCards(array $sales, array $money, array $vendorEarnings, ?string $moneyScopeNote, string $scope): array
    {
        $currentProfit = $money['current']['earnings'] - $money['current']['expenses'];
        $previousProfit = $money['previous']['earnings'] - $money['previous']['expenses'];

        return [
            $this->kpi(key: 'sales', label: translate('Total sales'), current: $sales['current']['total_sales'], previous: $sales['previous']['total_sales'], isMoney: true, link: [translate('Sales overview'), route('admin.analytics.sales-overview')]),
            $this->kpi(key: 'orders', label: translate('Total orders'), current: $sales['current']['total_orders'], previous: $sales['previous']['total_orders'], isMoney: false, link: [translate('Order overview'), route('admin.analytics.order-overview')]),
            $this->kpi(key: 'earnings', label: translate('Platform earnings'), current: $money['current']['earnings'] + $vendorEarnings['current'], previous: $money['previous']['earnings'] + $vendorEarnings['previous'], isMoney: true, link: [translate('Earnings overview'), route('admin.analytics.earnings-overview')], note: $moneyScopeNote ?? $this->platformEarningsNote(scope: $scope)),
            $this->kpi(key: 'expenses', label: translate('Expenses'), current: $money['current']['expenses'], previous: $money['previous']['expenses'], isMoney: true, link: [translate('Expense report'), route('admin.analytics.expenses-overview')], higherIsBetter: false, note: $moneyScopeNote),
            $this->kpi(key: 'profit', label: translate('Profit / loss'), current: $currentProfit, previous: $previousProfit, isMoney: true, link: [translate('P&L report'), route('admin.analytics.profit-loss-overview')], note: $moneyScopeNote ?? translate('Tax collected is not income')),
        ];
    }

    private function kpi(string $key, string $label, float|int $current, float|int $previous, bool $isMoney, array $link, bool $higherIsBetter = true, ?string $note = null): array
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
            'note' => $note,
        ];
    }

    private function attentionItems(?string $module, string $scope): array
    {
        $urls = $this->attentionUrls(module: $module);
        $sellerIs = $this->scopeSellerIs(scope: $scope);
        $isInHouse = $scope === AnalyticsPeriod::SCOPE_ADMIN;

        return [
            ['label' => translate('Order pending'), 'count' => $this->orderAnalyticsService->countPendingOrders(businessModule: $module, sellerIs: $sellerIs), 'url' => $urls[self::ATTENTION_PENDING_ORDERS], 'urgent' => true],
            ['label' => translate('Product request'), 'count' => $this->productAnalyticsService->countAcrossModules(businessModule: $module, filters: ['request_status' => self::PRODUCT_REQUEST_PENDING] + $this->productOwnerFilter(scope: $scope)), 'url' => $urls[self::ATTENTION_PRODUCT_REQUESTS], 'urgent' => false],
            ['label' => translate('Refund request'), 'count' => $this->refundRequestAnalyticsService->countPendingAcrossModules(businessModule: $module, sellerIs: $sellerIs), 'url' => $urls[self::ATTENTION_REFUND_REQUESTS], 'urgent' => false],
            ['label' => translate('Vendor payout'), 'count' => $isInHouse ? 0 : $this->withdrawRequestAnalyticsService->countPendingRequests(recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR), 'url' => route('admin.people.vendors.withdraw-list'), 'urgent' => false],
            ['label' => translate('Deliveryman payout'), 'count' => $this->withdrawRequestAnalyticsService->countPendingRequests(recipient: WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN), 'url' => route('admin.people.delivery-man.withdraw-list'), 'urgent' => false],
        ];
    }

    private function attentionUrls(?string $module): array
    {
        if ($module === BusinessModule::RETAIL) {
            return [
                self::ATTENTION_PENDING_ORDERS => route('admin.retail.orders.list', ['status' => OrderAnalyticsService::STATUS_PENDING]),
                self::ATTENTION_PRODUCT_REQUESTS => route('admin.retail.products.list', ['type' => 'vendor', 'request_status' => self::PRODUCT_REQUEST_PENDING]),
                self::ATTENTION_REFUND_REQUESTS => route('admin.retail.refund-section.refund.list', ['status' => RefundRequestAnalyticsService::STATUS_PENDING]),
            ];
        }

        if ($module === BusinessModule::WHOLESALE && Route::has('admin.wholesale.orders.list')) {
            return [
                self::ATTENTION_PENDING_ORDERS => route('admin.wholesale.orders.list', ['status' => OrderAnalyticsService::STATUS_PENDING]),
                self::ATTENTION_PRODUCT_REQUESTS => route('admin.wholesale.products.vendor-list', ['status' => ProductService::REQUEST_STATE_NEW]),
                self::ATTENTION_REFUND_REQUESTS => route('admin.wholesale.refund-section.refund.list', ['status' => RefundRequestAnalyticsService::STATUS_PENDING]),
            ];
        }

        return array_fill_keys([self::ATTENTION_PENDING_ORDERS, self::ATTENTION_PRODUCT_REQUESTS, self::ATTENTION_REFUND_REQUESTS], null);
    }

    private function productOwnerFilter(string $scope): array
    {
        $addedBy = $this->scopeProductAddedBy(scope: $scope);

        return $addedBy === null ? [] : ['added_by' => $addedBy];
    }

    private function trend(array $period, ?string $module, string $interval, bool $usesLedger, ?string $sellerIs, ?array $ownerScope): array
    {
        $currentBuckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $interval);
        $previousBucketLabels = $this->intervalBuckets(start: $period['previous_start'], end: $period['previous_end'], interval: $interval);
        $previousBuckets = array_keys($previousBucketLabels);
        $currentSales = $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['start'], to: $period['end'], interval: $interval, businessModule: $module, sellerIs: $sellerIs);
        $previousSales = $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $interval, businessModule: $module, sellerIs: $sellerIs);
        $currentOrders = array_map(fn (array $figures): int => $figures['orders'], $currentSales);
        $previousOrders = array_map(fn (array $figures): int => $figures['orders'], $previousSales);
        $auctionOrders = $this->coversAuctionOrders(module: $module) ? $this->requestAuctionOrderFigures(period: ['interval' => $interval] + $period, sellerId: null, sellerIs: $sellerIs) : null;
        $currentSales = $this->salesTrendWithAuctions(salesTrend: $currentSales, auctionTrend: $auctionOrders?->salesTrend['current'] ?? []);
        $previousSales = $this->salesTrendWithAuctions(salesTrend: $previousSales, auctionTrend: $auctionOrders?->salesTrend['previous'] ?? []);
        $currentOrders = $this->orderTrendWithAuctions(orderTrend: $currentOrders, soldTrend: $auctionOrders?->soldTrend['current'] ?? []);
        $previousOrders = $this->orderTrendWithAuctions(orderTrend: $previousOrders, soldTrend: $auctionOrders?->soldTrend['previous'] ?? []);
        $currentMoney = $usesLedger ? $this->ledgerIncomeTrend(from: $period['start'], to: $period['end'], interval: $interval, module: $module, ownerScope: $ownerScope) : [];
        $previousMoney = $usesLedger ? $this->ledgerIncomeTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $interval, module: $module, ownerScope: $ownerScope) : [];

        $series = [];
        foreach (self::TREND_TABS as $tab) {
            $series[$tab] = ['current' => [], 'previous' => []];
        }

        foreach (array_keys($currentBuckets) as $index => $bucket) {
            $previousBucket = $previousBuckets[$index] ?? null;
            $series['sales']['current'][] = $this->chartMoney(usdAmount: $currentSales[$bucket]['sales'] ?? 0);
            $series['orders']['current'][] = $currentOrders[$bucket] ?? 0;
            $series['profit']['current'][] = $this->chartMoney(usdAmount: $currentMoney[$bucket]['profit'] ?? 0);
            $series['sales']['previous'][] = $previousBucket ? $this->chartMoney(usdAmount: $previousSales[$previousBucket]['sales'] ?? 0) : null;
            $series['orders']['previous'][] = $previousBucket ? ($previousOrders[$previousBucket] ?? 0) : null;
            $series['profit']['previous'][] = $previousBucket ? $this->chartMoney(usdAmount: $previousMoney[$previousBucket]['profit'] ?? 0) : null;
        }

        $headline = [];
        foreach (self::TREND_TABS as $tab) {
            $currentTotal = array_sum($series[$tab]['current']);
            $previousTotal = array_sum(array_filter($series[$tab]['previous'], fn ($value): bool => $value !== null));
            $headline[$tab] = [
                'value' => $tab === 'orders' ? number_format($currentTotal) : $this->compactDisplayMoney(amount: $currentTotal),
                'title' => $tab === 'orders' ? null : setCurrencySymbol(amount: $currentTotal, currencyCode: getCurrencyCode()),
                'growth' => $this->growthBadge(current: $currentTotal, previous: $previousTotal, higherIsBetter: true),
            ];
        }

        return [
            'labels' => array_values($currentBuckets),
            'series' => $series,
            'headline' => $headline,
            'tabs' => [
                'sales' => translate('Sales'),
                'orders' => translate('Orders'),
                'profit' => translate('Profit / loss'),
            ],
            'money_tabs_available' => $usesLedger,
        ] + ['chart' => [
            'type' => 'area',
            'tab' => 'sales',
            'labels' => array_values($currentBuckets),
            'series' => $series,
            'headline' => $headline,
            'tabs' => [
                'sales' => translate('Sales'),
                'orders' => translate('Orders'),
                'profit' => translate('Profit / loss'),
            ],
            'money' => ['sales' => true, 'orders' => false, 'profit' => true],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ]];
    }

    private function marketplaceSummary(?string $module, string $scope): array
    {
        return [
            ['icon' => 'fi-rr-user', 'label' => translate('Customers'), 'value' => number_format($this->customerAnalyticsService->count(filters: [CustomerAnalyticsService::FILTER_EXCLUDE_WALKING_CUSTOMER => true])), 'url' => route('admin.people.customer.list')],
            ['icon' => 'fi-rr-shop', 'label' => translate('Vendors'), 'value' => number_format($scope === AnalyticsPeriod::SCOPE_ADMIN ? 0 : $this->vendorAnalyticsService->count()), 'url' => route('admin.people.vendors.vendor-list')],
            ['icon' => 'fi-rr-box-alt', 'label' => translate('Products'), 'value' => number_format($this->productAnalyticsService->countAcrossModules(filters: $this->productOwnerFilter(scope: $scope))), 'url' => $this->inHouseProductListUrl(module: $module)],
        ];
    }

    private function financialSummary(array $money, array $vendorEarnings): array
    {
        $rows = [
            ['key' => 'earnings', 'label' => translate('Platform earnings'), 'current' => $money['current']['earnings'] + $vendorEarnings['current'], 'previous' => $money['previous']['earnings'] + $vendorEarnings['previous'], 'higherIsBetter' => true],
            ['key' => 'admin', 'label' => translate('Admin earnings'), 'current' => $money['current']['earnings'], 'previous' => $money['previous']['earnings'], 'higherIsBetter' => true],
            ['key' => 'expenses', 'label' => translate('Expenses'), 'current' => $money['current']['expenses'], 'previous' => $money['previous']['expenses'], 'higherIsBetter' => false],
            ['key' => 'profit', 'label' => translate('Profit / loss'), 'current' => $money['current']['earnings'] - $money['current']['expenses'], 'previous' => $money['previous']['earnings'] - $money['previous']['expenses'], 'higherIsBetter' => true],
        ];

        return array_map(fn (array $row): array => [
            'key' => $row['key'],
            'label' => $row['label'],
            'value' => $this->compactMoney(usdAmount: $row['current']),
            'full_value' => $this->fullMoney(usdAmount: $row['current']),
            'previous' => $this->compactMoney(usdAmount: $row['previous']),
            'full_previous' => $this->fullMoney(usdAmount: $row['previous']),
            'growth' => $this->growthBadge(current: $row['current'], previous: $row['previous'], higherIsBetter: $row['higherIsBetter']),
            'is_negative' => $row['current'] < 0,
        ], $rows);
    }

    private function marketingSummary(array $period, ?string $module, string $scope, ?array $wholesale): array
    {
        $sellerIs = $this->scopeSellerIs(scope: $scope);
        $ownsPromotions = $scope !== AnalyticsPeriod::SCOPE_VENDOR;
        $coupon = $this->orderDailySummaryAnalyticsService->getCouponRedemptionSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $discount = $this->orderDailySummaryAnalyticsService->getProductDiscountSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);

        $cards = [];

        if ($wholesale !== null && ($module === null || $module === BusinessModule::WHOLESALE)) {
            $campaignSales = $this->orderDailySummaryAnalyticsService->getCampaignSalesTotal(from: $period['start'], to: $period['end'], sellerIs: $sellerIs);
            $cards[] = [
                'tone' => 'campaign',
                'title' => translate('Wholesale campaigns'),
                'url' => route('admin.analytics.marketing-overview'),
                'stats' => [
                    [translate('Available'), number_format($ownsPromotions ? $wholesale['campaigns']['lifecycle']['active'] : 0)],
                    [translate('Total sale'), $this->compactMoney(usdAmount: $campaignSales), $this->fullMoney(usdAmount: $campaignSales)],
                ],
            ];
        }

        $cards[] = [
            'tone' => 'promotion',
            'title' => translate('Promotion performance'),
            'url' => route('admin.analytics.promotional-deals'),
            'stats' => [
                [translate('Active deals'), number_format($ownsPromotions ? $this->flashDealAnalyticsService->countRunning() + $this->dealOfTheDayAnalyticsService->count(filters: ['status' => 1]) : 0)],
                [translate('Orders influenced'), number_format($this->orderDetailAnalyticsService->getAttributionTotals(from: $period['start'], to: $period['end'], dimension: OrderDetailAnalyticsService::ATTRIBUTION_DEAL, types: [DealExposureType::FLASH, DealExposureType::FEATURED], businessModule: $module, sellerIs: $sellerIs)['orders'])],
            ],
        ];
        $cards[] = [
            'tone' => 'coupon',
            'title' => translate('Coupon'),
            'url' => route('admin.analytics.coupon-performance'),
            'stats' => [
                [translate('Coupons redeemed'), number_format($coupon['redeemed'])],
                [translate('Discount applied'), $this->compactMoney(usdAmount: $coupon['discount']), $this->fullMoney(usdAmount: $coupon['discount'])],
            ],
        ];
        $cards[] = [
            'tone' => 'discount',
            'title' => translate('Discount'),
            'url' => route('admin.analytics.discount-performance'),
            'stats' => [
                [translate('Discount redeemed'), number_format($discount['redeemed'])],
                [translate('Discount applied'), $this->compactMoney(usdAmount: $discount['discount']), $this->fullMoney(usdAmount: $discount['discount'])],
            ],
        ];

        return $cards;
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total sales'), formula: translate('The value of orders placed in your dates: products, tax and delivery after discounts. Approved refunds are taken off, and canceled, failed and returned orders are left out. Example: orders of $50 and $30 with a $10 refund give $70.'), note: translate('Auction sales are added when the Auction module is on.'), noteModules: [BusinessModule::AUCTION]),
            $this->guideRow(figure: translate('Total orders'), formula: translate('The number of orders placed in your dates, leaving out canceled, failed and returned orders.'), note: translate('Sold auctions are counted as orders when the Auction module is on: an auction counts once the winner pays for it, on the day of payment.'), noteModules: [BusinessModule::AUCTION]),
            $this->guideRow(figure: translate('Platform earnings'), formula: translate('Everything earned on the marketplace in your dates: admin earnings plus vendor earnings. Example: $2,000 for admin and $8,000 for vendors give $10,000.'), note: translate('The same figure as Platform earnings on the Earnings page.')),
            $this->guideRow(figure: translate('Admin earnings'), formula: translate('What the marketplace itself earned: commission on vendor sales, sales of your own in-house products, delivery charges you collect, subscription fees and auction fees. Money that belongs to vendors is not included.'), note: translate('For dates before the accounting records started, the figure comes from the older earning report.')),
            $this->guideRow(figure: translate('Expenses'), formula: translate('Money the marketplace paid out of its own pocket: discounts and free delivery you funded, wallet top-up bonuses, referral rewards, loyalty points converted to wallet money, deliveryman earnings, courier fees and wallet adjustments.'), note: translate('Loyalty points become an expense only when a customer converts them to wallet money, not when they are earned. For dates before the accounting records started, the older expense report is used.')),
            $this->guideRow(figure: translate('Profit / loss'), formula: translate('Admin earnings minus expenses. Vendor earnings belong to vendors, so they do not change profit. Example: $5,000 earned and $1,200 spent give a profit of $3,800. A negative number means a loss.'), note: translate('Tax customers pay on products and delivery is held for the government, so it is not earnings and does not change profit.')),
            $this->guideRow(figure: translate('Ownership'), formula: translate('All shows the whole marketplace. In-house keeps your own store\'s orders, products and admin auctions; Vendors keeps vendor orders, vendor products and vendor and customer auctions. Earnings and expenses follow the same split from the accounting records.'), note: translate('Customers and deliveryman payouts are not owned by a store and always show the full count. Vendors and vendor payouts show 0 under In-house, and active deals and wholesale campaigns show 0 under Vendors. For dates before the accounting records started, earnings and expenses are not split.')),
            $this->guideRow(figure: translate('Business trends'), formula: translate('Sales, orders or profit for each day, week or month. The number above the chart is the total of the selected tab.'), note: translate('Profit appears once the accounting records cover your dates.')),
            $this->guideRow(figure: translate('Order pending, product request, refund request and payouts'), formula: translate('How many things are waiting for you right now: orders not yet confirmed, vendor products waiting for approval, refund requests, and payout requests from vendors and deliverymen.'), note: translate('These counts are live and ignore your dates.')),
            $this->guideRow(figure: translate('Customers, vendors and products'), formula: translate('Totals for all time, not only your dates. The walk-in customer used for in-store sales is not counted.')),
            $this->guideRow(figure: translate('Wholesale campaigns'), formula: translate('Available is the number of wholesale campaigns running now. Total sale is what campaign items sold for in your dates.'), modules: [BusinessModule::WHOLESALE]),
            $this->guideRow(figure: translate('Promotion performance'), formula: translate('Active deals are the flash deals running now plus the active deals of the day. Orders influenced are orders in your dates with an item bought through a flash or featured deal.')),
            $this->guideRow(figure: translate('Coupons redeemed'), formula: translate('Orders in your dates that used a coupon. Discount applied is the total coupon discount on those orders. Example: 3 orders with a $5 coupon each give 3 redeemed and $15 applied.')),
            $this->guideRow(figure: translate('Discount redeemed'), formula: translate('Orders in your dates with at least one discounted product. Discount applied is the total product discount given on them.')),
        ]);
    }
}
