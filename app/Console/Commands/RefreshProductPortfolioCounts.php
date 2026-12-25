<?php

namespace App\Console\Commands;

use App\Services\New\ProductPortfolioCountService;
use Illuminate\Console\Command;

class RefreshProductPortfolioCounts extends Command
{
    protected $signature = 'products:refresh-portfolio-counts {--force : Rebuild even when the counts are fresh}';

    protected $description = 'Rebuild the product portfolio counts the analytics pages read when a product changed or they are over five minutes old (--force always rebuilds)';

    public function handle(ProductPortfolioCountService $productPortfolioCountService): int
    {
        if ($this->option('force')) {
            $this->info('Product portfolio counts rebuilt: '.$productPortfolioCountService->rebuild().' groups.');

            return self::SUCCESS;
        }

        $this->info($productPortfolioCountService->refreshIfDue() ? 'Product portfolio counts rebuilt.' : 'Product portfolio counts are fresh.');

        return self::SUCCESS;
    }
}
