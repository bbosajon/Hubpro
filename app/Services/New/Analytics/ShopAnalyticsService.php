<?php

namespace App\Services\New\Analytics;

use App\Services\New\ShopService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ShopAnalyticsService extends ShopService
{
    public function getShopNamesByOwner(?array $sellerIds = null): array
    {
        return $this->query()
            ->when($sellerIds !== null, fn (Builder $query) => $query->where(fn (Builder $owner) => $owner->where('author_type', self::AUTHOR_TYPE_ADMIN)->orWhereIn('seller_id', $sellerIds)))
            ->get(['seller_id', 'author_type', 'name'])
            ->mapWithKeys(fn (Model $shop): array => [$shop->author_type === self::AUTHOR_TYPE_ADMIN ? self::AUTHOR_TYPE_ADMIN : (string) $shop->seller_id => $shop->name])
            ->all();
    }

    public function getNamesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->model->newQuery()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }
}
