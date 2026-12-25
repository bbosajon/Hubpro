<?php

namespace App\Observers;

use App\Events\ProductFacetsChangedEvent;
use App\Models\Product;
use App\Services\New\ProductCategoryFacetCountService;

class ProductFacetCountObserver
{
    public function created(Product $product): void
    {
        event(ProductFacetsChangedEvent::forProductRows(productRows: [$product->getAttributes()]));
    }

    public function updated(Product $product): void
    {
        if ($product->wasChanged(ProductCategoryFacetCountService::SOURCE_COLUMNS)) {
            event(ProductFacetsChangedEvent::forProductRows(productRows: [$product->getRawOriginal(), $product->getAttributes()]));
        }
    }

    public function deleted(Product $product): void
    {
        event(ProductFacetsChangedEvent::forProductRows(productRows: [$product->getAttributes()]));
    }
}
