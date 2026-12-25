<?php

namespace Modules\TaxModule\app\Services\New;

use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService as CoreOrderTransactionService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class OrderTransactionService extends CoreOrderTransactionService
{
    public function getShopTaxReportList(?int $shopId, ?string $searchValue, Carbon $from, Carbon $to, array $relations = [], array $columns = ['*']): Collection
    {
        return $this->shopTaxReportQuery(shopId: $shopId, searchValue: $searchValue, from: $from, to: $to)
            ->with($relations)
            ->get($columns);
    }

    public function getShopTaxReportPage(?int $shopId, ?string $searchValue, Carbon $from, Carbon $to, int|string $page, int|string $dataLimit, array $relations = []): Collection
    {
        $query = $this->shopTaxReportQuery(shopId: $shopId, searchValue: $searchValue, from: $from, to: $to)->with($relations);

        return (int) $dataLimit > 0
            ? $query->forPage($page, $dataLimit)->get()
            : $query->get()->forPage($page, $dataLimit);
    }

    private function shopTaxReportQuery(?int $shopId, ?string $searchValue, Carbon $from, Carbon $to): Builder
    {
        return $this->query()
            ->where(['status' => self::STATUS_DISBURSE])
            ->whereHas('order', fn (Builder $query) => $query->where(['order_status' => OrderService::STATUS_DELIVERED, 'order_type' => OrderService::ORDER_TYPE_DEFAULT]))
            ->when($shopId !== null, fn (Builder $query) => $query->where('shop_id', $shopId))
            ->when(! empty($searchValue), fn (Builder $query) => $query->whereHas('shop', fn (Builder $shopQuery) => $shopQuery->where('name', 'like', "%{$searchValue}%")))
            ->whereBetween('updated_at', [$from, $to])
            ->orderBy('created_at', 'desc');
    }
}
