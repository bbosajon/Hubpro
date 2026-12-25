<?php

namespace App\Listeners;

use App\Enums\AnalyticsPeriod;
use App\Enums\CacheGroup;
use App\Events\AppCacheWarmRequestedEvent;
use App\Http\Controllers\Admin\Analytics\ProductOverviewController;
use App\Services\DashboardChartService;
use App\Services\New\Analytics\AdminDashboardBuilder;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\VendorService;
use App\Traits\ComparablePeriodTrait;

class AdminReportCacheWarmListener
{
    use ComparablePeriodTrait;

    public function __construct(
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly DashboardChartService $dashboardChartService,
        private readonly AdminDashboardBuilder $dashboardBuilder,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly VendorService $vendorService,
    ) {}

    public function handle(AppCacheWarmRequestedEvent $event): void
    {
        $event->addWarmer(name: 'admin.dashboard-charts', warm: fn () => $this->warmDashboardCharts(), groups: [CacheGroup::REPORTS]);
        $event->addWarmer(name: 'admin.dashboard-statistics', warm: fn () => $this->warmDashboardStatistics(), groups: [CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS, CacheGroup::REVIEW_REPORTS, CacheGroup::CUSTOMER_REPORTS, CacheGroup::WISHLIST_REPORTS]);
        $event->addWarmer(name: 'admin.product-analytics', warm: fn () => $this->warmProductAnalytics(), groups: [CacheGroup::REPORTS]);
        $event->addWarmer(name: 'admin.vendor-verification-candidates', warm: fn () => $this->vendorService->countVerificationCandidates(), groups: [CacheGroup::REPORTS, CacheGroup::REVIEW_REPORTS, CacheGroup::SHOPS]);
    }

    private function warmDashboardCharts(): void
    {
        $this->dashboardChartService->getCachedAdminYearCharts();
        $this->dashboardChartService->getCachedAdminOrderStatistics(dateType: null);
        $this->dashboardChartService->getCachedAdminEarningStatistics(dateType: null);
    }

    private function warmDashboardStatistics(): void
    {
        $this->dashboardBuilder->getOrderStatusFigures(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE);
        $this->dashboardBuilder->getTopLists();
        $this->dashboardBuilder->getTopVendors();
    }

    private function warmProductAnalytics(): void
    {
        $period = $this->resolveComparablePeriod(period: AnalyticsPeriod::LAST_30_DAYS);

        $this->orderProductDailySummaryAnalyticsService->getProductPerformanceSummary(from: $period['start'], to: $period['end'], limit: ProductOverviewController::TOP_PRODUCT_LIMIT);
        $this->orderProductDailySummaryAnalyticsService->getProductPerformanceSummary(from: $period['previous_start'], to: $period['previous_end'], limit: ProductOverviewController::TOP_PRODUCT_LIMIT);
        $this->productAnalyticsService->countCreatedUntil(until: $period['end']);
        $this->productAnalyticsService->countCreatedUntil(until: $period['previous_end']);
    }
}
