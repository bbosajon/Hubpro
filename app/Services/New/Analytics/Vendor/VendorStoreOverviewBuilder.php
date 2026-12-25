<?php

namespace App\Services\New\Analytics\Vendor;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\RefundRequestAnalyticsService;
use App\Services\New\ProductService;
use App\Services\New\VendorWalletService;
use App\Traits\AnalyticsPresentationTrait;

class VendorStoreOverviewBuilder
{
    use AnalyticsPresentationTrait;

    public const ATTENTION_PENDING_ORDERS = 'pending_orders';

    public const ATTENTION_PRODUCTS_IN_REVIEW = 'products_in_review';

    public const ATTENTION_REFUND_REQUESTS = 'refund_requests';

    public const ATTENTION_LOW_STOCK = 'low_stock';

    public const ATTENTION_OUT_OF_STOCK = 'out_of_stock';

    public const TREND_SALES = 'sales';

    public const TREND_ORDERS = 'orders';

    public const TREND_EARNINGS = 'earnings';

    private const TREND_TABS = [self::TREND_SALES, self::TREND_ORDERS, self::TREND_EARNINGS];

    private const TOP_PRODUCT_LIMIT = 5;

    public function __construct(
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly VendorReportFigureBuilder $figureBuilder,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
        private readonly RefundRequestAnalyticsService $refundRequestAnalyticsService,
        private readonly VendorWalletService $vendorWalletService,
        private readonly VendorStockHealthBuilder $stockHealthBuilder,
        private readonly VendorSalesReportBuilder $salesReportBuilder,
    ) {}

    public function build(int $sellerId, array $period, ?string $module, string $ranking): array
    {
        $auction = $this->figureBuilder->auctionFigures(event: $this->figureBuilder->moduleFigures(sellerId: $sellerId, period: $period, module: $module));
        $statusCounts = $this->salesReportBuilder->statusCountsWithSoldAuctions(
            statusCounts: $this->orderDailySummaryAnalyticsService->getStatusCountsBetween(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId),
            soldAuctions: $module === null ? (int) ($auction['current']['orders'] ?? 0) : 0,
        );

        return [
            'auctionOrders' => (float) ($auction['current']['orders'] ?? 0),
            'sales' => $this->salesReportBuilder->orderTotalsWithAuction(sellerId: $sellerId, period: $period, module: $module, auction: $auction),
            'earnings' => $this->earnings(sellerId: $sellerId, period: $period, module: $module, auction: $auction),
            'statusCounts' => $statusCounts,
            'orderStatus' => $this->figureBuilder->statusBuckets(statusCounts: $statusCounts),
            'withdrawableBalance' => (float) ($this->vendorWalletService->findBy(params: ['seller_id' => $sellerId])?->total_earning ?? 0),
            'attention' => $this->attentionCounts(sellerId: $sellerId, module: $module, auctionPendingReview: (int) ($auction['pending_review'] ?? 0)),
            'trend' => $this->trend(sellerId: $sellerId, period: $period, module: $module),
            'topProducts' => $this->topProducts(sellerId: $sellerId, period: $period, module: $module, ranking: $ranking),
        ];
    }

