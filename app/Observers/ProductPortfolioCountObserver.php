<?php

namespace App\Observers;

use App\Models\Product;
use App\Services\New\ProductPortfolioCountService;

class ProductPortfolioCountObserver
{
    public function __construct(private readonly ProductPortfolioCountService $productPortfolioCountService) {}

    public function created(Product $product): void
    {
        $this->productPortfolioCountService->applyProductChange(before: null, after: $product->getAttributes());
    }

    public function updated(Product $product): void
    {
        if ($product->wasChanged(ProductPortfolioCountService::SOURCE_COLUMNS)) {
            $this->productPortfolioCountService->applyProductChange(before: $product->getRawOriginal(), after: $product->getAttributes());
        }
    }

    public function deleted(Product $product): void
    {
        $this->productPortfolioCountService->applyProductChange(before: $product->getRawOriginal(), after: null);
    }
}
