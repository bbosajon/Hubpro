<?php

namespace App\Builder;

use App\Services\New\ShopService;
use Illuminate\Support\Facades\Auth;
use Modules\Builder\app\Contracts\BuilderScopeResolver as BuilderScopeResolverContract;
use Modules\Builder\app\ValueObjects\StorefrontScope;

class BuilderScopeResolver implements BuilderScopeResolverContract
{
    public function __construct(private readonly ShopService $shopService) {}

    public function resolveFromAuth(): ?StorefrontScope
    {
        if (! Auth::guard('seller')->check()) {
            return null;
        }

        $sellerId = Auth::guard('seller')->id();
        $shop = $this->shopService->findBy(params: ['seller_id' => $sellerId], relations: []);

        return new StorefrontScope(
            tenantId: $sellerId,
            subTenantId: $shop?->id,
            logoUrl: $this->storageUrlPath(fileUrl: $shop?->image_full_url),
            displayName: $shop?->name ?? $shop?->slug,
            coverImageUrl: $this->storageUrlPath(fileUrl: $shop?->banner_full_url),
        );
    }

    private function storageUrlPath(array|string|null $fileUrl): ?string
    {
        return is_array($fileUrl) ? ($fileUrl['path'] ?? null) : $fileUrl;
    }
}