    private function earnings(int $sellerId, array $period, ?string $module, ?array $auction): array
    {
        $coversAuction = $auction !== null && $this->figureBuilder->coversAuctionEarnings(module: $module);
        $current = $this->figureBuilder->withAuctionEarnings(
            figures: $this->figureBuilder->earningFigures(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module),
            auction: $coversAuction ? ($auction['current'] ?? []) : null,
        );
        $current['commission_split'] = $this->figureBuilder->commissionSplit(sellerId: $sellerId, figures: $current, from: $period['start'], to: $period['end'], module: $module);

        return [
            'current' => $current,
            'previous' => $this->figureBuilder->withAuctionEarnings(
                figures: $this->figureBuilder->earningFigures(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], module: $module),
                auction: $coversAuction ? ($auction['previous'] ?? []) : null,
            ),
        ];
    }

    private function attentionCounts(int $sellerId, ?string $module, int $auctionPendingReview): array
    {
        if ($module === BusinessModule::AUCTION) {
            return [self::ATTENTION_PRODUCTS_IN_REVIEW => $auctionPendingReview];
        }

        $stock = $this->stockHealthBuilder->stockHealthSummary(sellerId: $sellerId, module: $module);

        return [
            self::ATTENTION_PENDING_ORDERS => $this->orderAnalyticsService->countPendingOrders(businessModule: $module, sellerId: $sellerId),
            self::ATTENTION_PRODUCTS_IN_REVIEW => $this->productAnalyticsService->countAcrossModules(businessModule: $module, filters: ['request_status' => ProductService::REQUEST_STATUS_PENDING], sellerId: $sellerId) + $auctionPendingReview,
            self::ATTENTION_REFUND_REQUESTS => $this->refundRequestAnalyticsService->countPendingAcrossModules(businessModule: $module, sellerId: $sellerId),
            self::ATTENTION_LOW_STOCK => $stock[ProductAnalyticsService::STOCK_BAND_LOW],
            self::ATTENTION_OUT_OF_STOCK => $stock[ProductAnalyticsService::STOCK_BAND_OUT],
        ];
    }

    private function trend(int $sellerId, array $period, ?string $module): array
    {
        $currentBuckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $previousBuckets = array_keys($this->intervalBuckets(start: $period['previous_start'], end: $period['previous_end'], interval: $period['interval']));
        $currentSales = $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], businessModule: $module, sellerId: $sellerId);
        $previousSales = $this->orderDailySummaryAnalyticsService->getSalesTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], businessModule: $module, sellerId: $sellerId);
        if ($this->coversAuctionOrders(module: $module)) {
            $auctionOrders = $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId);
            $currentSales = $this->salesTrendWithSoldAuctions(salesTrend: $currentSales, auctionSales: $auctionOrders->salesTrend['current'], soldAuctions: $auctionOrders->soldTrend['current']);
            $previousSales = $this->salesTrendWithSoldAuctions(salesTrend: $previousSales, auctionSales: $auctionOrders->salesTrend['previous'], soldAuctions: $auctionOrders->soldTrend['previous']);
        }

        $currentOrders = array_map(fn (array $bucket): int => (int) ($bucket['orders'] ?? 0), $currentSales);
        $previousOrders = array_map(fn (array $bucket): int => (int) ($bucket['orders'] ?? 0), $previousSales);
        $currentEarnings = $this->figureBuilder->earningTrend(sellerId: $sellerId, from: $period['start'], to: $period['end'], interval: $period['interval'], module: $module);
        $previousEarnings = $this->figureBuilder->earningTrend(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], module: $module);
        $series = array_fill_keys(self::TREND_TABS, ['current' => [], 'previous' => []]);
        $storedSeries = $series;

        foreach (array_keys($currentBuckets) as $index => $bucket) {
            $previousBucket = $previousBuckets[$index] ?? null;
            $series[self::TREND_SALES]['current'][] = $this->chartMoney(usdAmount: $currentSales[$bucket]['sales'] ?? 0);
            $series[self::TREND_ORDERS]['current'][] = $currentOrders[$bucket] ?? 0;
            $series[self::TREND_EARNINGS]['current'][] = $this->chartMoney(usdAmount: $currentEarnings[$bucket] ?? 0);
            $series[self::TREND_SALES]['previous'][] = $previousBucket ? $this->chartMoney(usdAmount: $previousSales[$previousBucket]['sales'] ?? 0) : null;
            $series[self::TREND_ORDERS]['previous'][] = $previousBucket ? ($previousOrders[$previousBucket] ?? 0) : null;
            $series[self::TREND_EARNINGS]['previous'][] = $previousBucket ? $this->chartMoney(usdAmount: $previousEarnings[$previousBucket] ?? 0) : null;
            $storedSeries[self::TREND_SALES]['current'][] = (float) ($currentSales[$bucket]['sales'] ?? 0);
            $storedSeries[self::TREND_ORDERS]['current'][] = (int) ($currentOrders[$bucket] ?? 0);
            $storedSeries[self::TREND_EARNINGS]['current'][] = (float) ($currentEarnings[$bucket] ?? 0);
            $storedSeries[self::TREND_SALES]['previous'][] = $previousBucket ? (float) ($previousSales[$previousBucket]['sales'] ?? 0) : null;
            $storedSeries[self::TREND_ORDERS]['previous'][] = $previousBucket ? (int) ($previousOrders[$previousBucket] ?? 0) : null;
            $storedSeries[self::TREND_EARNINGS]['previous'][] = $previousBucket ? (float) ($previousEarnings[$previousBucket] ?? 0) : null;
        }

        $headline = [];

        foreach (self::TREND_TABS as $tab) {
            $currentTotal = array_sum($series[$tab]['current']);
            $previousTotal = array_sum(array_filter($series[$tab]['previous'], fn (mixed $value): bool => $value !== null));
            $headline[$tab] = [
                'value' => $tab === self::TREND_ORDERS ? number_format($currentTotal) : $this->compactDisplayMoney(amount: $currentTotal),
                'growth' => $this->growthBadge(current: $currentTotal, previous: $previousTotal),
            ];
        }

        return ['labels' => array_values($currentBuckets), 'series' => $series, 'storedSeries' => $storedSeries, 'headline' => $headline];
    }

    private function salesTrendWithSoldAuctions(array $salesTrend, array $auctionSales, array $soldAuctions): array
    {
        $salesTrend = $this->salesTrendWithAuctions(salesTrend: $salesTrend, auctionTrend: $auctionSales);

        foreach ($soldAuctions as $bucket => $sold) {
            $salesTrend[$bucket]['orders'] = ($salesTrend[$bucket]['orders'] ?? 0) + $sold;
        }

        return $salesTrend;
    }

    private function topProducts(int $sellerId, array $period, ?string $module, string $ranking): array
    {
        $sortKey = $ranking === AnalyticsPeriod::RANK_BY_QUANTITY ? 'quantity' : 'sales';
        $rows = $module === BusinessModule::AUCTION ? [] : $this->topOrderedProducts(sellerId: $sellerId, period: $period, module: $module, sortKey: $sortKey);

        if ($this->coversAuctionOrders(module: $module)) {
            $rows = $this->figureBuilder->topProductsWithSoldAuctions(products: $rows, period: $period, sellerId: $sellerId, sortKey: $sortKey, limit: self::TOP_PRODUCT_LIMIT);
        }

        $categories = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_unique(array_column($rows, 'category_id'))));

        return array_values(array_map(fn (array $row): array => [
            'product_id' => $row['product_id'],
            'name' => $row['name'],
            'category' => $categories[$row['category_id'] ?? 0] ?? '—',
            'business_module' => $row['business_module'],
            'quantity' => $row['quantity'],
            'sales' => $row['sales'],
        ], $rows));
    }

    private function topOrderedProducts(int $sellerId, array $period, ?string $module, string $sortKey): array
    {
        $totals = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);
        uasort($totals, fn (array $first, array $second): int => $second[$sortKey] <=> $first[$sortKey]);
        $top = array_slice($totals, 0, self::TOP_PRODUCT_LIMIT, true);
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: array_keys($top));

        return array_map(fn (array $product): array => [
            'product_id' => $product['product_id'],
            'name' => $this->productDisplayName(catalog: $catalog, productId: $product['product_id'], savedName: $product['name']),
            'category_id' => $catalog[$product['product_id']]['category_id'] ?? null,
            'business_module' => $catalog[$product['product_id']]['business_module'] ?? null,
            'quantity' => $product['quantity'],
            'sales' => $product['sales'],
        ], $top);
    }
}
