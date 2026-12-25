<?php

namespace App\Listeners;

use App\Events\VendorOrderPlacedEvent;
use App\Services\New\ShopService;

class VendorOrderShopOrderCountListener
{
    public function __construct(private readonly ShopService $shopService) {}

    public function handle(VendorOrderPlacedEvent $event): void
    {
        $this->shopService->forgetCachedOrderCount(
            sellerIs: $event->vendorCart['seller_is'] ?? null,
            sellerId: isset($event->vendorCart['seller_id']) ? (int) $event->vendorCart['seller_id'] : null,
        );
    }
}
