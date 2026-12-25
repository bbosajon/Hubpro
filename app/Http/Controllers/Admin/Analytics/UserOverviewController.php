<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Exports\Analytics\ReportOverviewExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\CustomerAnalyticsService;
use App\Services\New\Analytics\DeliveryManAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\VendorAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UserOverviewController extends Controller
{
    use AnalyticsPresentationTrait;
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const UNTIL_KEY_FORMAT = 'Y-m-d H:i:s.u';

    private const BEGINNING_OF_TIME = '1970-01-01';

    public function __construct(
        private readonly CustomerAnalyticsService $customerAnalyticsService,
        private readonly VendorAnalyticsService $vendorAnalyticsService,
        private readonly DeliveryManAnalyticsService $deliveryManAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
    ) {}

    public function index(FilterRequest $request): View
    {
        return view('admin-views.analytics.users', $this->buildReport(request: $request));
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_USER_OVERVIEW,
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
        $userBase = $report['userBase'];
        $section = translate('User base');

        return new ReportOverviewExport(
            title: translate('User overview report'),
            filters: [translate('Date range') => $report['periodLabel'], translate('Module') => $this->exportModuleLabel(module: $request->businessModule())],
            rows: [
                $this->overviewRow(section: $section, metric: translate('Total users'), current: $userBase['total'], previous: $userBase['previous_total'], change: $this->overviewChange(growth: $userBase['total_growth'])),
                $this->overviewRow(section: $section, metric: translate('Active users'), current: $userBase['active_value'], previous: $userBase['previous_active'], change: $this->overviewChange(growth: $userBase['active_growth'])),
                $this->overviewRow(section: $section, metric: translate('Inactive users'), current: $userBase['inactive_value']),
                $this->overviewRow(section: $section, metric: translate('New users'), current: $userBase['new'], previous: $userBase['previous_new'], change: $this->overviewChange(growth: $userBase['new_growth'])),
                $this->overviewRow(section: $section, metric: translate('User growth'), current: $userBase['growth'], change: $userBase['growth_note']),
                ...array_merge(...array_map(fn (array $group): array => [
                    $this->overviewRow(section: $group['title'], metric: $group['total'], current: $group['total_value'], previous: $group['previous_total_value']),
                    $this->overviewRow(section: $group['title'], metric: $group['new'], current: $group['new_value'], previous: $group['previous_new_value'], change: $this->overviewChange(growth: $group['new_growth'])),
                    $this->overviewRow(section: $group['title'], metric: $group['active'], current: $group['active_value'], change: $group['active_share']),
                ], array_values($report['groups']))),
            ],
        );
    }

    private function buildReport(FilterRequest $request): array
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $active = $this->orderAnalyticsService->countActiveParticipants(from: $period['start'], to: $period['end'], businessModule: $module);
        $previousActive = $this->orderAnalyticsService->countActiveParticipants(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module);
        $customerUntils = [$period['end'], $period['previous_end'], $period['previous_start']->copy()->subSecond()];
        $customerTotals = array_combine(
            array_map(fn (CarbonInterface $until): string => $until->format(self::UNTIL_KEY_FORMAT), $customerUntils),
            $this->customerAnalyticsService->countJoinedUntil(since: self::BEGINNING_OF_TIME, untils: $customerUntils),
        );
        $groups = [
            'customers' => $this->groupFigures(period: $period, total: fn (CarbonInterface $until): int => $customerTotals[$until->format(self::UNTIL_KEY_FORMAT)], trend: fn (CarbonInterface $from, CarbonInterface $to): array => $this->customerAnalyticsService->getSignupTrend(from: $from, to: $to, interval: $period['interval']), active: $active['customers']),
            'vendors' => $this->groupFigures(period: $period, total: fn (CarbonInterface $until): int => $this->vendorAnalyticsService->count(filters: [VendorAnalyticsService::FILTER_JOINED_BETWEEN => [self::BEGINNING_OF_TIME, $until]]), trend: fn (CarbonInterface $from, CarbonInterface $to): array => $this->vendorAnalyticsService->getSignupTrend(from: $from, to: $to, interval: $period['interval']), active: $active['vendors']),
            'delivery_men' => $this->groupFigures(period: $period, total: fn (CarbonInterface $until): int => $this->deliveryManAnalyticsService->countJoinedBetween(from: null, to: $until), trend: fn (CarbonInterface $from, CarbonInterface $to): array => $this->deliveryManAnalyticsService->getSignupTrend(from: $from, to: $to, interval: $period['interval']), active: $active['delivery_men']),
        ];

        if ($module === BusinessModule::AUCTION) {
            unset($groups['delivery_men'], $active['delivery_men'], $previousActive['delivery_men']);
        }

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, groups: $groups)),
            'pageTitle' => translate('User overview'),
            'pageSubtitle' => translate('Understand the overall marketplace user base, monitor growth and track activity.'),
            'filterUrl' => route('admin.analytics.user-overview'),
            'exportUrl' => route('admin.analytics.user-overview.export', $request->except(['page'])),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'periodLabel' => $period['label'],
            'userBase' => $this->userBase(groups: $groups, active: array_sum($active), previousActive: array_sum($previousActive)),
            'groups' => $this->groupCards(groups: $groups, period: $period, reportQuery: $this->carriedQuery(request: $request, except: ['page', 'search', 'sort', 'direction', 'status'])),
            'overallTrend' => $this->overallTrend(groups: $groups, period: $period),
            'hasDeliverymen' => isset($groups['delivery_men']),
        ];
    }

    private function groupFigures(array $period, callable $total, callable $trend, int $active): array
    {
        $totalNow = $total($period['end']);
        $totalBefore = $total($period['previous_end']);
        $totalTwoBefore = $total($period['previous_start']->copy()->subSecond());

        return [
            'total' => $totalNow,
            'new' => $totalNow - $totalBefore,
            'previous_new' => $totalBefore - $totalTwoBefore,
            'previous_total' => $totalBefore,
            'active' => $active,
            'trend_current' => $trend($period['start'], $period['end']),
            'trend_previous' => $trend($period['previous_start'], $period['previous_end']),
        ];
    }

    private function userBase(array $groups, int $active, int $previousActive): array
    {
        $total = array_sum(array_column($groups, 'total'));
        $previousTotal = array_sum(array_column($groups, 'previous_total'));
        $new = array_sum(array_column($groups, 'new'));
        $previousNew = array_sum(array_column($groups, 'previous_new'));
        $growth = $this->growthPercent(current: $total, previous: $previousTotal);

        return [
            'total' => number_format($total),
            'total_growth' => $this->growthBadge(current: $total, previous: $previousTotal),
            'active' => $this->compactNumber(value: $active),
            'active_title' => number_format($active),
            'inactive' => $this->compactNumber(value: max($total - $active, 0)),
            'inactive_value' => number_format(max($total - $active, 0)),
            'previous_total' => number_format($previousTotal),
            'previous_new' => number_format($previousNew),
            'previous_active' => number_format($previousActive),
            'new' => number_format($new),
            'new_growth' => $this->growthBadge(current: $new, previous: $previousNew),
            'active_value' => number_format($active),
            'active_growth' => $this->growthBadge(current: $active, previous: $previousActive),
            'active_share' => $this->sharePercent(part: $active, total: $total),
            'growth' => $this->growthPercentText(percent: $growth),
            'growth_note' => (isSingularCount(($new >= 0 ? '+' : '').number_format($new)) ? translate(':count new registration', ['count' => ($new >= 0 ? '+' : '').number_format($new)]) : translate(':count new registrations', ['count' => ($new >= 0 ? '+' : '').number_format($new)])),
        ];
    }

    private function groupCards(array $groups, array $period, array $reportQuery): array
    {
        $meta = [
            'customers' => ['role' => translate('Customers'), 'title' => translate('Customer overview'), 'caption' => translate('Customer base summary and signup trend'), 'total' => translate('Total customers'), 'new' => translate('New customers'), 'active' => translate('Active customers'), 'trend' => translate('Customer growth trend'), 'tone' => 'good', 'link' => [translate('View customer report'), route('admin.analytics.customer-report', $reportQuery)]],
            'vendors' => ['role' => translate('Vendors'), 'title' => translate('Vendor overview'), 'caption' => translate('Vendor base summary and signup trend'), 'total' => translate('Total vendors'), 'new' => translate('New vendors'), 'active' => translate('Active vendors'), 'trend' => translate('Vendor growth trend'), 'tone' => 'blue', 'link' => [translate('View vendor report'), route('admin.analytics.vendor-report', $reportQuery)]],
            'delivery_men' => ['role' => translate('Deliverymen'), 'title' => translate('Deliveryman overview'), 'caption' => translate('Deliveryman base summary and signup trend'), 'total' => translate('Total deliverymen'), 'new' => translate('New deliverymen'), 'active' => translate('Active deliverymen'), 'trend' => translate('Deliveryman growth'), 'tone' => 'amber', 'link' => [translate('View deliveryman report'), route('admin.analytics.deliveryman-report')]],
        ];

        $cards = [];
        foreach ($groups as $key => $group) {
            $series = $this->compareSeries(period: $period, current: $group['trend_current'], previous: $group['trend_previous'], value: fn (?int $count): int => (int) $count);
            $cards[$key] = $meta[$key] + [
                'key' => $key,
                'total_value' => number_format($group['total']),
                'previous_total_value' => number_format($group['previous_total']),
                'new_value' => number_format($group['new']),
                'previous_new_value' => number_format($group['previous_new']),
                'new_growth' => $this->growthBadge(current: $group['new'], previous: $group['previous_new']),
                'active_value' => number_format($group['active']),
                'active_share' => translate(':percent% of total', ['percent' => $this->sharePercent(part: $group['active'], total: $group['total'])]),
                'chart' => $this->signupChart(series: $series, label: translate('New signups'), period: $period),
            ];
        }

        return $cards;
    }

    private function overallTrend(array $groups, array $period): array
    {
        $current = [];
        $previous = [];
        foreach ($groups as $group) {
            foreach ($group['trend_current'] as $bucket => $count) {
                $current[$bucket] = ($current[$bucket] ?? 0) + $count;
            }
            foreach ($group['trend_previous'] as $bucket => $count) {
                $previous[$bucket] = ($previous[$bucket] ?? 0) + $count;
            }
        }

        return $this->signupChart(series: $this->compareSeries(period: $period, current: $current, previous: $previous, value: fn (?int $count): int => (int) $count), label: translate('New users'), period: $period);
    }

    private function signupChart(array $series, string $label, array $period): array
    {
        return [
            'type' => 'area',
            'tab' => 'users',
            'color' => '#8b5cf6',
            'height' => 260,
            'labels' => $series['labels'],
            'series' => ['users' => ['current' => $series['current'], 'previous' => $series['previous']]],
            'money' => ['users' => false],
            'currency' => '',
            'currentLabel' => $label,
        ];
    }

    private function guideBreakdowns(array $period, array $groups): array
    {
        $roles = [
            'customers' => ['part' => translate('Customers'), 'title' => translate('How total customers is made up'), 'previous' => translate('Customers at the end of the previous period'), 'new' => translate('New customers'), 'total' => translate('Total customers')],
            'vendors' => ['part' => translate('Vendors'), 'title' => translate('How total vendors is made up'), 'previous' => translate('Vendors at the end of the previous period'), 'new' => translate('New vendors'), 'total' => translate('Total vendors')],
            'delivery_men' => ['part' => translate('Deliverymen'), 'title' => translate('How total deliverymen is made up'), 'previous' => translate('Deliverymen at the end of the previous period'), 'new' => translate('New deliverymen'), 'total' => translate('Total deliverymen')],
        ];

        $roles = array_intersect_key($roles, $groups);
        $userLines = [];
        foreach ($roles as $key => $role) {
            $userLines[] = $this->guideLine(label: $role['part'], value: (float) $groups[$key]['total'], operator: $userLines === [] ? '' : self::GUIDE_PLUS, isMoney: false);
        }

        $breakdowns = [
            $this->guideBreakdown(
                title: translate('How total users is made up'),
                lines: $userLines,
                totalLabel: translate('Total users'),
                total: (float) array_sum(array_column($groups, 'total')),
                isMoney: false,
                caption: $period['label'],
            ),
        ];

        foreach ($roles as $key => $role) {
            $breakdowns[] = $this->guideBreakdown(
                title: $role['title'],
                lines: [
                    $this->guideLine(label: $role['previous'], value: (float) $groups[$key]['previous_total'], operator: '', isMoney: false),
                    $this->guideLine(label: $role['new'], value: (float) $groups[$key]['new'], operator: self::GUIDE_PLUS, isMoney: false),
                ],
                totalLabel: $role['total'],
                total: (float) $groups[$key]['total'],
                isMoney: false,
                caption: $period['label'],
            );
        }

        return $breakdowns;
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total users'), formula: translate('Everyone registered on your marketplace by the last day of your dates: customers, vendors and deliverymen added together. Example: 120 customers, 15 vendors and 5 deliverymen make 140 users.'), note: translate('Walk-in customers from the point of sale are not counted.')),
            $this->guideRow(figure: translate('New users'), formula: translate('How many more users you have now than at the end of the previous period. Example: 140 users today against 128 at the end of last period means 12 new users.'), note: translate('Only accounts that still exist are counted, so a user who joined and was later deleted is left out.')),
            $this->guideRow(figure: translate('Active users'), formula: translate('Users who actually did something in your dates: customers who placed an order or bid in an auction, vendors who made a sale, and deliverymen who delivered at least one order. Each person is counted once, however many orders they had.'), note: translate('Canceled, failed and returned orders do not make anyone active.')),
            $this->guideRow(figure: translate('Inactive'), formula: translate('Registered users who were not active in your dates. Example: 140 users with 90 active leaves 50 inactive.'), note: translate('The module filter changes only the active and inactive figures. Total and new users always cover every module. Deliverymen are hidden for the Auction module.')),
            $this->guideRow(figure: translate('User growth'), formula: translate('How much your total user count grew against the end of the previous period, as a percentage. Example: going from 128 to 140 users is a growth of 9.4%.')),
        ]);
    }
}
