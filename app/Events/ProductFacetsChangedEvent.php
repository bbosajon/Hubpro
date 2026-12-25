<?php

namespace App\Events;

use App\Services\New\ProductCategoryFacetCountService;
use Illuminate\Foundation\Events\Dispatchable;

class ProductFacetsChangedEvent
{
    use Dispatchable;

    public function __construct(public readonly array $categoryIdsByColumn) {}

    public static function forProductRows(iterable $productRows): self
    {
        $categoryIdsByColumn = array_fill_keys(array_keys(ProductCategoryFacetCountService::CATEGORY_COLUMN_INDEXES), []);

        foreach ($productRows as $productRow) {
            foreach (array_keys($categoryIdsByColumn) as $categoryColumn) {
                $categoryIdsByColumn[$categoryColumn][] = data_get($productRow, $categoryColumn);
            }
        }

        return new self(categoryIdsByColumn: $categoryIdsByColumn);
    }
}
