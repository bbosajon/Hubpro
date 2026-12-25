<?php

namespace App\Console\Commands;

use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductRetailService;
use Illuminate\Console\Command;

class RefreshClearanceProductPrices extends Command
{
    protected $signature = 'products:refresh-clearance-prices';

    protected $description = 'Recompute the stored discounted unit price of every product in a clearance sale, so a sale window opening or closing moves it in price sorts';

    public function handle(ProductRetailService $productService, StockClearanceProductService $stockClearanceProductService): int
    {
        $changedCount = $productService->syncDiscountedUnitPrices(
            productIds: $stockClearanceProductService->getProductIds(),
            runningClearanceDiscounts: $stockClearanceProductService->getRunningDiscountQuery(),
        );

        $this->info("Refreshed clearance prices, {$changedCount} changed.");

        return self::SUCCESS;
    }
}
