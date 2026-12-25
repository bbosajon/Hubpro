<?php

namespace App\Http\Resources\V6\Vendor;

use App\Enums\BusinessModule;
use Illuminate\Http\Request;

class SalesOrdersReportResource extends AnalyticsReportResource
{
    public function toArray(Request $request): array
    {
        $sales = $this->resource['sales'];
        $orderStatus = $this->resource['orderStatus']['current'];

        return [
            'period' => $this->periodBlock(period: $this->resource['period']),
            'kpis' => $this->kpis(sales: $sales, orderTotal: (int) $orderStatus['total'], previousOrderTotal: (int) $this->resource['orderStatus']['previous']['total'], module: $this->resource['module']),
            'trend' => $this->trend(series: $this->resource['trend'], sales: $sales, period: $this->resource['period']),
            'order_status' => [
                'total' => $orderStatus['total'],
                'total_label' => (isSingularCount($this->compactNumber(value: $orderStatus['total'])) ? translate(':count order', ['count' => $this->compactNumber(value: $orderStatus['total'])]) : translate(':count orders', ['count' => $this->compactNumber(value: $orderStatus['total'])])),
                'buckets' => array_values(array_map(fn (array $bucket): array => [
                    'key' => $bucket['key'],
                    'label' => $bucket['label'],
                    'count' => $bucket['count'],
                    'share' => $bucket['share'],
                ], $orderStatus['buckets'])),
            ],
            'rates' => $this->rates(rates: $this->resource['rates'], previousRates: $this->resource['previousRates'], module: $this->resource['module']),
        ];
    }

    private function kpis(array $sales, int $orderTotal, int $previousOrderTotal, ?string $module): array
    {
        ['current' => $current, 'previous' => $previous, 'average' => $average, 'quantity' => $quantity, 'refunds' => $refunds] = $sales;
        $orderDifference = $orderTotal - $previousOrderTotal;

        return [
            $this->kpi(
                key: 'total_sales',
                label: translate('Total sales'),
                value: $current['total_sales'],
                isMoney: true,
                growth: $this->growthBadge(current: $current['total_sales'], previous: $previous['total_sales']),
                note: translate('Prev. period'),
                previous: $previous['total_sales'],
            ),
            $this->kpi(
                key: 'total_orders',
                label: translate('Total orders'),
                value: $orderTotal,
                isMoney: false,
                growth: $this->growthBadge(current: $orderTotal, previous: $previousOrderTotal),
                note: (isSingularCount(($orderDifference >= 0 ? '+' : '').number_format($orderDifference)) ? translate(':count order against the previous period', ['count' => ($orderDifference >= 0 ? '+' : '').number_format($orderDifference)]) : translate(':count orders against the previous period', ['count' => ($orderDifference >= 0 ? '+' : '').number_format($orderDifference)])),
                previous: $previousOrderTotal,
            ),
            $this->kpi(
                key: 'average_order_value',
                label: translate('Avg. order value'),
                value: $average['current'],
                isMoney: true,
                growth: $this->growthBadge(current: $average['current'], previous: $average['previous']),
                note: (isSingularCount(number_format($current['paid_orders'])) ? translate('Across :count paid order', ['count' => number_format($current['paid_orders'])]) : translate('Across :count paid orders', ['count' => number_format($current['paid_orders'])])),
                previous: $average['previous'],
            ),
            $this->kpi(
                key: 'refunded_amount',
                label: translate('Refunded amount'),
                value: $refunds['amount'],
                isMoney: true,
                note: translate(':percent% of sales before refunds', ['percent' => $this->sharePercent(part: $refunds['amount'], total: $current['total_sales'] + $refunds['amount'])]),
            ),
            $this->kpi(
                key: 'units_sold',
                label: translate('Units sold'),
                value: $quantity['current'],
                isMoney: false,
                growth: $this->growthBadge(current: $quantity['current'], previous: $quantity['previous']),
                note: $module === null ? translate('Across all modules') : ($this->moduleLabels()[$module] ?? ''),
                previous: $quantity['previous'],
            ),
        ];
    }

    private function trend(array $series, array $sales, array $period): array
    {
        $comparison = $this->comparisonLabels(period: $period);

        return [
            'is_money' => true,
            'labels' => $series['labels'],
            'previous_labels' => $series['previous_labels'],
            'current_label' => $comparison['current'],
            'previous_label' => $comparison['previous'],
            'current' => $series['current'],
            'previous' => $series['previous'],
            'total' => $sales['current']['total_sales'],
            'growth' => $this->growthBadge(current: $sales['current']['total_sales'], previous: $sales['previous']['total_sales']),
            'peak' => $this->peak(labels: $series['labels'], values: $series['current']),
        ];
    }

    private function rates(array $rates, array $previousRates, ?string $module): array
    {
        $row = fn (string $key, string $label): array => [
            'key' => $key,
            'label' => $label,
            'rate' => $rates[$key]['rate'],
            'orders' => $rates[$key]['orders'],
            'note' => (isSingularCount(number_format($rates['all_orders'])) ? translate(':count of :total order', ['count' => number_format($rates[$key]['orders']), 'total' => number_format($rates['all_orders'])]) : translate(':count of :total orders', ['count' => number_format($rates[$key]['orders']), 'total' => number_format($rates['all_orders'])])),
            'growth' => $this->growthBadge(current: $rates[$key]['rate'], previous: $previousRates[$key]['rate'], higherIsBetter: false),
        ];

        if ($module === BusinessModule::AUCTION) {
            return [$row('unsold', translate('Auction unsold rate'))];
        }

        return [
            $row('refund', translate('Order refund rate (refunded orders ÷ orders)')),
            $row('cancellation', translate('Order cancellation rate')),
        ];
    }
}
