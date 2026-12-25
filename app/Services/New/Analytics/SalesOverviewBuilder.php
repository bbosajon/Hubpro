<?php

namespace App\Services\New\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Carbon\CarbonInterface;

class SalesOverviewBuilder
{
    public const GROUP_CATEGORY = 'category_id';

    public const GROUP_BRAND = 'brand_id';

    public const NO_GROUP = 0;

    private const PRODUCT_FIGURES_CACHE_KEY = 'analytics.sales-overview-product-figures';

    private const CACHE_DATE_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
    ) {}

    public function getProductFigures(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $sellerIs, string $ranking, int $topLimit, int $groupLimit, bool $needsGroups): array
    {
        $from = $from->copy();
        $to = $to->copy();

        return AppCache::rememberLatest(
            group: CacheGroup::REPORTS,
            key: self::PRODUCT_FIGURES_CACHE_KEY,
            params: [
                'from' => $from->format(self::CACHE_DATE_FORMAT),
                'to' => $to->format(self::CACHE_DATE_FORMAT),
                'business_module' => $businessModule,
                'seller_is' => $sellerIs,
                'ranking' => $ranking,
                'top_limit' => $topLimit,
                'group_limit' => $groupLimit,
                'needs_groups' => $needsGroups,
            ],
            build: fn (): array => $this->buildProductFigures(from: $from, to: $to, businessModule: $businessModule, sellerIs: $sellerIs, ranking: $ranking, topLimit: $topLimit, groupLimit: $groupLimit, needsGroups: $needsGroups),
        );
    }

    private function buildProductFigures(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $sellerIs, string $ranking, int $topLimit, int $groupLimit, bool $needsGroups): array
    {
        $productTotals = $this->orderProductDailySummaryAnalyticsService->getProductSalesTotals(from: $from, to: $to, businessModule: $businessModule, sellerIs: $sellerIs);
        $catalog = $this->productAnalyticsService->getCatalogGroupIds(productIds: array_keys($productTotals));
        $productOrderIds = $needsGroups ? $this->orderDetailAnalyticsService->getProductOrderIds(from: $from, to: $to, businessModule: $businessModule, sellerIs: $sellerIs) : [];

        return [
            'product_sales' => array_sum(array_column($productTotals, 'sales')),
            'top' => $this->topProducts(productTotals: $productTotals, ranking: $ranking, limit: $topLimit),
            self::GROUP_CATEGORY => $this->groupBreakdown(productTotals: $productTotals, productOrderIds: $productOrderIds, catalog: $catalog, attribute: self::GROUP_CATEGORY, limit: $groupLimit),
            self::GROUP_BRAND => $this->groupBreakdown(productTotals: $productTotals, productOrderIds: $productOrderIds, catalog: $catalog, attribute: self::GROUP_BRAND, limit: $groupLimit),
        ];
    }

    private function topProducts(array $productTotals, string $ranking, int $limit): array
    {
        $sortKey = $ranking === AnalyticsPeriod::RANK_BY_QUANTITY ? 'quantity' : 'sales';
        uasort($productTotals, fn (array $first, array $second): int => $second[$sortKey] <=> $first[$sortKey]);

        return array_slice($productTotals, 0, $limit, true);
    }

    private function groupBreakdown(array $productTotals, array $productOrderIds, array $catalog, string $attribute, int $limit): array
    {
        $groups = [];
        $groupOrderIds = [];

        foreach ($productTotals as $productId => $product) {
            $groupId = (int) ($catalog[$productId][$attribute] ?? self::NO_GROUP);
            $groups[$groupId]['sales'] = ($groups[$groupId]['sales'] ?? 0) + $product['sales'];
            $groupOrderIds[$groupId] ??= [];

            foreach ($productOrderIds[$productId] ?? [] as $orderId) {
                $groupOrderIds[$groupId][$orderId] = true;
            }
        }

        foreach ($groups as $groupId => $group) {
            $groups[$groupId]['orders'] = count($groupOrderIds[$groupId]);
        }

        uasort($groups, fn (array $first, array $second): int => $second['sales'] <=> $first['sales']);
        $groupsWithSales = array_filter($groups, fn (array $group): bool => round($group['sales'], 2) > 0);

        return ['total' => array_sum(array_column($groups, 'sales')), 'top' => array_slice($groupsWithSales, 0, $limit, true)];
    }
}
