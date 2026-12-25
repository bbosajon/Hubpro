<?php

namespace Tests\Feature\Wholesale\ShopRanking;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Vendor\ShopRanking\ShopRankingTestCase;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;

class WholesaleShopApiRankingTest extends ShopRankingTestCase
{
    use RequiresWholesaleAddon;

    private const FIGURES = [
        'A' => ['average_rating' => 2.0, 'review_count' => 1, 'total_product' => 2],
        'B' => ['average_rating' => 4.2, 'review_count' => 5, 'total_product' => 3],
        'C' => ['average_rating' => 4.0, 'review_count' => 3, 'total_product' => 1],
        'E' => ['average_rating' => 5.0, 'review_count' => 2, 'total_product' => 4],
    ];

    public static function typesWithoutPriority(): array
    {
        return [
            'every wholesaler' => ['all', ['A', 'B', 'C', 'E']],
            'default type' => [null, ['A', 'B', 'C', 'E']],
            'top wholesalers' => ['top-wholesaler', ['E', 'B', 'C', 'A']],
            'verified sellers' => ['verified-seller', ['B', 'E']],
            'top discounted' => ['top-discounted', ['E', 'B', 'A']],
            'recommended for a guest' => ['recommended', ['E', 'B', 'C', 'A']],
        ];
    }

    public static function sortsPerType(): array
    {
        return [
            'all latest' => ['all', 'latest', ['E', 'C', 'B', 'A']],
            'all oldest' => ['all', 'oldest', ['A', 'B', 'C', 'E']],
            'all a-z' => ['all', 'a-z', ['B', 'E', 'C', 'A']],
            'all z-a' => ['all', 'z-a', ['A', 'C', 'E', 'B']],
            'top latest' => ['top-wholesaler', 'latest', ['E', 'C', 'B', 'A']],
            'top oldest' => ['top-wholesaler', 'oldest', ['A', 'B', 'C', 'E']],
            'top a-z' => ['top-wholesaler', 'a-z', ['B', 'E', 'C', 'A']],
            'top z-a' => ['top-wholesaler', 'z-a', ['A', 'C', 'E', 'B']],
            'verified latest' => ['verified-seller', 'latest', ['E', 'B']],
            'verified a-z' => ['verified-seller', 'a-z', ['B', 'E']],
            'discounted latest' => ['top-discounted', 'latest', ['E', 'B', 'A']],
            'discounted oldest' => ['top-discounted', 'oldest', ['A', 'B', 'E']],
            'discounted z-a' => ['top-discounted', 'z-a', ['A', 'E', 'B']],
        ];
    }

    public static function topWholesalerPriorityRules(): array
    {
        return [
            'most orders' => [['custom_sorting_status' => 1, 'sort_by' => 'order'], ['A', 'E', 'C', 'B']],
            'most reviews' => [['custom_sorting_status' => 1, 'sort_by' => 'reviews_count'], ['B', 'C', 'E', 'A']],
            'minimum rating 4' => [['custom_sorting_status' => 1, 'minimum_rating_point' => '4'], ['E', 'B', 'C']],
            'hide vacation' => [['custom_sorting_status' => 1, 'vacation_mode_sorting' => 'hide'], ['E', 'B', 'C']],
        ];
    }

    protected function bootPriority(): ?array
    {
        $rule = $this->providedData()[0] ?? null;

        return is_array($rule) && array_key_exists('custom_sorting_status', $rule) ? $rule : null;
    }

    #[DataProvider('typesWithoutPriority')]
    public function test_each_wholesaler_rail_lists_its_shops_in_order(?string $type, array $expected): void
    {
        $cast = $this->seedCast();

        $this->assertSame($expected, $this->ownOrder($this->ids($this->shops(['type' => $type])), $cast));
    }

    #[DataProvider('sortsPerType')]
    public function test_an_explicit_sort_reorders_each_wholesaler_rail(string $type, string $sortBy, array $expected): void
    {
        $cast = $this->seedCast();

        $this->assertSame($expected, $this->ownOrder($this->ids($this->shops(['type' => $type, 'sort_by' => $sortBy])), $cast));
    }

    #[DataProvider('topWholesalerPriorityRules')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_top_wholesaler_rail_follows_the_top_vendor_priority_setup(array $priority, array $expected): void
    {
        $cast = $this->seedCast();

        $this->assertSame($expected, $this->ownOrder($this->ids($this->shops(['type' => 'top-wholesaler'])), $cast));
    }

    public function test_pages_continue_the_ranking_of_the_rail(): void
    {
        $cast = $this->seedCast();

        $first = $this->shops(['type' => 'top-wholesaler', 'limit' => 3, 'offset' => 1]);
        $second = $this->shops(['type' => 'top-wholesaler', 'limit' => 3, 'offset' => 2]);

        $this->assertSame(['E', 'B', 'C'], $this->ownOrder($this->ids($first), $cast));
        $this->assertSame(['A'], $this->ownOrder($this->ids($second), $cast));
    }

    public function test_pages_continue_the_sql_ordering_of_the_every_wholesaler_rail(): void
    {
        $cast = $this->seedCast();

        $first = $this->shops(['type' => 'all', 'sort_by' => 'a-z', 'limit' => 2, 'offset' => 1]);
        $second = $this->shops(['type' => 'all', 'sort_by' => 'a-z', 'limit' => 2, 'offset' => 2]);

        $this->assertSame(['B', 'E'], $this->ownOrder($this->ids($first), $cast));
        $this->assertSame(['C', 'A'], $this->ownOrder($this->ids($second), $cast));
    }

    public function test_each_wholesaler_carries_its_rating_review_and_product_figures(): void
    {
        $cast = $this->seedCast();

        $rows = collect($this->shops(['type' => 'top-wholesaler'])->json('content.data'))->keyBy('id');

        $figures = [];
        foreach ($cast as $label => $shop) {
            if ($rows->has($shop->id)) {
                $figures[$label] = [
                    'average_rating' => $rows[$shop->id]['average_rating'],
                    'review_count' => $rows[$shop->id]['review_count'],
                    'total_product' => $rows[$shop->id]['total_product'],
                ];
            }
        }

        $this->assertEquals(self::FIGURES, $figures);
    }

    public function test_the_category_filter_narrows_the_ranked_rails(): void
    {
        $cast = $this->seedCast();

        $this->assertSame(['E', 'B'], $this->ownOrder($this->ids($this->shops(['type' => 'top-wholesaler', 'category_id' => 9002])), $cast));
        $this->assertSame(['B', 'E'], $this->ownOrder($this->ids($this->shops(['type' => 'all', 'category_id' => 9002])), $cast));
    }

    private function shops(array $query): TestResponse
    {
        $query = array_filter($query, static fn (mixed $value): bool => $value !== null);

        $response = $this->getJson('api/v6/wholesale/shops?'.http_build_query($query + ['search' => self::NAME_PROBE, 'limit' => 100]));

        $response->assertOk();

        return $response;
    }

    private function ids(TestResponse $response): array
    {
        return array_column($response->json('content.data'), 'id');
    }
}
