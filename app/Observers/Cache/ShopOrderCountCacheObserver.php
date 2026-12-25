<?php

namespace App\Observers\Cache;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\New\ShopService;

class ShopOrderCountCacheObserver
{
    private const OWNERSHIP_COLUMNS = ['seller_is', 'seller_id', 'business_module'];

    public function __construct(
        private readonly ShopService $shopService,
    ) {}

    public function created(Order $order): void
    {
        $this->forgetRetailOwnerCount(businessModule: $order->business_module, sellerIs: $order->seller_is, sellerId: $order->seller_id);
    }

    public function updated(Order $order): void
    {
        if (! $order->wasChanged(self::OWNERSHIP_COLUMNS)) {
            return;
        }

        $this->forgetRetailOwnerCount(
            businessModule: $order->getOriginal('business_module'),
            sellerIs: $order->getOriginal('seller_is'),
            sellerId: $order->getOriginal('seller_id'),
        );
        $this->forgetRetailOwnerCount(businessModule: $order->business_module, sellerIs: $order->seller_is, sellerId: $order->seller_id);
    }

    public function deleted(Order $order): void
    {
        $this->forgetRetailOwnerCount(businessModule: $order->business_module, sellerIs: $order->seller_is, sellerId: $order->seller_id);
    }

    private function forgetRetailOwnerCount(?string $businessModule, ?string $sellerIs, mixed $sellerId): void
    {
        if (($businessModule ?? BusinessModule::RETAIL) !== BusinessModule::RETAIL) {
            return;
        }

        $this->shopService->forgetCachedOrderCount(sellerIs: $sellerIs, sellerId: $sellerId === null ? null : (int) $sellerId);
    }
}
