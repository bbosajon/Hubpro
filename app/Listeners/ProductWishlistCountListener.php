<?php

namespace App\Listeners;

use App\Events\WishlistChangedEvent;
use App\Services\New\ProductRetailService;

class ProductWishlistCountListener
{
    public function __construct(private readonly ProductRetailService $productService) {}

    public function handle(WishlistChangedEvent $event): void
    {
        $this->productService->refreshWishlistAggregates(productIds: $event->productIds);
    }
}
