<?php

namespace App\Listeners;

use App\Events\ProductPortfolioChangedEvent;
use App\Services\New\ProductPortfolioCountService;
use App\Services\New\ProductRetailService;

class ProductPortfolioCountListener
{
    public function __construct(
        private readonly ProductRetailService $productService,
        private readonly ProductPortfolioCountService $productPortfolioCountService,
    ) {}

    public function handle(ProductPortfolioChangedEvent $event): void
    {
        $after = $this->productService->getPortfolioSourceRow(id: $event->productId, columns: ProductPortfolioCountService::SOURCE_COLUMNS);

        if ($after === null) {
            return;
        }

        $before = $event->previousValues === null ? null : [...$after, ...$event->previousValues];

        if ($before !== null && $event->stockChange !== 0) {
            $before['current_stock'] = (float) $after['current_stock'] - $event->stockChange;
        }

        $this->productPortfolioCountService->applyProductChange(before: $before, after: $after);
    }
}
