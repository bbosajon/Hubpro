<?php

namespace App\Services\New\Analytics;

use App\Models\ProductStock;
use App\Services\BaseService;

class ProductStockAnalyticsService extends BaseService
{
    private const VARIANT_COUNT_CHUNK_SIZE = 1000;

    public function __construct(ProductStock $productStock)
    {
        parent::__construct($productStock);
    }

    public function getVariantStockCounts(array $productIds): array
    {
        $counts = [];

        foreach (array_chunk(array_map('intval', $productIds), self::VARIANT_COUNT_CHUNK_SIZE) as $chunk) {
            $rows = $this->model->newQuery()
                ->whereIntegerInRaw('product_id', $chunk)
                ->selectRaw('product_id, COUNT(*) AS variants, SUM(qty <= 0) AS out_of_stock')
                ->groupBy('product_id')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $counts[(int) $row->product_id] = ['variants' => (int) $row->variants, 'out_of_stock' => (int) $row->out_of_stock];
            }
        }

        return $counts;
    }
}
