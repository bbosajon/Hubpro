<?php

namespace App\Listeners;

use App\Enums\CacheGroup;
use App\Events\ProductFacetsChangedEvent;
use App\Services\Cache\AppCache;
use App\Services\New\ProductCategoryFacetCountService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProductFacetCountRefreshListener implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly ProductCategoryFacetCountService $productCategoryFacetCountService) {}

    public function handle(ProductFacetsChangedEvent $event): void
    {
        try {
            $changedGroups = $this->productCategoryFacetCountService->refreshCategories(categoryIdsByColumn: $event->categoryIdsByColumn);
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                throw $exception;
            }

            report($exception);

            return;
        }

        if ($changedGroups > 0) {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
        }
    }
}
