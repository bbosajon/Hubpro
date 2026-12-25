<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Contracts\AuctionAccountSummaryProvider;
use App\Enums\ExportFileNames\Admin\Analytics;
use App\Exports\Analytics\WithdrawalDetailsExport;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\Vendor\VendorWithdrawalReportBuilder;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Services\New\VendorWalletService;
use App\Services\New\WithdrawRequestService;
use App\Traits\OverviewExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class WithdrawalController extends AnalyticsBaseController
{
    use OverviewExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'my-withdrawals';

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const SECONDS_PER_HOUR = 3600;

    private const SECONDS_PER_DAY = 86400;

    private const STATUS_TONES = [
        WithdrawRequestService::STATUS_PENDING => 'pending',
        WithdrawRequestService::STATUS_APPROVED => 'completed',
        WithdrawRequestService::STATUS_DENIED => 'cancelled',
    ];

    public function __construct(
        private readonly WithdrawRequestAnalyticsService $withdrawRequestAnalyticsService,
        private readonly VendorWithdrawalReportBuilder $withdrawalReportBuilder,
        private readonly VendorWalletService $vendorWalletService,
        private readonly AuctionAccountSummaryProvider $auctionAccountSummaryProvider,
    ) {}

    public function index(FilterRequest $request): View
    {
        $period = $this->reportPeriod(request: $request);
        $requests = $this->withdrawalReportBuilder->requestList(
            sellerId: $this->sellerId(),
            period: $period,
            searchValue: $request->validated('search'),
            dataLimit: self::DETAIL_PAGE_SIZE,
            page: $request->validated('page'),
        )->withQueryString();

        return view('vendor-views.analytics.withdrawals', [
            ...$this->overview(period: $period),
            'pageTitle' => translate('My withdrawals'),
            'pageSubtitle' => translate('Your wallet balance, withdraw requests, and how fast they get approved.'),
            'filterUrl' => route('vendor.analytics.withdrawals'),
            'exportUrl' => route('vendor.analytics.withdrawals.export', $request->except(['page'])),
            'overviewExportUrl' => route('vendor.analytics.withdrawals.overview-export', $request->except(['page'])),
            'showModuleFilter' => false,
            'filters' => $this->reportFilters(request: $request, period: $period, module: null),
            'periodLabel' => $period['label'],
            'requests' => $requests,
            'requestRows' => $this->requestRows(requests: $requests->items(), methodNames: $this->withdrawalReportBuilder->methodNames(methodIds: array_map(fn (Model $withdrawRequest): mixed => $withdrawRequest->withdrawal_method_id, $requests->items()))),
        ]);
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(period: $period);

        return $this->downloadOverviewExport(
            title: translate('My withdrawals report'),
            filters: [translate('Date range') => $period['label']],
            rows: [
                ...array_map(fn (array $card): array => $this->overviewRow(section: translate('Wallet and payouts'), metric: $card['label'], current: $card['full_value'], change: $card['badge'] ?? ''), $overview['cards']),
                ...array_map(fn (array $item): array => $this->overviewRow(section: translate('Total payable to admin'), metric: $item['label'], current: $item['full_value']), [$overview['payable']['total'], ...$overview['payable']['parts']]),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(array $period): array
    {
        $sellerId = $this->sellerId();
        $methods = $this->withdrawRequestAnalyticsService->getMethodSummary(from: $period['start'], to: $period['end'], recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, sellerId: $sellerId);
        $methodNames = $this->withdrawalReportBuilder->methodNames(methodIds: array_column($methods, 'method_id'));
        $wallet = $this->withdrawalReportBuilder->walletFigures(sellerId: $sellerId, period: $period);
        $requested = $this->withdrawRequestAnalyticsService->getAmountTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, sellerId: $sellerId);

        return [
            'guide' => $this->guide(breakdowns: $this->withdrawalBreakdowns(wallet: $wallet, requested: $requested, caption: $period['label'])),
            'cards' => $this->walletCards(figures: $wallet),
            'trend' => $this->trend(period: $period, requested: $requested),
            'methods' => $this->methodRows(methods: $methods, methodNames: $methodNames),
            'payable' => $this->payable(sellerId: $sellerId),
        ];
    }

    public function exportList(FilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);
        $requests = $this->withdrawalReportBuilder->requestList(
            sellerId: $this->sellerId(),
            period: $period,
            searchValue: $request->validated('search'),
            dataLimit: self::EXPORT_ROW_LIMIT,
        );
        $methodNames = $this->withdrawalReportBuilder->methodNames(methodIds: array_map(fn (Model $withdrawRequest): mixed => $withdrawRequest->withdrawal_method_id, $requests->items()));

        return Excel::download(new WithdrawalDetailsExport(rows: $this->requestRows(requests: $requests->items(), methodNames: $methodNames), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label']], searchValue: $request->validated('search'))), Analytics::WITHDRAWAL_DETAILS);
    }

    private function walletCards(array $figures): array
    {
        return array_map(fn (array $card): array => [
            'key' => $card['key'],
            'label' => $card['label'],
            'tone' => $card['tone'],
            'value' => $this->kpiMoney(usdAmount: $card['amount']),
            'full_value' => $this->fullMoney(usdAmount: $card['amount']),
            'badge' => $card['badge'],
            'note' => $card['note'],
            'share' => $card['share'],
            'action' => $card['key'] === VendorWithdrawalReportBuilder::CARD_BALANCE ? ['label' => translate('Request withdrawal'), 'url' => route('vendor.business-settings.withdraw.index')] : null,
        ], $this->withdrawalReportBuilder->walletCards(figures: $figures));
    }

    private function trend(array $period, array $requested): array
    {
        $sellerId = $this->sellerId();
        $decisions = $this->withdrawRequestAnalyticsService->getDecisionTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, sellerId: $sellerId);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $series = fn (callable $amount): array => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $amount($bucket)), array_keys($buckets));

        return [
            'type' => 'bar-lines',
            'labels' => array_values($buckets),
            'lines' => [
                ['name' => translate('Withdrawn'), 'data' => $series(fn (string $bucket): float => $decisions[$bucket][WithdrawRequestService::APPROVAL_APPROVED] ?? 0)],
                ['name' => translate('Pending'), 'data' => $series(fn (string $bucket): float => $requested[$bucket][WithdrawRequestService::APPROVAL_PENDING] ?? 0)],
            ],
            'colors' => ['#10b981', '#f59e0b'],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'isMoney' => true,
        ];
    }

    private function payable(int $sellerId): array
    {
        $summary = $this->vendorWalletService->getSummary(sellerId: $sellerId, auctionWallet: $this->auctionAccountSummaryProvider->vendorWallet(sellerId: $sellerId));
        $total = (float) $summary['commissionTotal'];
        $share = fn (float $amount): float => $total > 0 ? round(min(100, $amount / $total * 100), 1) : 0.0;
        $item = fn (string $label, float $amount, string $tone): array => [
            'label' => $label,
            'tone' => $tone,
            'value' => $this->cardMoney(usdAmount: $amount),
            'full_value' => $this->fullMoney(usdAmount: $amount),
            'share' => $share($amount),
        ];

        return [
            'total' => $item(translate('Total payable to admin'), $total, 'total'),
            'parts' => [
                $item(translate('Paid'), (float) $summary['commissionGiven'], 'paid'),
                $item(translate('Remaining'), (float) $summary['commissionDue'], 'remaining'),
            ],
        ];
    }

    private function methodRows(array $methods, array $methodNames): array
    {
        return array_map(function (array $method) use ($methodNames): array {
            $decided = $method['approved'] + $method['denied'];

            return [
                'name' => $method['method_id'] === null ? translate('Method not recorded') : ($methodNames[$method['method_id']] ?? translate('Removed method')),
                'requests' => number_format($method['requests']),
                'amount' => $this->fullMoney(usdAmount: $method['amount']),
                'decision_time' => $this->decisionTime(seconds: $method['average_decision_seconds']),
                'approval_rate' => $decided > 0 ? $this->sharePercent(part: $method['approved'], total: $decided) : null,
                'denied' => $method['denied'],
            ];
        }, $methods);
    }

    private function decisionTime(?float $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        if ($seconds < self::SECONDS_PER_DAY) {
            return translate(':count hours', ['count' => number_format($seconds / self::SECONDS_PER_HOUR, 1)]);
        }

        return translate(':count days', ['count' => number_format($seconds / self::SECONDS_PER_DAY, 1)]);
    }

    private function requestRows(array $requests, array $methodNames): array
    {
        return array_map(fn (array $row): array => [
            'id' => $row['display_id'],
            'requested_on' => $row['requested_on'],
            'method' => $row['method'] ?? '—',
            'amount' => $this->fullMoney(usdAmount: $row['amount']),
            'updated_on' => $row['status'] === WithdrawRequestService::STATUS_PENDING ? '—' : $row['updated_on'],
            'note' => $row['note'] ?? '—',
            'status' => [self::STATUS_TONES[$row['status']], $row['status_label']],
        ], $this->withdrawalReportBuilder->requestRows(requests: $requests, methodNames: $methodNames));
    }

    private function withdrawalBreakdowns(array $wallet, array $requested, string $caption): array
    {
        $statusTotal = fn (int $status): float => (float) array_sum(array_map(fn (array $bucket): float => (float) ($bucket[$status] ?? 0), $requested));
        $requestedTotal = (float) array_sum(array_map(fn (array $bucket): float => (float) array_sum($bucket), $requested));
        $approved = $statusTotal(WithdrawRequestService::APPROVAL_APPROVED);
        $denied = $statusTotal(WithdrawRequestService::APPROVAL_DENIED);
        $pending = $statusTotal(WithdrawRequestService::APPROVAL_PENDING);

        return [
            $this->guideBreakdown(
                title: translate('How requested withdrawals stand'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Approved'), value: $approved, operator: ''),
                    $this->guideLine(label: translate('Denied'), value: $denied),
                    $this->guideLine(label: translate('Still pending'), value: $pending),
                    $this->guideRemainder(label: translate('Other statuses'), total: $requestedTotal, sumOfParts: $approved + $denied + $pending),
                ],
                totalLabel: translate('Requested'),
                total: $requestedTotal,
            ),
            $this->guideBreakdown(
                title: translate('Where your wallet money is'),
                caption: translate('All time'),
                lines: [
                    $this->guideLine(label: translate('Withdrawable balance'), value: $wallet['balance'], operator: ''),
                    $this->guideLine(label: translate('Pending'), value: (float) $wallet['pending']['amount']),
                    $this->guideLine(label: translate('Total withdrawn'), value: $wallet['withdrawn']),
                ],
                totalLabel: translate('Wallet money so far'),
                total: $wallet['balance'] + (float) $wallet['pending']['amount'] + $wallet['withdrawn'],
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Withdrawable balance'), formula: translate('The money in your wallet that you can ask to withdraw right now.'), note: translate('This figure does not follow the selected dates.')),
            $this->guideRow(figure: translate('Pending'), formula: translate('The money in withdrawal requests still waiting for the admin to approve or deny them.'), note: translate('This counts all your requests, not only the selected dates.')),
            $this->guideRow(figure: translate('Total withdrawn'), formula: translate('All the money paid out to you so far.'), note: translate('This counts all your requests, not only the selected dates.')),
            $this->guideRow(figure: translate('Denied'), formula: translate('The money in requests the admin denied in the selected dates.')),
            $this->guideRow(figure: translate('Payout trend'), formula: translate('Withdrawn amounts are placed on the day the admin approved the request. Pending shows what is still waiting from each day\'s requests.')),
            $this->guideRow(figure: translate('Total payable to admin'), formula: translate('The commission you owe the admin. Paid is what you have already given. Remaining is what is still due.'), note: translate('This figure does not follow the selected dates.')),
            $this->guideRow(figure: translate('Withdraw methods'), formula: translate('Your requests and amounts for each payout method. Average decision time is how long a request took from the day you asked until it was approved or denied. Approval rate is approved requests out of decided ones. Example: 3 approved out of 4 decided is 75%.')),
        ]);
    }
}
