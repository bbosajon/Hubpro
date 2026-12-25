<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Exports\Analytics\DeliverymanDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Analytics\DeliverymanFilterRequest;
use App\Services\New\Analytics\DeliveryManAnalyticsService;
use App\Services\New\Analytics\DeliverymanWalletAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderStatusHistoryAnalyticsService;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DeliverymanReportController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'deliveryman-report-overview';

    private const TOP_COURIER_LIMIT = 5;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    public function __construct(
        private readonly DeliveryManAnalyticsService $deliveryManAnalyticsService,
        private readonly DeliverymanWalletAnalyticsService $deliverymanWalletAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly OrderStatusHistoryAnalyticsService $orderStatusHistoryAnalyticsService,
        private readonly WithdrawRequestAnalyticsService $withdrawRequestAnalyticsService,
    ) {}

    public function index(DeliverymanFilterRequest $request): View
    {
        $module = $request->businessModule();
        $ownerIs = $this->scopeSellerIs(scope: $request->scope());
        $period = $this->reportPeriod(request: $request);
        $current = $this->deliveryStats(period: $period, from: $period['start'], to: $period['end'], module: $module, ownerIs: $ownerIs);
        $deliveryMen = $this->deliveryManAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), relations: ['wallet'], filters: $this->ownerFilters(ownerIs: $ownerIs))->withQueryString();

        return view('admin-views.analytics.deliverymen', [
            ...$this->overviewFigures(period: $period, module: $module, ownerIs: $ownerIs, current: $current),
            'pageTitle' => translate('Deliveryman report'),
            'pageSubtitle' => translate('Track deliveryman numbers, delivery activity and delivery performance.'),
            'filterUrl' => route('admin.analytics.deliveryman-report'),
            'exportUrl' => route('admin.analytics.deliveryman-report.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.deliveryman-report.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'deliveryMen' => $deliveryMen,
            'deliveryManRows' => $this->registryRows(deliveryMen: $deliveryMen->items(), stats: $current),
            'searchQuery' => $this->carriedQuery(request: $request, except: ['search', 'page']),
        ]);
    }

    public function exportOverview(DeliverymanFilterRequest $request): BinaryFileResponse
    {
        $module = $request->businessModule();
        $ownerIs = $this->scopeSellerIs(scope: $request->scope());
        $period = $this->reportPeriod(request: $request);
        $figures = $this->overviewFigures(period: $period, module: $module, ownerIs: $ownerIs, current: $this->deliveryStats(period: $period, from: $period['start'], to: $period['end'], module: $module, ownerIs: $ownerIs));

        return $this->downloadOverviewExport(
            title: translate('Deliveryman report'),
            filters: $this->exportCriteria(request: $request, period: $period, module: $module),
            rows: [
                ...$this->overviewKpiRows(section: translate('Deliveryman overview'), cards: $figures['overview']),
                $this->overviewRow(section: translate('Deliveryman overview'), metric: translate('Payout requests pending'), current: $figures['strip']['pending_payouts']),
                $this->overviewRow(section: translate('Deliveryman overview'), metric: translate('Cash in hand'), current: $figures['strip']['cash_in_hand']),
                $this->overviewRow(section: translate('Deliveryman overview'), metric: translate('Withdrawable balance'), current: $figures['strip']['withdrawable_balance']),
                $this->overviewRow(section: translate('Active against total deliverymen'), metric: translate('Active accounts'), current: $figures['availability']['active'], change: $figures['availability']['share'].'%'),
                $this->overviewRow(section: translate('Active against total deliverymen'), metric: translate('Inactive accounts'), current: $figures['availability']['inactive'], change: $figures['availability']['offline_share'].'%'),
                ...$this->overviewKpiRows(section: translate('Delivery performance'), cards: $figures['performance']),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overviewFigures(array $period, ?string $module, ?string $ownerIs, array $current): array
    {
        $previous = $this->deliveryStats(period: $period, from: $period['previous_start'], to: $period['previous_end'], module: $module, ownerIs: $ownerIs);
        $topCouriers = $this->topCouriers(current: $current);

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, current: $current, topCouriers: $topCouriers)),
            'overview' => $this->overview(period: $period, ownerIs: $ownerIs, current: $current, previous: $previous),
            'strip' => [
                'pending_payouts' => number_format($this->withdrawRequestAnalyticsService->countPendingRequests(recipient: WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN, deliveryManOwnerIs: $ownerIs)),
                'cash_in_hand' => $this->fullMoney(usdAmount: $this->deliverymanWalletAnalyticsService->getTotalCashInHand(ownerIs: $ownerIs)),
                'withdrawable_balance' => $this->fullMoney(usdAmount: $this->deliverymanWalletAnalyticsService->getTotalWithdrawableBalance(ownerIs: $ownerIs)),
            ],
            'availability' => $this->availability(ownerIs: $ownerIs),
            'activityChart' => $this->activityChart(period: $period, current: $current),
            'performance' => $this->performance(period: $period, current: $current, previous: $previous),
            'kpiChart' => $this->kpiChart(period: $period, current: $current),
            'topCouriers' => $topCouriers,
        ];
    }

    public function exportList(DeliverymanFilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_DELIVERYMAN_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(DeliverymanFilterRequest $request): int
    {
        return min(self::EXPORT_ROW_LIMIT, $this->deliveryManAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: 1, filters: $this->ownerFilters(ownerIs: $this->scopeSellerIs(scope: $request->scope())))->total());
    }

    public function exportDetails(DeliverymanFilterRequest $request): DeliverymanDetailsExport
    {
        $period = $this->reportPeriod(request: $request);
        $module = $request->businessModule();
        $ownerIs = $this->scopeSellerIs(scope: $request->scope());
        $deliveryMen = $this->deliveryManAnalyticsService->getList(searchValue: $request->validated('search'), dataLimit: self::EXPORT_ROW_LIMIT, relations: ['wallet'], filters: $this->ownerFilters(ownerIs: $ownerIs));
        $stats = $this->deliveryStats(period: $period, from: $period['start'], to: $period['end'], module: $module, ownerIs: $ownerIs);

        return new DeliverymanDetailsExport(rows: $this->registryRows(deliveryMen: $deliveryMen->items(), stats: $stats), filters: $this->exportFilters(criteria: $this->exportCriteria(request: $request, period: $period, module: $module), searchValue: $request->validated('search')));
    }

    private function exportCriteria(DeliverymanFilterRequest $request, array $period, ?string $module): array
    {
        return [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]];
    }

    private function ownerFilters(?string $ownerIs): array
    {
        return $ownerIs === null ? [] : [DeliveryManAnalyticsService::FILTER_OWNER_IS => $ownerIs];
    }

    private function deliveryStats(array $period, Carbon $from, Carbon $to, ?string $module, ?string $ownerIs): array
    {
        return $this->orderAnalyticsService->getDeliveryManFigures(
            from: $from,
            to: $to,
            interval: $period['interval'],
            businessModule: $module,
            firstDeliveredQuery: $this->orderStatusHistoryAnalyticsService->getFirstReachedStatusBetweenQuery(status: OrderAnalyticsService::STATUS_DELIVERED, from: $from, to: $to),
            dispatchedAtQuery: $this->orderStatusHistoryAnalyticsService->getFirstReachedStatusTimeQuery(status: OrderAnalyticsService::STATUS_OUT_FOR_DELIVERY, orderIdColumn: OrderAnalyticsService::QUALIFIED_ID_COLUMN),
            deliveredHistoryQuery: $this->orderStatusHistoryAnalyticsService->getReachedStatusQuery(status: OrderAnalyticsService::STATUS_DELIVERED, orderIdColumn: OrderAnalyticsService::QUALIFIED_ID_COLUMN),
            deliveryManOwnerIs: $ownerIs,
        );
    }

    private function rate(int $part, int $total): ?float
    {
        return $total > 0 ? round($part / $total * 100, 1) : null;
    }

    private function overview(array $period, ?string $ownerIs, array $current, array $previous): array
    {
        $total = $this->deliveryManAnalyticsService->countJoinedBetween(from: null, to: $period['end'], ownerIs: $ownerIs);
        $previousTotal = $this->deliveryManAnalyticsService->countJoinedBetween(from: null, to: $period['previous_end'], ownerIs: $ownerIs);

        return [
            ['label' => translate('Total deliverymen'), 'value' => number_format($total), 'full_previous' => number_format($previousTotal), 'growth' => $this->growthBadge(current: $total, previous: $previousTotal), 'note' => translate('Vs previous period')],
            ['label' => translate('Total deliveries'), 'value' => number_format($current['delivered']), 'full_previous' => number_format($previous['delivered']), 'growth' => $this->growthBadge(current: $current['delivered'], previous: $previous['delivered']), 'note' => translate('Orders delivered in this period')],
        ];
    }

    private function availability(?string $ownerIs): array
    {
        $total = $this->deliveryManAnalyticsService->count(filters: $this->ownerFilters(ownerIs: $ownerIs));
        $active = $this->deliveryManAnalyticsService->count(filters: [...$this->ownerFilters(ownerIs: $ownerIs), 'is_active' => DeliveryManAnalyticsService::STATUS_ACTIVE]);
        $share = $this->sharePercent(part: $active, total: $total);

        return [
            'active' => number_format($active),
            'inactive' => number_format($total - $active),
            'share' => $share,
            'offline_share' => round(100 - $share, 1),
            'chart' => [
                'type' => 'donut',
                'labels' => [translate('Active'), translate('Inactive')],
                'values' => [$active, $total - $active],
                'colors' => ['#10b981', '#f59e0b'],
                'height' => 160,
            ],
        ];
    }

    private function activityChart(array $period, array $current): array
    {
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);

        return [
            'type' => 'bar-lines',
            'labels' => array_values($buckets),
            'lines' => [
                ['name' => translate('Assigned'), 'data' => array_map(fn (string $bucket): int => $current['buckets'][$bucket]['assigned'] ?? 0, array_keys($buckets))],
                ['name' => translate('Completed'), 'data' => array_map(fn (string $bucket): int => $current['buckets'][$bucket]['delivered'] ?? 0, array_keys($buckets))],
            ],
            'colors' => ['#1e40af', '#10b981'],
            'currency' => '',
            'isMoney' => false,
        ];
    }

    private function performance(array $period, array $current, array $previous): array
    {
        $days = $this->rangeDays(period: $period);
        $activeCouriers = $this->activeCourierCount(stats: $current);
        $previousActiveCouriers = $this->activeCourierCount(stats: $previous);
        $perDay = $activeCouriers > 0 ? $current['delivered'] / $days / $activeCouriers : 0.0;
        $previousPerDay = $previousActiveCouriers > 0 ? $previous['delivered'] / $days / $previousActiveCouriers : 0.0;
        $failed = $this->rate(part: $current['failed_returned'], total: $current['assigned']);
        $previousFailed = $this->rate(part: $previous['failed_returned'], total: $previous['assigned']);

        return [
            ['label' => translate('Average deliveries per day'), 'value' => number_format($perDay, 2), 'full_previous' => number_format($previousPerDay, 2), 'growth' => $this->growthBadge(current: $perDay, previous: $previousPerDay), 'note' => translate('Per deliveryman with deliveries')],
            ['label' => translate('Failed or returned'), 'value' => $failed === null ? '—' : $failed.'%', 'full_previous' => $previousFailed === null ? '—' : $previousFailed.'%', 'growth' => $this->pointChange(current: $failed, previous: $previousFailed, higherIsBetter: false), 'note' => translate(':count of :total assigned orders · lower is better', ['count' => number_format($current['failed_returned']), 'total' => number_format($current['assigned'])])],
        ];
    }

    private function unmeasuredBadge(): array
    {
        return ['text' => '—', 'direction' => 'flat', 'tone' => 'neutral'];
    }

    private function pointChange(?float $current, ?float $previous, bool $higherIsBetter): array
    {
        if ($current === null || $previous === null) {
            return $this->unmeasuredBadge();
        }

        $change = round($current - $previous, 1);
        $isBetter = $higherIsBetter ? $change > 0 : $change < 0;

        return [
            'text' => ($change >= 0 ? '+' : '').$change.'pp',
            'direction' => $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat'),
            'tone' => abs($change) < 0.05 ? 'neutral' : ($isBetter ? 'good' : 'bad'),
        ];
    }

    private function kpiChart(array $period, array $current): array
    {
        $buckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);

        return [
            'type' => 'bar',
            'labels' => array_values($buckets),
            'bars' => [
                ['name' => translate('Completion rate'), 'data' => array_map(fn (string $bucket): float => $this->rate(part: $current['buckets'][$bucket]['delivered'] ?? 0, total: $current['buckets'][$bucket]['assigned'] ?? 0) ?? 0.0, array_keys($buckets))],
            ],
            'colors' => ['#1e40af'],
            'legend' => true,
            'currency' => '',
            'isMoney' => false,
        ];
    }

    private function rangeDays(array $period): int
    {
        return max((int) ceil($period['start']->diffInDays($period['end'])), 1);
    }

    private function activeCourierCount(array $stats): int
    {
        return count(array_filter($stats['couriers'], fn (array $courier): bool => $courier['delivered'] > 0));
    }

    private function topCourierFigures(array $current): array
    {
        $couriers = $current['couriers'];
        uasort($couriers, fn (array $first, array $second): int => $second['delivered'] <=> $first['delivered']);

        return array_slice(array_filter($couriers, fn (array $courier): bool => $courier['delivered'] > 0), 0, self::TOP_COURIER_LIMIT, true);
    }

    private function topCouriers(array $current): array
    {
        $top = $this->topCourierFigures(current: $current);

        if ($top === []) {
            return [];
        }

        $names = $this->deliveryManAnalyticsService->getList(dataLimit: 'all', filters: ['id' => array_keys($top)])->keyBy('id');
        $rows = [];

        foreach ($top as $courierId => $courier) {
            $deliveryMan = $names->get($courierId);
            $rows[] = [
                'rank' => count($rows) + 1,
                'name' => $deliveryMan ? trim($deliveryMan->f_name.' '.$deliveryMan->l_name) : translate('Removed deliveryman'),
                'url' => $deliveryMan ? route('admin.people.delivery-man.earning-statement-overview', ['id' => $deliveryMan->id]) : null,
                'completed' => (isSingularCount(number_format($courier['delivered'])) ? translate(':count order', ['count' => number_format($courier['delivered'])]) : translate(':count orders', ['count' => number_format($courier['delivered'])])),
                'revenue' => $this->fullMoney(usdAmount: $courier['revenue']),
            ];
        }

        return $rows;
    }

    private function registryRows(array $deliveryMen, array $stats): array
    {
        return array_map(fn (Model $deliveryMan): array => [
            'url' => route('admin.people.delivery-man.earning-statement-overview', ['id' => $deliveryMan->id]),
            'name' => trim($deliveryMan->f_name.' '.$deliveryMan->l_name),
            'email' => $deliveryMan->email ?? '—',
            'phone' => trim(($deliveryMan->country_code ?? '').' '.$deliveryMan->phone),
            'deliveries' => number_format($stats['couriers'][(int) $deliveryMan->id]['delivered'] ?? 0),
            'cash_in_hand' => $this->fullMoney(usdAmount: (float) ($deliveryMan->wallet?->cash_in_hand ?? 0)),
            'withdrawable_balance' => $this->fullMoney(usdAmount: $this->deliverymanWalletAnalyticsService->getWithdrawableBalanceOf(wallet: $deliveryMan->wallet)),
            'status' => (int) $deliveryMan->is_active === DeliveryManAnalyticsService::STATUS_ACTIVE ? ['completed', translate('Active')] : ['failed', translate('Inactive')],
            'joined' => $deliveryMan->created_at?->format('d M Y') ?? '—',
        ], $deliveryMen);
    }

    private function guideBreakdowns(array $period, array $current, array $topCouriers): array
    {
        $days = $this->rangeDays(period: $period);
        $activeCouriers = $this->activeCourierCount(stats: $current);
        $topFigures = array_values($this->topCourierFigures(current: $current));
        $deliveryLines = [];

        foreach ($topCouriers as $index => $row) {
            $deliveryLines[] = $this->guideLine(label: $row['name'], value: (float) $topFigures[$index]['delivered'], operator: $deliveryLines === [] ? '' : self::GUIDE_PLUS, isMoney: false);
        }

        $deliveryLines[] = $this->guideRemainder(label: translate('Other deliverymen'), total: (float) $current['delivered'], sumOfParts: (float) array_sum(array_column($topFigures, 'delivered')), isMoney: false);

        return [
            $this->guideBreakdown(
                title: translate('How assigned orders are made up'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('Delivered'), value: (float) $current['delivered'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Failed or returned'), value: (float) $current['failed_returned'], operator: self::GUIDE_PLUS, isMoney: false),
                    $this->guideRemainder(label: translate('Still in progress or cancelled'), total: (float) $current['assigned'], sumOfParts: (float) ($current['delivered'] + $current['failed_returned']), isMoney: false),
                ],
                totalLabel: translate('Assigned orders'),
                total: (float) $current['assigned'],
            ),
            $activeCouriers === 0 ? null : $this->guideBreakdown(
                title: translate('How average deliveries per day is worked out'),
                caption: $period['label'],
                isMoney: false,
                isFormula: true,
                lines: [
                    $this->guideLine(label: translate('Delivered orders'), value: (float) $current['delivered'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Days in your dates'), value: (float) $days, operator: self::GUIDE_DIVIDE, isMoney: false),
                    $this->guideLine(label: translate('Deliverymen with a delivery'), value: (float) $activeCouriers, operator: self::GUIDE_DIVIDE, isMoney: false),
                ],
                totalLabel: translate('Average deliveries per day, per deliveryman'),
                total: round($current['delivered'] / $days / $activeCouriers, 2),
            ),
            $topCouriers === [] ? null : $this->guideBreakdown(
                title: translate('How total deliveries is made up'),
                caption: $period['label'],
                isMoney: false,
                lines: $deliveryLines,
                totalLabel: translate('Total deliveries'),
                total: (float) $current['delivered'],
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total deliverymen'), formula: translate('Every deliveryman on your marketplace, yours and vendors\', registered by the last day of your dates, active or not.')),
            $this->guideRow(figure: translate('Total deliveries'), formula: translate('Orders a deliveryman marked as delivered during your dates. An order counts on the day it was delivered, even if it was placed earlier.')),
            $this->guideRow(figure: translate('Payout requests pending'), formula: translate('Withdrawal requests from deliverymen that are still waiting for you to approve or deny them.'), note: translate('This shows today\'s figure and ignores the dates you picked.')),
            $this->guideRow(figure: translate('Cash in hand'), formula: translate('Cash that deliverymen collected from customers on cash on delivery orders and have not handed over to you yet.'), note: translate('This shows today\'s figure and ignores the dates you picked.')),
            $this->guideRow(figure: translate('Withdrawable balance'), formula: translate('What deliverymen can withdraw now: their wallet balance less the cash they still hold and the payouts already requested. Example: a $100 balance with $30 cash in hand and $20 requested leaves $50.'), note: translate('This shows today\'s figure and ignores the dates you picked.')),
            $this->guideRow(figure: translate('Active accounts'), formula: translate('Deliverymen whose account is switched on and can take orders, against those switched off.'), note: translate('This shows today\'s figure and ignores the dates you picked.')),
            $this->guideRow(figure: translate('Delivery activity'), formula: translate('Assigned are orders placed in your dates that were given to a deliveryman, yours or a vendor\'s. Completed are orders delivered in your dates.')),
            $this->guideRow(figure: translate('Average deliveries per day'), formula: translate('How many orders one deliveryman delivers on a normal day. Example: 60 deliveries over 10 days by 3 deliverymen gives 2 deliveries per day.'), note: translate('Only deliverymen who delivered at least one order are counted.')),
            $this->guideRow(figure: translate('Failed or returned'), formula: translate('The share of assigned orders that failed to deliver or came back as returns. Example: 3 failed or returned out of 60 assigned is 5%. Lower is better.')),
            $this->guideRow(figure: translate('Fulfilment rate trends'), formula: translate('Completion rate over time: completed deliveries out of assigned ones for each day, week or month.')),
            $this->guideRow(figure: translate('Incentive earned'), formula: translate('The incentive each deliveryman earned on the orders they delivered in your dates: the deliveryman charge set on each order. Example: 60 deliveries at $2.50 give $150.00.')),
            $this->guideRow(figure: translate('Deliveryman list'), formula: translate('Every deliveryman with their contact details and status. Deliveries cover only your dates and the module you picked. Cash in hand and withdrawable balance show the figures as of today.')),
            $this->guideRow(figure: translate('Ownership'), formula: translate('In-house shows only the marketplace\'s own deliverymen and Vendors shows only deliverymen that vendors added. Every figure on this page, including deliveries, cash and payouts, follows the choice.')),
        ]);
    }
}
