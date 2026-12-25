<?php

namespace Tests\Feature\Review;

use App\Enums\BusinessModule;
use App\Services\New\ProductService;
use App\Services\New\ReviewService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReviewAggregateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $sellerId;

    private int $deliveryManId;

    private int $productId;

    private int $otherProductId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->sellerId = random_int(900000, 999999);
        $this->deliveryManId = random_int(900000, 999999);
        $this->productId = $this->insertProduct(sellerId: $this->sellerId);
        $this->otherProductId = $this->insertProduct(sellerId: $this->sellerId + 1);

        $this->insertReview(productId: $this->productId, rating: 5, comment: 'great');
        $this->insertReview(productId: $this->productId, rating: 4, comment: '');
        $this->insertReview(productId: $this->productId, rating: 2, comment: null);
        $this->insertReview(productId: $this->productId, rating: 1, comment: 'inactive', status: 0);
        $this->insertReview(productId: $this->otherProductId, rating: 3, comment: 'other');
        $this->insertReview(productId: null, rating: 5, comment: 'delivery', deliveryManId: $this->deliveryManId);
        $this->insertReview(productId: null, rating: 3, comment: null, deliveryManId: $this->deliveryManId);
    }

    public function test_rating_summary_filtered_by_seller_matches_a_full_load(): void
    {
        $service = app(ReviewService::class);

        $reviews = $service->getList(
            dataLimit: 'all',
            relations: [],
            filters: [ReviewService::FILTER_PRODUCT_SELLER_ID => $this->sellerId],
        );

        $summary = $service->getRatingSummary(filters: [ReviewService::FILTER_PRODUCT_SELLER_ID => $this->sellerId]);

        $this->assertSame($reviews->count(), $summary['total_review']);
        $this->assertSame(3, $summary['total_review']);
        $this->assertSame(round($reviews->avg('rating'), 2), $summary['avg_rating']);
        $this->assertSame($reviews->filter(fn ($review) => $review->comment !== null && $review->comment !== '')->count(), $summary['total_comment']);
    }

    public function test_rating_summary_filtered_by_delivery_man_matches_a_full_load(): void
    {
        $service = app(ReviewService::class);

        $reviews = $service->getList(dataLimit: 'all', filters: ['delivery_man_id' => $this->deliveryManId]);
        $summary = $service->getRatingSummary(filters: ['delivery_man_id' => $this->deliveryManId]);

        $this->assertSame(2, $summary['total_review']);
        $this->assertSame($reviews->count(), $summary['total_review']);
        $this->assertSame(round($reviews->avg('rating'), 2), $summary['avg_rating']);
        $this->assertSame(1, $summary['total_comment']);
    }

    public function test_rating_distribution_matches_a_full_load_for_seller_and_delivery_man(): void
    {
        $service = app(ReviewService::class);

        foreach ([[ReviewService::FILTER_PRODUCT_SELLER_ID => $this->sellerId], ['delivery_man_id' => $this->deliveryManId]] as $filters) {
            $reviews = $service->getList(dataLimit: 'all', filters: $filters);

            $expected = $reviews->groupBy('rating')->map->count()->sortKeys()->all();
            $actual = $service->getRatingDistribution(filters: $filters)->pluck('total', 'rating')->map(fn ($total) => (int) $total)->sortKeys()->all();

            $this->assertSame($expected, $actual);
        }
    }

    public function test_count_matches_a_full_load(): void
    {
        $service = app(ReviewService::class);
        $filters = [ReviewService::FILTER_PRODUCT_SELLER_ID => $this->sellerId];

        $this->assertSame($service->getList(dataLimit: 'all', filters: $filters)->count(), $service->count(filters: $filters));
        $this->assertSame(0, $service->count(filters: [ReviewService::FILTER_PRODUCT_SELLER_ID => $this->sellerId + 12345]));
    }

    private function insertProduct(int $sellerId): int
    {
        return DB::table('products')->insertGetId([
            'added_by' => ProductService::ADDED_BY_SELLER,
            'user_id' => $sellerId,
            'business_module' => BusinessModule::RETAIL,
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
        ]);
    }

    private function insertReview(?int $productId, int $rating, ?string $comment, int $status = 1, ?int $deliveryManId = null): void
    {
        DB::table('reviews')->insert([
            'product_id' => $productId,
            'customer_id' => 1,
            'delivery_man_id' => $deliveryManId,
            'comment' => $comment,
            'rating' => $rating,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
