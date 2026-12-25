<?php

namespace App\Services\New\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\CacheGroup;
use App\Services\New\WishlistService;
use App\Traits\AnalyticsFigureCacheTrait;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class WishlistAnalyticsService extends WishlistService
{
    use AnalyticsFigureCacheTrait;
    use ComparablePeriodTrait;

    public function getCountTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?array $productIds = null, ?string $productAddedBy = null, ?int $productSellerId = null, ?string $productBusinessModule = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), alsoReading: [CacheGroup::WISHLIST_REPORTS], build: function () use ($from, $to, $interval, $productIds, $productAddedBy, $productSellerId, $productBusinessModule): array {
            $trend = [];

            foreach ($this->bucketRanges(from: $from, to: $to, interval: $interval) as $bucket => [$rangeStart, $rangeEnd]) {
                $total = $this->model->newQuery()
                    ->where('created_at', '>=', $rangeStart)
                    ->where('created_at', '<=', $rangeEnd)
                    ->when($productIds !== null, fn (Builder $query) => $query->whereIn('product_id', $productIds))
                    ->tap(fn (Builder $query) => $this->whereProductOwnedBySeller(query: $query, sellerId: $productSellerId, businessModule: $productBusinessModule))
                    ->when($productAddedBy !== null, fn (Builder $query) => $query->whereHas('product', fn (Builder $product) => $product->where('added_by', $productAddedBy)))
                    ->count();

                if ($total > 0) {
                    $trend[$bucket] = $total;
                }
            }

            return $trend;
        });
    }

    private function bucketRanges(CarbonInterface $from, CarbonInterface $to, string $interval): array
    {
        $ranges = [];
        $cursor = match ($interval) {
            AnalyticsPeriod::INTERVAL_YEARLY => Carbon::parse($from)->startOfYear(),
            AnalyticsPeriod::INTERVAL_HOURLY => Carbon::parse($from)->startOfHour(),
            AnalyticsPeriod::INTERVAL_MONTHLY => Carbon::parse($from)->startOfMonth(),
            AnalyticsPeriod::INTERVAL_WEEKLY => Carbon::parse($from)->startOfWeek(weekStartsAt: Carbon::MONDAY),
            default => Carbon::parse($from)->startOfDay(),
        };

        while ($cursor->lte($to)) {
            $next = match ($interval) {
                AnalyticsPeriod::INTERVAL_YEARLY => $cursor->copy()->addYear(),
                AnalyticsPeriod::INTERVAL_HOURLY => $cursor->copy()->addHour(),
                AnalyticsPeriod::INTERVAL_MONTHLY => $cursor->copy()->addMonth(),
                AnalyticsPeriod::INTERVAL_WEEKLY => $cursor->copy()->addWeek(),
                default => $cursor->copy()->addDay(),
            };
            $ranges[$this->intervalKey(date: $cursor, interval: $interval)] = [max($cursor, Carbon::parse($from)), min($next->copy()->subSecond(), Carbon::parse($to))];
            $cursor = $next;
        }

        return $ranges;
    }

    public function countBetween(CarbonInterface $from, CarbonInterface $to, ?array $productIds = null, ?string $productAddedBy = null, ?int $productSellerId = null, ?string $productBusinessModule = null): int
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), alsoReading: [CacheGroup::WISHLIST_REPORTS], build: function () use ($from, $to, $productIds, $productAddedBy, $productSellerId, $productBusinessModule): int {
            return $this->model->newQuery()
                ->whereBetween('created_at', [$from, $to])
                ->when($productIds !== null, fn (Builder $query) => $query->whereIn('product_id', $productIds))
                ->tap(fn (Builder $query) => $this->whereProductOwnedBySeller(query: $query, sellerId: $productSellerId, businessModule: $productBusinessModule))
                ->when($productAddedBy !== null, fn (Builder $query) => $query->whereHas('product', fn (Builder $product) => $product->where('added_by', $productAddedBy)))
                ->count();
        });
    }

    public function getMostWishlistedProducts(int $limit, ?array $productIds = null, ?int $productSellerId = null, ?string $productBusinessModule = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), alsoReading: [CacheGroup::WISHLIST_REPORTS], build: function () use ($limit, $productIds, $productSellerId, $productBusinessModule): array {
            return $this->model->newQuery()
                ->when($productIds !== null, fn (Builder $query) => $query->whereIn('product_id', $productIds))
                ->tap(fn (Builder $query) => $this->whereProductOwnedBySeller(query: $query, sellerId: $productSellerId, businessModule: $productBusinessModule))
                ->selectRaw('product_id, COUNT(*) AS total')
                ->groupBy('product_id')
                ->orderByDesc('total')
                ->limit($limit)
                ->toBase()
                ->pluck('total', 'product_id')
                ->map(fn (mixed $total): int => (int) $total)
                ->all();
        });
    }

    public function getCountsByProduct(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, COUNT(*) AS total')
            ->groupBy('product_id')
            ->toBase()
            ->pluck('total', 'product_id')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }
}
