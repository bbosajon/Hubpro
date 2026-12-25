<?php

namespace Tests\Feature\Wholesale\ShopRanking;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Wholesale\app\Services\ShopService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Vendor\ShopRanking\ShopRankingTestCase;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;

class WholesaleRankerTest extends ShopRankingTestCase
{
    use RequiresWholesaleAddon;

    private const FIGURES = [
        'A' => ['products_count' => 2, 'review_count' => 1, 'average_rating' => 2.0, 'positive_review' => 0.0, 'total_rating' => 2],
        'B' => ['products_count' => 3, 'review_count' => 5, 'average_rating' => 4.2, 'positive_review' => 80.0, 'total_rating' => 21],
        'C' => ['products_count' => 1, 'review_count' => 3, 'average_rating' => 4.0, 'positive_review' => 100.0, 'total_rating' => 12],
        'E' => ['products_count' => 4, 'review_count' => 2, 'average_rating' => 5.0, 'positive_review' => 100.0, 'total_rating' => 10],
    ];

    public static function topWholesalerPriorityRules(): array
    {
        return [
            'custom sorting off' => [['custom_sorting_status' => 0, 'sort_by' => 'order'], ['E', 'B', 'C', 'A']],
            'no sort key' => [['custom_sorting_status' => 1], ['E', 'B', 'C', 'A']],
            'most orders' => [['custom_sorting_status' => 1, 'sort_by' => 'order'], ['A', 'E', 'C', 'B']],
            'most reviews' => [['custom_sorting_status' => 1, 'sort_by' => 'reviews_count'], ['B', 'C', 'E', 'A']],
            'highest rating' => [['custom_sorting_status' => 1, 'sort_by' => 'rating'], ['E', 'B', 'C', 'A']],
            'rating and review' => [['custom_sorting_status' => 1, 'sort_by' => 'rating_and_review'], ['E', 'B', 'C', 'A']],
            'minimum rating 4' => [['custom_sorting_status' => 1, 'minimum_rating_point' => '4'], ['E', 'B', 'C']],
            'minimum rating 3.5' => [['custom_sorting_status' => 1, 'minimum_rating_point' => '3.5'], ['E', 'B', 'C']],
            'minimum rating 3' => [['custom_sorting_status' => 1, 'minimum_rating_point' => '3'], ['E', 'B', 'C']],
            'minimum rating 2' => [['custom_sorting_status' => 1, 'minimum_rating_point' => '2'], ['E', 'B', 'C', 'A']],
            'hide vacation' => [['custom_sorting_status' => 1, 'vacation_mode_sorting' => 'hide'], ['E', 'B', 'C']],
            'vacation last' => [['custom_sorting_status' => 1, 'sort_by' => 'order', 'vacation_mode_sorting' => 'desc'], ['E', 'C', 'B', 'A']],
            'hide temporary close' => [['custom_sorting_status' => 1, 'temporary_close_sorting' => 'hide'], ['E', 'B', 'A']],
            'temporary close last' => [['custom_sorting_status' => 1, 'sort_by' => 'order', 'temporary_close_sorting' => 'desc'], ['A', 'E', 'B', 'C']],
        ];
    }

