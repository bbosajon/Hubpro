<?php

namespace App\Services\New\Analytics;

use App\Enums\CacheGroup;
use App\Services\New\ReviewService;
use App\Traits\AnalyticsFigureCacheTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class ReviewAnalyticsService extends ReviewService
{
    use AnalyticsFigureCacheTrait;

    public const RATING_VALUES = [5, 4, 3, 2, 1];

    public function getRatingCounts(?array $productIds = null, ?CarbonInterface $from = null, ?CarbonInterface $to = null, ?int $productSellerId = null, ?string $productBusinessModule = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($productIds, $from, $to, $productSellerId, $productBusinessModule): array {
            $counts = array_fill_keys(self::RATING_VALUES, 0);

            if ($productIds === [] || ($productIds === null && $productSellerId === null)) {
                return $counts;
            }

            $rows = $this->model->newQuery()
                ->active()
                ->when($productIds !== null, fn (Builder $query) => $query->whereIn('product_id', $productIds))
                ->tap(fn (Builder $query) => $this->whereProductOwnedBySeller(query: $query, sellerId: $productSellerId, businessModule: $productBusinessModule))
                ->when($from !== null && $to !== null, fn (Builder $query) => $query->whereBetween('created_at', [$from, $to]))
                ->selectRaw('ROUND(rating) AS rating_value, COUNT(*) AS total')
                ->groupBy('rating_value')
                ->toBase()
                ->pluck('total', 'rating_value');

            foreach ($rows as $rating => $total) {
                $rating = (int) $rating;

                if (array_key_exists($rating, $counts)) {
                    $counts[$rating] += (int) $total;
                }
            }

            return $counts;
        }, alsoReading: [CacheGroup::REVIEW_REPORTS], adminGroup: CacheGroup::CATALOG_REPORTS);
    }

    public function getRatingTotals(?array $productIds = null, ?CarbonInterface $from = null, ?CarbonInterface $to = null, ?int $productSellerId = null, ?string $productBusinessModule = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($productIds, $from, $to, $productSellerId, $productBusinessModule): array {
            if ($productIds === [] || ($productIds === null && $productSellerId === null)) {
                return ['reviews' => 0, 'average' => 0.0];
            }

            $row = $this->model->newQuery()
                ->active()
                ->when($productIds !== null, fn (Builder $query) => $query->whereIn('product_id', $productIds))
                ->tap(fn (Builder $query) => $this->whereProductOwnedBySeller(query: $query, sellerId: $productSellerId, businessModule: $productBusinessModule))
                ->when($from !== null && $to !== null, fn (Builder $query) => $query->whereBetween('created_at', [$from, $to]))
                ->selectRaw('COUNT(*) AS reviews, COALESCE(AVG(rating), 0) AS average')
                ->toBase()
                ->first();

            return ['reviews' => (int) $row->reviews, 'average' => round((float) $row->average, 1)];
        }, alsoReading: [CacheGroup::REVIEW_REPORTS], adminGroup: CacheGroup::CATALOG_REPORTS);
    }

    public function getAverageRatingsByProduct(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->active()
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, AVG(rating) AS average')
            ->groupBy('product_id')
            ->toBase()
            ->pluck('average', 'product_id')
            ->map(fn (mixed $average): float => round((float) $average, 1))
            ->all();
    }
}
