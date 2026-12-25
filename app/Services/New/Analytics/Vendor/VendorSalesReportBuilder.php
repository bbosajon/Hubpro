<?php

namespace App\Services\New\Analytics\Vendor;

use App\Enums\BusinessModule;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;

class VendorSalesReportBuilder
{
    use AnalyticsPresentationTrait;

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly VendorReportFigureBuilder $figureBuilder,
    ) {}

    public function orderTotals(int $sellerId, array $period, ?string $module): array
    {
        $auction = $this->figureBuilder->auctionFigures(event: $this->figureBuilder->moduleFigures(sellerId: $sellerId, period: $period, module: $module));

        return ['auction' => $auction] + $this->orderTotalsWithAuction(sellerId: $sellerId, period: $period, module: $module, auction: $auction);
    }

    public function orderTotalsWithAuction(int $sellerId, array $period, ?string $module, ?array $auction): array
    {
        return [
            'current' => $this->periodOrderTotals(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module, auction: $auction['current'] ?? null),
            'previous' => $this->periodOrderTotals(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], module: $module, auction: $auction['previous'] ?? null),
        ];
    }

    public function salesFigures(int $sellerId, array $period, ?string $module): array
    {
        ['auction' => $auction, 'current' => $current, 'previous' => $previous] = $this->orderTotals(sellerId: $sellerId, period: $period, module: $module);

        return [
            'auction' => $auction,
            'current' => $current,
            'previous' => $previous,
            'average' => [
                'current' => $current['paid_orders'] > 0 ? $current['total_sales'] / $current['paid_orders'] : 0,
                'previous' => $previous['paid_orders'] > 0 ? $previous['total_sales'] / $previous['paid_orders'] : 0,
            ],
            'quantity' => [
                'current' => $this->orderDailySummaryAnalyticsService->getQuantitySold(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId) + (int) ($auction['current']['orders'] ?? 0),
                'previous' => $this->orderDailySummaryAnalyticsService->getQuantitySold(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerId: $sellerId) + (int) ($auction['previous']['orders'] ?? 0),
            ],
            'refunds' => $this->refunds(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module),
        ];
    }

    public function salesTrend(int $sellerId, array $period, ?string $module): array
    {
        if ($module === BusinessModule::AUCTION) {
            return $this->auctionSalesTrend(period: $period, salesTrend: $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId)->salesTrend);
        }

        $auctionTrend = $module === null ? $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId)->salesTrend : ['current' => [], 'previous' => []];

        return $this->compareSeries(
            period: $period,
            current: $this->salesTrendWithAuctions(salesTrend: $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerId: $sellerId), auctionTrend: $auctionTrend['current']),
            previous: $this->salesTrendWithAuctions(salesTrend: $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module, sellerId: $sellerId), auctionTrend: $auctionTrend['previous']),
            value: fn (?array $bucket): float => (float) ($bucket['sales'] ?? 0),
        );
    }

    public function orderStatusFigures(int $sellerId, array $period, ?string $module): array
    {
        $auction = $module === null ? $this->figureBuilder->auctionFigures(event: $this->figureBuilder->moduleFigures(sellerId: $sellerId, period: $period, module: $module)) : null;
        $current = $this->statusCountsWithSoldAuctions(statusCounts: $this->statusCounts(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module), soldAuctions: (int) ($auction['current']['orders'] ?? 0));
        $previous = $this->statusCountsWithSoldAuctions(statusCounts: $this->statusCounts(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], module: $module), soldAuctions: (int) ($auction['previous']['orders'] ?? 0));

        return [
            'currentCounts' => $current,
            'previousCounts' => $previous,
            'bucketCounts' => $current,
            'current' => $this->figureBuilder->statusBuckets(statusCounts: $current),
            'previous' => $this->figureBuilder->statusBuckets(statusCounts: $previous),
        ];
    }

    public function statusCounts(int $sellerId, CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        return $this->orderDailySummaryAnalyticsService->getStatusCountsBetween(from: $from, to: $to, businessModule: $module, sellerId: $sellerId);
    }

    public function statusCountsWithSoldAuctions(array $statusCounts, int $soldAuctions): array
    {
        if ($soldAuctions > 0) {
            $statusCounts[OrderAnalyticsService::STATUS_DELIVERED] = ($statusCounts[OrderAnalyticsService::STATUS_DELIVERED] ?? 0) + $soldAuctions;
        }

        return $statusCounts;
    }

    public function orderRates(array $statusCounts, array $refunds): array
    {
        $allOrders = array_sum($statusCounts);
        $canceled = $statusCounts[OrderAnalyticsService::STATUS_CANCELED] ?? 0;

        return [
            'all_orders' => $allOrders,
            'refund' => ['rate' => $this->sharePercent(part: $refunds['orders'], total: $allOrders), 'orders' => $refunds['orders']],
            'cancellation' => ['rate' => $this->sharePercent(part: $canceled, total: $allOrders), 'orders' => $canceled],
        ];
    }

    public function auctionOrderFigures(int $sellerId, array $period): array
    {
        $figures = $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId);

        return [
            'trend' => $this->auctionSalesTrend(period: $period, salesTrend: $figures->salesTrend),
            'orderStatus' => [
                'current' => $this->auctionStatusWithoutCanceled(statusCounts: $figures->statusCounts['current']),
                'previous' => $this->auctionStatusWithoutCanceled(statusCounts: $figures->statusCounts['previous']),
            ],
            'rates' => $this->auctionOrderRates(statusCounts: $this->auctionCountsWithoutCanceled(statusCounts: $figures->statusCounts['current'])),
            'previousRates' => $this->auctionOrderRates(statusCounts: $this->auctionCountsWithoutCanceled(statusCounts: $figures->statusCounts['previous'])),
        ];
    }

    public function previousRefunds(int $sellerId, array $period, ?string $module): array
    {
        return $this->refunds(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], module: $module);
    }

    private function auctionSalesTrend(array $period, array $salesTrend): array
    {
        return $this->compareSeries(
            period: $period,
            current: $salesTrend['current'],
            previous: $salesTrend['previous'],
            value: fn (?float $sales): float => (float) $sales,
        );
    }

    private function periodOrderTotals(int $sellerId, CarbonInterface $from, CarbonInterface $to, ?string $module, ?array $auction): array
    {
        $summary = $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $from, to: $to, businessModule: $module, sellerId: $sellerId);
        $paidOrders = (int) $summary['total_orders'] + (int) ($auction['orders'] ?? 0);

        return [
            'total_sales' => (float) $summary['total_sales'] + (float) ($auction['sales'] ?? 0),
            'total_orders' => $paidOrders,
            'paid_orders' => $paidOrders,
        ];
    }

    private function refunds(int $sellerId, CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        return $this->orderDailySummaryAnalyticsService->getAcceptedRefundSummary(from: $from, to: $to, businessModule: $module, sellerId: $sellerId);
    }
}
