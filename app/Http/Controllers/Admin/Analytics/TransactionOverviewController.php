<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Exports\Analytics\LedgerTransactionsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\CustomerService;
use App\Services\New\DeliveryManService;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\Ledger\LedgerJournalFigureService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Services\New\ShopService;
use App\Services\New\WithdrawRequestService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\LedgerEntryPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TransactionOverviewController extends Controller
{
    use AnalyticsPresentationTrait;
    use LedgerEntryPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'transaction-overview';

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const TREND_TABS = ['transactions', 'amount', 'average'];

    private const CATEGORY_TONES = [
        LedgerEvent::CATEGORY_ORDERS => 'txn-orders',
        LedgerEvent::CATEGORY_ORDER_EDITS => 'txn-order-edits',
        LedgerEvent::CATEGORY_REFUNDS => 'txn-refunds',
        LedgerEvent::CATEGORY_WALLET => 'txn-wallet',
        LedgerEvent::CATEGORY_LOYALTY => 'txn-loyalty',
        LedgerEvent::CATEGORY_WITHDRAWALS => 'txn-withdrawals',
        LedgerEvent::CATEGORY_CASH => 'txn-cash',
        LedgerEvent::CATEGORY_AUCTION => 'txn-auction',
        LedgerEvent::CATEGORY_OPENING => 'txn-opening',
    ];

    private ?bool $isJournalFiguresCaughtUp = null;

    public function __construct(
        private readonly LedgerReportService $ledgerReportService,
        private readonly LedgerDailySummaryService $ledgerDailySummaryService,
        private readonly LedgerJournalFigureService $ledgerJournalFigureService,
        private readonly CustomerService $customerService,
        private readonly ShopService $shopService,
        private readonly DeliveryManService $deliveryManService,
        private readonly OrderService $orderService,
        private readonly RefundRequestService $refundRequestService,
        private readonly WithdrawRequestService $withdrawRequestService,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $category = $request->validated('category');
        $ownerScope = $this->ownerScope(request: $request);
        $journalTotals = $this->journalTotalsByEvent(from: $period['start'], to: $period['end'], module: $module, moneyMovementsOnly: false, ownerScope: $ownerScope);
        $transactions = $this->journals(request: $request, period: $period, module: $module, dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'))->withQueryString();

        return view('admin-views.analytics.transactions', [
            ...$this->overview(period: $period, module: $module, ownerScope: $ownerScope),
            'pageTitle' => translate('Transactions'),
            'pageSubtitle' => translate('Every money movement in the ledger: orders, refunds, wallet, loyalty, withdrawals, cash collection and auction fees.'),
            'filterUrl' => route('admin.analytics.transaction-overview'),
            'exportUrl' => route('admin.analytics.transaction-overview.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.transaction-overview.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'tab' => $category ?? 'all',
            'tabs' => $this->tabs(request: $request, current: $this->categoryTotals(eventTotals: $journalTotals, categories: $this->shownCategories())),
            'transactions' => $transactions,
            'ledgerRows' => $this->ledgerRows(journals: $transactions->items()),
            'typeOptions' => $this->typeOptions(eventTotals: $journalTotals, category: $category),
            'selectedType' => $request->validated('type'),
            'emptyMessage' => $transactions->total() > 0 ? translate('No records on this page') : translate('No transactions in this period'),
            'searchQuery' => $this->carriedQuery(request: $request, except: ['search', 'page']),
            'typeQuery' => $this->carriedQuery(request: $request, except: ['type', 'page']),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(period: $period, module: $module, ownerScope: $this->ownerScope(request: $request));
        $activity = $overview['activity'];

        return $this->downloadOverviewExport(
            title: translate('Transaction overview report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]],
            rows: [
                ...$this->overviewKpiRows(section: translate('Transaction summary'), cards: $overview['summary']),
                $this->overviewRow(section: translate('Transaction activity'), metric: translate('Transaction volume'), current: $activity['volume'], previous: $activity['previous_volume'], change: $this->overviewChange(growth: $activity['volume_growth'])),
                $this->overviewRow(section: translate('Transaction activity'), metric: translate('Transaction value'), current: $activity['value_full'], previous: $activity['previous_value_full']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function ownerScope(FilterRequest $request): ?array
    {
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());

        if ($sellerIs === null) {
            return null;
        }

        $sources = [
            LedgerReportService::OWNER_SOURCE_ORDER => $this->orderService->getSellerIsIdQuery(sellerIs: $sellerIs),
            LedgerReportService::OWNER_SOURCE_REFUND => $this->refundRequestService->getOrderSellerIsIdQuery(sellerIs: $sellerIs),
        ];

        if ($request->scope() === AnalyticsPeriod::SCOPE_VENDOR) {
            $sources[LedgerReportService::OWNER_SOURCE_WITHDRAW_REQUEST] = $this->withdrawRequestService->getVendorIdQuery();
        }

        return $this->ledgerOwnerScope(scope: $request->scope(), sources: $sources);
    }

    private function overview(array $period, ?string $module, ?array $ownerScope): array
    {
        $currentTotals = $this->journalTotalsByEvent(from: $period['start'], to: $period['end'], module: $module, moneyMovementsOnly: true, ownerScope: $ownerScope);
        $previousTotals = $this->journalTotalsByEvent(from: $period['previous_start'], to: $period['previous_end'], module: $module, moneyMovementsOnly: true, ownerScope: $ownerScope);
        $current = $this->categoryTotals(eventTotals: $currentTotals, categories: $this->moneyMovementCategories());
        $previous = $this->categoryTotals(eventTotals: $previousTotals, categories: $this->moneyMovementCategories());
        $categories = $this->categoryRows(current: $current, previous: $previous);
        $grandTotal = $this->grandTotal(categoryTotals: $current);
        $previousGrandTotal = $this->grandTotal(categoryTotals: $previous);

        return [
            'guide' => $this->guide(breakdowns: $this->totalBreakdowns(categoryTotals: $current, grandTotal: $grandTotal, caption: $period['label'])),
            'summary' => $this->summary(current: $grandTotal, previous: $previousGrandTotal, period: $period),
            'activity' => $this->activity(current: $grandTotal, previous: $previousGrandTotal, period: $period),
            'types' => $this->types(categories: $categories),
            'earnings' => $this->commissionAndDelivery(period: $period, module: $module, ownerScope: $ownerScope),
            'statuses' => $categories,
            'trend' => $this->trend(period: $period, module: $module, ownerScope: $ownerScope),
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_TRANSACTION_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        $period = $this->reportPeriod(request: $request);

        return min(self::EXPORT_ROW_LIMIT, $this->journals(request: $request, period: $period, module: $request->businessModule(), dataLimit: 1, page: null)->total());
    }

    public function exportDetails(FilterRequest $request): LedgerTransactionsExport
    {
        $period = $this->reportPeriod(request: $request);
        $journals = $this->journals(request: $request, period: $period, module: $request->businessModule(), dataLimit: self::EXPORT_ROW_LIMIT, page: null);

        $category = $request->validated('category');
        $type = $request->validated('type');
        $criteria = [
            translate('Date range') => $period['label'],
            translate('Module') => $this->exportModuleLabel(module: $request->businessModule()),
            translate('Ownership') => $this->scopeLabels()[$request->scope()],
            translate('Category') => $category === null ? translate('All') : LedgerEvent::categoryLabels()[$category],
            translate('Type') => $type === null ? translate('All types') : LedgerEvent::label($type),
        ];

        return new LedgerTransactionsExport(
            rows: $this->ledgerRows(journals: $journals->items()),
            filters: $this->exportFilters(criteria: $criteria, searchValue: $request->validated('search')),
            currencySymbol: getCurrencySymbol(currencyCode: getCurrencyCode()),
        );
    }

    private function journals(FilterRequest $request, array $period, ?string $module, int $dataLimit, ?int $page): LengthAwarePaginator
    {
        $ownerScope = $this->ownerScope(request: $request);

        if (blank($request->validated('search')) && $this->usesJournalFigures(ownerScope: $ownerScope)) {
            $journalPage = $this->ledgerJournalFigureService->getJournalPage(from: $period['start'], to: $period['end'], businessModule: $module, events: $this->selectedEvents(request: $request), dataLimit: $dataLimit, page: $page);

            return $this->ledgerReportService->getJournalListPage(pageJournalIds: $journalPage['ids'], total: $journalPage['total'], dataLimit: $dataLimit, page: $page);
        }

        return $this->ledgerReportService->getJournalList(
            from: $period['start'],
            to: $period['end'],
            businessModule: $module,
            events: $this->selectedEvents(request: $request),
            searchValue: $request->validated('search'),
            dataLimit: $dataLimit,
            page: $page,
            ownerScope: $ownerScope,
        );
    }

    private function selectedEvents(FilterRequest $request): array
    {
        $type = $request->validated('type');
        $category = $request->validated('category');
        $categoryEvents = $category === null ? $this->shownEvents() : $this->shownCategories()[$category];

        if ($type !== null && in_array($type, $categoryEvents, true)) {
            return [$type];
        }

        return $categoryEvents;
    }

    private function shownEvents(): array
    {
        return array_values(array_diff(array_keys(LedgerEvent::labels()), LedgerEvent::POINTS_ONLY));
    }

    private function shownCategories(): array
    {
        return array_map(fn (array $events): array => array_values(array_diff($events, LedgerEvent::POINTS_ONLY)), LedgerEvent::CATEGORIES);
    }

    private function moneyMovementCategories(): array
    {
        return array_filter($this->shownCategories(), fn (array $events): bool => array_diff($events, LedgerEvent::WITHOUT_MONEY_MOVEMENT) !== []);
    }

    private function categoryTotals(array $eventTotals, array $categories): array
    {
        $totals = [];

        foreach ($categories as $category => $events) {
            $totals[$category] = ['transactions' => 0, 'amount' => 0.0];

            foreach ($events as $event) {
                $totals[$category]['transactions'] += $eventTotals[$event]['journals'] ?? 0;
                $totals[$category]['amount'] += $eventTotals[$event]['amount'] ?? 0.0;
            }
        }

        return $totals;
    }

    private function grandTotal(array $categoryTotals): array
    {
        return [
            'transactions' => array_sum(array_column($categoryTotals, 'transactions')),
            'amount' => array_sum(array_column($categoryTotals, 'amount')),
        ];
    }

    private function totalBreakdowns(array $categoryTotals, array $grandTotal, string $caption): array
    {
        $labels = LedgerEvent::categoryLabels();
        $countLines = [];
        $amountLines = [];

        foreach ($categoryTotals as $category => $totals) {
            $countLines[] = $this->guideLine(label: $labels[$category], value: $totals['transactions'], isMoney: false, isOptional: true);
            $amountLines[] = $this->guideLine(label: $labels[$category], value: $totals['amount'], isOptional: true);
        }

        return [
            $this->guideBreakdown(title: translate('How total transactions are made up'), caption: $caption, lines: $countLines, totalLabel: translate('Total transactions'), total: $grandTotal['transactions'], isMoney: false),
            $this->guideBreakdown(title: translate('How total transaction value is made up'), caption: $caption, lines: $amountLines, totalLabel: translate('Total transaction value'), total: $grandTotal['amount']),
            $this->guideBreakdown(
                title: translate('How the average transaction value is worked out'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Total transaction value'), value: $grandTotal['amount'], operator: ''),
                    $this->guideLine(label: translate('Total transactions'), value: $grandTotal['transactions'], operator: self::GUIDE_DIVIDE, isMoney: false),
                ],
                totalLabel: translate('Average transaction value'),
                total: $grandTotal['transactions'] > 0 ? $grandTotal['amount'] / $grandTotal['transactions'] : 0.0,
                isFormula: true,
            ),
        ];
    }

    private function summary(array $current, array $previous, array $period): array
    {
        $average = $current['transactions'] > 0 ? $current['amount'] / $current['transactions'] : 0.0;
        $previousAverage = $previous['transactions'] > 0 ? $previous['amount'] / $previous['transactions'] : 0.0;

        return [
            ['label' => translate('Total transactions'), 'value' => number_format($current['transactions']), 'full_value' => number_format($current['transactions']), 'full_previous' => number_format($previous['transactions']), 'growth' => $this->growthBadge(current: $current['transactions'], previous: $previous['transactions']), 'tone' => 'good', 'note' => translate('Number of payments recorded in this period')],
            ['label' => translate('Total transaction value'), 'value' => $this->kpiMoney(usdAmount: $current['amount']), 'full_value' => $this->fullMoney(usdAmount: $current['amount']), 'full_previous' => $this->fullMoney(usdAmount: $previous['amount']), 'growth' => $this->growthBadge(current: $current['amount'], previous: $previous['amount']), 'tone' => 'navy', 'note' => translate('Total amount of money across those payments')],
            ['label' => translate('Average transaction value'), 'value' => $this->kpiMoney(usdAmount: $average), 'full_value' => $this->fullMoney(usdAmount: $average), 'full_previous' => $this->fullMoney(usdAmount: $previousAverage), 'growth' => $this->growthBadge(current: $average, previous: $previousAverage), 'tone' => 'amber', 'bar' => $this->sharePercent(part: $average, total: max($average, $previousAverage)), 'note' => $this->previousAmountNote(period: $period, amount: $this->fullMoney(usdAmount: $previousAverage))],
        ];
    }

    private function activity(array $current, array $previous, array $period): array
    {
        $isOneDay = $period['start']->isSameDay($period['end']);
        $previousLabel = $this->comparisonLabels(period: $period)['previous'];
        $difference = $current['transactions'] - $previous['transactions'];
        $largest = max($current['amount'], $previous['amount'], 0.000001);

        return [
            'volume' => number_format($current['transactions']),
            'volume_growth' => $this->growthBadge(current: $current['transactions'], previous: $previous['transactions']),
            'previous_volume' => number_format($previous['transactions']),
            'volume_tone' => $difference < 0 ? 'bad' : 'good',
            'volume_difference' => $isOneDay
                ? (isSingularCount(($difference >= 0 ? '+' : '').number_format($difference)) ? translate(':count transaction against :day', ['count' => ($difference >= 0 ? '+' : '').number_format($difference), 'day' => $previousLabel]) : translate(':count transactions against :day', ['count' => ($difference >= 0 ? '+' : '').number_format($difference), 'day' => $previousLabel]))
                : (isSingularCount(($difference >= 0 ? '+' : '').number_format($difference)) ? translate(':count transaction against the previous period', ['count' => ($difference >= 0 ? '+' : '').number_format($difference)]) : translate(':count transactions against the previous period', ['count' => ($difference >= 0 ? '+' : '').number_format($difference)])),
            'value' => $this->kpiMoney(usdAmount: $current['amount']),
            'previous_value' => $this->kpiMoney(usdAmount: $previous['amount']),
            'value_full' => $this->fullMoney(usdAmount: $current['amount']),
            'previous_value_full' => $this->fullMoney(usdAmount: $previous['amount']),
            'value_bar' => $this->sharePercent(part: $current['amount'], total: $largest),
            'previous_value_bar' => $this->sharePercent(part: $previous['amount'], total: $largest),
        ];
    }

    private function categoryRows(array $current, array $previous): array
    {
        $labels = LedgerEvent::categoryLabels();
        $totalCount = array_sum(array_column($current, 'transactions'));
        $totalAmount = array_sum(array_column($current, 'amount'));
        $rows = [];

        foreach ($current as $category => $totals) {
            $previousCount = $previous[$category]['transactions'] ?? 0;

            $rows[] = [
                'key' => self::CATEGORY_TONES[$category],
                'category' => $category,
                'label' => $labels[$category],
                'count' => $totals['transactions'],
                'value' => number_format($totals['transactions']),
                'previous_value' => number_format($previousCount),
                'share' => $this->sharePercent(part: $totals['transactions'], total: $totalCount),
                'amount' => $totals['amount'],
                'amount_value' => $this->fullMoney(usdAmount: $totals['amount']),
                'amount_share' => $this->sharePercent(part: $totals['amount'], total: $totalAmount),
                'comparison' => number_format($totals['transactions']).' / '.number_format($previousCount),
                'growth' => $this->growthBadge(current: $totals['transactions'], previous: $previousCount),
            ];
        }

        return $rows;
    }

    private function types(array $categories): array
    {
        $rows = array_map(fn (array $row): array => [
            'label' => $row['label'],
            'amount' => $row['amount'],
            'value' => $row['amount_value'],
            'share' => $row['amount_share'],
            'tone' => $row['key'],
        ], array_values(array_filter($categories, fn (array $row): bool => $row['amount'] > 0)));

        usort($rows, fn (array $first, array $second): int => $second['amount'] <=> $first['amount']);

        return ['top' => $rows[0] ?? null, 'rows' => $rows];
    }

    private function commissionAndDelivery(array $period, ?string $module, ?array $ownerScope): array
    {
        $accountCodes = [LedgerAccount::COMMISSION_REVENUE, LedgerAccount::AUCTION_COMMISSION_REVENUE, LedgerAccount::SHIPPING_REVENUE, LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::PAYABLE_TO_DELIVERY_MEN];
        $net = $ownerScope === null
            ? $this->ledgerDailySummaryService->getNetCreditsByAccountAndTag(from: $period['start'], to: $period['end'], accountCodes: $accountCodes, businessModule: $module)
            : $this->ledgerReportService->getNetCreditsByAccountAndTag(from: $period['start'], to: $period['end'], accountCodes: $accountCodes, businessModule: $module, ownerScope: $ownerScope);
        $figures = [
            ['label' => translate('Commission'), 'earner' => translate('Admin'), 'tone' => 'completed', 'amount' => ($net[LedgerAccount::COMMISSION_REVENUE][LedgerTag::COMMISSION] ?? 0.0) + ($net[LedgerAccount::AUCTION_COMMISSION_REVENUE][LedgerTag::COMMISSION] ?? 0.0)],
            ['label' => translate('Delivery charge'), 'earner' => translate('Admin'), 'tone' => 'navy', 'amount' => $net[LedgerAccount::SHIPPING_REVENUE][LedgerTag::SHIPPING] ?? 0.0],
            ['label' => translate('Delivery charge'), 'earner' => translate('Vendors'), 'tone' => 'pending', 'amount' => $net[LedgerAccount::PAYABLE_TO_VENDORS][LedgerTag::SHIPPING] ?? 0.0],
            ['label' => translate('Delivery incentive'), 'earner' => translate('Delivery men'), 'tone' => 'disbursed', 'amount' => $net[LedgerAccount::PAYABLE_TO_DELIVERY_MEN][LedgerTag::INCENTIVE] ?? 0.0],
        ];
        $total = array_sum(array_map(fn (array $figure): float => max($figure['amount'], 0.0), $figures));

        return array_map(fn (array $figure): array => [
            'label' => $figure['label'],
            'earner' => $figure['earner'],
            'tone' => $figure['tone'],
            'value' => $this->fullMoney(usdAmount: $figure['amount']),
            'share' => $this->sharePercent(part: max($figure['amount'], 0.0), total: $total),
        ], $figures);
    }

    private function journalTotalsByEvent(CarbonInterface $from, CarbonInterface $to, ?string $module, bool $moneyMovementsOnly, ?array $ownerScope): array
    {
        return $this->usesJournalFigures(ownerScope: $ownerScope)
            ? $this->ledgerJournalFigureService->getJournalTotalsByEvent(from: $from, to: $to, businessModule: $module, moneyMovementsOnly: $moneyMovementsOnly)
            : $this->ledgerReportService->getJournalTotalsByEvent(from: $from, to: $to, businessModule: $module, moneyMovementsOnly: $moneyMovementsOnly, ownerScope: $ownerScope);
    }

    private function journalTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $module, ?array $ownerScope): array
    {
        return $this->usesJournalFigures(ownerScope: $ownerScope)
            ? $this->ledgerJournalFigureService->getJournalTrend(from: $from, to: $to, interval: $interval, businessModule: $module, events: $this->shownEvents(), moneyMovementsOnly: true)
            : $this->ledgerReportService->getJournalTrend(from: $from, to: $to, interval: $interval, businessModule: $module, events: $this->shownEvents(), moneyMovementsOnly: true, ownerScope: $ownerScope);
    }

    private function usesJournalFigures(?array $ownerScope): bool
    {
        return $ownerScope === null && ($this->isJournalFiguresCaughtUp ??= $this->ledgerJournalFigureService->isCaughtUp());
    }

    private function trend(array $period, ?string $module, ?array $ownerScope): array
    {
        $current = $this->journalTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], module: $module, ownerScope: $ownerScope);
        $previous = $this->journalTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], module: $module, ownerScope: $ownerScope);
        $series = [];
        $labels = [];

        foreach (self::TREND_TABS as $tab) {
            $compared = $this->compareSeries(period: $period, current: $current, previous: $previous, value: fn (?array $bucket): float => $this->trendValue(tab: $tab, bucket: $bucket));
            $labels = $compared['labels'];
            $series[$tab] = ['current' => $compared['current'], 'previous' => $compared['previous']];
        }

        $currentTotals = ['transactions' => array_sum(array_column($current, 'transactions')), 'amount' => array_sum(array_column($current, 'amount'))];
        $previousTotals = ['transactions' => array_sum(array_column($previous, 'transactions')), 'amount' => array_sum(array_column($previous, 'amount'))];
        $currentAverage = $currentTotals['transactions'] > 0 ? $currentTotals['amount'] / $currentTotals['transactions'] : 0.0;
        $previousAverage = $previousTotals['transactions'] > 0 ? $previousTotals['amount'] / $previousTotals['transactions'] : 0.0;
        $tabs = ['transactions' => translate('Total transactions'), 'amount' => translate('Transaction value'), 'average' => translate('Average value')];

        return [
            'type' => 'area',
            'tab' => 'transactions',
            'color' => '#10b981',
            'labels' => $labels,
            'series' => $series,
            'tabs' => $tabs,
            'headline' => [
                'transactions' => ['value' => number_format($currentTotals['transactions']), 'title' => null, 'growth' => $this->growthBadge(current: $currentTotals['transactions'], previous: $previousTotals['transactions'])],
                'amount' => ['value' => $this->compactMoney(usdAmount: $currentTotals['amount']), 'title' => $this->fullMoney(usdAmount: $currentTotals['amount']), 'growth' => $this->growthBadge(current: $currentTotals['amount'], previous: $previousTotals['amount'])],
                'average' => ['value' => $this->fullMoney(usdAmount: $currentAverage), 'title' => null, 'growth' => $this->growthBadge(current: $currentAverage, previous: $previousAverage)],
            ],
            'money' => ['transactions' => false, 'amount' => true, 'average' => true],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function trendValue(string $tab, ?array $bucket): float
    {
        if ($bucket === null) {
            return 0.0;
        }

        return match ($tab) {
            'transactions' => (float) $bucket['transactions'],
            'amount' => $this->chartMoney(usdAmount: $bucket['amount']),
            default => $bucket['transactions'] > 0 ? $this->chartMoney(usdAmount: $bucket['amount'] / $bucket['transactions']) : 0.0,
        };
    }

    private function tabs(FilterRequest $request, array $current): array
    {
        $query = $request->except(['category', 'type', 'page']);
        $tabs = [[
            'key' => 'all',
            'label' => translate('All').' ('.number_format(array_sum(array_column($current, 'transactions'))).')',
            'url' => route('admin.analytics.transaction-overview', $query),
        ]];

        foreach (array_diff_key(LedgerEvent::categoryLabels(), [LedgerEvent::CATEGORY_OPENING => true]) as $category => $label) {
            $tabs[] = [
                'key' => $category,
                'label' => $label.' ('.number_format($current[$category]['transactions']).')',
                'url' => route('admin.analytics.transaction-overview', array_merge($query, ['category' => $category])),
            ];
        }

        return $tabs;
    }

    private function typeOptions(array $eventTotals, ?string $category): array
    {
        $events = $category === null ? $this->shownEvents() : $this->shownCategories()[$category];
        $options = [];

        foreach ($events as $event) {
            if (isset($eventTotals[$event])) {
                $options[$event] = LedgerEvent::label($event).' ('.number_format($eventTotals[$event]['journals']).')';
            }
        }

        return $options;
    }

    private function ledgerRows(array $journals): array
    {
        $linesByJournal = $this->ledgerReportService->getJournalLines(journalIds: array_map(fn (object $journal): int => (int) $journal->id, $journals));
        $partyNames = $this->partyNames(linesByJournal: $linesByJournal);
        $categoryLabels = LedgerEvent::categoryLabels();

        return array_map(function (object $journal) use ($linesByJournal, $partyNames, $categoryLabels): array {
            $lines = $linesByJournal[$journal->id] ?? [];
            $effects = $this->journalEffects(lines: $lines, partyNames: $partyNames);
            $entries = $this->journalEntries(lines: $lines, partyNames: $partyNames);
            $commission = $this->journalCommission(lines: $lines);
            $status = LedgerEvent::statusOf(event: $journal->event);

            return [
                'date' => date('d M Y, h:i A', strtotime($journal->occurred_at)),
                'number' => $journal->number,
                'type' => LedgerEvent::label($journal->event),
                'category' => $categoryLabels[LedgerEvent::categoryOf($journal->event)] ?? '—',
                'reference' => $this->journalReference(sourceType: $journal->source_type, sourceId: (string) $journal->source_id, segment: $journal->segment),
                'transaction_ref' => $journal->transaction_ref ?: '—',
                'payment_method' => $journal->payment_method ? ucwords(str_replace('_', ' ', $journal->payment_method)) : '—',
                'module_label' => $this->moduleLabels()[$journal->segment] ?? '—',
                'effects' => $effects,
                'entries' => $entries,
                'effects_text' => $this->effectsText(effects: $effects),
                'entries_text' => $this->entriesText(entries: $entries),
                'amount' => $this->fullMoney(usdAmount: (float) $journal->amount),
                'amount_value' => $this->chartMoney(usdAmount: (float) $journal->amount),
                'commission' => $this->fullMoney(usdAmount: $commission),
                'net' => $this->fullMoney(usdAmount: (float) $journal->amount - $commission),
                'status' => $status,
                'status_label' => $this->journalStatusLabels()[$status],
            ];
        }, $journals);
    }

    private function journalCommission(array $lines): float
    {
        $commission = 0.0;

        foreach ($lines as $line) {
            if (in_array($line->account_code, LedgerAccount::commissionCodes(), true)) {
                $commission += LedgerAccount::balanceEffect(accountType: $line->account_type, debit: (float) $line->debit, credit: (float) $line->credit);
            }
        }

        return abs($commission);
    }

    private function journalStatusLabels(): array
    {
        return [
            LedgerEvent::STATUS_COMPLETED => translate('Completed'),
            LedgerEvent::STATUS_PROCESSING => translate('Processing'),
            LedgerEvent::STATUS_DENIED => translate('Denied'),
        ];
    }

    private function partyNames(array $linesByJournal): array
    {
        $ids = $this->partyIdsByType(linesByJournal: $linesByJournal);

        return [
            LedgerAccount::PARTY_CUSTOMER => $this->customerService->getNamesByIds(ids: $ids[LedgerAccount::PARTY_CUSTOMER]),
            LedgerAccount::PARTY_SELLER => $this->shopService->getShopNamesBySellerIds(sellerIds: $ids[LedgerAccount::PARTY_SELLER]),
            LedgerAccount::PARTY_DELIVERY_MAN => $this->deliveryManService->getNamesByIds(ids: $ids[LedgerAccount::PARTY_DELIVERY_MAN]),
        ];
    }

    private function registeredRoute(string $name, array $parameters): ?string
    {
        return Route::has($name) ? route($name, $parameters) : null;
    }

    private function journalReference(?string $sourceType, string $sourceId, ?string $segment): array
    {
        $isWholesale = $segment === BusinessModule::WHOLESALE;

        return match ($sourceType) {
            'order' => ['label' => translate('Order #:id', ['id' => $sourceId]), 'url' => $this->registeredRoute(name: $isWholesale ? 'admin.wholesale.orders.details' : 'admin.retail.orders.details', parameters: ['id' => $sourceId])],
            'refund' => ['label' => translate('Refund #:id', ['id' => $sourceId]), 'url' => $this->registeredRoute(name: $isWholesale ? 'admin.wholesale.refund-section.refund.details' : 'admin.retail.refund-section.refund.details', parameters: ['id' => $sourceId])],
            'withdraw_request' => ['label' => translate('Withdrawal #:id', ['id' => $sourceId]), 'url' => null],
            'wallet_transaction' => ['label' => translate('Wallet transaction #:id', ['id' => $sourceId]), 'url' => route('admin.people.customer.wallet.report')],
            'loyalty_point_transaction' => ['label' => translate('Loyalty point entry #:id', ['id' => $sourceId]), 'url' => route('admin.people.customer.loyalty.report')],
            'delivery_man_transaction' => ['label' => translate('Cash collection #:id', ['id' => $sourceId]), 'url' => null],
            'vendor_cash_collection' => ['label' => translate('Vendor cash collection #:id', ['id' => $sourceId]), 'url' => null],
            LedgerPostingService::SOURCE_DELIVERY_MAN_EARNING_SETTLEMENT => ['label' => translate('Deliveryman earning settlement #:id', ['id' => $sourceId]), 'url' => null],
            default => ['label' => $sourceId !== '' ? '#'.$sourceId : '—', 'url' => null],
        };
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total transactions'), formula: translate('The number of times money moved in your dates, such as a paid order, a refund, a wallet top-up or a payout. Each movement is counted once, however many people it touched.'), note: translate('Steps that move no new money are left out: opening balances, payout requests that are still waiting or were denied, delivering an order that was already paid online, and paying out a refund that was already approved. Canceled entries and their corrections are left out too.')),
            $this->guideRow(figure: translate('Total transaction value'), formula: translate('The money moved by all those transactions, added together. Example: a $50 order payment and a $20 refund give $70.')),
            $this->guideRow(figure: translate('Average transaction value'), formula: translate('Total transaction value divided by the number of transactions. Example: $700 over 10 transactions is $70 each.')),
            $this->guideRow(figure: translate('Transactions by category'), formula: translate('Transactions grouped by kind, such as order payments, refunds, wallet, loyalty points, withdrawals, cash collection and auction, with each group\'s share of the count. Order payments count each money movement of an order, not orders: a cash on delivery order delivered by a deliveryman adds two, the order payment and the deliveryman earning. Top category is the group that moved the most money.')),
            $this->guideRow(figure: translate('Commission and delivery charge'), formula: translate('Commission is what the marketplace earned from vendor sales in your dates, after refunds. Delivery charge is split by who earned it: admin when the marketplace ships and vendors when they ship themselves. Delivery incentive is what deliverymen earn for each delivery they make.')),
            $this->guideRow(figure: translate('Transaction details'), formula: translate('Every recorded money movement in your dates, sorted into tabs by kind. This list also shows the entries the totals above leave out, such as opening balances.')),
        ]);
    }
}
