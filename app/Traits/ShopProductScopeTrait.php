<?php

namespace App\Traits;

use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait ShopProductScopeTrait
{
    abstract protected function shopService(): ShopService;

    abstract protected function productRetailService(): ProductRetailService;

    /**
     * @return array{found: bool, product_ids: Builder|null}
     */
    protected function resolveShopProductIds(?string $shopSlug): array
    {
        if ($shopSlug === null) {
            return ['found' => true, 'product_ids' => null];
        }

        $shop = $this->shopService()->findBy(params: ['slug' => $shopSlug]);

        if ($shop === null) {
            return ['found' => false, 'product_ids' => null];
        }

        return ['found' => true, 'product_ids' => $this->productRetailService()->getActiveIdQuery(filters: $this->getShopOwnershipFilters($shop))];
    }

    private function getShopOwnershipFilters(Model $shop): array
    {
        if ($shop->author_type === ShopService::AUTHOR_TYPE_ADMIN) {
            return [ProductRetailService::FILTER_ADDED_BY => ProductRetailService::ADDED_BY_IN_HOUSE];
        }

        return [
            ProductRetailService::FILTER_ADDED_BY => ProductRetailService::ADDED_BY_SELLER,
            ProductRetailService::FILTER_SELLER_ID => (int) $shop->seller_id,
        ];
    }
}
