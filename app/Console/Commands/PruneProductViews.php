<?php

namespace App\Console\Commands;

use App\Services\New\CustomerSearchService;
use App\Services\New\ProductViewService;
use Illuminate\Console\Command;

class PruneProductViews extends Command
{
    protected $signature = 'product-views:prune {--days=90 : Delete view/search rows older than this many days}';

    protected $description = 'Remove stale personalization signal rows (product_views, customer_searches)';

    public function handle(ProductViewService $productViewService, CustomerSearchService $customerSearchService): int
    {
        $days = (int) $this->option('days');
        $cutoff = now()->subDays($days);

        $views = $productViewService->deleteViewedBefore(cutoff: $cutoff);
        $searches = $customerSearchService->deleteSearchedBefore(cutoff: $cutoff);

        $this->info("Pruned {$views} product view rows and {$searches} search rows older than {$days} days.");

        return self::SUCCESS;
    }
}
