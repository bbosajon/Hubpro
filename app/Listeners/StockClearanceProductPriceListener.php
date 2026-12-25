<?php

namespace App\Listeners;

use App\Events\StockClearanceOfferChangedEvent;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductRetailService;

class StockClearanceProductPriceListener
{
    public function __construct(
        private readonly ProductRetailService $productRetailService,
        private readonly StockClearanceProductService $stockClearanceProductService,
    ) {}

    public function handle(StockClearanceOfferChangedEvent $event): void
    {
        $this->productRetailService->syncDiscountedUnitPrices(
            productIds: $event->productIds ?? $this->stockClearanceProductService->getProductIds(),
            runningClearanceDiscounts: $this->stockClearanceProductService->getRunningDiscountQuery(),
        );
    }
}
