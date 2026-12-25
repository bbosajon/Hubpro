<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;

class ExpenseReportResource extends AnalyticsReportResource
{
    public function toArray(Request $request): array
    {
        ['current' => $current, 'previous' => $previous, 'sales' => $sales] = $this->resource['totals'];

        return [
            'period' => $this->periodBlock(period: $this->resource['period']),
            'total' => [
                'label' => translate('Discount you funded'),
                'value' => $current['total'],
                'growth' => $this->growthBadge(current: $current['total'], previous: $previous['total'], higherIsBetter: false),
                'note' => translate('Including free delivery you covered'),
                'free_delivery' => $current['free_delivery'],
                'share_of_sales' => $this->sharePercent(part: $current['total'], total: $sales),
            ],
            'categories' => $this->resource['categories'],
            'top_coupons' => $this->resource['topCoupons'],
            'recent' => $this->resource['recent'],
        ];
    }
}
