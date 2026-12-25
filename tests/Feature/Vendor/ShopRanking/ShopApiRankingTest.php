<?php

namespace Tests\Feature\Vendor\ShopRanking;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

class ShopApiRankingTest extends ShopRankingTestCase
{
    private const FIGURES = [
        'A' => ['avg_rating' => 4.33, 'rating_percentage' => 87, 'total_review' => 3, 'total_order' => 2, 'total_product' => 5],
        'B' => ['avg_rating' => 4.25, 'rating_percentage' => 85, 'total_review' => 4, 'total_order' => 5, 'total_product' => 1],
        'C' => ['avg_rating' => 2.5, 'rating_percentage' => 50, 'total_review' => 2, 'total_order' => 1, 'total_product' => 2],
        'D' => ['avg_rating' => 1.0, 'rating_percentage' => 20, 'total_review' => 1, 'total_order' => 0, 'total_product' => 4],
        'E' => ['avg_rating' => 4.17, 'rating_percentage' => 83, 'total_review' => 6, 'total_order' => 3, 'total_product' => 3],
        'G' => ['avg_rating' => 0.0, 'rating_percentage' => 0, 'total_review' => 0, 'total_order' => 4, 'total_product' => 0],
    ];

    public static function everyShopRules(): array
    {
        return [
            'custom sorting off' => [['custom_sorting_status' => 0, 'sort_by' => 'rating'], ['G', 'E', 'D', 'C', 'B', 'A']],
            'no sort key' => [['custom_sorting_status' => 1], ['G', 'E', 'D', 'C', 'B', 'A']],
            'unknown sort key' => [['custom_sorting_status' => 1, 'sort_by' => 'unsupported'], ['G', 'E', 'D', 'C', 'B', 'A']],
            'most orders' => [['custom_sorting_status' => 1, 'sort_by' => 'order'], ['B', 'G', 'E', 'A', 'C', 'D']],
            'most orders alias' => [['custom_sorting_status' => 1, 'sort_by' => 'most_order'], ['B', 'G', 'E', 'A', 'C', 'D']],
            'most reviews' => [['custom_sorting_status' => 1, 'sort_by' => 'reviews_count'], ['E', 'B', 'A', 'C', 'D', 'G']],
            'highest rating' => [['custom_sorting_status' => 1, 'sort_by' => 'rating'], ['A', 'B', 'E', 'C', 'D', 'G']],
            'rating and review' => [['custom_sorting_status' => 1, 'sort_by' => 'rating_and_review'], ['A', 'B', 'E', 'C', 'D', 'G']],
            'first created' => [['custom_sorting_status' => 1, 'sort_by' => 'first_created'], ['A', 'B', 'C', 'D', 'E', 'G']],
            'name a to z' => [['custom_sorting_status' => 1, 'sort_by' => 'a_to_z'], ['B', 'D', 'E', 'G', 'C', 'A']],
            'name z to a' => [['custom_sorting_status' => 1, 'sort_by' => 'z_to_a'], ['A', 'C', 'G', 'E', 'D', 'B']],
            'minimum rating 4' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '4'], ['A', 'B', 'E']],
            'minimum rating 3.5' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '3.5'], ['A', 'B', 'E']],
            'minimum rating 3' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '3'], ['A', 'B', 'E']],
            'minimum rating 2' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '2'], ['A', 'B', 'E', 'C']],
            'unsupported minimum rating' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '1'], ['A', 'B', 'E', 'C', 'D', 'G']],
            'hide vacation' => [['custom_sorting_status' => 1, 'sort_by' => 'first_created', 'vacation_mode_sorting' => 'hide'], ['A', 'B', 'C', 'E', 'G']],
            'vacation last' => [['custom_sorting_status' => 1, 'sort_by' => 'first_created', 'vacation_mode_sorting' => 'desc'], ['A', 'B', 'C', 'E', 'G', 'D']],
            'hide temporary close' => [['custom_sorting_status' => 1, 'sort_by' => 'first_created', 'temporary_close_sorting' => 'hide'], ['A', 'B', 'D', 'E', 'G']],
            'temporary close last' => [['custom_sorting_status' => 1, 'sort_by' => 'first_created', 'temporary_close_sorting' => 'desc'], ['A', 'B', 'D', 'E', 'G', 'C']],
            'hide both' => [['custom_sorting_status' => 1, 'sort_by' => 'first_created', 'vacation_mode_sorting' => 'hide', 'temporary_close_sorting' => 'hide'], ['A', 'B', 'E', 'G']],
            'both last' => [['custom_sorting_status' => 1, 'sort_by' => 'first_created', 'vacation_mode_sorting' => 'desc', 'temporary_close_sorting' => 'desc'], ['A', 'B', 'E', 'G', 'D', 'C']],
            'rating with minimum and hide' => [['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '2', 'temporary_close_sorting' => 'hide'], ['A', 'B', 'E']],
        ];
    }

    public static function topShopRules(): array
    {
        return [
            'custom sorting off' => [['custom_sorting_status' => 0], ['G', 'E', 'C', 'B', 'A']],
            'most orders' => [['custom_sorting_status' => 1, 'sort_by' => 'order'], ['B', 'G', 'E', 'A', 'C']],
            'highest rating' => [['custom_sorting_status' => 1, 'sort_by' => 'rating'], ['A', 'B', 'E', 'C', 'G']],
            'most reviews hiding closed' => [['custom_sorting_status' => 1, 'sort_by' => 'reviews_count', 'temporary_close_sorting' => 'hide'], ['E', 'B', 'A', 'G']],
        ];
    }

    #[DataProvider('everyShopRules')]
    public function test_every_shop_rail_follows_the_vendor_priority_setup(array $priority, array $expected): void
    {
        $cast = $this->seedCast();
        $this->useVendorPriority($priority);

        $response = $this->shops(['type' => 'all']);

        $this->assertSame($expected, $this->ownOrder($this->ids($response), $cast));
    }

    #[DataProvider('topShopRules')]
    public function test_top_shop_rail_lists_only_shops_with_orders_and_follows_the_top_vendor_priority_setup(array $priority, array $expected): void
    {
        $cast = $this->seedCast();
        $this->useVendorPriority($priority);

        $response = $this->shops(['type' => 'top']);

        $this->assertSame($expected, $this->ownOrder($this->ids($response), $cast));
    }

    public function test_a_missing_or_unknown_type_behaves_like_the_every_shop_rail(): void
    {
        $cast = $this->seedCast();
        $this->useVendorPriority(['custom_sorting_status' => 1, 'sort_by' => 'rating']);

        $missing = $this->ownOrder($this->ids($this->shops([])), $cast);
        $unknown = $this->ownOrder($this->ids($this->shops(['type' => 'unsupported'])), $cast);

        $this->assertSame(['A', 'B', 'E', 'C', 'D', 'G'], $missing);
        $this->assertSame($missing, $unknown);
    }

    public function test_new_rail_lists_the_newest_shops_first_and_ignores_the_priority_setup(): void
    {
        $cast = $this->seedCast();
        $this->useVendorPriority(['custom_sorting_status' => 1, 'sort_by' => 'rating']);

        $response = $this->shops(['type' => 'new']);

        $this->assertSame(['G', 'E', 'D', 'C', 'B', 'A'], $this->ownOrder($this->ids($response), $cast));
    }

    public function test_random_rail_returns_every_visible_shop_in_an_unspecified_order(): void
    {
        $cast = $this->seedCast();

        $response = $this->shops(['type' => 'random']);

        $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'D', 'E', 'G'], $this->ownOrder($this->ids($response), $cast));
    }

    public function test_each_shop_carries_its_rating_review_order_and_product_figures(): void
    {
        $cast = $this->seedCast();

        $rows = collect($this->shops(['type' => 'all'])->json('content.data'))->keyBy('id');

        $figures = [];
        foreach ($cast as $label => $shop) {
            if ($rows->has($shop->id)) {
                $row = $rows[$shop->id];
                $figures[$label] = [
                    'avg_rating' => $row['avg_rating'],
                    'rating_percentage' => $row['rating_percentage'],
                    'total_review' => $row['total_review'],
                    'total_order' => $row['total_order'],
                    'total_product' => $row['total_product'],
                ];
            }
        }

        $this->assertEquals(self::FIGURES, $figures);
        $this->assertFalse($rows->has($cast['F']->id));
    }

    public function test_pages_follow_the_priority_ranking(): void
    {
        $cast = $this->seedCast();
        $this->useVendorPriority(['custom_sorting_status' => 1, 'sort_by' => 'rating']);

        $first = $this->shops(['type' => 'all', 'limit' => 4, 'offset' => 1]);
        $second = $this->shops(['type' => 'all', 'limit' => 4, 'offset' => 2]);

        $this->assertSame(['A', 'B', 'E', 'C'], $this->ownOrder($this->ids($first), $cast));
        $this->assertSame(['D', 'G'], $this->ownOrder($this->ids($second), $cast));
    }

    public function test_pages_follow_the_newest_first_order_when_custom_sorting_is_off(): void
    {
        $cast = $this->seedCast();

        $first = $this->shops(['type' => 'new', 'limit' => 4, 'offset' => 1]);
        $second = $this->shops(['type' => 'new', 'limit' => 4, 'offset' => 2]);

        $this->assertSame(['G', 'E', 'D', 'C'], $this->ownOrder($this->ids($first), $cast));
        $this->assertSame(['B', 'A'], $this->ownOrder($this->ids($second), $cast));
    }

    private function shops(array $query): TestResponse
    {
        $response = $this->getJson('api/v6/shops?'.http_build_query($query + ['search' => self::NAME_PROBE, 'limit' => 100]));

        $response->assertOk();

        return $response;
    }

    private function ids(TestResponse $response): array
    {
        return array_column($response->json('content.data'), 'id');
    }
}
