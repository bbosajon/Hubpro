<?php

namespace App\Builder;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\ShopService;
use App\Services\New\VendorService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Modules\Builder\app\Contracts\StorefrontScopeResolver as StorefrontScopeResolverContract;
use Modules\Builder\app\ValueObjects\StorefrontScope;

class StorefrontScopeResolver implements StorefrontScopeResolverContract
{
    private const NO_DOMAIN_MATCH = '__builder_scope_no_domain_match__';

    private const HOST_SCOPE_CACHE_KEY = 'storefront-scopes.by-host';

    private const MAX_HOST_LENGTH = 253;

    private const HOST_FORMAT_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    public function __construct(
        private readonly ShopService $shopService,
        private readonly VendorService $vendorService,
    ) {}

    public function resolveFromRequest(Request $request): ?StorefrontScope
    {
        if (getWebConfig(name: 'business_mode') === 'single') {
            return null;
        }

        $host = \strtolower(\trim($request->getHost()));

        if ($host && \strlen($host) <= self::MAX_HOST_LENGTH && \preg_match(self::HOST_FORMAT_PATTERN, $host) === 1) {
            $scope = AppCache::remember(
                group: CacheGroup::SHOPS,
                key: self::HOST_SCOPE_CACHE_KEY,
                params: ['host' => $host],
                build: function () use ($host): StorefrontScope|string|null {
                    $shop = $this->resolveShopByDomain($host);

                    if (! $shop) {
                        return self::NO_DOMAIN_MATCH;
                    }

                    if (! $this->vendorCanServeStorefront($shop->seller_id)) {
                        return null;
                    }

                    return $this->buildScope($shop);
                },
            );

            if ($scope !== self::NO_DOMAIN_MATCH) {
                return $scope;
            }
        }

        $shop = $this->resolveShopByIdentifier($request);

        if (! $shop) {
            return null;
        }

        if (! $this->vendorCanServeStorefront($shop->seller_id)) {
            return null;
        }

        return $this->buildScope($shop);
    }

    private function buildScope(Model $shop): StorefrontScope
    {
        $image = $shop->image_full_url;
        $banner = $shop->banner_full_url;

        return new StorefrontScope(
            tenantId: $shop->seller_id,
            subTenantId: $shop->id,
            logoUrl: is_array($image) ? ($image['path'] ?? null) : $image,
            displayName: $shop->name ?? $shop->slug,
            coverImageUrl: is_array($banner) ? ($banner['path'] ?? null) : $banner,
        );
    }

    private function vendorCanServeStorefront(?int $sellerId): bool
    {
        if (! $sellerId) {
            return true;
        }

        $status = $this->vendorService->find(id: $sellerId)?->status;

        return $status !== null && $status !== VendorService::STATUS_SUSPENDED;
    }

    private function resolveShopByIdentifier(Request $request): ?Model
    {
        $shopIdentifier = $request->query('shop_id', $request->query('shop'));

        if (! $shopIdentifier) {
            return null;
        }

        return $this->shopService->findBy(
            params: is_numeric($shopIdentifier) ? ['id' => (int) $shopIdentifier] : ['slug' => $shopIdentifier],
            relations: [],
        );
    }

    private function resolveShopByDomain(string $host): ?Model
    {
        $websiteConfig = $this->vendorService->findServingWebsiteConfigByHost(host: $host);

        if (! $websiteConfig) {
            return null;
        }

        if (! $websiteConfig->website_visibility) {
            return null;
        }

        return $this->shopService->findBy(
            params: ['id' => $websiteConfig->sub_tenant_id, 'seller_id' => $websiteConfig->tenant_id],
            relations: [],
        );
    }
}
