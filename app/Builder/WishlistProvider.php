<?php

namespace App\Builder;

use App\Enums\BusinessModule;
use App\Services\New\ProductRetailService;
use App\Services\New\WishlistService;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Contracts\WishlistProvider as WishlistProviderContract;
use Modules\Builder\app\Services\StorefrontContext;

class WishlistProvider implements WishlistProviderContract
{
    public function __construct(
        private StorefrontContext $context,
        private ItemProvider $itemProvider,
        private WishlistService $wishlistService,
        private ProductRetailService $productService,
    ) {}

    public function toggle(int $itemId): array
    {
        $customerId = $this->requireCustomerId();

        $existing = $this->wishlistService->findBy(params: $this->retailWishlistFilters(customerId: $customerId, itemId: $itemId));

        if ($existing) {
            $this->wishlistService->delete(id: $existing->id);
            $inWishlist = false;
        } else {
            if ($this->productService->count(filters: ['id' => $itemId]) === 0) {
                throw ValidationException::withMessages([
                    'item_id' => translate('Product not found'),
                ]);
            }

            $this->wishlistService->create(data: [
                'customer_id' => $customerId,
                'product_id' => $itemId,
            ]);
            $inWishlist = true;
        }

        return [
            'inWishlist' => $inWishlist,
            'count' => $this->countFor($customerId),
        ];
    }

    public function count(): int
    {
        $customerId = $this->context->getUserId();

        return $customerId ? $this->countFor($customerId) : 0;
    }

    public function has(int $itemId): bool
    {
        $customerId = $this->context->getUserId();
        if (! $customerId) {
            return false;
        }

        return $this->wishlistService->exists(params: $this->retailWishlistFilters(customerId: $customerId, itemId: $itemId));
    }

    private function retailWishlistFilters(int $customerId, int $itemId): array
    {
        return [
            'customer_id' => $customerId,
            'product_id' => $itemId,
            WishlistService::FILTER_BUSINESS_MODULE => BusinessModule::RETAIL,
        ];
    }

    private function countFor(int $customerId): int
    {
        return $this->itemProvider->wishlistCount(scope: $this->context->getScope(), customerId: $customerId);
    }

    private function requireCustomerId(): int
    {
        $customerId = $this->context->getUserId();
        if (! $customerId) {
            throw ValidationException::withMessages([
                '_form' => translate('Sign in required') ?: 'Sign in required',
            ]);
        }

        return $customerId;
    }
}
