<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Enums\LedgerEvent;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderTransactionAnalyticsService;
use App\Services\New\Analytics\RefundRequestAnalyticsService;
use App\Services\New\Analytics\VendorEarningBuilder;
use App\Services\New\EarningReportService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\Ledger\LedgerJournalFigureService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

class EarningsOverviewController extends FinancialBaseController
{
    private const DETAIL_PAGE_SIZE = 10;

    private const VENDOR_EARNING_SPLIT_CACHE_KEY = 'analytics.earnings-vendor-split';

    private const CACHE_DATE_FORMAT = 'Y-m-d H:i:s.u';

    private ?bool $isJournalFiguresCaughtUp = null;

    public function __construct(
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly OrderTransactionAnalyticsService $orderTransactionAnalyticsService,
        private readonly LedgerJournalFigureService $ledgerJournalFigureService,
        private readonly VendorEarningBuilder $vendorEarningBuilder,
        RefundRequestAnalyticsService $refundRequestAnalyticsService,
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
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $money = $this->moneyFigures(period: $period, module: $module);
        $isLedger = $money['source'] === self::SOURCE_LEDGER;
        $vendor = $this->vendorEarnings(from: $period['start'], to: $period['end'], module: $module, isLedger: $isLedger);
        $previousVendor = $this->vendorEarnings(from: $period['previous_start'], to: $period['previous_end'], module: $module, isLedger: $isLedger);
        $admin = $money['current']['earnings'];
        $previousAdmin = $money['previous']['earnings'];
        $platform = $admin + $vendor['total'];
        $previousPlatform = $previousAdmin + $previousVendor['total'];
        $adminPerUnit = $platform > 0 ? round($admin / $platform, 2) : 0.0;
        $vendorPerUnit = $platform > 0 ? 1 - $adminPerUnit : 0.0;
        $currencyUnit = setCurrencySymbol(amount: 1, currencyCode: getCurrencyCode());
        $orders = $this->earningDetails(request: $request, period: $period, module: $module, isLedger: $isLedger)->withQueryString();

        return view('admin-views.analytics.earnings', [
            'guide' => $this->guide(breakdowns: [
                $this->platformBreakdown(money: $money, vendor: $vendor, platform: $platform, caption: $period['label']),
                $this->vendorBreakdown(vendor: $vendor, caption: $period['label']),
            ]),
            'pageTitle' => translate('Earnings'),
            'pageSubtitle' => translate('Analyze overall earnings, admin earnings, vendor earnings and earnings trends for the marketplace.'),
            'filterUrl' => route('admin.analytics.earnings-overview'),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'scope' => $request->scope(),
            'summary' => [
                ['label' => translate('Platform earnings'), 'value' => $this->kpiMoney(usdAmount: $platform), 'title' => $this->fullMoney(usdAmount: $platform), 'growth' => $this->growthBadge(current: $platform, previous: $previousPlatform), 'bar' => 100, 'note' => translate('Admin plus vendor earnings'), 'tone' => 'good'],
                ['label' => translate('Admin earnings'), 'value' => $this->kpiMoney(usdAmount: $admin), 'title' => $this->fullMoney(usdAmount: $admin), 'growth' => $this->growthBadge(current: $admin, previous: $previousAdmin), 'bar' => $this->sharePercent(part: $admin, total: $platform), 'note' => translate(':percent% share of total', ['percent' => $this->sharePercent(part: $admin, total: $platform)]), 'tone' => 'navy'],
                ['label' => translate('Vendor earnings'), 'value' => $this->kpiMoney(usdAmount: $vendor['total']), 'title' => $this->fullMoney(usdAmount: $vendor['total']), 'growth' => $this->growthBadge(current: $vendor['total'], previous: $previousVendor['total']), 'bar' => $this->sharePercent(part: $vendor['total'], total: $platform), 'note' => translate(':percent% share of total', ['percent' => $this->sharePercent(part: $vendor['total'], total: $platform)]), 'tone' => 'amber'],
            ],
            'share' => ['admin' => $this->sharePercent(part: max($admin, 0), total: max($admin, 0) + max($vendor['total'], 0)), 'vendor' => $this->sharePercent(part: max($vendor['total'], 0), total: max($admin, 0) + max($vendor['total'], 0)), 'admin_value' => $this->compactMoney(usdAmount: $admin), 'admin_title' => $this->fullMoney(usdAmount: $admin), 'vendor_value' => $this->compactMoney(usdAmount: $vendor['total']), 'vendor_title' => $this->fullMoney(usdAmount: $vendor['total'])],
            'adminBlock' => [
                'value' => $this->kpiMoney(usdAmount: $admin),
                'title' => $this->fullMoney(usdAmount: $admin),
                'growth' => $this->growthBadge(current: $admin, previous: $previousAdmin),
                'previous' => $this->kpiMoney(usdAmount: $previousAdmin),
                'previous_title' => $this->fullMoney(usdAmount: $previousAdmin),
                'share' => $this->sharePercent(part: $admin, total: $platform),
                'per_unit' => setCurrencySymbol(amount: $adminPerUnit, currencyCode: getCurrencyCode()),
                'unit' => $currencyUnit,
                'rows' => $this->rows(values: $money['current']['sources'], labels: $this->earningSourceLabels()),
            ],
            'vendorBlock' => [
                'value' => $this->kpiMoney(usdAmount: $vendor['total']),
                'title' => $this->fullMoney(usdAmount: $vendor['total']),
                'growth' => $this->growthBadge(current: $vendor['total'], previous: $previousVendor['total']),
                'previous' => $this->kpiMoney(usdAmount: $previousVendor['total']),
                'previous_title' => $this->fullMoney(usdAmount: $previousVendor['total']),
                'share' => $this->sharePercent(part: $vendor['total'], total: $platform),
                'per_unit' => setCurrencySymbol(amount: $vendorPerUnit, currencyCode: getCurrencyCode()),
                'unit' => $currencyUnit,
                'rows' => [
                    ['label' => translate('Product sales (:current vs :previous)', ['current' => $this->compactMoney(usdAmount: $vendor['physical']), 'previous' => $this->compactMoney(usdAmount: $previousVendor['physical'])]), 'label_title' => translate('Product sales (:current vs :previous)', ['current' => $this->fullMoney(usdAmount: $vendor['physical']), 'previous' => $this->fullMoney(usdAmount: $previousVendor['physical'])]), 'value' => $this->compactMoney(usdAmount: $vendor['physical']), 'title' => $this->fullMoney(usdAmount: $vendor['physical']), 'share' => $this->sharePercent(part: $vendor['physical'], total: $vendor['total'])],
                    ['label' => translate('Digital goods (:current vs :previous)', ['current' => $this->compactMoney(usdAmount: $vendor['digital']), 'previous' => $this->compactMoney(usdAmount: $previousVendor['digital'])]), 'label_title' => translate('Digital goods (:current vs :previous)', ['current' => $this->fullMoney(usdAmount: $vendor['digital']), 'previous' => $this->fullMoney(usdAmount: $previousVendor['digital'])]), 'value' => $this->compactMoney(usdAmount: $vendor['digital']), 'title' => $this->fullMoney(usdAmount: $vendor['digital']), 'share' => $this->sharePercent(part: $vendor['digital'], total: $vendor['total'])],
                ],
            ],
            'bySource' => $this->rows(values: $money['current']['sources'] + ['vendor_sales' => $vendor['total']], labels: $this->earningSourceLabels() + ['vendor_sales' => translate('Vendor product sales')]),
            'byModule' => $this->byModule(period: $period, module: $module),
            'comparison' => ['current' => $this->compactMoney(usdAmount: $platform), 'current_title' => $this->fullMoney(usdAmount: $platform), 'previous' => $this->compactMoney(usdAmount: $previousPlatform), 'previous_title' => $this->fullMoney(usdAmount: $previousPlatform), 'growth' => $this->moneyGrowthBadge(current: $platform, previous: $previousPlatform), 'growth_title' => $this->moneyGrowthTitle(current: $platform, previous: $previousPlatform)],
            'source' => $money['source'],
            'trend' => $this->trend(period: $period, module: $module, source: $money['source']),
            'orders' => $orders,
            'orderRows' => $isLedger ? $this->journalRows(journals: $orders->items()) : $this->orderRows(orders: $orders->items(), transactions: $this->orderTransactions(orders: $orders->items())),
            'scopeTabs' => [
                AnalyticsPeriod::SCOPE_ALL => [translate('All earnings'), route('admin.analytics.earnings-overview', array_merge($request->query(), ['scope' => AnalyticsPeriod::SCOPE_ALL, 'page' => 1]))],
                AnalyticsPeriod::SCOPE_ADMIN => [translate('Admin earnings'), route('admin.analytics.earnings-overview', array_merge($request->query(), ['scope' => AnalyticsPeriod::SCOPE_ADMIN, 'page' => 1]))],
                AnalyticsPeriod::SCOPE_VENDOR => [translate('Vendor earnings'), route('admin.analytics.earnings-overview', array_merge($request->query(), ['scope' => AnalyticsPeriod::SCOPE_VENDOR, 'page' => 1]))],
            ],
        ]);
    }

