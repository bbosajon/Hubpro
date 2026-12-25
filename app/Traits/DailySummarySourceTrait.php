<?php

namespace App\Traits;

use App\Events\OrderFiguresChangedEvent;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\New\OrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

trait DailySummarySourceTrait
{
    abstract protected function getSummarisedColumns(): array;

    abstract protected function makeFiguresChangedEvent(array $days, array $vendorIds): OrderFiguresChangedEvent;

    protected function updateWhereRefreshingSummaries(array $params, array $data): int
    {
        $changedDays = $this->getPastDaysChangedBy(query: $this->query()->where($params), params: $params, data: $data);
        $vendorIds = $this->getVendorIdsWrittenBy(query: $this->query()->where($params), data: $data);
        $updatedCount = $this->query()->where($params)->update($data);

        if ($updatedCount > 0) {
            $this->dispatchFiguresChanged(days: $changedDays, vendorIds: $vendorIds);
            CacheGroupObserver::forgetGroupsOfVendors(model: $this->model::class, vendorIds: $vendorIds);
        }

        return $updatedCount;
    }

    protected function updateOrInsertRefreshingSummaries(array $params, array $data): bool
    {
        $changedDays = $this->getPastDaysChangedBy(query: $this->query()->where($params), params: $params, data: $data);
        $vendorIds = $this->getVendorIdsWrittenBy(query: $this->query()->where($params), data: [...$params, ...$data]);
        $isWritten = (bool) $this->query()->updateOrInsert($params, $data);

        if ($isWritten) {
            $this->dispatchFiguresChanged(days: $changedDays, vendorIds: $vendorIds);
            CacheGroupObserver::forgetGroupsOfVendors(model: $this->model::class, vendorIds: $vendorIds);
        }

        return $isWritten;
    }

    private function getPastDaysChangedBy(Builder $query, array $params, array $data): array
    {
        if (array_intersect(array_keys($data), $this->getSummarisedColumns()) === []) {
            return [];
        }

        $writtenCreatedAt = $data['created_at'] ?? $params['created_at'] ?? null;
        $matchedDays = $query->toBase()
            ->where('created_at', '<', Carbon::today())
            ->distinct()
            ->selectRaw('DATE(created_at) AS created_day')
            ->pluck('created_day')
            ->all();

        return $writtenCreatedAt === null ? $matchedDays : [...$matchedDays, $writtenCreatedAt];
    }

    private function getVendorIdsWrittenBy(Builder $query, array $data): array
    {
        $vendorIds = $query->toBase()
            ->where('seller_is', OrderService::SELLER_IS_SELLER)
            ->distinct()
            ->pluck('seller_id')
            ->all();

        if (($data['seller_is'] ?? null) === OrderService::SELLER_IS_SELLER && isset($data['seller_id'])) {
            $vendorIds[] = $data['seller_id'];
        }

        return $vendorIds;
    }

    private function dispatchFiguresChanged(array $days, array $vendorIds): void
    {
        if ($days !== []) {
            event($this->makeFiguresChangedEvent(days: $days, vendorIds: $vendorIds));
        }
    }
}
