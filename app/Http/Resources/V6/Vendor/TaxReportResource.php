<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class TaxReportResource extends AnalyticsReportResource
{
    public function toArray(Request $request): array
    {
        $taxType = $this->resource['taxType'];
        $categoryTax = $this->resource['categoryTax'];
        $returns = $this->resource['returns'];

        return [
            'period' => $this->periodBlock(period: $this->resource['period']),
            'kpis' => array_map(fn (array $card): array => $this->kpi(
                key: $card['key'],
                label: $card['label'],
                value: $card['value'],
                isMoney: $card['is_money'],
                growth: $card['growth'],
                note: $card['note'],
                previous: $card['previous'],
            ), $this->resource['summaryCards']),
            'tax_types' => [
                'total' => $taxType['total'],
                'rows' => array_map(fn (array $row): array => [
                    'key' => $row['key'],
                    'label' => $row['label'],
                    'amount' => $row['amount'],
                    'share' => $row['share'],
                ], $taxType['rows']),
            ],
            'categories' => [
                'total' => $categoryTax['total'],
                'rows' => array_map(fn (array $row, int $index): array => ['rank' => $index + 1, ...Arr::except($row, ['category_id'])], $categoryTax['rows'], array_keys($categoryTax['rows'])),
            ],
            'returns' => [
                'tax_reversed' => $returns['tax'],
                'returned_orders' => $returns['orders'],
                'refunded_products' => $returns['products'],
                'growth' => $returns['growth'],
                'module' => $returns['module'],
            ],
            'recent_orders' => $this->resource['recentOrders'],
        ];
    }
}