    private function earningDetails(FilterRequest $request, array $period, ?string $module, bool $isLedger): LengthAwarePaginator
    {
        if ($isLedger && blank($request->validated('search')) && $this->usesJournalFigures()) {
            return $this->ledgerJournalFigureService->getEarningJournalList(
                from: $period['start'],
                to: $period['end'],
                businessModule: $module,
                scope: $request->scope(),
                dataLimit: self::DETAIL_PAGE_SIZE,
                page: $request->validated('page'),
            );
        }

        if ($isLedger) {
            return $this->ledgerReportService->getEarningJournalList(
                from: $period['start'],
                to: $period['end'],
                businessModule: $module,
                scope: $request->scope(),
                searchValue: $request->validated('search'),
                dataLimit: self::DETAIL_PAGE_SIZE,
                page: $request->validated('page'),
            );
        }

        return $this->orderAnalyticsService->getEarningOrderList(
            from: $period['start'],
            to: $period['end'],
            businessModule: $module,
            scope: $request->scope(),
            searchValue: $request->validated('search'),
            dataLimit: self::DETAIL_PAGE_SIZE,
            page: $request->validated('page'),
        );
    }

    private function usesJournalFigures(): bool
    {
        return $this->isJournalFiguresCaughtUp ??= $this->ledgerJournalFigureService->isCaughtUp();
    }

