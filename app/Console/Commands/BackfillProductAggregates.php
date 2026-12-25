<?php

namespace App\Console\Commands;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class BackfillProductAggregates extends Command
{
    protected $signature = 'products:backfill-aggregates {--fresh : Ignore the saved cursor and restart} {--chunk=500 : Rows per batch}';

    protected $description = 'Backfill denormalized product aggregate columns (rating_avg, rating_count, order_count, wishlist_count, discounted_unit_price, the lowest retail variation stock) and the storefront facet counts from source, resumably';

    private const CURSOR_KEY = 'products:backfill-aggregates:cursor';

    private const VERIFY_SAMPLE_SIZE = 25;

    public function handle(ProductRetailService $productService, StockClearanceProductService $stockClearanceProductService, ProductCategoryFacetCountService $productCategoryFacetCountService): int
    {
        $chunk = max(1, (int) $this->option('chunk'));

        if ($this->option('fresh')) {
            Cache::forget(self::CURSOR_KEY);
            $this->info('Cursor reset — starting from the beginning.');
        }

        $cursor = (int) Cache::get(self::CURSOR_KEY, 0);
        $total = $productService->countIdsAfter(afterId: $cursor);

        if ($total === 0) {
            $this->info('Nothing to backfill (cursor at '.$cursor.').');

            return $this->verify($productService, $stockClearanceProductService);
        }

        $this->info("Backfilling {$total} products from id > {$cursor} in chunks of {$chunk}…");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $processed = 0;
        $changedCount = 0;

        while (($ids = $productService->getIdsAfter(afterId: $cursor, limit: $chunk)) !== []) {
            $changedCount += $productService->refreshAggregates(productIds: $ids);
            $changedCount += $productService->refreshWishlistAggregates(productIds: $ids);
            $changedCount += $productService->refreshLowestVariationStocks(productIds: $ids);
            $changedCount += $productService->refreshDiscountedUnitPrices(productIds: $ids, runningClearanceDiscounts: $stockClearanceProductService->getRunningDiscountQuery());

            $cursor = end($ids);
            Cache::forever(self::CURSOR_KEY, $cursor);
            $processed += count($ids);
            $bar->advance(count($ids));
        }

        $changedCount += $productCategoryFacetCountService->rebuild();

        if ($changedCount > 0) {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
        }

        $bar->finish();
        $this->newLine(2);
        $this->info("Backfilled {$processed} products. Cursor at {$cursor}.");

        return $this->verify($productService, $stockClearanceProductService);
    }

    private function verify(ProductRetailService $productService, StockClearanceProductService $stockClearanceProductService): int
    {
        $sample = $productService->getRandomIds(limit: self::VERIFY_SAMPLE_SIZE);
        $mismatch = count(array_unique([
            ...$productService->getAggregateDriftIds(productIds: $sample),
            ...$productService->getDiscountedUnitPriceDriftIds(productIds: $sample, runningClearanceDiscounts: $stockClearanceProductService->getRunningDiscountQuery()),
        ]));

        if ($mismatch === 0) {
            $this->info('Verification passed on '.count($sample).' sampled products.');
            $this->line('Safe to use PRODUCT_SORT_SOURCE=denormalized');

            return self::SUCCESS;
        }

        $this->error("Verification found {$mismatch}/".count($sample).' mismatches — do NOT switch yet; investigate / re-run --fresh.');

        return self::FAILURE;
    }
}
