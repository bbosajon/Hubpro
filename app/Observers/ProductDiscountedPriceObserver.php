<?php

namespace App\Observers;

use App\Models\Product;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductRetailService;

class ProductDiscountedPriceObserver
{
    private const PRICE_COLUMNS = ['unit_price', 'discount', 'discount_type'];

    public function __construct(
        private readonly ProductRetailService $productRetailService,
        private readonly StockClearanceProductService $stockClearanceProductService,
    ) {}

    public function saved(Product $product): void
    {
        if (! $product->wasRecentlyCreated && ! $product->wasChanged(self::PRICE_COLUMNS)) {
            return;
        }

        $this->productRetailService->refreshDiscountedUnitPrices(
            productIds: [$product->id],
            runningClearanceDiscounts: $this->stockClearanceProductService->getRunningDiscountQuery(),
        );
    }
}