    private function vendorEarnings(CarbonInterface $from, CarbonInterface $to, ?string $module, bool $isLedger): array
    {
        return AppCache::rememberLatest(
            group: CacheGroup::REPORTS,
            key: self::VENDOR_EARNING_SPLIT_CACHE_KEY,
            params: ['from' => $from->format(self::CACHE_DATE_FORMAT), 'to' => $to->format(self::CACHE_DATE_FORMAT), 'business_module' => $module, 'is_ledger' => $isLedger],
            build: fn (): array => $this->buildVendorEarnings(from: $from, to: $to, module: $module, isLedger: $isLedger),
        );
    }

    private function buildVendorEarnings(CarbonInterface $from, CarbonInterface $to, ?string $module, bool $isLedger): array
    {
        $totals = $isLedger
            ? ($this->usesJournalFigures() ? $this->ledgerJournalFigureService->getVendorEarningTotals(from: $from, to: $to, businessModule: $module) : $this->ledgerReportService->getVendorEarningTotals(from: $from, to: $to, businessModule: $module))
            : $this->orderTransactionAnalyticsService->getSettledVendorEarningTotals(from: $from, to: $to, businessModule: $module);
        $digital = $this->orderDetailAnalyticsService->getVendorEarningsDigitalPart(vendorAmountByOrder: $totals['by_order'], vendorTotal: $totals['total']);

        return ['total' => $totals['total'], 'digital' => $digital, 'physical' => $totals['total'] - $digital];
    }

    private function platformBreakdown(array $money, array $vendor, float $platform, string $caption): array
    {
        $admin = $money['current']['earnings'];

        return $this->guideBreakdown(
            title: translate('How platform earnings are made up'),
            caption: $caption,
            lines: [
                ...$this->keyedLines(values: $money['current']['sources'], labels: $this->earningSourceLabels()),
                $this->guideRemainder(label: translate('Other earnings'), total: $admin, sumOfParts: array_sum($money['current']['sources'])),
                $this->guideLine(label: translate('Admin earnings'), value: $admin, operator: '', isSubtotal: true),
                $this->guideLine(label: translate('Vendor product sales'), value: $vendor['physical'], isOptional: true),
                $this->guideLine(label: translate('Vendor digital goods'), value: $vendor['digital'], isOptional: true),
            ],
            totalLabel: translate('Platform earnings'),
            total: $platform,
        );
    }

