<?php

namespace App\Http\Resources\V6\Vendor;

use App\Enums\BusinessModule;
use App\Services\New\Analytics\Vendor\VendorStoreOverviewBuilder;
use Illuminate\Http\Request;

class StoreOverviewReportResource extends AnalyticsReportResource
{
    public function toArray(Request $request): array
    {
        $figures = $this->resource['figures'];

        return [
            'period' => $this->periodBlock(period: $this->resource['period']),
            'kpis' => $this->kpis(figures: $figures),
            'attention' => $this->attention(counts: $figures['attention']),
            'trend' => $this->trend(trend: $figures['trend']),
            'top_products' => $this->topProducts(products: $figures['topProducts'], thumbnails: $this->resource['thumbnails']),
        ];
    }

    private function kpis(array $figures): array
    {
        ['sales' => $sales, 'earnings' => $earnings] = $figures;
        $split = $earnings['current']['commission_split'];
        $previousCommission = $earnings['previous']['components']['commission'] + ($earnings['previous']['components']['auction_commission'] ?? 0.0);

        return [
            $this->kpi(
                key: 'sales',
                label: translate('Total sales'),
                value: $sales['current']['total_sales'],
                isMoney: true,
                growth: $this->growthBadge(current: $sales['current']['total_sales'], previous: $sales['previous']['total_sales']),
            ),
            $this->kpi(
                key: 'orders',
                label: translate('Total orders'),
                value: $sales['current']['total_orders'],
                isMoney: false,
                growth: $this->growthBadge(current: $sales['current']['total_orders'], previous: $sales['previous']['total_orders']),
            ),
            $this->kpi(
                key: 'earnings',
                label: translate('My earnings'),
                value: $earnings['current']['earnings'],
                isMoney: true,
                growth: $this->growthBadge(current: $earnings['current']['earnings'], previous: $earnings['previous']['earnings']),
                note: translate('Counted when orders are delivered'),
            ),
            [
                ...$this->kpi(
                    key: 'commission',
                    label: translate('Admin commission'),
                    value: $split['total'],
                    isMoney: true,
                    growth: $this->growthBadge(current: $split['total'], previous: $previousCommission, higherIsBetter: false),
                ),
                'split' => ['paid' => $split['paid'], 'owed' => $split['owed']],
            ],
            $this->kpi(
                key: 'withdrawable_balance',
                label: translate('Withdrawable balance'),
                value: $figures['withdrawableBalance'],
                isMoney: true,
            ),
        ];
    }

    private function attention(array $counts): array
    {
        $items = [
            VendorStoreOverviewBuilder::ATTENTION_PENDING_ORDERS => [translate('Pending orders'), true],
            VendorStoreOverviewBuilder::ATTENTION_PRODUCTS_IN_REVIEW => [translate('Products in review'), false],
            VendorStoreOverviewBuilder::ATTENTION_REFUND_REQUESTS => [translate('Refund requests'), false],
            VendorStoreOverviewBuilder::ATTENTION_LOW_STOCK => [translate('Low stock'), false],
            VendorStoreOverviewBuilder::ATTENTION_OUT_OF_STOCK => [translate('Out of stock'), true],
        ];

        return array_values(array_map(fn (string $key): array => ['key' => $key, 'label' => $items[$key][0], 'count' => $counts[$key], 'is_urgent' => $items[$key][1]], array_keys(array_intersect_key($counts, $items))));
    }

    private function trend(array $trend): array
    {
        ['labels' => $labels, 'storedSeries' => $series, 'headline' => $headline] = $trend;
        $tab = fn (string $key, bool $isMoney): array => [
            'is_money' => $isMoney,
            'current' => $series[$key]['current'],
            'previous' => $series[$key]['previous'],
            'total' => array_sum($series[$key]['current']),
            'growth' => $headline[$key]['growth'],
            'peak' => $this->peak(labels: $labels, values: $series[$key]['current']),
        ];

        return [
            'labels' => $labels,
            VendorStoreOverviewBuilder::TREND_SALES => $tab(VendorStoreOverviewBuilder::TREND_SALES, true),
            VendorStoreOverviewBuilder::TREND_ORDERS => $tab(VendorStoreOverviewBuilder::TREND_ORDERS, false),
            VendorStoreOverviewBuilder::TREND_EARNINGS => $tab(VendorStoreOverviewBuilder::TREND_EARNINGS, true),
        ];
    }

    private function topProducts(array $products, array $thumbnails): array
    {
        return array_map(fn (array $product, int $index): array => [
            'rank' => $index + 1,
            'id' => $product['product_id'],
            'name' => $product['name'],
            'category' => $product['category'],
            'business_module' => $product['business_module'],
            'module_label' => $this->moduleLabels()[$product['business_module']] ?? null,
            'thumbnail_url' => $product['business_module'] === BusinessModule::AUCTION ? null : ($thumbnails[$product['product_id']] ?? null),
            'quantity' => $product['quantity'],
            'sales' => $product['sales'],
        ], $products, array_keys($products));
    }
}
