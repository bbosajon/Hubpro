<?php

namespace App\Services\New;

use App\Models\ProductView;
use App\Services\BaseService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ProductViewService extends BaseService
{
    public function __construct(ProductView $productView)
    {
        parent::__construct($productView);
    }

    /** @return array<int, int> */
    public function getRecentlyViewedProductIds(int $customerId, ?int $excludeProductId, int $dataLimit): array
    {
        return $this->query()
            ->where('customer_id', $customerId)
            ->where('is_guest', false)
            ->when($excludeProductId, fn (Builder $query) => $query->where('product_id', '!=', $excludeProductId))
            ->orderByDesc('viewed_at')
            ->limit($dataLimit)
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function recordCustomerView(int $customerId, int $productId): Model
    {
        $view = $this->query()->firstOrNew([
            'customer_id' => $customerId,
            'is_guest' => false,
            'product_id' => $productId,
        ]);

        if (! $view->exists) {
            $view->view_count = 1;
        } elseif (! $view->viewed_at || $view->viewed_at->lt(now()->startOfDay())) {
            $view->view_count = (int) $view->view_count + 1;
        }

        $view->viewed_at = now();
        $view->save();

        return $view;
    }

    public function deleteViewedBefore(CarbonInterface $cutoff): int
    {
        return $this->query()->where('viewed_at', '<', $cutoff)->delete();
    }
}
