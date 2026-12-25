<?php

namespace Tests\Feature\Vendor\ShopRanking;

use App\Http\Controllers\Web\v6\HomeController;
use App\Models\Product;
use App\Services\New\ShopService;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionMethod;

class TopVendorsRankingTest extends ShopRankingTestCase
{
    private const SAMPLE_SIZE = 3;

    private const AGGREGATES = [
        'A' => ['products_count' => 5, 'review_count' => 3, 'average_rating' => 4.3333, 'positive_review' => 100.0, 'total_rating' => 13],
        'B' => ['products_count' => 1, 'review_count' => 4, 'average_rating' => 4.25, 'positive_review' => 75.0, 'total_rating' => 17],
        'C' => ['products_count' => 2, 'review_count' => 2, 'average_rating' => 2.5, 'positive_review' => 0.0, 'total_rating' => 5],
        'D' => ['products_count' => 4, 'review_count' => 1, 'average_rating' => 1.0, 'positive_review' => 0.0, 'total_rating' => 1],
        'E' => ['products_count' => 3, 'review_count' => 6, 'average_rating' => 4.1667, 'positive_review' => 100.0, 'total_rating' => 25],
    ];

    public static function priorityRules(): array
    {
        return [
            'custom sorting off' => [['custom_sorting_status' => 0, 'sort_by' => 'rating'], ['A', 'B', 'C', 'D', 'E']],
            'no sort key' => [['custom_sorting_status' => 1], ['A', 'B', 'C', 'D', 'E']],
            'most orders' => [['custom_sorting_status' => 1, 'sort_by' => 'order'], ['B', 'E', 'A', 'C', 'D']],
            'most reviews' => [['custom_sorting_status' => 1, 'sort_by' => 'reviews_count'], ['E', 'B', 'A', 'C', 'D']],
            'highest rating' => [['custom_sorting_status' => 1, 'sort_by' => 'rating'], ['A', 'B', 'E', 'C', 'D']],
            'rating and review' => [['custom_sorting_status' => 1, 'sort_by' => 'rating_and_review'], ['A', 'B', 'E', 'C', 'D']],
            'minimum rating 4' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '4'], ['A', 'B', 'E']],
            'minimum rating 3.5' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '3.5'], ['A', 'B', 'E']],
            'minimum rating 3' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '3'], ['A', 'B', 'E']],
            'minimum rating 2' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '2'], ['A', 'B', 'E', 'C']],
            'hide vacation' => [['custom_sorting_status' => 1, 'vacation_mode_sorting' => 'hide'], ['A', 'B', 'C', 'E']],
            'vacation last' => [['custom_sorting_status' => 1, 'vacation_mode_sorting' => 'desc'], ['A', 'B', 'C', 'E', 'D']],
            'hide temporary close' => [['custom_sorting_status' => 1, 'temporary_close_sorting' => 'hide'], ['A', 'B', 'D', 'E']],
            'temporary close last' => [['custom_sorting_status' => 1, 'temporary_close_sorting' => 'desc'], ['A', 'B', 'D', 'E', 'C']],
            'most orders with both last' => [['custom_sorting_status' => 1, 'sort_by' => 'order', 'vacation_mode_sorting' => 'desc', 'temporary_close_sorting' => 'desc'], ['B', 'E', 'A', 'D', 'C']],
        ];
    }

    protected function bootPriority(): ?array
    {
        $rule = $this->providedData()[0] ?? null;

        return is_array($rule) ? $rule : null;
    }

    #[DataProvider('priorityRules')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_top_vendors_follow_the_top_vendor_priority_setup(array $priority, array $expected): void
    {
        $cast = $this->seedCast();

        $this->assertSame($expected, $this->ownOrder($this->topVendors(), $cast));
    }

    public function test_top_vendors_are_the_approved_shops_with_active_retail_products(): void
    {
        $cast = $this->seedCast();

        $vendors = $this->topVendors();

        $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'D', 'E'], $this->ownOrder($vendors, $cast));
        $this->assertSame(ShopService::AUTHOR_TYPE_ADMIN, $vendors->first()->author_type);
    }

    public function test_top_vendors_carry_the_rating_review_and_positive_figures_of_their_retail_products(): void
    {
        $cast = $this->seedCast();

        $vendors = $this->topVendors();

        $aggregates = [];
        foreach ($cast as $label => $shop) {
            $vendor = $vendors->firstWhere('id', $shop->id);

            if ($vendor !== null) {
                $aggregates[$label] = [
                    'products_count' => (int) $vendor->products_count,
                    'review_count' => $vendor->review_count,
                    'average_rating' => round((float) $vendor->average_rating, 4),
                    'positive_review' => (float) $vendor->positive_review,
                    'total_rating' => (int) $vendor->total_rating,
                ];
            }
        }

        $this->assertSame(self::AGGREGATES, $aggregates);
    }

    public function test_top_vendors_sample_at_most_three_of_their_own_retail_products(): void
    {
        $cast = $this->seedCast();

        $vendors = $this->topVendors();

        foreach (['A', 'B', 'C', 'D', 'E'] as $label) {
            $vendor = $vendors->firstWhere('id', $cast[$label]->id);
            $ownProductIds = Product::query()
                ->where('user_id', $cast[$label]->seller_id)
                ->where('business_module', 'retail')
                ->pluck('id')
                ->all();

            $this->assertCount(min(self::AGGREGATES[$label]['products_count'], self::SAMPLE_SIZE), $vendor->products);
            $this->assertEmpty(array_diff($vendor->products->pluck('id')->all(), $ownProductIds));
        }
    }

    public function test_top_vendors_flag_the_shops_on_vacation_and_count_retail_orders(): void
    {
        $cast = $this->seedCast();

        $vendors = $this->topVendors();

        $this->assertTrue((bool) $vendors->firstWhere('id', $cast['D']->id)->is_vacation_mode_now);
        $this->assertFalse((bool) $vendors->firstWhere('id', $cast['A']->id)->is_vacation_mode_now);
        $this->assertSame(
            ['A' => 2, 'B' => 5, 'C' => 1, 'D' => 0, 'E' => 3],
            collect(['A', 'B', 'C', 'D', 'E'])->mapWithKeys(fn (string $label): array => [$label => (int) $vendors->firstWhere('id', $cast[$label]->id)->orders_count])->all(),
        );
    }

    private function topVendors(): Collection
    {
        $method = new ReflectionMethod(HomeController::class, 'getTopVendors');

        return $method->invoke($this->app->make(HomeController::class));
    }
}
