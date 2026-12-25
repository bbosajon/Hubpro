<?php

namespace App\Services\New\Analytics;

use App\Services\New\RestockProductService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RestockProductAnalyticsService extends RestockProductService
{
    public function getRequestCountsByProduct(?array $productIds = null, ?int $productSellerId = null, ?string $productBusinessModule = null): array
    {
        if ($productIds === [] || ($productIds === null && $productSellerId === null)) {
            return [];
        }

        return $this->model->newQuery()
            ->when($productIds !== null, fn (Builder $query) => $query->whereIn('product_id', $productIds))
            ->tap(fn (Builder $query) => $this->whereProductOwnedBySeller(query: $query, sellerId: $productSellerId, businessModule: $productBusinessModule))
            ->withCount('restockProductCustomers')
            ->get(['id', 'product_id'])
            ->groupBy('product_id')
            ->map(fn ($restocks): int => (int) $restocks->sum(fn (Model $restock): int => (int) $restock->restock_product_customers_count))
            ->all();
    }
}
