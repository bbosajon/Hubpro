<?php

namespace App\Observers;

use App\Models\Review;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;

class ReviewAggregateObserver
{
    public function __construct(private readonly ProductRetailService $productService) {}

    public function created(Review $review): void
    {
        $this->productService->refreshRatingAggregates(productIds: [$review->product_id]);
        $this->productService->refreshReviewFacetCounts(productIds: [$review->product_id]);
    }

    public function updated(Review $review): void
    {
        $productIds = [$review->product_id, $review->getOriginal('product_id')];

        $this->productService->refreshRatingAggregates(productIds: $productIds);

        if ($review->wasChanged(ProductCategoryFacetCountService::REVIEW_SOURCE_COLUMNS)) {
            $this->productService->refreshReviewFacetCounts(productIds: $productIds);
        }
    }

    public function deleted(Review $review): void
    {
        $this->productService->refreshRatingAggregates(productIds: [$review->product_id]);
        $this->productService->refreshReviewFacetCounts(productIds: [$review->product_id]);
    }
}