    private function vendorBreakdown(array $vendor, string $caption): array
    {
        return $this->guideBreakdown(
            title: translate('How vendor earnings are made up'),
            caption: $caption,
            lines: [
                $this->guideLine(label: translate('Product sales'), value: $vendor['physical']),
                $this->guideLine(label: translate('Digital goods'), value: $vendor['digital']),
            ],
            totalLabel: translate('Vendor earnings'),
            total: $vendor['total'],
        );
    }

    private function rows(array $values, array $labels): array
    {
        $values = array_filter($values, fn (float $value): bool => abs($value) > 0.000001);
        arsort($values);
        $total = array_sum(array_map('abs', $values));

        return array_map(fn (string $key, float $value): array => ['label' => $labels[$key] ?? $key, 'label_title' => null, 'value' => $this->compactMoney(usdAmount: $value), 'title' => $this->fullMoney(usdAmount: $value), 'share' => $this->sharePercent(part: abs($value), total: $total)], array_keys($values), $values);
    }

    private function byModule(array $period, ?string $module): array
    {
        $modules = $module === null ? array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules())) : [$module];
        $values = [];

        foreach ($modules as $key) {
            $money = $this->moneyFigures(period: $period, module: $key);
            $vendorTotal = $key === BusinessModule::AUCTION ? 0.0 : $this->vendorEarningBuilder->getVendorEarningTotal(from: $period['start'], to: $period['end'], businessModule: $key, isLedger: $money['source'] === self::SOURCE_LEDGER);
            $values[$key] = $money['current']['earnings'] + $vendorTotal;
        }

        return $this->rows(values: $values, labels: $this->moduleLabels());
    }

    private function trend(array $period, ?string $module, string $source): array
    {
        $money = $this->moneyTrend(period: $period, module: $module, source: $source);
        $vendor = $source === self::SOURCE_LEDGER
            ? ($this->usesJournalFigures() ? $this->ledgerJournalFigureService->getVendorEarningTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module) : $this->ledgerReportService->getVendorEarningTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module))
            : $this->orderTransactionAnalyticsService->getSettledVendorEarningTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module);
        $buckets = array_keys($this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']));
        $admin = array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $money['current'][$bucket]['revenue'] ?? 0), $buckets);
        $vendorSeries = array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $vendor[$bucket] ?? 0), $buckets);

        return [
            'type' => 'bar-lines',
            'labels' => array_values($this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval'])),
            'lines' => [
                ['name' => translate('Platform earnings'), 'data' => array_map(fn (float $first, float $second): float => round($first + $second, 2), $admin, $vendorSeries)],
                ['name' => translate('Admin earnings'), 'data' => $admin],
                ['name' => translate('Vendor earnings'), 'data' => $vendorSeries],
            ],
            'colors' => ['#10b981', '#1e3a8a', '#f59e0b'],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'isMoney' => true,
        ];
    }

    private function orderTransactions(array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        return $this->orderTransactionAnalyticsService->getList(dataLimit: 'all', filters: ['order_id' => array_map(fn (Model $order): int => (int) $order->id, $orders)])
            ->keyBy('order_id')
            ->all();
    }

    private function orderRows(array $orders, array $transactions): array
    {
        return array_map(function (Model $order) use ($transactions): array {
            $isInhouse = $order->seller_is === 'admin';
            $transaction = $transactions[$order->id] ?? null;
            $commission = (float) ($transaction?->admin_commission ?? $order->admin_commission);
            $admin = $isInhouse ? (float) $order->order_amount : $commission;
            $vendor = $isInhouse ? 0.0 : (float) ($transaction?->seller_amount ?? ((float) $order->order_amount - $commission));
            $isCollected = $order->order_status === OrderAnalyticsService::STATUS_DELIVERED;

            return [
                'date' => $order->created_at?->format('d M Y'),
                'source' => ['label' => translate('Order #:id', ['id' => $order->id]), 'url' => route($order->business_module === BusinessModule::WHOLESALE ? 'admin.wholesale.orders.details' : 'admin.retail.orders.details', ['id' => $order->id])],
                'module' => $order->business_module,
                'module_label' => $this->moduleLabels()[$order->business_module] ?? $order->business_module,
                'type' => $isInhouse ? translate('In-house sale') : translate('Commission and vendor sale'),
                'admin' => $this->fullMoney(usdAmount: $admin),
                'vendor' => $this->fullMoney(usdAmount: $vendor),
                'total' => $this->fullMoney(usdAmount: $admin + $vendor),
                'status' => $isCollected ? ['completed', translate('Collected')] : ['pending', translate('Pending')],
            ];
        }, $orders);
    }

    private function journalRows(array $journals): array
    {
        $categoryLabels = LedgerEvent::categoryLabels();

        return array_map(function (object $journal) use ($categoryLabels): array {
            $admin = (float) $journal->admin_amount;
            $vendor = (float) $journal->vendor_amount;
            $isWholesale = $journal->segment === BusinessModule::WHOLESALE;
            $source = match ($journal->source_type) {
                'order' => ['label' => translate('Order #:id', ['id' => $journal->source_id]), 'url' => route($isWholesale ? 'admin.wholesale.orders.details' : 'admin.retail.orders.details', ['id' => $journal->source_id])],
                'refund' => ['label' => translate('Refund #:id', ['id' => $journal->source_id]), 'url' => route($isWholesale ? 'admin.wholesale.refund-section.refund.details' : 'admin.retail.refund-section.refund.details', ['id' => $journal->source_id])],
                default => ['label' => '#'.$journal->source_id, 'url' => null],
            };

            return [
                'date' => date('d M Y', strtotime($journal->occurred_at)),
                'source' => $source,
                'module' => $journal->segment,
                'module_label' => $this->moduleLabels()[$journal->segment] ?? '—',
                'type' => LedgerEvent::earningLabel(event: $journal->event),
                'admin' => $this->fullMoney(usdAmount: $admin),
                'vendor' => $this->fullMoney(usdAmount: $vendor),
                'total' => $this->fullMoney(usdAmount: $admin + $vendor),
                'status' => [$admin + $vendor < 0 ? 'failed' : 'completed', $categoryLabels[LedgerEvent::categoryOf($journal->event)] ?? '—'],
            ];
        }, $journals);
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Platform earnings'), formula: translate('Everything earned on the marketplace in your dates: admin earnings plus vendor earnings. Example: $2,000 for admin and $8,000 for vendors give $10,000.')),
            $this->guideRow(figure: translate('Admin earnings'), formula: translate('What the marketplace itself earned: commission on vendor sales, sales of your own in-house products, delivery charges you collect, subscription fees and auction fees. Example: a $100 vendor order with 10% commission adds $10.'), note: translate('For dates before the accounting records started, the figure comes from the older earning report.')),
            $this->guideRow(figure: translate('Vendor earnings'), formula: translate('What vendors keep from their sales: the product price, tax and delivery charges they receive, minus your commission and any coupons or refunds they pay for. Example: a $100 sale with $10 commission earns the vendor $90.'), note: translate('For dates before the accounting records started, it is each item\'s sale price minus its share of the commission.')),
            $this->guideRow(figure: translate('Admin share of total'), formula: translate('Admin earnings as a share of platform earnings. The vendor share is the rest. Example: $2,000 of $10,000 is a 20% admin share.')),
            $this->guideRow(figure: translate('Product sales and digital goods'), formula: translate('Vendor earnings split between physical products and digital products, in proportion to what each kind sold in those orders.')),
            $this->guideRow(figure: translate('By module'), formula: translate('Platform earnings for each business module, such as retail and wholesale. Auction shows admin earnings only.'), isModuleComparison: true),
            $this->guideRow(figure: translate('Total growth'), formula: translate('How much platform earnings rose or fell against the previous period. When the previous period had nothing, the amount earned is shown instead.')),
            $this->guideRow(figure: translate('Earnings details'), formula: translate('Each order or refund that changed earnings, with the admin part, the vendor part and the total. Click a reference to open it.'), note: translate('For dates before the accounting records started, each order is listed instead and marked Collected once it is delivered.')),
        ]);
    }
}
