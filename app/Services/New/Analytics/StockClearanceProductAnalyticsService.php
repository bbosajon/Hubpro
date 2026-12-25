<?php

namespace App\Services\New\Analytics;

use App\Services\New\Clearance\StockClearanceProductService;

class StockClearanceProductAnalyticsService extends StockClearanceProductService
{
    public function getProductIdsBySetup(array $setupIds): array
    {
        if ($setupIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('setup_id', $setupIds)
            ->where('is_active', 1)
            ->get(['setup_id', 'product_id'])
            ->groupBy('setup_id')
            ->map(fn ($products): array => $products->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all())
            ->all();
    }
}
