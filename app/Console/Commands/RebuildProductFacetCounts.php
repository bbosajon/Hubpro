<?php

namespace App\Console\Commands;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\ProductCategoryFacetCountService;
use Illuminate\Console\Command;

class RebuildProductFacetCounts extends Command
{
    protected $signature = 'products:rebuild-facet-counts';

    protected $description = 'Rebuild the storefront category and brand product counts from the products table and report the groups that had drifted';

    public function handle(ProductCategoryFacetCountService $productCategoryFacetCountService): int
    {
        $changedGroups = $productCategoryFacetCountService->rebuild();

        if ($changedGroups > 0) {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
        }

        $this->info("Product facet counts rebuilt, {$changedGroups} groups changed.");

        return self::SUCCESS;
    }
}
