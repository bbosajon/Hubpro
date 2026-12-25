<?php

namespace App\Services\New\Analytics;

use App\Services\New\DeliveryManService;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class DeliveryManAnalyticsService extends DeliveryManService
{
    use ComparablePeriodTrait;

    public function getSignupTrend(CarbonInterface $from, CarbonInterface $to, string $interval): array
    {
        return $this->countByInterval(query: $this->query()->whereBetween('created_at', [$from, $to]), column: 'created_at', interval: $interval);
    }

    public function countJoinedBetween(?CarbonInterface $from, CarbonInterface $to, ?string $ownerIs = null): int
    {
        return $this->query()
            ->ownedBy($ownerIs)
            ->when(
                $from !== null,
                fn (Builder $query) => $query->whereBetween('created_at', [$from, $to]),
                fn (Builder $query) => $query->where(fn (Builder $joined) => $joined->where('created_at', '<=', $to)->orWhereNull('created_at')),
            )
            ->count();
    }

    public function getOwnerSellerIdsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->query()
            ->whereIn('id', $ids)
            ->pluck('seller_id', 'id')
            ->map(fn (mixed $sellerId): int => (int) $sellerId)
            ->all();
    }
}
