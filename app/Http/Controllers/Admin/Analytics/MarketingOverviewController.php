<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Exports\Analytics\ReportOverviewExport;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Traits\OverviewExportTrait;
use App\Traits\QueuedExportTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MarketingOverviewController extends PromotionBaseController
{
    use OverviewExportTrait;
    use QueuedExportTrait;

    private const TREND_TAB_CAMPAIGN_SALES = 'campaign_sales';

    private const TREND_TABS = ['sales', self::TREND_TAB_CAMPAIGN_SALES, 'redemptions'];

    public function index(MarketingFilterRequest $request): View
    {
        $period = $this->reportPeriod(request: $request);

        return view('admin-views.analytics.marketing', [
            ...$this->overview(request: $request, period: $period),
            'pageTitle' => translate('Marketing overview'),
            'pageSubtitle' => translate('Monitor marketing and promotional activity, usage, and associated sales.'),
            'filterUrl' => route('admin.analytics.marketing-overview'),
            'exportUrl' => route('admin.analytics.marketing-overview.export', $request->except(['page'])),
            'filters' => $this->reportFilters(request: $request, period: $period, module: $request->businessModule()),
            'scopeFilter' => $this->scopeFilter(request: $request),
            'periodLabel' => $period['label'],
        ]);
    }

    public function exportList(MarketingFilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminAnalyticsExports::REPORT_MARKETING_OVERVIEW,
            parameters: $this->exportParameters(request: $request),
            extension: $this->exportExtension(exportType: 'xlsx'),
        );
    }

    public function exportRowCount(MarketingFilterRequest $request): int
    {
        return count($this->overviewExportRows(overview: $this->overview(request: $request, period: $this->reportPeriod(request: $request))));
    }

    public function exportDetails(MarketingFilterRequest $request): ReportOverviewExport
    {
        $period = $this->reportPeriod(request: $request);

        return new ReportOverviewExport(
            title: translate('Marketing overview report'),
            filters: $this->overviewExportFilters(request: $request, period: $period),
            rows: $this->overviewExportRows(overview: $this->overview(request: $request, period: $period)),
        );
    }

    private function overviewExportRows(array $overview): array
    {
        $usage = $overview['usage'];
        $campaigns = $overview['campaigns'];

        return [
            ...array_map(fn (array $card): array => $this->overviewRow(section: translate('Summary'), metric: $card['label'], current: $card['full_value'] ?? $card['value'], previous: $card['full_previous'] ?? '', change: $card['growth'] === null ? (string) $card['note'] : $this->overviewChange(growth: $card['growth'])), $overview['kpis']),
            $this->overviewRow(section: translate('Promotion usage'), metric: translate('Redemptions'), current: $usage['redemptions'], previous: $usage['full_previous'], change: $this->overviewChange(growth: $usage['growth'])),
            $this->overviewRow(section: translate('Promotion usage'), metric: translate('Active'), current: $usage['active']),
            $this->overviewRow(section: translate('Promotion usage'), metric: translate('Scheduled'), current: $usage['scheduled']),
            $this->overviewRow(section: translate('Promotion usage'), metric: translate('Ended'), current: $usage['ended']),
            ...($campaigns === null ? [] : [
                $this->overviewRow(section: translate('Campaign activity'), metric: translate('Active'), current: $campaigns['active']),
                $this->overviewRow(section: translate('Campaign activity'), metric: translate('Scheduled'), current: $campaigns['scheduled']),
                $this->overviewRow(section: translate('Campaign activity'), metric: translate('Completed'), current: $campaigns['completed']),
                $this->overviewRow(section: translate('Campaign activity'), metric: translate('Total campaigns'), current: $campaigns['total']),
                $this->overviewRow(section: translate('Wholesale campaign summary'), metric: translate('Campaign orders'), current: $campaigns['orders']),
                $this->overviewRow(section: translate('Wholesale campaign summary'), metric: translate('Campaign units'), current: $campaigns['units']),
                $this->overviewRow(section: translate('Wholesale campaign summary'), metric: translate('Campaign sales'), current: $campaigns['full_sales'], previous: $campaigns['full_previous_sales'], change: $this->overviewChange(growth: $campaigns['growth'])),
            ]),
        ];
    }

    private function overview(MarketingFilterRequest $request, array $period): array
    {
        $module = $request->businessModule();
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());
        $addedBy = $this->scopeCouponAddedBy(scope: $request->scope());
        $promotions = $this->ownedPromotions(promotions: $this->promotions(from: $period['start'], to: $period['end'], module: $module), sellerIs: $sellerIs);
        $previousPromotions = $this->ownedPromotions(promotions: $this->promotions(from: $period['previous_start'], to: $period['previous_end'], module: $module), sellerIs: $sellerIs);
        $current = $this->promotionTotals(from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs);
        $previous = $this->promotionTotals(from: $period['previous_start'], to: $period['previous_end'], module: $module, sellerIs: $sellerIs);
        $coupons = $this->couponAnalyticsService->getLifecycleCounts(at: Carbon::now(), businessModule: $module, addedBy: $addedBy);
        $statusCounts = array_count_values(array_column($promotions, 'status'));
        $scheduledPromotions = $this->countScheduledPromotions(module: $module, sellerIs: $sellerIs);
        $campaigns = $this->campaignFigures(period: $period, module: $module, sellerIs: $sellerIs);
        $couponsRunning = $this->couponAnalyticsService->countOverlapping(from: $period['start'], to: $period['end'], businessModule: $module, addedBy: $addedBy);

        return [
            'guide' => $this->guide(breakdowns: $this->guideBreakdowns(period: $period, promotions: $promotions, couponsRunning: $couponsRunning, current: $current)),
            'kpis' => $this->kpis(
                totalPromotions: count($promotions) + $couponsRunning,
                previousPromotions: count($previousPromotions) + $this->couponAnalyticsService->countOverlapping(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, addedBy: $addedBy),
                active: ($statusCounts[self::STATUS_ACTIVE] ?? 0) + $coupons['active'],
                scheduled: $scheduledPromotions + $coupons['scheduled'],
                campaigns: $campaigns,
                current: $current,
                previous: $previous,
            ),
            'usage' => $this->usage(period: $period, module: $module, current: $current, previous: $previous, statusCounts: $statusCounts, scheduledPromotions: $scheduledPromotions, coupons: $coupons, sellerIs: $sellerIs),
            'performance' => $this->performance(current: $current, previous: $previous),
            'campaigns' => $this->campaignSummary(period: $period, module: $module, campaigns: $campaigns, sellerIs: $sellerIs),
            'trend' => $this->trend(period: $period, module: $module, sellerIs: $sellerIs, hasCampaigns: $campaigns !== null),
        ];
    }

    private function promotionTotals(CarbonInterface $from, CarbonInterface $to, ?string $module, ?string $sellerIs): array
    {
        $all = $this->orderAnalyticsService->getAttributedPromotionalOrderSummary(from: $from, to: $to, businessModule: $module, sellerIs: $sellerIs);
        $items = $this->orderAnalyticsService->getAttributedPromotionalOrderSummary(from: $from, to: $to, businessModule: $module, scope: OrderAnalyticsService::PROMOTIONAL_SCOPE_ITEMS, sellerIs: $sellerIs);
        $coupons = $this->orderAnalyticsService->getAttributedPromotionalOrderSummary(from: $from, to: $to, businessModule: $module, scope: OrderAnalyticsService::PROMOTIONAL_SCOPE_COUPON, sellerIs: $sellerIs);

        return [
            'orders' => $all['orders'],
            'sales' => $all['sales'],
            'item_orders' => $items['orders'],
            'item_sales' => $items['sales'],
            'coupon_orders' => $coupons['orders'],
            'coupon_sales' => $coupons['sales'],
        ];
    }

    private function kpis(int $totalPromotions, int $previousPromotions, int $active, int $scheduled, ?array $campaigns, array $current, array $previous): array
    {
        $cards = [
            ['label' => translate('Total promotions'), 'value' => number_format($totalPromotions), 'full_previous' => number_format($previousPromotions), 'growth' => $this->growthBadge(current: $totalPromotions, previous: $previousPromotions), 'note' => null, 'tone' => 'blue'],
            ['label' => translate('Active promotions'), 'value' => number_format($active), 'growth' => null, 'note' => translate(':count scheduled', ['count' => number_format($scheduled)]), 'tone' => 'good'],
        ];

        if ($campaigns !== null) {
            $cards[] = ['label' => translate('Total campaigns'), 'value' => number_format($campaigns['lifecycle']['all']), 'previous' => number_format($campaigns['previous_created']), 'full_previous' => number_format($campaigns['previous_created']), 'growth' => $this->growthBadge(current: $campaigns['created'], previous: $campaigns['previous_created']), 'note' => null, 'tone' => 'blue'];
        }

        $cards[] = ['label' => translate('Promotional orders'), 'value' => number_format($current['orders']), 'full_previous' => number_format($previous['orders']), 'growth' => $this->growthBadge(current: $current['orders'], previous: $previous['orders']), 'note' => null, 'tone' => 'blue'];
        $cards[] = ['label' => translate('Promotional sales'), 'value' => $this->kpiMoney(usdAmount: $current['sales']), 'full_value' => $this->fullMoney(usdAmount: $current['sales']), 'full_previous' => $this->fullMoney(usdAmount: $previous['sales']), 'growth' => $this->growthBadge(current: $current['sales'], previous: $previous['sales']), 'note' => null, 'tone' => 'neutral'];

        return $cards;
    }

    private function usage(array $period, ?string $module, ?string $sellerIs, array $current, array $previous, array $statusCounts, int $scheduledPromotions, array $coupons): array
    {
        $discounts = $this->discountFigures(from: $period['start'], to: $period['end'], module: $module, sellerIs: $sellerIs);
        $labels = $this->discountTypeLabels();
        $orderTotal = array_sum(array_column($discounts['types'], 'orders'));

        return [
            'redemptions' => number_format($current['orders']),
            'full_previous' => number_format($previous['orders']),
            'growth' => $this->growthBadge(current: $current['orders'], previous: $previous['orders']),
            'active' => number_format(($statusCounts[self::STATUS_ACTIVE] ?? 0) + $coupons['active']),
            'scheduled' => number_format($scheduledPromotions + $coupons['scheduled']),
            'ended' => number_format(($statusCounts[self::STATUS_EXPIRED] ?? 0) + $coupons['ended']),
            'types' => array_map(fn (string $type, array $figures): array => [
                'label' => $labels[$type],
                'tone' => self::DISCOUNT_TONES[$type],
                'share' => $this->sharePercent(part: $figures['orders'], total: $orderTotal),
            ], array_keys($discounts['types']), $discounts['types']),
        ];
    }

    private function performance(array $current, array $previous): array
    {
        $average = $current['orders'] > 0 ? $current['sales'] / $current['orders'] : 0.0;
        $previousAverage = $previous['orders'] > 0 ? $previous['sales'] / $previous['orders'] : 0.0;

        return [
            ['label' => translate('Promotional orders'), 'value' => number_format($current['orders']), 'full_previous' => number_format($previous['orders']), 'unit' => translate('Orders'), 'growth' => $this->growthBadge(current: $current['orders'], previous: $previous['orders']), 'tone' => 'blue'],
            ['label' => translate('Promotional sales'), 'value' => $this->compactMoney(usdAmount: $current['sales']), 'full_value' => $this->fullMoney(usdAmount: $current['sales']), 'full_previous' => $this->fullMoney(usdAmount: $previous['sales']), 'unit' => translate('Revenue'), 'growth' => $this->growthBadge(current: $current['sales'], previous: $previous['sales']), 'tone' => 'good'],
            ['label' => translate('Avg. promo order value'), 'value' => $this->fullMoney(usdAmount: $average), 'full_previous' => $this->fullMoney(usdAmount: $previousAverage), 'unit' => translate('Per order'), 'growth' => $this->growthBadge(current: $average, previous: $previousAverage), 'tone' => 'violet'],
        ];
    }

    private function campaignSummary(array $period, ?string $module, ?string $sellerIs, ?array $campaigns): ?array
    {
        if ($campaigns === null) {
            return null;
        }

        $current = $this->orderDetailAnalyticsService->getCampaignOrderTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerIs: $sellerIs);
        $previous = $this->orderDetailAnalyticsService->getCampaignOrderTotals(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerIs: $sellerIs);

        return [
            'active' => number_format($campaigns['lifecycle']['active']),
            'scheduled' => number_format($campaigns['lifecycle']['scheduled']),
            'completed' => number_format($campaigns['lifecycle']['completed']),
            'total' => number_format($campaigns['lifecycle']['all']),
            'orders' => number_format($current['orders']),
            'sales' => $this->compactMoney(usdAmount: $current['sales']),
            'full_sales' => $this->fullMoney(usdAmount: $current['sales']),
            'full_previous_sales' => $this->fullMoney(usdAmount: $previous['sales']),
            'units' => number_format($current['units']),
            'growth' => $this->growthBadge(current: $current['sales'], previous: $previous['sales']),
        ];
    }

    private function trend(array $period, ?string $module, ?string $sellerIs, bool $hasCampaigns): array
    {
        $trendTabs = $hasCampaigns ? self::TREND_TABS : array_values(array_diff(self::TREND_TABS, [self::TREND_TAB_CAMPAIGN_SALES]));
        $current = $this->trendBuckets(from: $period['start'], to: $period['end'], interval: $period['interval'], module: $module, sellerIs: $sellerIs);
        $previous = $this->trendBuckets(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], module: $module, sellerIs: $sellerIs);
        $tabs = array_intersect_key(['sales' => translate('Promotional sales'), self::TREND_TAB_CAMPAIGN_SALES => translate('Campaign sales'), 'redemptions' => translate('Promotional orders')], array_flip($trendTabs));
        $series = [];
        $headline = [];
        $labels = [];

        foreach ($trendTabs as $tab) {
            $isMoney = $tab !== 'redemptions';
            $compared = $this->compareSeries(period: $period, current: $current, previous: $previous, value: fn (?array $bucket): float => $isMoney ? $this->chartMoney(usdAmount: $bucket[$tab] ?? 0) : (float) ($bucket[$tab] ?? 0));
            $labels = $compared['labels'];
            $series[$tab] = ['current' => $compared['current'], 'previous' => $compared['previous']];
            $currentTotal = array_sum(array_column($current, $tab));
            $previousTotal = array_sum(array_column($previous, $tab));
            $headline[$tab] = [
                'value' => $isMoney ? $this->compactMoney(usdAmount: $currentTotal) : number_format($currentTotal),
                'full_value' => $isMoney ? $this->fullMoney(usdAmount: $currentTotal) : number_format($currentTotal),
                'full_previous' => $isMoney ? $this->fullMoney(usdAmount: $previousTotal) : number_format($previousTotal),
                'title' => $isMoney ? $this->fullMoney(usdAmount: $currentTotal) : null,
                'growth' => $this->growthBadge(current: $currentTotal, previous: $previousTotal),
            ];
        }

        return [
            'type' => 'area',
            'tab' => 'sales',
            'color' => '#0ea5e9',
            'labels' => $labels,
            'series' => $series,
            'tabs' => $tabs,
            'headline' => $headline,
            'money' => array_intersect_key(['sales' => true, self::TREND_TAB_CAMPAIGN_SALES => true, 'redemptions' => false], array_flip($trendTabs)),
            'currency' => getCurrencySymbol(currencyCode: getCurrencyCode()),
            'currentLabel' => $this->comparisonLabels(period: $period)['current'],
        ];
    }

    private function trendBuckets(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $module, ?string $sellerIs): array
    {
        $buckets = [];
        $campaigns = $this->orderDetailAnalyticsService->getCampaignSalesTrend(from: $from, to: $to, interval: $interval, businessModule: $module, sellerIs: $sellerIs);

        foreach ($this->orderAnalyticsService->getAttributedPromotionalOrderTrend(from: $from, to: $to, interval: $interval, businessModule: $module, sellerIs: $sellerIs) as $bucket => $figures) {
            $buckets[$bucket]['sales'] = $figures['sales'];
            $buckets[$bucket]['redemptions'] = $figures['orders'];
        }

        foreach ($campaigns as $bucket => $sales) {
            $buckets[$bucket][self::TREND_TAB_CAMPAIGN_SALES] = $sales;
        }

        return $buckets;
    }

    private function guideBreakdowns(array $period, array $promotions, int $couponsRunning, array $current): array
    {
        $typeCounts = array_count_values(array_column($promotions, 'type'));
        $typeLines = [];

        foreach ($this->promotionTypeLabels() as $type => $label) {
            $typeLines[] = $this->guideLine(label: $label, value: (float) ($typeCounts[$type] ?? 0), operator: $typeLines === [] ? '' : self::GUIDE_PLUS, isMoney: false);
        }

        return [
            $this->guideBreakdown(
                title: translate('How promotional sales are made up'),
                caption: $period['label'],
                lines: [
                    $this->guideLine(label: translate('Sales of orders with a promoted item'), value: (float) $current['item_sales'], operator: ''),
                    $this->guideLine(label: translate('Sales of orders that used a coupon'), value: (float) $current['coupon_sales']),
                    $this->guideRemainder(label: translate('Counted in both'), total: (float) $current['sales'], sumOfParts: (float) ($current['item_sales'] + $current['coupon_sales'])),
                ],
                totalLabel: translate('Promotional sales'),
                total: (float) $current['sales'],
            ),
            $this->guideBreakdown(
                title: translate('How promotional orders are counted'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    $this->guideLine(label: translate('Orders with a promoted item'), value: (float) $current['item_orders'], operator: '', isMoney: false),
                    $this->guideLine(label: translate('Orders that used a coupon'), value: (float) $current['coupon_orders'], isMoney: false),
                    $this->guideRemainder(label: translate('Counted in both'), total: (float) $current['orders'], sumOfParts: (float) ($current['item_orders'] + $current['coupon_orders']), isMoney: false),
                ],
                totalLabel: translate('Promotional orders'),
                total: (float) $current['orders'],
            ),
            $this->guideBreakdown(
                title: translate('How total promotions are counted'),
                caption: $period['label'],
                isMoney: false,
                lines: [
                    ...$typeLines,
                    $this->guideLine(label: translate('Coupons running in the selected dates'), value: (float) $couponsRunning, isMoney: false),
                ],
                totalLabel: translate('Total promotions'),
                total: (float) (count($promotions) + $couponsRunning),
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Total promotions'), formula: translate('Every flash sale, featured deal, deal of the day, clearance sale and coupon that was running at some point during the selected dates. Example: 2 flash sales and 3 coupons running in the month give 5 promotions.'), note: translate('Deals and clearance sales belong to retail, so with the Wholesale filter only coupons are counted.')),
            $this->guideRow(figure: translate('Active promotions'), formula: translate('Promotions and coupons that are switched on and running today. The line below the number shows how many are switched on but have not started yet.')),
            $this->guideRow(figure: translate('Total campaigns'), formula: translate('All wholesale campaigns. The change compares the campaigns created in the selected dates with those created in the previous period, and Previous period shows how many were created then.'), modules: [BusinessModule::WHOLESALE]),
            $this->guideRow(figure: translate('Promotional orders'), formula: translate('Orders placed in the selected dates that used a coupon or hold at least one item sold under a deal or promotion. An order with both is counted once. Cancelled, failed and returned orders are left out.'), note: translate('Orders placed before your shop was updated to version 16.7 are not counted here, because older orders did not record which deal a product was bought under.')),
            $this->guideRow(figure: translate('Promotional sales'), formula: translate('The amount customers paid for those promotional orders, minus any approved refunds. Example: an $80 order with a $10 refund adds $70.')),
            $this->guideRow(figure: translate('Avg. promo order value'), formula: translate('Promotional sales divided by promotional orders. Example: 2 orders of $50 and $30 give an average of $40.')),
            $this->guideRow(figure: translate('Total redemptions'), formula: translate('How many times promotions were used, counted as promotional orders. Active, scheduled and ended show where the promotions and coupons stand today.'), note: translate('The discount type bars show the share of discounted orders that got a percentage, fixed amount or free shipping discount. Free shipping counts free delivery coupons and free delivery for reaching the free delivery amount.')),
            $this->guideRow(figure: translate('Campaign sales'), formula: translate('The value of items bought through a wholesale campaign: price times quantity, minus the item discount. Refunded items are left out. Example: 10 units at $5 with no discount add $50.'), modules: [BusinessModule::WHOLESALE]),
        ]);
    }
}
