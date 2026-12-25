<?php

namespace App\Services;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionDailySummaryService;
use App\Services\New\OrderTransactionService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DashboardChartService
{
    private const YEAR_CHARTS_CACHE_KEY = 'dashboard-charts.year';

    private const ORDER_STATISTICS_CACHE_KEY = 'dashboard-charts.order-statistics';

    private const EARNING_STATISTICS_CACHE_KEY = 'dashboard-charts.earning-statistics';

    private const SCOPE_ADMIN = 'admin';

    private const SCOPE_VENDOR = 'vendor';

    private const DEFAULT_CURRENCY_SETTING = 'system_default_currency';

    public function __construct(
        private readonly DashboardService $dashboardService,
        private readonly OrderDailySummaryService $orderDailySummaryService,
        private readonly OrderTransactionDailySummaryService $orderTransactionDailySummaryService,
    ) {}

    public function getCachedAdminYearCharts(): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::REPORTS,
            key: self::YEAR_CHARTS_CACHE_KEY,
            params: ['scope' => self::SCOPE_ADMIN, 'year' => Carbon::now()->year, 'currency' => getWebConfig(name: self::DEFAULT_CURRENCY_SETTING)],
            build: fn (): array => $this->getAdminYearCharts(),
        );
    }

    public function getCachedVendorYearCharts(int $vendorId): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::vendorReports(vendorId: $vendorId),
            key: self::YEAR_CHARTS_CACHE_KEY,
            params: ['scope' => self::SCOPE_VENDOR, 'vendor_id' => $vendorId, 'year' => Carbon::now()->year, 'currency' => getWebConfig(name: self::DEFAULT_CURRENCY_SETTING)],
            build: fn (): array => $this->getVendorYearCharts(vendorId: $vendorId),
        );
    }

    public function getCachedAdminOrderStatistics(?string $dateType): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::REPORTS,
            key: self::ORDER_STATISTICS_CACHE_KEY,
            params: ['scope' => self::SCOPE_ADMIN, 'date_type' => $dateType ?: OrderTransactionService::STATISTICS_YEAR, 'as_of' => Carbon::today()->toDateString(), 'currency' => getWebConfig(name: self::DEFAULT_CURRENCY_SETTING)],
            build: function () use ($dateType): array {
                $period = $this->dashboardService->getDateTypeData(dateType: $dateType);

                return [
                    array_values($this->getOrderStatisticsData(from: $period['from'], until: $period['until'], range: $period['range'], type: $period['type'], sellerIs: OrderService::SELLER_IS_ADMIN)),
                    array_values($this->getOrderStatisticsData(from: $period['from'], until: $period['until'], range: $period['range'], type: $period['type'], sellerIs: OrderService::SELLER_IS_SELLER)),
                ];
            },
        );
    }

    public function getCachedAdminEarningStatistics(?string $dateType): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::REPORTS,
            key: self::EARNING_STATISTICS_CACHE_KEY,
            params: ['scope' => self::SCOPE_ADMIN, 'date_type' => $dateType ?: OrderTransactionService::STATISTICS_YEAR, 'as_of' => Carbon::today()->toDateString(), 'currency' => getWebConfig(name: self::DEFAULT_CURRENCY_SETTING)],
            build: function () use ($dateType): array {
                $period = $this->dashboardService->getDateTypeData(dateType: $dateType);

                return [
                    array_values($this->getEarning(from: $period['from'], until: $period['until'], range: $period['range'], type: $period['type'], sellerIs: OrderService::SELLER_IS_ADMIN)),
                    array_values($this->getEarning(from: $period['from'], until: $period['until'], range: $period['range'], type: $period['type'], sellerIs: OrderService::SELLER_IS_SELLER)),
                    array_values($this->getAdminCommission(from: $period['from'], until: $period['until'], range: $period['range'], type: $period['type'])),
                ];
            },
        );
    }

    public function getCachedVendorEarningStatistics(int $vendorId, ?string $dateType): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::vendorReports(vendorId: $vendorId),
            key: self::EARNING_STATISTICS_CACHE_KEY,
            params: ['scope' => self::SCOPE_VENDOR, 'vendor_id' => $vendorId, 'date_type' => $dateType ?: OrderTransactionService::STATISTICS_YEAR, 'as_of' => Carbon::today()->toDateString(), 'currency' => getWebConfig(name: self::DEFAULT_CURRENCY_SETTING)],
            build: function () use ($vendorId, $dateType): array {
                $period = $this->dashboardService->getDateTypeData(dateType: $dateType);

                return [
                    array_values($this->getEarning(from: $period['from'], until: $period['until'], range: $period['range'], type: $period['type'], sellerIs: OrderService::SELLER_IS_SELLER, sellerId: $vendorId)),
                    array_values($this->getAdminCommission(from: $period['from'], until: $period['until'], range: $period['range'], type: $period['type'], sellerId: $vendorId)),
                ];
            },
        );
    }

    public function getOrderStatisticsData(string|Carbon $from, string|Carbon $until, array $range, string $type, string $sellerIs, ?int $sellerId = null): array
    {
        $filters = ['seller_is' => $sellerIs, 'payment_status' => OrderService::PAYMENT_STATUS_PAID];
        if ($sellerId !== null) {
            $filters['seller_id'] = $sellerId;
        }
        $orderEarnings = $this->orderDailySummaryService->sumOrderAmounts(from: $from, until: $until, bucket: $type, filters: $filters);
        $orderEarningArray = [];
        foreach ($range as $value) {
            $matchingEarnings = $orderEarnings->where($type, $value);
            $orderEarningArray[$value] = $matchingEarnings->count() > 0
                ? usdToDefaultCurrency($matchingEarnings->sum('sums'))
                : 0;
        }

        return $orderEarningArray;
    }

    public function getEarning(string|Carbon $from, string|Carbon $until, array $range, string $type, string $sellerIs, ?int $sellerId = null): array
    {
        $filters = ['seller_is' => $sellerIs, 'status' => OrderTransactionService::STATUS_DISBURSE];
        if ($sellerId !== null) {
            $filters['seller_id'] = $sellerId;
        }
        $earning = $this->sumTransactionsByPeriod(filters: $filters, amountColumn: OrderTransactionService::AMOUNT_COLUMN_SELLER_AMOUNT, from: $from, until: $until, groupBy: $type);

        return $this->dashboardService->getDateWiseAmount(range: $range, type: $type, amountArray: $earning);
    }

    public function getAdminCommission(string|Carbon $from, string|Carbon $until, array $range, string $type, ?int $sellerId = null): array
    {
        $filters = ['seller_is' => OrderTransactionService::SELLER_IS_SELLER, 'status' => OrderTransactionService::STATUS_DISBURSE];
        if ($sellerId !== null) {
            $filters['seller_id'] = $sellerId;
        }
        $commissionGiven = $this->sumTransactionsByPeriod(filters: $filters, amountColumn: OrderTransactionService::AMOUNT_COLUMN_ADMIN_COMMISSION, from: $from, until: $until, groupBy: $type);

        return $this->dashboardService->getDateWiseAmount(range: $range, type: $type, amountArray: $commissionGiven);
    }

    private function sumTransactionsByPeriod(array $filters, string $amountColumn, string|Carbon $from, string|Carbon $until, string $groupBy): Collection
    {
        return $this->orderTransactionDailySummaryService->sumAmounts(amountColumn: $amountColumn, from: $from, until: $until, bucket: $groupBy, filters: $filters);
    }

    public function getAdminYearCharts(): array
    {
        ['from' => $from, 'until' => $until, 'range' => $range] = $this->dashboardService->getDateTypeData(dateType: OrderTransactionService::STATISTICS_YEAR);

        return [
            'inHouseOrderEarningArray' => $this->getOrderStatisticsData(from: $from, until: $until, range: $range, type: OrderDailySummaryService::BUCKET_MONTH, sellerIs: OrderService::SELLER_IS_ADMIN),
            'vendorOrderEarningArray' => $this->getOrderStatisticsData(from: $from, until: $until, range: $range, type: OrderDailySummaryService::BUCKET_MONTH, sellerIs: OrderService::SELLER_IS_SELLER),
            'inHouseEarning' => $this->getEarning(from: $from, until: $until, range: $range, type: OrderDailySummaryService::BUCKET_MONTH, sellerIs: OrderService::SELLER_IS_ADMIN),
            'vendorEarning' => $this->getEarning(from: $from, until: $until, range: $range, type: OrderDailySummaryService::BUCKET_MONTH, sellerIs: OrderService::SELLER_IS_SELLER),
            'commissionEarn' => $this->getAdminCommission(from: $from, until: $until, range: $range, type: OrderDailySummaryService::BUCKET_MONTH),
        ];
    }

    public function getVendorYearCharts(int $vendorId): array
    {
        ['from' => $from, 'until' => $until, 'range' => $range] = $this->dashboardService->getDateTypeData(dateType: OrderTransactionService::STATISTICS_YEAR);

        return [
            'vendorEarning' => $this->getEarning(from: $from, until: $until, range: $range, type: OrderDailySummaryService::BUCKET_MONTH, sellerIs: OrderService::SELLER_IS_SELLER, sellerId: $vendorId),
            'commissionEarn' => $this->getAdminCommission(from: $from, until: $until, range: $range, type: OrderDailySummaryService::BUCKET_MONTH, sellerId: $vendorId),
        ];
    }
}
