<?php

namespace App\Console\Commands;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductRetailService;
use Illuminate\Console\Command;

class ReconcileProductAggregates extends Command
{
    protected $signature = 'products:reconcile-aggregates {--chunk=500 : Rows per batch}';

    protected $description = 'Recompute all denormalized product aggregate columns and the discounted unit price from source (drift correction)';

    public function handle(ProductRetailService $productService, StockClearanceProductService $stockClearanceProductService): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $cursor = 0;
        $updated = 0;
        $changedCount = 0;

        while (($ids = $productService->getIdsAfter(afterId: $cursor, limit: $chunk)) !== []) {
            $changedCount += $productService->refreshAggregates(productIds: $ids);
            $changedCount += $productService->refreshWishlistAggregates(productIds: $ids);
            $changedCount += $productService->refreshDiscountedUnitPrices(productIds: $ids, runningClearanceDiscounts: $stockClearanceProductService->getRunningDiscountQuery());
            $cursor = end($ids);
            $updated += count($ids);
        }

        if ($changedCount > 0) {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
        }

        $this->info("Reconciled {$updated} products, {$changedCount} changed.");

        return self::SUCCESS;
    }
}
