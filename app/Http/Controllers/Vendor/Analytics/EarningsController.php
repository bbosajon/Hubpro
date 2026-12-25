<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\BusinessModule;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Exports\Analytics\EarningDetailsExport;
use App\Exports\Analytics\LedgerTransactionsExport;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderTransactionAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorEarningsReportBuilder;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService;
use App\Services\New\VendorWalletService;
use App\Traits\LedgerEntryPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Utils\OrderManager;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EarningsController extends AnalyticsBaseController
{
    use LedgerEntryPresentationTrait;
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'my-earnings';

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const SETTLEMENT_STATUSES = [OrderTransactionService::STATUS_DISBURSE, OrderTransactionService::STATUS_HOLD];

    private const TAB_LEDGER = 'ledger';

    private const VENDOR_BALANCE_ACCOUNTS = [LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::VENDOR_PAYOUTS_IN_PROCESS, LedgerAccount::CASH_HELD_BY_VENDORS];

    private const REFUND_DETAIL_ROUTES = [
        BusinessModule::RETAIL => 'vendor.retail.refund.details',
        BusinessModule::WHOLESALE => 'vendor.wholesale.refund.details',
    ];

    private const ORDER_DETAIL_ROUTES = [
        BusinessModule::RETAIL => 'vendor.retail.orders.details',
        BusinessModule::WHOLESALE => 'vendor.wholesale.orders.details',
    ];

    private const AUCTION_DETAIL_ROUTE = 'vendor.auction.products.view';

    private const CALCULATION_SIGNS = [
        VendorEarningsReportBuilder::SIGN_PLUS => '+',
        VendorEarningsReportBuilder::SIGN_MINUS => '−',
    ];

    public function __construct(
        private readonly OrderTransactionAnalyticsService $orderTransactionAnalyticsService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly VendorWalletService $vendorWalletService,
        private readonly LedgerReportService $ledgerReportService,
        private readonly VendorEarningsReportBuilder $earningsReportBuilder,
    ) {}

    public function index(FilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $status = $this->settlementStatus(request: $request);
        $figures = $this->periodFigures(period: $period, module: $module);
        $isLedgerTab = $request->validated('status') === self::TAB_LEDGER;
        $details = $isLedgerTab
            ? null
            : $this->detailTable(
                request: $request,
                period: $period,
                module: $module,
                deliveredOrderIds: $figures['deliveredOrderIds'],
                dataLimit: self::DETAIL_PAGE_SIZE,
                page: (int) ($request->validated('page') ?? 1),
            );
        $transactions = $details['list'] ?? $this->ledgerTransactions(request: $request, period: $period, module: $module, dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'));
        $transactions->withQueryString();

        return view('vendor-views.analytics.earnings', [
            ...$this->overview(period: $period, module: $module, figures: $figures),
            'pageTitle' => translate('My earnings'),
            'pageSubtitle' => translate('What you earned from your orders after commission, delivery and discounts.'),
            'filterUrl' => route('vendor.analytics.earnings'),
            'exportUrl' => route('vendor.analytics.earnings.export', $request->except(['page'])),
            'overviewExportUrl' => route('vendor.analytics.earnings.overview-export', $request->except(['page'])),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'transactions' => $transactions,
            'isLedgerTab' => $isLedgerTab,
            'transactionRows' => $details['rows'] ?? [],
            'ledgerRows' => $isLedgerTab ? $this->ledgerRows(journals: $transactions->items()) : [],
            'categoryOptions' => $isLedgerTab ? LedgerEvent::categoryLabels() : [],
            'selectedCategory' => $request->validated('category'),
            'status' => $isLedgerTab ? self::TAB_LEDGER : $status,
            'statusTabs' => $this->statusTabs(request: $request),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(period: $period, module: $module, figures: $this->periodFigures(period: $period, module: $module));
        $calculation = $overview['calculation'];
        $calculationRow = fn (array $row): array => $this->overviewRow(section: translate('Earnings calculation'), metric: $row['label'], current: $row['full_value'], change: $row['share'].'%');

        return $this->downloadOverviewExport(
            title: translate('My earnings report'),
            filters: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)],
            rows: [
                ...$this->overviewKpiRows(section: translate('Earnings summary'), cards: $overview['summary']),
                ...array_map(fn (array $item): array => $this->overviewRow(section: translate('Settlement status'), metric: $item['label'], current: $item['full_value'], change: $item['share'].'% · '.(isSingularCount(number_format($item['count'])) ? translate(':count order', ['count' => number_format($item['count'])]) : translate(':count orders', ['count' => number_format($item['count'])]))), $overview['settlement']['items']),
                ...array_map(fn (array $item): array => $this->overviewRow(section: translate('Wallet'), metric: $item['label'], current: $item['value']), $overview['wallet']),
                ...array_map($calculationRow, [$calculation['before_tax'], $calculation['tax'], $calculation['total']]),
                $this->overviewRow(section: translate('Earnings calculation'), metric: translate('You keep'), current: $calculation['keep_rate'].'%'),
                $this->overviewRow(section: translate('Earnings summary'), metric: translate('My earnings'), current: $overview['comparison']['full_current'], previous: $overview['comparison']['full_previous'], change: $this->overviewChange(growth: $overview['comparison']['growth'])),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function periodFigures(array $period, ?string $module): array
    {
        ['earnings' => $earnings, 'orderSales' => $orderSales] = $this->earningsReportBuilder->periodFigures(sellerId: $this->sellerId(), period: $period, module: $module);

        return [
            'earnings' => $earnings,
            'orderSales' => $orderSales,
            'deliveredOrderIds' => $this->earningsReportBuilder->deliveredOrderIds(sellerId: $this->sellerId(), earnings: $earnings['current'], period: $period, module: $module),
        ];
    }

    private function overview(array $period, ?string $module, array $figures): array
    {
        ['earnings' => $earnings, 'orderSales' => $orderSales, 'deliveredOrderIds' => $deliveredOrderIds] = $figures;
        $productTypeValues = $this->productTypeValues(period: $period, module: $module, earnings: $earnings['current'], deliveredOrderIds: $deliveredOrderIds);

        return [
            'guide' => $this->guide(breakdowns: $this->earningsBreakdowns(earnings: $earnings['current'], orderSales: $orderSales['current'], productTypeValues: $productTypeValues, caption: $period['label'])),
            'source' => $earnings['current']['source'],
            'summary' => $this->summaryCards(earnings: $earnings, orderSales: $orderSales),
            'wallet' => $this->walletStrip(),
            'settlement' => $this->settlement(period: $period, module: $module, earnings: $earnings['current'], deliveredOrderIds: $deliveredOrderIds),
            'calculation' => $this->calculation(earnings: $earnings, orderSales: $orderSales['current']),
            'byProductType' => array_filter($productTypeValues) === [] ? [] : $this->shareRows(values: $productTypeValues, labels: $this->productTypeLabels()),
            'productTypeCaption' => translate('My earnings split by item sales of each product type'),
            'byModule' => $this->moduleRows(period: $period, module: $module),
            'comparison' => [
                'current' => $this->cardMoney(usdAmount: $earnings['current']['earnings']),
                'previous' => $this->cardMoney(usdAmount: $earnings['previous']['earnings']),
                'full_current' => $this->fullMoney(usdAmount: $earnings['current']['earnings']),
                'full_previous' => $this->fullMoney(usdAmount: $earnings['previous']['earnings']),
                'growth' => $this->moneyGrowthBadge(current: $earnings['current']['earnings'], previous: $earnings['previous']['earnings']),
                'growth_title' => $this->moneyGrowthTitle(current: $earnings['current']['earnings'], previous: $earnings['previous']['earnings']),
            ],
            'trend' => $this->trend(period: $period, module: $module),
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        if ($request->validated('status') === self::TAB_LEDGER) {
            $journals = $this->ledgerTransactions(request: $request, period: $period, module: $module, dataLimit: self::EXPORT_ROW_LIMIT, page: null);

            return Excel::download(new LedgerTransactionsExport(rows: $this->ledgerRows(journals: $journals->items()), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)], searchValue: $request->validated('search')), currencySymbol: getCurrencySymbol(currencyCode: getCurrencyCode())), Analytics::EARNING_DETAILS);
        }

        $deliveredOrderIds = $this->earningsReportBuilder->deliveredOrderIds(sellerId: $this->sellerId(), earnings: $this->periodEarnings(from: $period['start'], to: $period['end'], module: $module), period: $period, module: $module);
        $details = $this->detailTable(
            request: $request,
            period: $period,
            module: $module,
            deliveredOrderIds: $deliveredOrderIds,
            dataLimit: self::EXPORT_ROW_LIMIT,
            page: 1,
        );

        return Excel::download(new EarningDetailsExport(rows: $details['rows'], filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module)], searchValue: $request->validated('search'))), Analytics::EARNING_DETAILS);
    }

    private function detailTable(FilterRequest $request, array $period, ?string $module, ?array $deliveredOrderIds, int $dataLimit, int $page): array
    {
        if ($deliveredOrderIds === null) {
            $list = $this->orderTransactionAnalyticsService->getPeriodList(
                from: $period['start'],
                to: $period['end'],
                businessModule: $module,
                status: $this->settlementStatus(request: $request),
                searchValue: $request->validated('search'),
                dataLimit: $dataLimit,
                page: $page,
                sellerId: $this->sellerId(),
            );

            return ['list' => $list, 'rows' => $this->transactionRows(transactions: $list->items())];
        }

        $details = $this->earningsReportBuilder->detailEntries(
            sellerId: $this->sellerId(),
            period: $period,
            module: $module,
            settlement: $this->settlementStatus(request: $request),
            searchValue: $request->validated('search'),
            dataLimit: $dataLimit,
            page: $page,
        );
        $orders = array_values(array_filter(array_column($details['entries'], 'order')));
        $orderIds = array_map(fn (Model $order): int => (int) $order->id, $orders);
        $ledgerEarnings = $this->vendorNetByOrder(orderIds: $orderIds, tags: []);
        $ledgerCommissions = $this->vendorNetByOrder(orderIds: $orderIds, tags: [LedgerTag::COMMISSION]);
        $rows = array_map(fn (array $entry): array => $entry['order'] !== null
            ? $this->settledOrderRow(order: $entry['order'], earning: $ledgerEarnings[(int) $entry['order']->id] ?? null, commission: isset($ledgerCommissions[(int) $entry['order']->id]) ? -$ledgerCommissions[(int) $entry['order']->id] : null)
            : $this->auctionEarningRow(auction: $entry['auction']), $details['entries']);

        return [
            'list' => new LengthAwarePaginator(items: $rows, total: $details['total'], perPage: $details['perPage'], currentPage: $details['page'], options: ['path' => LengthAwarePaginator::resolveCurrentPath()]),
            'rows' => $rows,
        ];
    }

    private function vendorNetByOrder(array $orderIds, array $tags): array
    {
        if ($orderIds === []) {
            return [];
        }

        return $this->ledgerReportService->getPartyNetByOrder(
            accountCode: LedgerAccount::PAYABLE_TO_VENDORS,
            partyType: LedgerAccount::PARTY_SELLER,
            partyId: $this->sellerId(),
            orderIds: $orderIds,
            excludedTags: [LedgerTag::PAYOUT],
            tags: $tags,
        );
    }

    private function settledOrderRow(Model $order, ?float $earning, ?float $commission): array
    {
        $transaction = $order->orderTransaction;
        $module = $order->business_module;
        $detailRoute = self::ORDER_DETAIL_ROUTES[$module] ?? null;
        $isAdminShipped = $order->shipping_responsibility === OrderService::SHIPPING_RESPONSIBILITY_INHOUSE;

        return [
            'order_id' => $order->id,
            'url' => $detailRoute !== null && Route::has($detailRoute) ? route($detailRoute, ['id' => $order->id]) : null,
            'date' => $order->earning_date ? date('d M Y', strtotime((string) $order->earning_date)) : null,
            'module' => $module,
            'module_label' => $this->moduleLabels()[$module] ?? '—',
            'order_amount' => $this->fullMoney(usdAmount: $this->orderAmount(order: $order)),
            'commission' => '−'.$this->fullMoney(usdAmount: $commission ?? (float) ($transaction?->admin_commission ?? 0)),
            'delivery_charge' => $isAdminShipped ? '—' : $this->fullMoney(usdAmount: (float) ($transaction?->delivery_charge ?? $order->shipping_cost ?? 0)),
            'earning' => $this->fullMoney(usdAmount: $earning ?? (float) ($transaction?->seller_amount ?? 0)),
            'status' => $order->is_settled ? ['completed', translate('Settled')] : ['pending', translate('On hold')],
        ];
    }

    private function orderAmount(Model $order): float
    {
        return $order->order_type === OrderService::SOURCE_POS
            ? (float) OrderManager::getOrderTotalPriceSummary(order: $order)['totalAmount']
            : (float) $order->order_amount;
    }

    private function auctionEarningRow(array $auction): array
    {
        $commission = (float) ($auction['commission'] ?? 0);

        return [
            'order_id' => $auction['id'],
            'url' => Route::has(self::AUCTION_DETAIL_ROUTE) ? route(self::AUCTION_DETAIL_ROUTE, ['id' => $auction['id']]) : null,
            'date' => $auction['sold_at'] ? date('d M Y', strtotime($auction['sold_at'])) : null,
            'module' => BusinessModule::AUCTION,
            'module_label' => $this->moduleLabels()[BusinessModule::AUCTION] ?? translate('Auction'),
            'order_amount' => $this->fullMoney(usdAmount: (float) $auction['amount']),
            'commission' => '−'.$this->fullMoney(usdAmount: $commission),
            'delivery_charge' => '—',
            'earning' => $this->fullMoney(usdAmount: (float) $auction['amount'] - $commission),
            'status' => ['completed', translate('Settled')],
        ];
    }

    private function settlementStatus(FilterRequest $request): ?string
    {
        $status = $request->validated('status');

        return in_array($status, self::SETTLEMENT_STATUSES, true) ? $status : null;
    }

    private function periodEarnings(CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        return $this->earningFigures(
            from: $from,
            to: $to,
            module: $module,
        );
    }

    private function summaryCards(array $earnings, array $orderSales): array
    {
        return array_map(fn (array $card): array => [
            'label' => $card['label'],
            'tone' => $card['tone'],
            'value' => $this->kpiMoney(usdAmount: $card['amount']),
            'full_value' => $this->fullMoney(usdAmount: $card['amount']),
            'previous' => $this->kpiMoney(usdAmount: $card['previous']),
            'full_previous' => $this->fullMoney(usdAmount: $card['previous']),
            'growth' => $card['growth'],
            'bar' => $card['bar'],
            'note' => isset($card['split']) ? translate('Paid to admin :paid · Owed to admin :owed', ['paid' => $this->fullMoney(usdAmount: $card['split']['paid']), 'owed' => $this->fullMoney(usdAmount: $card['split']['owed'])]) : $card['note'],
        ], $this->earningsReportBuilder->summaryCards(earnings: $earnings, orderSales: $orderSales));
    }

    private function walletStrip(): array
    {
        $wallet = $this->vendorWalletService->findBy(params: ['seller_id' => $this->sellerId()]);

        return [
            ['label' => translate('Cash you collected, all time'), 'value' => $this->fullMoney(usdAmount: (float) ($wallet?->collected_cash ?? 0)), 'note' => translate('Cash on delivery taken directly by you, kept outside the withdrawable balance')],
            ['label' => translate('Withdrawable balance'), 'value' => $this->fullMoney(usdAmount: (float) ($wallet?->total_earning ?? 0)), 'note' => translate('Current wallet balance you can request to withdraw')],
        ];
    }

    private function settlement(array $period, ?string $module, array $earnings, ?array $deliveredOrderIds): array
    {
        $settlement = $this->earningsReportBuilder->settlement(sellerId: $this->sellerId(), period: $period, module: $module, earnings: $earnings, deliveredOrderIds: $deliveredOrderIds);
        $styleKeys = [VendorEarningsReportBuilder::SETTLEMENT_SETTLED => 'disbursed', VendorEarningsReportBuilder::SETTLEMENT_ON_HOLD => 'pending'];

        return [
            'total' => $settlement['total'],
            'items' => array_map(fn (string $key, array $item): array => [
                'key' => $styleKeys[$key],
                'label' => $item['label'],
                'legend' => $item['label'],
                'value' => $this->compactMoney(usdAmount: $item['amount']),
                'full_value' => $this->fullMoney(usdAmount: $item['amount']),
                'count' => $item['orders'],
                'share' => $item['share'],
            ], array_keys($settlement['items']), $settlement['items']),
            'note' => $deliveredOrderIds === null
                ? translate('Settled: order transactions paid out to your wallet. On hold: digitally paid orders not delivered yet, so the earning is not in your balance yet.')
                : translate('Settled: your earnings on orders delivered this period, the same as My earnings. On hold: digitally paid orders not delivered yet, so the earning is not in your balance yet.'),
        ];
    }

    private function calculation(array $earnings, float $orderSales): array
    {
        $current = $earnings['current'];
        $calculation = $this->earningsReportBuilder->calculation(figures: $current, orderSales: $orderSales);
        $line = fn (array $row): array => [
            'label' => $row['label'],
            'value' => (self::CALCULATION_SIGNS[$row['sign']] ?? '').$this->compactMoney(usdAmount: $row['amount']),
            'full_value' => (self::CALCULATION_SIGNS[$row['sign']] ?? '').$this->fullMoney(usdAmount: $row['amount']),
            'share' => number_format($row['share'], 1),
            'bar' => min($row['share'], 100),
            'tone' => $row['tone'],
        ];

        return [
            'earnings' => $this->kpiMoney(usdAmount: $current['earnings']),
            'full_earnings' => $this->fullMoney(usdAmount: $current['earnings']),
            'earnings_growth' => $this->moneyGrowthBadge(current: $current['earnings'], previous: $earnings['previous']['earnings']),
            'earnings_growth_title' => $this->moneyGrowthTitle(current: $current['earnings'], previous: $earnings['previous']['earnings']),
            'previous_earnings' => $this->kpiMoney(usdAmount: $earnings['previous']['earnings']),
            'full_previous_earnings' => $this->fullMoney(usdAmount: $earnings['previous']['earnings']),
            'keep_rate' => number_format($calculation['keep_rate'], 1),
            'rows' => array_map($line, $calculation['rows']),
            'before_tax' => $line($calculation['before_tax']),
            'tax' => $line($calculation['tax']),
            'tax_note' => $this->figureBuilder()->isAuctionAvailable() ? translate('Auction tax is in the Tax report') : null,
            'total' => $line($calculation['total']),
            'is_netted' => $calculation['is_netted'],
        ];
    }

    private function productTypeValues(array $period, ?string $module, array $earnings, ?array $deliveredOrderIds): array
    {
        $vendorAmountByOrder = $this->vendorAmountByOrder(period: $period, module: $module, deliveredOrderIds: $deliveredOrderIds);

        if ($vendorAmountByOrder === []) {
            return [ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL => 0.0, ProductAnalyticsService::PRODUCT_TYPE_DIGITAL => 0.0];
        }

        $orderEarnings = $earnings['order_earnings'] ?? $earnings['earnings'];
        $digital = $this->orderDetailAnalyticsService->getVendorEarningsDigitalPart(vendorAmountByOrder: $vendorAmountByOrder, vendorTotal: $orderEarnings);

        return [
            ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL => $orderEarnings - $digital,
            ProductAnalyticsService::PRODUCT_TYPE_DIGITAL => $digital,
        ];
    }

    private function vendorAmountByOrder(array $period, ?string $module, ?array $deliveredOrderIds): array
    {
        if ($deliveredOrderIds === null) {
            return $this->orderTransactionAnalyticsService->getSettledVendorEarningTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $this->sellerId())['by_order'];
        }

        return $this->ledgerReportService->getPartyNetByOrder(
            accountCode: LedgerAccount::PAYABLE_TO_VENDORS,
            partyType: LedgerAccount::PARTY_SELLER,
            partyId: $this->sellerId(),
            orderIds: $deliveredOrderIds,
            excludedTags: [LedgerTag::PAYOUT],
        );
    }

    private function productTypeLabels(): array
    {
        return [
            ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL => translate('Physical'),
            ProductAnalyticsService::PRODUCT_TYPE_DIGITAL => translate('Digital'),
        ];
    }

    private function moduleRows(array $period, ?string $module): array
    {
        $permitted = array_keys(array_intersect_key($this->moduleLabels(), businessModuleManager()->permittedBusinessModules()));
        $modules = $module === null ? $permitted : array_intersect($permitted, [$module]);
        $auction = $this->auctionFigures(event: $this->moduleFigures(period: $period, module: $module));
        $values = [];

        foreach ($modules as $key) {
            if ($key === BusinessModule::AUCTION) {
                if ($auction !== null) {
                    $values[$key] = (float) ($auction['current']['earnings'] ?? 0);
                }

                continue;
            }

            $values[$key] = $this->periodEarnings(from: $period['start'], to: $period['end'], module: $key)['earnings'];
        }

        return $this->shareRows(values: $values, labels: $this->moduleLabels());
    }

    private function shareRows(array $values, array $labels): array
    {
        $total = array_sum(array_map(fn (float|int $value): float => max((float) $value, 0), $values));
        $rows = [];

        foreach ($values as $key => $value) {
            $rows[] = [
                'key' => $key,
                'label' => $labels[$key] ?? $key,
                'value' => $this->compactMoney(usdAmount: $value),
                'full_value' => $this->fullMoney(usdAmount: $value),
                'share' => $this->sharePercent(part: max((float) $value, 0), total: $total),
            ];
        }

        usort($rows, fn (array $first, array $second): int => $second['share'] <=> $first['share']);

        return $rows;
    }

    private function trend(array $period, ?string $module): array
    {
        $ledgerEarnings = $this->earningTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], module: $module);
        $transactions = $this->orderTransactionAnalyticsService->getEarningAndCommissionTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerId: $this->sellerId(), status: OrderTransactionService::STATUS_DISBURSE);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $usesLedger = $ledgerEarnings !== [];

        return [
            'type' => 'bar-lines',
            'labels' => array_values($buckets),
            'lines' => [
                ['name' => translate('My earnings'), 'data' => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $usesLedger ? ($ledgerEarnings[$bucket] ?? 0) : ($transactions[$bucket]['seller_amount'] ?? 0)), array_keys($buckets))],
                ['name' => translate('Commission'), 'data' => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $transactions[$bucket]['admin_commission'] ?? 0), array_keys($buckets))],
            ],
            'colors' => ['#10b981', '#1e3a8a'],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'isMoney' => true,
        ];
    }

    private function statusTabs(FilterRequest $request): array
    {
        $query = $request->except(['status', 'page']);

        return array_map(fn (?string $key, string $label): array => [
            'key' => $key,
            'label' => $label,
            'url' => route('vendor.analytics.earnings', $key === null ? $query : array_merge($query, ['status' => $key])),
        ], [null, OrderTransactionService::STATUS_DISBURSE, OrderTransactionService::STATUS_HOLD, self::TAB_LEDGER], [translate('All'), translate('Settled'), translate('On hold'), translate('Every transaction')]);
    }

    private function ledgerTransactions(FilterRequest $request, array $period, ?string $module, int $dataLimit, ?int $page): LengthAwarePaginatorContract
    {
        return $this->ledgerReportService->getJournalList(
            from: $period['start'],
            to: $period['end'],
            businessModule: $module,
            events: LedgerEvent::CATEGORIES[$request->validated('category')] ?? [],
            partyType: LedgerAccount::PARTY_SELLER,
            partyId: $this->sellerId(),
            partyAccountCodes: self::VENDOR_BALANCE_ACCOUNTS,
            searchValue: $request->validated('search'),
            dataLimit: $dataLimit,
            page: $page,
        );
    }

    private function ledgerRows(array $journals): array
    {
        $sellerId = (string) $this->sellerId();
        $linesByJournal = $this->ledgerReportService->getJournalLines(journalIds: array_map(fn (object $journal): int => (int) $journal->id, $journals));
        $partyNames = [LedgerAccount::PARTY_SELLER => [$sellerId => translate('Your store')]];

        return array_map(function (object $journal) use ($linesByJournal, $partyNames, $sellerId): array {
            $balanceEffect = (float) $journal->party_amount;
            $ownLines = array_values(array_filter($linesByJournal[$journal->id] ?? [], fn (object $line): bool => $line->party_type === LedgerAccount::PARTY_SELLER && (string) $line->party_id === $sellerId));
            $effects = $this->journalEffects(lines: $ownLines, partyNames: $partyNames);
            $entries = $this->journalEntries(lines: $ownLines, partyNames: $partyNames);

            return [
                'date' => date('d M Y, h:i A', strtotime($journal->occurred_at)),
                'number' => $journal->number,
                'type' => LedgerEvent::earningLabel(event: $journal->event),
                'category' => LedgerEvent::categoryLabels()[LedgerEvent::categoryOf($journal->event)] ?? '—',
                'reference' => $this->journalReference(sourceType: $journal->source_type, sourceId: (string) $journal->source_id, segment: $journal->segment),
                'transaction_ref' => $journal->transaction_ref ?: '—',
                'payment_method' => $journal->payment_method ? ucwords(str_replace('_', ' ', $journal->payment_method)) : '—',
                'module' => $journal->segment,
                'module_label' => $this->moduleLabels()[$journal->segment] ?? '—',
                'effects' => $effects,
                'entries' => $entries,
                'effects_text' => $this->effectsText(effects: $effects),
                'entries_text' => $this->entriesText(entries: $entries),
                'amount' => $this->signedMoney(amount: $balanceEffect),
                'amount_value' => $this->chartMoney(usdAmount: $balanceEffect),
                'tone' => $balanceEffect < 0 ? 'bad' : 'good',
            ];
        }, $journals);
    }

    private function journalReference(?string $sourceType, string $sourceId, ?string $segment): array
    {
        $orderRoute = self::ORDER_DETAIL_ROUTES[$segment] ?? null;
        $refundRoute = self::REFUND_DETAIL_ROUTES[$segment] ?? null;

        return match ($sourceType) {
            'order' => ['label' => translate('Order #:id', ['id' => $sourceId]), 'url' => $orderRoute !== null && Route::has($orderRoute) ? route($orderRoute, ['id' => $sourceId]) : null],
            'refund' => ['label' => translate('Refund #:id', ['id' => $sourceId]), 'url' => $refundRoute !== null && Route::has($refundRoute) ? route($refundRoute, ['id' => $sourceId]) : null],
            'withdraw_request' => ['label' => translate('Withdrawal #:id', ['id' => $sourceId]), 'url' => route('vendor.analytics.withdrawals')],
            'delivery_man_transaction' => ['label' => translate('Cash collection #:id', ['id' => $sourceId]), 'url' => null],
            default => ['label' => $sourceId ? '#'.$sourceId : '—', 'url' => null],
        };
    }

    private function transactionRows(array $transactions): array
    {
        $statusLabels = [
            OrderTransactionService::STATUS_DISBURSE => ['completed', translate('Settled')],
            OrderTransactionService::STATUS_HOLD => ['pending', translate('On hold')],
            OrderTransactionService::STATUS_RETURNED => ['returned', translate('Returned')],
            OrderTransactionService::STATUS_CANCELED => ['cancelled', translate('Canceled')],
        ];

        $closedStatusLabels = [
            OrderService::STATUS_CANCELED => ['cancelled', translate('Canceled')],
            OrderService::STATUS_FAILED => ['cancelled', translate('Failed to deliver')],
            OrderService::STATUS_RETURNED => ['returned', translate('Returned')],
        ];

        return array_map(function (Model $transaction) use ($statusLabels, $closedStatusLabels): array {
            $module = $transaction->order?->business_module;
            $detailRoute = self::ORDER_DETAIL_ROUTES[$module] ?? null;

            return [
                'order_id' => $transaction->order_id,
                'url' => $detailRoute !== null && Route::has($detailRoute) && $transaction->order ? route($detailRoute, ['id' => $transaction->order_id]) : null,
                'date' => $transaction->created_at?->format('d M Y'),
                'module' => $module,
                'module_label' => $this->moduleLabels()[$module] ?? '—',
                'order_amount' => $this->fullMoney(usdAmount: (float) $transaction->order_amount),
                'commission' => '−'.$this->fullMoney(usdAmount: (float) $transaction->admin_commission),
                'delivery_charge' => $transaction->order?->shipping_responsibility === OrderService::SHIPPING_RESPONSIBILITY_INHOUSE ? '—' : $this->fullMoney(usdAmount: (float) $transaction->delivery_charge),
                'earning' => $this->fullMoney(usdAmount: (float) $transaction->seller_amount),
                'status' => in_array($transaction->status, [OrderTransactionService::STATUS_RETURNED, OrderTransactionService::STATUS_CANCELED], true)
                    ? ($closedStatusLabels[$transaction->order?->order_status] ?? $statusLabels[$transaction->status])
                    : ($statusLabels[$transaction->status] ?? ['pending', '—']),
            ];
        }, $transactions);
    }

    private function earningsBreakdowns(array $earnings, float $orderSales, array $productTypeValues, string $caption): array
    {
        $breakdowns = [$this->earningsBreakdown(figures: $earnings, caption: $caption)];

        if ($earnings['source'] !== self::SOURCE_LEDGER) {
            return $breakdowns;
        }

        $components = $earnings['components'];
        $breakdowns[] = $this->guideBreakdown(
            title: translate('From order sales to my earnings'),
            caption: $caption,
            lines: [
                $this->guideLine(label: translate('Order sales'), value: $orderSales, operator: ''),
                $this->guideLine(label: translate('Admin commission'), value: $this->figureBuilder()->totalCommission(figures: $earnings), operator: self::GUIDE_MINUS),
                $this->guideLine(label: translate('Refunds'), value: $components['refunds'], operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideRemainder(label: translate('Other adjustments'), total: $earnings['earnings'], sumOfParts: $orderSales - $this->figureBuilder()->totalCommission(figures: $earnings) - $components['refunds']),
            ],
            totalLabel: translate('My earnings'),
            total: $earnings['earnings'],
        );
        $typeLines = [];

        foreach ($this->productTypeLabels() as $type => $label) {
            $typeLines[] = $this->guideLine(label: $label, value: (float) ($productTypeValues[$type] ?? 0), operator: $typeLines === [] ? '' : self::GUIDE_PLUS);
        }

        $typeLines[] = $this->guideLine(label: translate('Auction earnings'), value: ($components['auction_sales'] ?? 0.0) - ($components['auction_commission'] ?? 0.0), isOptional: true);
        $typeLines[] = $this->guideRemainder(label: translate('Earnings not tied to delivered items'), total: $earnings['earnings'], sumOfParts: (float) array_sum($productTypeValues) + ($components['auction_sales'] ?? 0.0) - ($components['auction_commission'] ?? 0.0));
        $breakdowns[] = $this->guideBreakdown(
            title: translate('How my earnings are split by product type'),
            caption: $caption,
            lines: $typeLines,
            totalLabel: translate('My earnings'),
            total: $earnings['earnings'],
        );

        return $breakdowns;
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total earnings'), formula: translate('The money you keep from orders delivered in the selected dates: item sales, delivery charges and tax, minus commission, the discounts and coupons you pay for, and refunds, plus auction lots the winner paid for in these dates (winning bid minus auction commission). Example: a delivered order of $100 with $10 commission gives you $90.'), note: translate('For dates before the accounting records started, the amount settled for your orders is used instead.')),
            $this->guideRow(figure: translate('Who pays for a coupon'), formula: translate('If the coupon is yours, its discount is taken from your earnings. If the admin pays for the coupon, the platform covers it and your earnings stay the same.')),
            $this->guideRow(figure: translate('Order sales'), formula: translate('The value of your orders delivered in the selected dates: item prices after discounts, plus delivery charges and tax.'), note: translate('Winning bids of auction lots paid in these dates are added.')),
            $this->guideRow(figure: translate('Admin commission'), formula: translate('The commission on your orders and auction lots in the selected dates, also shown as a share of order sales. Paid to admin is the part already settled; owed to admin is the commission on cash orders you delivered and kept the cash for, which the admin has not collected yet. Example: $15 commission on $300 of order sales is 5%.')),
            $this->guideRow(figure: translate('Settlement status'), formula: translate('Settled is the money from your orders that is already in your wallet. On hold is the earning from orders paid online but not delivered yet, so it is not in your balance yet.')),
            $this->guideRow(figure: translate('You keep'), formula: translate('Your earnings before tax as a share of your order sales. Every row of the earnings calculation is a share of order sales too. Example: $85 of earnings before tax on $100 of order sales is 85%.')),
            $this->guideRow(figure: translate('Earnings by module and product type'), formula: translate('Your earnings split by business module and by physical or digital products, each as a share of its own total.')),
            $this->guideRow(figure: translate('Every transaction'), formula: translate('Every money movement that changed your balance, such as an order earning, a refund or a withdrawal, with the amount it added or took away.')),
        ]);
    }
}
