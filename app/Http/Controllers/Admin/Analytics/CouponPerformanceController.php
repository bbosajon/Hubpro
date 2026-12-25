<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Exports\Analytics\CouponDetailsExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CouponPerformanceController extends PromotionBaseController
{
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const OVERVIEW_EXPORT_FILE_NAME = 'coupon-performance';

    private const DISTRIBUTION_LIMIT = 5;

    private const DETAIL_PAGE_SIZE = 10;

    private const EXPORT_ROW_LIMIT = 100000;

    private const DISTRIBUTION_TONES = ['navy', 'good', 'amber', 'bad', 'violet'];

    private const OTHER_DISTRIBUTION_TONE = 'muted';

    public function index(MarketingFilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $coupons = $this->couponAnalyticsService->getReportList(businessModule: $module, searchValue: $request->validated('search'), dataLimit: self::DETAIL_PAGE_SIZE, page: $request->validated('page'), addedBy: $this->scopeCouponAddedBy(scope: $request->scope()))->withQueryString();
        $overview = $this->overview(request: $request, period: $period);

        return view('admin-views.analytics.coupons', [
            ...$overview,
            'pageTitle' => translate('Coupon performance'),
            'pageSubtitle' => translate('Coupon redemptions, the sales they brought and the discount they cost.'),
            'filterUrl' => route('admin.analytics.coupon-performance'),
            'exportUrl' => route('admin.analytics.coupon-performance.export', $request->except(['page'])),
            'overviewExportUrl' => route('admin.analytics.coupon-performance.overview-export', $request->query()),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $module),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
            'coupons' => $coupons,
            'couponRows' => $this->couponRows(coupons: $coupons->items(), usage: $overview['usage']),
        ]);
    }

    public function exportOverview(MarketingFilterRequest $request): BinaryFileResponse
    {
        $period = $this->reportPeriod(request: $request);
        $overview = $this->overview(request: $request, period: $period);
        $metrics = $overview['metrics'];

        return $this->downloadOverviewExport(
            title: translate('Coupon performance report'),
            filters: $this->overviewExportFilters(request: $request, period: $period),
            rows: [
                ...$this->overviewKpiRows(section: translate('Summary'), cards: $overview['kpis']),
                $this->overviewRow(section: translate('Coupon performance metrics'), metric: translate('Orders generated'), current: $metrics['orders']),
                $this->overviewRow(section: translate('Coupon performance metrics'), metric: translate('Sales generated'), current: $metrics['full_sales']),
                $this->overviewRow(section: translate('Coupon performance metrics'), metric: translate('Discount value redeemed'), current: $metrics['full_discount']),
                $this->overviewRow(section: translate('Coupon performance metrics'), metric: translate('Coupon orders with promoted items'), current: $metrics['with_promoted_items']),
                $this->overviewRow(section: translate('Coupon sales'), metric: translate('Total sales generated'), current: $overview['trend']['full_current'], previous: $overview['trend']['full_previous'], change: $this->overviewChange(growth: $overview['trend']['growth'])),
            ],
            fileName: self::OVERVIEW_EXPORT_FILE_NAME,
        );
    }

    private function overview(MarketingFilterRequest $request, array $period): array
    {
        $module = $request->businessModule();
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());
        $usage = $this->orderAnalyticsService->getCouponUsageByCode(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $previousUsage = $this->orderAnalyticsService->getCouponUsageByCode(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs);

        return [
            'usage' => $usage,
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, usage: $usage)),
            'kpis' => $this->kpis(period: $period, module: $module, addedBy: $this->scopeCouponAddedBy(scope: $request->scope()), usage: $usage, previousUsage: $previousUsage),
            'distribution' => $this->distribution(usage: $usage),
            'metrics' => [
                'orders' => number_format(array_sum(array_column($usage, 'orders'))),
                'sales' => $this->kpiMoney(usdAmount: array_sum(array_column($usage, 'sales'))),
                'full_sales' => $this->fullMoney(usdAmount: array_sum(array_column($usage, 'sales'))),
                'discount' => $this->kpiMoney(usdAmount: array_sum(array_column($usage, 'discount'))),
                'full_discount' => $this->fullMoney(usdAmount: array_sum(array_column($usage, 'discount'))),
                'with_promoted_items' => number_format($this->orderAnalyticsService->countCouponOrdersWithAttributedItems(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs)),
                'rows' => $this->metricRows(usage: $usage),
            ],
            'trend' => $this->trend(period: $period, module: $module, sellerIs: $sellerIs),
        ];
    }

    public function exportList(MarketingFilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_COUPON_DETAILS,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(MarketingFilterRequest $request): int
    {
        return min(self::EXPORT_ROW_LIMIT, $this->couponAnalyticsService->getReportList(businessModule: $request->businessModule(), searchValue: $request->validated('search'), dataLimit: 1, addedBy: $this->scopeCouponAddedBy(scope: $request->scope()))->total());
    }

    public function exportDetails(MarketingFilterRequest $request): CouponDetailsExport
    {
        $module = $request->businessModule();
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());
        $addedBy = $this->scopeCouponAddedBy(scope: $request->scope());
        $period = $this->reportPeriod(request: $request);
        $coupons = $this->couponAnalyticsService->getReportList(businessModule: $module, searchValue: $request->validated('search'), dataLimit: self::EXPORT_ROW_LIMIT, addedBy: $addedBy);
        $usage = $this->orderAnalyticsService->getCouponUsageByCode(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);

        return new CouponDetailsExport(rows: $this->couponRows(coupons: $coupons->items(), usage: $usage), filters: $this->exportFilters(criteria: [translate('Date range') => $period['label'], translate('Module') => $this->exportModuleLabel(module: $module), translate('Ownership') => $this->scopeLabels()[$request->scope()]], searchValue: $request->validated('search')));
    }

    private function kpis(array $period, ?string $module, ?string $addedBy, array $usage, array $previousUsage): array
    {
        $total = $this->couponAnalyticsService->countOverlapping(from: $period['start'], to: $period['end'], businessModule: $module, addedBy: $addedBy);
        $previousTotal = $this->couponAnalyticsService->countOverlapping(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, addedBy: $addedBy);
        $orders = array_sum(array_column($usage, 'orders'));
        $previousOrders = array_sum(array_column($previousUsage, 'orders'));
        $sales = array_sum(array_column($usage, 'sales'));
        $previousSales = array_sum(array_column($previousUsage, 'sales'));

        return [
            ['label' => translate('Total coupons'), 'icon' => 'fi-rr-ticket', 'tone' => 'bad', 'value' => number_format($total), 'full_previous' => number_format($previousTotal), 'growth' => $this->growthBadge(current: $total, previous: $previousTotal)],
            ['label' => translate('Coupon orders'), 'icon' => 'fi-rr-shopping-bag', 'tone' => 'navy', 'value' => number_format($orders), 'previous' => number_format($previousOrders), 'full_previous' => number_format($previousOrders), 'growth' => $this->growthBadge(current: $orders, previous: $previousOrders)],
            ['label' => translate('Coupon sales'), 'icon' => 'fi-rr-dollar', 'tone' => 'amber', 'value' => $this->kpiMoney(usdAmount: $sales), 'full_value' => $this->fullMoney(usdAmount: $sales), 'full_previous' => $this->fullMoney(usdAmount: $previousSales), 'growth' => $this->growthBadge(current: $sales, previous: $previousSales)],
        ];
    }

    private function distribution(array $usage): array
    {
        $top = array_slice($usage, 0, self::DISTRIBUTION_LIMIT, true);
        $totalOrders = array_sum(array_column($usage, 'orders'));
        $rows = [];

        foreach ($top as $code => $figures) {
            $share = $this->sharePercent(part: $figures['orders'], total: $totalOrders);
            $rows[] = ['code' => (string) $code, 'orders' => number_format($figures['orders']), 'share' => $share, 'bar' => $share, 'tone' => self::DISTRIBUTION_TONES[count($rows)]];
        }

        $otherOrders = $totalOrders - array_sum(array_column($top, 'orders'));

        if ($otherOrders > 0) {
            $otherShare = $this->sharePercent(part: $otherOrders, total: $totalOrders);
            $rows[] = ['code' => translate('Other coupons'), 'orders' => number_format($otherOrders), 'share' => $otherShare, 'bar' => $otherShare, 'tone' => self::OTHER_DISTRIBUTION_TONE];
        }

        return $rows;
    }

    private function metricRows(array $usage): array
    {
        return array_map(fn (string $code, array $figures): array => [
            'code' => $code,
            'orders' => number_format($figures['orders']),
            'customers' => number_format($figures['customers']),
            'sales' => $this->fullMoney(usdAmount: $figures['sales']),
            'discount' => $this->fullMoney(usdAmount: $figures['discount']),
        ], array_keys(array_slice($usage, 0, self::DISTRIBUTION_LIMIT, true)), array_slice($usage, 0, self::DISTRIBUTION_LIMIT, true));
    }

    private function trend(array $period, ?string $module, ?string $sellerIs): array
    {
        $current = $this->orderAnalyticsService->getCouponUsageTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs);
        $previous = $this->orderAnalyticsService->getCouponUsageTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module, sellerIs: $sellerIs);
        $series = $this->compareSeries(period: $period, current: $current, previous: $previous, value: fn (?array $bucket): float => $this->chartMoney(usdAmount: $bucket['sales'] ?? 0));
        $sales = array_sum(array_column($current, 'sales'));
        $previousSales = array_sum(array_column($previous, 'sales'));

        return [
            'chart' => [
                'type' => 'bar',
                'labels' => $series['labels'],
                'bars' => [
                    ['name' => translate('Current period'), 'data' => $series['current']],
                ],
                'colors' => ['#0ea5e9'],
                'legend' => true,
                'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
                'isMoney' => true,
            ],
            'current' => $this->compactMoney(usdAmount: $sales),
            'previous' => $this->compactMoney(usdAmount: $previousSales),
            'full_current' => $this->fullMoney(usdAmount: $sales),
            'full_previous' => $this->fullMoney(usdAmount: $previousSales),
            'growth' => $this->growthBadge(current: $sales, previous: $previousSales),
        ];
    }

    private function couponRows(array $coupons, array $usage): array
    {
        $today = Carbon::today();

        return array_map(function (Model $coupon) use ($usage, $today): array {
            $figures = $usage[$coupon->code] ?? ['orders' => 0, 'sales' => 0.0, 'discount' => 0.0];
            $isExpired = $coupon->expire_date !== null && Carbon::parse($coupon->expire_date)->lt($today);

            return [
                'code' => $coupon->code,
                'title' => $coupon->title,
                'module_label' => $this->moduleLabels()[$coupon->business_module] ?? $coupon->business_module,
                'orders' => number_format($figures['orders']),
                'sales' => $this->fullMoney(usdAmount: $figures['sales']),
                'discount' => $this->fullMoney(usdAmount: $figures['discount']),
                'status' => match (true) {
                    ! $coupon->status => ['failed', translate('Inactive')],
                    $coupon->start_date !== null && Carbon::parse($coupon->start_date)->gt($today) => ['pending', translate('Scheduled')],
                    $isExpired => ['cancelled', translate('Expired')],
                    default => ['completed', translate('Active')],
                },
            ];
        }, $coupons);
    }

    private function guideBreakdowns(array $period, array $usage): array
    {
        $metrics = [
            'sales' => [translate('How coupon sales are made up'), translate('Coupon sales'), true],
            'orders' => [translate('How coupon orders are counted'), translate('Coupon orders'), false],
            'discount' => [translate('How the coupon discount is made up'), translate('Discount value redeemed'), true],
        ];
        $breakdowns = [];

        foreach ($metrics as $key => [$title, $totalLabel, $isMoney]) {
            $values = array_map(fn (array $figures): float => (float) $figures[$key], $usage);
            arsort($values);
            $total = (float) array_sum($values);
            $topValues = array_slice($values, 0, self::DISTRIBUTION_LIMIT, true);
            $lines = [];

            foreach ($topValues as $code => $value) {
                $lines[] = $this->guideLine(label: (string) $code, value: $value, operator: $lines === [] ? '' : self::GUIDE_PLUS, isMoney: $isMoney);
            }

            $lines[] = $this->guideRemainder(label: translate('Other coupons'), total: $total, sumOfParts: (float) array_sum($topValues), isMoney: $isMoney);
            $breakdowns[] = $this->guideBreakdown(title: $title, caption: $period['label'], isMoney: $isMoney, lines: $lines, totalLabel: $totalLabel, total: $total);
        }

        return $breakdowns;
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total coupons'), formula: translate('Coupons that were running at some point during the selected dates, whether anyone used them or not. A coupon with no start or end date counts as running.')),
            $this->guideRow(figure: translate('Coupon orders'), formula: translate('Orders placed in the selected dates that used a coupon code. Cancelled, failed and returned orders are left out.')),
            $this->guideRow(figure: translate('Coupon sales'), formula: translate('The amount customers paid for those coupon orders, minus any approved refunds. Example: two coupon orders of $40 and $60 give $100.')),
            $this->guideRow(figure: translate('Discount value redeemed'), formula: translate('The total amount coupons took off those orders. Example: a $5 coupon used on 10 orders gives $50.')),
            $this->guideRow(figure: translate('Order distribution'), formula: translate('The five coupons used on the most orders in the selected dates, plus Other coupons for the rest. Each bar shows its share of all coupon orders, so together the bars cover every coupon order.')),
            $this->guideRow(figure: translate('Coupon sales trend'), formula: translate('Coupon sales for each day, week or month of the selected dates.')),
            $this->guideRow(figure: translate('Customers'), formula: translate('The number of different customers who used a coupon. A customer who used coupons on 3 orders counts once.')),
            $this->guideRow(figure: translate('Coupon details'), formula: translate('Every coupon with its orders, sales and discount in the selected dates. The status shows where the coupon stands today: active, scheduled, expired or inactive.')),
        ]);
    }
}
