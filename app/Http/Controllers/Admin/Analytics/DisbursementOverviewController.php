<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Contracts\AuctionCommissionDueSettler;
use App\Exports\Analytics\DisbursementDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\DeliverymanWalletAnalyticsService;
use App\Services\New\Analytics\VendorWalletAnalyticsService;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Services\New\DeliveryManTransactionService;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DisbursementOverviewController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const STATUS_PENDING = 0;

    private const STATUS_DISBURSED = 1;

    private const STATUS_DENIED = 2;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const ROUTES = [
        null => 'admin.analytics.disbursement-overview',
        WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => 'admin.analytics.vendor-disbursement',
        WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => 'admin.analytics.deliveryman-disbursement',
    ];

    public function __construct(
        private readonly WithdrawRequestAnalyticsService $withdrawRequestAnalyticsService,
        private readonly VendorWalletAnalyticsService $vendorWalletAnalyticsService,
        private readonly DeliverymanWalletAnalyticsService $deliverymanWalletAnalyticsService,
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly AuctionCommissionDueSettler $auctionCommissionDueSettler,
        private readonly DeliveryManTransactionService $deliveryManTransactionService,
    ) {}

    public function index(FilterRequest $request): View
    {
        return $this->render(request: $request, recipient: null);
    }

    public function vendors(FilterRequest $request): View
    {
        return $this->render(request: $request, recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR);
    }

    public function deliveryMen(FilterRequest $request): View
    {
        return $this->render(request: $request, recipient: WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN);
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_DISBURSEMENT_DETAILS,
            parameters: $this->exportParameters(request: $request) + ['recipient' => $this->exportRecipient(request: $request)],
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(FilterRequest $request): int
    {
        $period = $this->reportPeriod(request: $request);

        return min(self::EXPORT_ROW_LIMIT, $this->withdrawRequestAnalyticsService->getPeriodList(from: $period['start'], to: $period['end'], recipient: $this->exportRecipient(request: $request), searchValue: $this->searchedValue(request: $request), dataLimit: 1, isRecipientNameSearchable: true)->total());
    }

    public function exportDetails(FilterRequest $request): DisbursementDetailsExport
    {
        $period = $this->reportPeriod(request: $request);
        $recipient = $this->exportRecipient(request: $request);
        $requests = $this->withdrawRequestAnalyticsService->getPeriodList(from: $period['start'], to: $period['end'], recipient: $recipient, searchValue: $this->searchedValue(request: $request), dataLimit: self::EXPORT_ROW_LIMIT, isRecipientNameSearchable: true);

        return new DisbursementDetailsExport(
            rows: $this->detailRows(requests: $requests->items()),
            filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Recipient') => $this->recipientLabel(recipient: $recipient)], searchValue: $request->validated('search')),
            title: $this->detailsExportTitle(recipient: $recipient),
            currencySymbol: getCurrencySymbol(currencyCode: getCurrencyCode()),
        );
    }

    public function exportFileName(array $parameters): string
    {
        $recipient = in_array($parameters['recipient'] ?? null, [WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN], true) ? $parameters['recipient'] : null;
        $prefix = match ($recipient) {
            WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => 'vendor-disbursement-details',
            WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => 'deliveryman-disbursement-details',
            default => 'disbursement-details',
        };

        return $prefix.'-'.$parameters['from'].'-to-'.$parameters['to'];
    }

    private function detailsExportTitle(?string $recipient): string
    {
        return match ($recipient) {
            WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => translate('Vendor disbursement details report'),
            WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => translate('Deliveryman disbursement details report'),
            default => translate('Disbursement details report'),
        };
    }

    private function overviewExportTitle(?string $recipient): string
    {
        return match ($recipient) {
            WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => translate('Vendor disbursement overview report'),
            WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => translate('Deliveryman disbursement overview report'),
            default => translate('Disbursement overview report'),
        };
    }

    private function overviewExportFileName(?string $recipient): string
    {
        return match ($recipient) {
            WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => 'vendor-disbursement-overview',
            WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => 'deliveryman-disbursement-overview',
            default => 'disbursement-overview',
        };
    }

    private function searchedValue(FilterRequest $request): ?string
    {
        $search = trim((string) $request->validated('search'));

        return $search === '' ? null : $search;
    }

    private function exportRecipient(FilterRequest $request): ?string
    {
        return in_array($request->query('recipient'), [WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN], true) ? $request->query('recipient') : null;
    }

    public function exportOverview(FilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);
        $recipient = $this->exportRecipient(request: $request);
        $overview = $this->overview(period: $period, recipient: $recipient);

        return $this->downloadOverviewExport(
            title: $this->overviewExportTitle(recipient: $recipient),
            filters: [translate('Date range') => $period['label'], translate('Recipient') => $this->recipientLabel(recipient: $recipient)],
            rows: [
                ...$this->overviewKpiRows(section: translate('Disbursement summary'), cards: $overview['summary']),
                ...array_merge(...array_map(fn (array $card): array => [
                    $this->liveOverviewRow(section: translate('Withdrawable balance'), metric: $card['title'].' · '.translate('Pending requests'), current: $card['pending']),
                    $this->liveOverviewRow(section: translate('Withdrawable balance'), metric: $card['title'].' · '.translate('Withdrawable balance'), current: $card['balance']),
                    ...$this->receivableExportRows(receivable: $card['receivable']),
                ], $overview['strip'])),
            ],
            fileName: $this->overviewExportFileName(recipient: $recipient),
        );
    }

    private function render(FilterRequest $request, ?string $recipient): View
    {
        $period = $this->reportPeriod(request: $request);
        $requests = $this->withdrawRequestAnalyticsService->getPeriodList(from: $period['start'], to: $period['end'], recipient: $recipient, searchValue: $this->searchedValue(request: $request), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), isRecipientNameSearchable: true)->withQueryString();
        $titles = [
            null => [translate('Disbursement overview'), translate('Monitor payout activity, recipients, status and detailed payout records across the marketplace.'), translate('Disbursement Overview')],
            WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => [translate('Vendor disbursement'), translate('Track vendor payouts, pending requests and payout history.'), translate('Vendor Disbursement')],
            WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => [translate('Deliveryman disbursement'), translate('Track deliveryman payouts, pending requests and payout history.'), translate('Deliveryman Disbursement')],
        ];

        return view('admin-views.analytics.disbursement', [
            ...$this->overview(period: $period, recipient: $recipient),
            'pageTitle' => $titles[$recipient][0],
            'pageSubtitle' => $titles[$recipient][1],
            'tabTitle' => $titles[$recipient][2],
            'filterUrl' => route(self::ROUTES[$recipient]),
            'exportUrl' => route('admin.analytics.disbursement-overview.export', array_merge($request->except(['page']), ['recipient' => $recipient])),
            'overviewExportUrl' => route('admin.analytics.disbursement-overview.overview-export', array_merge($request->except(['page']), ['recipient' => $recipient])),
            'showModuleFilter' => false,
            'filters' => $this->reportFilters(request: $request, period: $period, module: null),
            'periodLabel' => $period['label'],
            'recipient' => $recipient,
            'requests' => $requests,
            'requestRows' => $this->detailRows(requests: $requests->items()),
            'emptyMessage' => $requests->total() > 0 ? translate('No records on this page') : translate('No payout requests in this period'),
            'searchQuery' => $this->carriedQuery(request: $request, except: ['search', 'page']),
        ]);
    }

    private function overview(array $period, ?string $recipient): array
    {
        $current = $this->withdrawRequestAnalyticsService->getPeriodTotals(from: $period['start'], to: $period['end'], recipient: $recipient);
        $previous = $this->withdrawRequestAnalyticsService->getPeriodTotals(from: $period['previous_start'], to: $period['previous_end'], recipient: $recipient);
        $statuses = $this->statusTotals(current: $current, previous: $previous);
        $recipients = $recipient === null ? $this->recipients(current: $this->payableRows(rows: $current), previous: $this->payableRows(rows: $previous)) : null;

        return [
            'guide' => $this->guide(recipient: $recipient, breakdowns: [
                $this->volumeByStatusBreakdown(statuses: $statuses, caption: $period['label']),
                $recipients === null ? null : $this->volumeByRecipientBreakdown(recipients: $recipients, total: $statuses['total'], caption: $period['label']),
            ]),
            'summary' => $this->summary(statuses: $statuses),
            'strip' => $this->strip(recipient: $recipient),
            'statuses' => $statuses,
            'trend' => $this->trend(period: $period, recipient: $recipient),
            'recipients' => $recipients,
        ];
    }

    private function payableRows(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $row['status'] !== self::STATUS_DENIED));
    }

    private function statusTotals(array $current, array $previous): array
    {
        $sum = fn (array $rows, int $status): float => array_sum(array_map(fn (array $row): float => $row['status'] === $status ? $row['amount'] : 0, $rows));
        $total = array_sum(array_column($this->payableRows(rows: $current), 'amount'));
        $requestedTotal = array_sum(array_column($current, 'amount'));
        $labels = [self::STATUS_DISBURSED => ['disbursed', translate('Disbursed'), 'good'], self::STATUS_PENDING => ['pending', translate('Pending'), 'amber'], self::STATUS_DENIED => ['denied', translate('Denied'), 'bad']];
        $statuses = [
            'total' => $total,
            'previous_total' => array_sum(array_column($this->payableRows(rows: $previous), 'amount')),
            'full_requested_value' => $this->fullMoney(usdAmount: $requestedTotal),
            'items' => [],
        ];

        foreach ($labels as $status => [$key, $label, $tone]) {
            $amount = $sum($current, $status);
            $previousAmount = $sum($previous, $status);
            $statuses['items'][$key] = [
                'key' => $key,
                'label' => $label,
                'tone' => $tone,
                'amount' => $amount,
                'value' => $this->kpiMoney(usdAmount: $amount),
                'full_value' => $this->fullMoney(usdAmount: $amount),
                'previous' => $this->kpiMoney(usdAmount: $previousAmount),
                'full_previous' => $this->fullMoney(usdAmount: $previousAmount),
                'previous_amount' => $previousAmount,
                'share' => $this->sharePercent(part: $amount, total: $requestedTotal),
                'volume_share' => $this->sharePercent(part: $amount, total: $total),
                'growth' => $this->growthBadge(current: $amount, previous: $previousAmount, higherIsBetter: $status !== self::STATUS_DENIED),
                'bar' => $this->sharePercent(part: $amount, total: max($amount, $previousAmount)),
                'previous_bar' => $this->sharePercent(part: $previousAmount, total: max($amount, $previousAmount)),
            ];
        }

        return $statuses;
    }

    private function volumeByStatusBreakdown(array $statuses, string $caption): array
    {
        $payableItems = [$statuses['items']['disbursed'], $statuses['items']['pending']];
        $lines = array_map(fn (array $item): ?array => $this->guideLine(label: $item['label'], value: $item['amount'], isOptional: true), $payableItems);

        return $this->guideBreakdown(
            title: translate('How paid and pending payouts are made up'),
            caption: $caption,
            lines: [...$lines, $this->guideRemainder(label: translate('Other status'), total: $statuses['total'], sumOfParts: array_sum(array_column($payableItems, 'amount')))],
            totalLabel: translate('Paid and pending payouts'),
            total: $statuses['total'],
        );
    }

    private function volumeByRecipientBreakdown(array $recipients, float $total, string $caption): array
    {
        $lines = array_map(fn (array $row): ?array => $this->guideLine(label: $row['label'], value: $row['amount'], isOptional: true), array_values($recipients['rows']));

        return $this->guideBreakdown(
            title: translate('Payout volume by recipient'),
            lines: [...$lines, $this->guideRemainder(label: translate('Other recipients'), total: $total, sumOfParts: array_sum(array_column($recipients['rows'], 'amount')))],
            totalLabel: translate('Paid and pending payouts'),
            total: $total,
            caption: $caption,
        );
    }

    private function summary(array $statuses): array
    {
        return [
            ['label' => translate('Total disbursed'), 'tone' => 'good', 'value' => $statuses['items']['disbursed']['value'], 'full_value' => $statuses['items']['disbursed']['full_value'], 'full_previous' => $statuses['items']['disbursed']['full_previous'], 'growth' => $statuses['items']['disbursed']['growth'], 'bar' => $statuses['items']['disbursed']['volume_share'], 'note' => translate(':percent% of total', ['percent' => $statuses['items']['disbursed']['volume_share']])],
            ['label' => translate('Pending'), 'tone' => 'amber', 'value' => $statuses['items']['pending']['value'], 'full_value' => $statuses['items']['pending']['full_value'], 'full_previous' => $statuses['items']['pending']['full_previous'], 'growth' => $statuses['items']['pending']['growth'], 'bar' => $statuses['items']['pending']['volume_share'], 'caption' => translate('Awaiting processing'), 'note' => translate(':percent% of total', ['percent' => $statuses['items']['pending']['volume_share']])],
            ['label' => translate('Paid and pending payouts'), 'tone' => 'neutral', 'value' => $this->kpiMoney(usdAmount: $statuses['total']), 'full_value' => $this->fullMoney(usdAmount: $statuses['total']), 'full_previous' => $this->fullMoney(usdAmount: $statuses['previous_total']), 'growth' => $this->growthBadge(current: $statuses['total'], previous: $statuses['previous_total']), 'note' => translate(':amount in the previous period', ['amount' => $this->kpiMoney(usdAmount: $statuses['previous_total'])]), 'note_title' => translate(':amount in the previous period', ['amount' => $this->fullMoney(usdAmount: $statuses['previous_total'])])],
        ];
    }

    private function strip(?string $recipient): array
    {
        $cards = [];

        if ($recipient !== WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN) {
            $cards[] = [
                'title' => translate('Vendor'),
                'pending' => number_format($this->withdrawRequestAnalyticsService->countPendingRequests(recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR)),
                'balance' => $this->fullMoney(usdAmount: $this->vendorWalletAnalyticsService->getTotalWithdrawableBalance()),
                'receivable' => $this->vendorReceivable(),
            ];
        }

        if ($recipient !== WithdrawRequestAnalyticsService::RECIPIENT_VENDOR) {
            $cards[] = [
                'title' => translate('Deliveryman'),
                'pending' => number_format($this->withdrawRequestAnalyticsService->countPendingRequests(recipient: WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN)),
                'balance' => $this->fullMoney(usdAmount: $this->deliverymanWalletAnalyticsService->getTotalWithdrawableBalance()),
                'receivable' => $this->deliverymanReceivable(),
            ];
        }

        return $cards;
    }

    private function vendorReceivable(): array
    {
        $auctionCommission = $this->auctionCommissionDueSettler->getVendorCommissionTotals();

        return $this->receivableWithSplit(
            label: translate('Total receivable from vendor'),
            received: $this->vendorCommissionDuePaymentService->sumPaidOrderCommission() + $auctionCommission['paid'],
            remaining: $this->vendorWalletAnalyticsService->getTotalCommissionDue() + $auctionCommission['due'],
        );
    }

    private function deliverymanReceivable(): array
    {
        $received = $this->deliveryManTransactionService->sumCredit(filters: ['user_type' => DeliveryManTransactionService::USER_TYPE_ADMIN]);
        $remaining = $this->deliverymanWalletAnalyticsService->getInHouseCashInHand();

        return $this->receivableWithSplit(label: translate('Total receivable from deliveryman'), received: $received, remaining: $remaining);
    }

    private function receivableWithSplit(string $label, float $received, float $remaining): array
    {
        return $this->receivable(label: $label, total: $received + $remaining) + [
            'received' => $this->compactMoney(usdAmount: $received),
            'full_received' => $this->fullMoney(usdAmount: $received),
            'remaining' => $this->compactMoney(usdAmount: $remaining),
            'full_remaining' => $this->fullMoney(usdAmount: $remaining),
        ];
    }

    private function receivableExportRows(array $receivable): array
    {
        $rows = [$this->liveOverviewRow(section: translate('Receivable'), metric: $receivable['label'], current: $receivable['full_value'])];

        if (isset($receivable['received'])) {
            $rows[] = $this->liveOverviewRow(section: translate('Receivable'), metric: $receivable['label'].' · '.translate('Received'), current: $receivable['full_received']);
            $rows[] = $this->liveOverviewRow(section: translate('Receivable'), metric: $receivable['label'].' · '.translate('Remaining'), current: $receivable['full_remaining']);
        }

        return $rows;
    }

    private function liveOverviewRow(string $section, string $metric, mixed $current): array
    {
        return $this->overviewRow(section: $section, metric: $metric, current: $current, previous: translate('N/A'), change: translate('N/A'));
    }

    private function receivable(string $label, float $total): array
    {
        return [
            'label' => $label,
            'amount' => $total,
            'value' => $this->kpiMoney(usdAmount: $total),
            'full_value' => $this->fullMoney(usdAmount: $total),
        ];
    }

    private function trend(array $period, ?string $recipient): array
    {
        $current = $this->withdrawRequestAnalyticsService->getAmountTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], recipient: $recipient);
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $pick = fn (int $status): array => array_map(fn (string $bucket): float => $this->chartMoney(usdAmount: $current[$bucket][$status] ?? 0), array_keys($buckets));

        return [
            'type' => 'bar-lines',
            'labels' => array_values($buckets),
            'lines' => [
                ['name' => translate('Disbursed'), 'data' => $pick(self::STATUS_DISBURSED)],
                ['name' => translate('Pending'), 'data' => $pick(self::STATUS_PENDING)],
            ],
            'colors' => ['#10b981', '#f59e0b'],
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'isMoney' => true,
        ];
    }

    private function recipients(array $current, array $previous): array
    {
        $sum = fn (array $rows, string $recipient): float => array_sum(array_map(fn (array $row): float => $row['recipient'] === $recipient ? $row['amount'] : 0, $rows));
        $total = array_sum(array_column($current, 'amount'));
        $rows = [];

        foreach ([WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => translate('Vendors'), WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => translate('Deliverymen')] as $key => $label) {
            $amount = $sum($current, $key);
            $previousAmount = $sum($previous, $key);
            $rows[$key] = [
                'key' => $key,
                'label' => $label,
                'value' => $this->kpiMoney(usdAmount: $amount),
                'full_value' => $this->fullMoney(usdAmount: $amount),
                'previous' => $this->kpiMoney(usdAmount: $previousAmount),
                'full_previous' => $this->fullMoney(usdAmount: $previousAmount),
                'amount' => $amount,
                'share' => $this->sharePercent(part: $amount, total: $total),
                'previous_amount' => $previousAmount,
                'growth' => $this->growthBadge(current: $amount, previous: $previousAmount),
            ];
        }

        uasort($rows, fn (array $first, array $second): int => $second['amount'] <=> $first['amount']);

        $barScale = max([...array_column($rows, 'amount'), ...array_column($rows, 'previous_amount'), 0.0]);

        foreach ($rows as $key => $row) {
            $rows[$key]['bar'] = $this->sharePercent(part: $row['amount'], total: $barScale);
            $rows[$key]['previous_bar'] = $this->sharePercent(part: $row['previous_amount'], total: $barScale);
        }

        return ['rows' => $rows, 'top' => $total > 0 ? reset($rows) : null, 'total' => $this->compactMoney(usdAmount: $total), 'full_total' => $this->fullMoney(usdAmount: $total)];
    }

    private function recipientLabel(?string $recipient): string
    {
        return match ($recipient) {
            WithdrawRequestAnalyticsService::RECIPIENT_VENDOR => translate('Vendor'),
            WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN => translate('Deliveryman'),
            default => translate('All'),
        };
    }

    private function detailRows(array $requests): array
    {
        $statusLabels = [self::STATUS_PENDING => ['pending', translate('Pending')], self::STATUS_DISBURSED => ['completed', translate('Disbursed')], self::STATUS_DENIED => ['cancelled', translate('Denied')]];

        return array_map(function (Model $request) use ($statusLabels): array {
            $isVendor = $request->delivery_man_id === null;
            $person = $isVendor ? $request->seller : $request->deliveryMan;

            return [
                'id' => WithdrawRequestAnalyticsService::ADMIN_DISPLAY_ID_PREFIX.str_pad((string) $request->id, 5, '0', STR_PAD_LEFT),
                'recipient' => $person ? trim($person->f_name.' '.$person->l_name) : translate('Removed account'),
                'type' => $isVendor ? translate('Vendor') : translate('Deliveryman'),
                'is_vendor' => $isVendor,
                'amount' => $this->fullMoney(usdAmount: (float) $request->amount),
                'amount_value' => $this->chartMoney(usdAmount: (float) $request->amount),
                'date' => $request->created_at?->format('d M Y'),
                'status' => $statusLabels[(int) $request->approved] ?? $statusLabels[self::STATUS_PENDING],
                'url' => $isVendor
                    ? ($request->seller_id ? route('admin.people.vendors.withdraw-view', ['withdrawId' => $request->id, 'vendorId' => $request->seller_id]) : null)
                    : route('admin.people.delivery-man.withdraw-list', ['withdraw_id' => $request->id]),
            ];
        }, $requests);
    }

    private function guide(?string $recipient, array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: array_values(array_filter([
            $this->guideRow(figure: translate('Total disbursed'), formula: translate('The total of payout requests you approved and paid, counted by the date the request was made. Example: a $300 request made on 2 March and paid on 5 March counts on 2 March.')),
            $this->guideRow(figure: translate('Pending and denied'), formula: translate('Pending is the total of payout requests still waiting for your decision. Denied is the total of requests you turned down. Both are counted by the date the request was made.')),
            $this->guideRow(figure: translate('Paid and pending payouts'), formula: translate('Paid plus pending payout requests in your dates. Denied requests are left out. Example: $800 paid and $200 pending give $1,000.')),
            $this->guideRow(figure: translate('Total requested'), formula: translate('Every payout request in your dates, denied ones included. The status mix shows what share of it was paid, is still pending or was denied.')),
            $this->guideRow(figure: translate('Payout request pending'), formula: translate('How many payout requests are waiting for a decision right now.'), note: translate('This count is live and ignores your dates.')),
            $this->guideRow(figure: translate('Vendor withdrawable balance'), formula: translate('The money all vendors could ask to withdraw today: what they have earned and not yet taken out.'), note: translate('This figure is live and ignores your dates.')),
            $this->guideRow(figure: translate('Deliveryman withdrawable balance'), formula: translate('The money all deliverymen could ask to withdraw today: their balance minus the order cash they still hold and the payouts they have already requested. A deliveryman who holds more than their balance counts as zero, never less.'), note: translate('This figure is live and ignores your dates.')),
            $recipient === WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN ? null : $this->guideRow(figure: translate('Total receivable from vendor'), formula: translate('The commission vendors owe you on orders they collected the cash for themselves and on auctions: Received is what they have paid through Commission due payment or had taken from their balance, Remaining is what they still owe. Example: $300 paid and $200 still owed give $500.'), note: translate('This figure covers all time and ignores your dates.')),
            $recipient === WithdrawRequestAnalyticsService::RECIPIENT_VENDOR ? null : $this->guideRow(figure: translate('Total receivable from deliveryman'), formula: translate('Order cash deliverymen collected for you: Received is what they have already handed over, Remaining is the cash they still hold. Example: $3,000 handed over and $2,000 still held give $5,000.'), note: translate('This figure covers all time and ignores your dates.')),
            $this->guideRow(figure: translate('Disbursement by recipient'), formula: translate('Paid and pending payouts split between vendors and deliverymen, next to the same figures for the previous period.')),
        ])));
    }
}