    public static function verifiedSellerPriorityRules(): array
    {
        return [
            'highest rating' => [['custom_sorting_status' => 1, 'sort_by' => 'rating'], ['E', 'B']],
            'most reviews' => [['custom_sorting_status' => 1, 'sort_by' => 'reviews_count'], ['B', 'E']],
            'most orders' => [['custom_sorting_status' => 1, 'sort_by' => 'order'], ['E', 'B']],
            'minimum rating 5' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '4'], ['E', 'B']],
        ];
    }

    public static function topDiscountedPriorityRules(): array
    {
        return [
            'most orders' => [['custom_sorting_status' => 1, 'sort_by' => 'order'], ['E', 'B', 'A']],
            'hide vacation' => [['custom_sorting_status' => 1, 'vacation_mode_sorting' => 'hide'], ['E', 'B']],
        ];
    }

    protected function bootPriority(): ?array
    {
        $rule = $this->providedData()[0] ?? null;

        return is_array($rule) ? $rule : null;
    }

    #[DataProvider('topWholesalerPriorityRules')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_top_wholesalers_follow_the_top_vendor_priority_setup(array $priority, array $expected): void
    {
        $cast = $this->seedCast();

        $this->assertSame($expected, $this->ownOrder($this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE), $cast));
    }

    #[DataProvider('verifiedSellerPriorityRules')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_verified_sellers_follow_the_top_vendor_priority_setup(array $priority, array $expected): void
    {
        $cast = $this->seedCast();

        $this->assertSame($expected, $this->ownOrder($this->service()->getVerifiedSellers(searchValue: self::NAME_PROBE), $cast));
    }

    #[DataProvider('topDiscountedPriorityRules')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_top_discounted_wholesalers_are_ranked_by_discount_whatever_the_priority_setup(array $priority, array $expected): void
    {
        $cast = $this->seedCast();

        $this->assertSame($expected, $this->ownOrder($this->service()->getTopDiscountedWholesalers(searchValue: self::NAME_PROBE), $cast));
    }

    public function test_top_wholesalers_carry_the_rating_review_and_positive_figures_of_their_wholesale_products(): void
    {
        $cast = $this->seedCast();

        $this->assertSame(self::FIGURES, $this->figures($this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE), $cast));
    }

    public function test_top_wholesalers_are_the_approved_shops_with_a_wholesale_product(): void
    {
        $cast = $this->seedCast();

        $wholesalers = $this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE);

        $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'E'], $this->ownOrder($wholesalers, $cast));
        $this->assertSame(['A' => 4, 'B' => 1, 'C' => 2, 'E' => 3], $this->ordersCounts($wholesalers, $cast));
    }

    public function test_top_wholesalers_honour_an_explicit_sort(): void
    {
        $cast = $this->seedCast();

        $this->assertSame(['E', 'C', 'B', 'A'], $this->ownOrder($this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_LATEST), $cast));
        $this->assertSame(['A', 'B', 'C', 'E'], $this->ownOrder($this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_OLDEST), $cast));
        $this->assertSame(['B', 'E', 'C', 'A'], $this->ownOrder($this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_NAME_ASC), $cast));
        $this->assertSame(['A', 'C', 'E', 'B'], $this->ownOrder($this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_NAME_DESC), $cast));
    }

    public function test_top_wholesalers_narrow_to_the_category_tree(): void
    {
        $cast = $this->seedCast();

        $byCategory = $this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE, categoryTree: ['category_ids' => [9002]]);
        $none = $this->service()->getCachedTopWholesalers(searchValue: self::NAME_PROBE, categoryTree: ['category_ids' => [9999]]);

        $this->assertSame(['E', 'B'], $this->ownOrder($byCategory, $cast));
        $this->assertSame([], $this->ownOrder($none, $cast));
    }

    public function test_verified_sellers_are_the_verified_approved_stocked_shops(): void
    {
        $cast = $this->seedCast();

        $stockedOnly = $this->service()->getVerifiedSellers(searchValue: self::NAME_PROBE);
        $withUnstocked = $this->service()->getVerifiedSellers(searchValue: self::NAME_PROBE, isStockedOnly: false);

        $this->assertSame(['B', 'E'], $this->ownOrder($stockedOnly, $cast));
        $this->assertSame(['B', 'E', 'G'], $this->ownOrder($withUnstocked, $cast));
        $this->assertSame(self::FIGURES['B'], $this->figures($stockedOnly, $cast)['B']);
    }

    public function test_verified_sellers_honour_an_explicit_sort_and_the_category_tree(): void
    {
        $cast = $this->seedCast();

        $this->assertSame(['E', 'B'], $this->ownOrder($this->service()->getVerifiedSellers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_LATEST), $cast));
        $this->assertSame(['B', 'E'], $this->ownOrder($this->service()->getVerifiedSellers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_NAME_ASC), $cast));
        $this->assertSame(['B', 'E'], $this->ownOrder($this->service()->getVerifiedSellers(searchValue: self::NAME_PROBE, categoryTree: ['category_ids' => [9002]]), $cast));
        $this->assertSame([], $this->ownOrder($this->service()->getVerifiedSellers(searchValue: self::NAME_PROBE, categoryTree: ['category_ids' => [9001]]), $cast));
    }

    public function test_top_discounted_wholesalers_list_the_shops_with_a_discounted_product_deepest_discount_first(): void
    {
        $cast = $this->seedCast();

        $wholesalers = $this->service()->getTopDiscountedWholesalers(searchValue: self::NAME_PROBE);

        $this->assertSame(['E', 'B', 'A'], $this->ownOrder($wholesalers, $cast));
        $this->assertNotContains($cast['C']->id, $wholesalers->pluck('id')->all());
    }

    public function test_top_discounted_wholesalers_honour_an_explicit_sort(): void
    {
        $cast = $this->seedCast();

        $this->assertSame(['E', 'B', 'A'], $this->ownOrder($this->service()->getTopDiscountedWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_LATEST), $cast));
        $this->assertSame(['A', 'B', 'E'], $this->ownOrder($this->service()->getTopDiscountedWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_OLDEST), $cast));
        $this->assertSame(['B', 'E', 'A'], $this->ownOrder($this->service()->getTopDiscountedWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_NAME_ASC), $cast));
        $this->assertSame(['A', 'E', 'B'], $this->ownOrder($this->service()->getTopDiscountedWholesalers(searchValue: self::NAME_PROBE, sortBy: ShopService::SORT_NAME_DESC), $cast));
    }

    public function test_wholesalers_by_product_count_list_the_shop_with_the_most_wholesale_products_first(): void
    {
        $cast = $this->seedCast();

        $filters = ['id' => $this->ownIds($cast, 'A', 'B', 'C', 'D', 'E', 'G'), ShopService::FILTER_SELLER_APPROVED => true];

        $first = $this->service()->getWholesalersByProductCount(dataLimit: 4, page: 1, filters: $filters);
        $second = $this->service()->getWholesalersByProductCount(dataLimit: 4, page: 2, filters: $filters);

        $this->assertSame(['E', 'B', 'A', 'C'], $this->ownOrder($first->getCollection(), $cast));
        $this->assertSame(['D', 'G'], $this->ownOrder($second->getCollection(), $cast));
        $this->assertSame(6, $first->total());
    }

    public function test_wholesaler_directory_lists_stocked_shops_before_empty_ones(): void
    {
        $cast = $this->seedCast();

        $filters = ['id' => $this->ownIds($cast, 'A', 'B', 'C', 'D', 'E', 'G'), ShopService::FILTER_SELLER_APPROVED => true];

        $first = $this->service()->getWholesalerDirectory(dataLimit: 4, page: 1, filters: $filters);
        $second = $this->service()->getWholesalerDirectory(dataLimit: 4, page: 2, filters: $filters);

        $this->assertSame(['A', 'B', 'C', 'E'], $this->ownOrder($first->getCollection(), $cast));
        $this->assertSame(['D', 'G'], $this->ownOrder($second->getCollection(), $cast));
    }

    public function test_wholesaler_directory_applies_an_explicit_sort_inside_the_stocked_and_empty_groups(): void
    {
        $cast = $this->seedCast();

        $filters = ['id' => $this->ownIds($cast, 'A', 'B', 'C', 'D', 'E', 'G'), ShopService::FILTER_SELLER_APPROVED => true];

        $latest = $this->service()->getWholesalerDirectory(dataLimit: 10, page: 1, filters: $filters, sortBy: ShopService::SORT_LATEST);
        $ascending = $this->service()->getWholesalerDirectory(dataLimit: 10, page: 1, filters: $filters, sortBy: ShopService::SORT_NAME_ASC);
        $descending = $this->service()->getWholesalerDirectory(dataLimit: 10, page: 1, filters: $filters, sortBy: ShopService::SORT_NAME_DESC);

        $this->assertSame(['E', 'C', 'B', 'A', 'G', 'D'], $this->ownOrder($latest->getCollection(), $cast));
        $this->assertSame(['B', 'E', 'C', 'A', 'D', 'G'], $this->ownOrder($ascending->getCollection(), $cast));
        $this->assertSame(['A', 'C', 'E', 'B', 'G', 'D'], $this->ownOrder($descending->getCollection(), $cast));
    }

    public function test_wholesaler_directory_filters_by_name(): void
    {
        $cast = $this->seedCast();

        $filters = ['id' => $this->ownIds($cast, 'A', 'B', 'C', 'D', 'E', 'G'), ShopService::FILTER_SELLER_APPROVED => true];

        $directory = $this->service()->getWholesalerDirectory(searchValue: 'Midway', dataLimit: 10, page: 1, filters: $filters);

        $this->assertSame(['C'], $this->ownOrder($directory->getCollection(), $cast));
    }

    public function test_manufacturers_are_grouped_per_category_with_a_capped_shop_list_and_a_full_count(): void
    {
        $cast = $this->seedCast();

        $capped = $this->service()->getManufacturersByCategory(categoryIds: [9001, 9002, 9999], shopLimit: 1);
        $uncapped = $this->service()->getManufacturersByCategory(categoryIds: [9001, 9002, 9999], shopLimit: 5);

        $this->assertSame([9001, 9002, 9999], array_keys($capped));
        $this->assertSame(['A'], $this->ownOrder($capped[9001]['shops'], $cast));
        $this->assertSame(1, $capped[9001]['count']);
        $this->assertSame(['B'], $this->ownOrder($capped[9002]['shops'], $cast));
        $this->assertSame(2, $capped[9002]['count']);
        $this->assertSame(['B', 'E'], $this->ownOrder($uncapped[9002]['shops'], $cast));
        $this->assertSame([], $this->ownOrder($uncapped[9999]['shops'], $cast));
        $this->assertSame(0, $uncapped[9999]['count']);
    }

    public function test_manufacturers_of_no_categories_are_empty(): void
    {
        $this->assertSame([], $this->service()->getManufacturersByCategory(categoryIds: [], shopLimit: 5));
    }

    private function service(): ShopService
    {
        return $this->app->make(ShopService::class);
    }

    private function figures(Collection $wholesalers, array $cast): array
    {
        $figures = [];
        foreach ($cast as $label => $shop) {
            $wholesaler = $wholesalers->firstWhere('id', $shop->id);

            if ($wholesaler instanceof Model) {
                $figures[$label] = [
                    'products_count' => (int) $wholesaler->products_count,
                    'review_count' => $wholesaler->review_count,
                    'average_rating' => round((float) $wholesaler->average_rating, 4),
                    'positive_review' => (float) $wholesaler->positive_review,
                    'total_rating' => (int) $wholesaler->total_rating,
                ];
            }
        }

        return $figures;
    }

    private function ordersCounts(Collection $wholesalers, array $cast): array
    {
        $counts = [];
        foreach (['A', 'B', 'C', 'E'] as $label) {
            $counts[$label] = (int) $wholesalers->firstWhere('id', $cast[$label]->id)->orders_count;
        }

        return $counts;
    }
}
