<?php

namespace Tests\Feature\Vendor\ShopRanking;

use App\Models\Shop;
use App\Services\New\ShopService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;

class VendorListingRankingTest extends ShopRankingTestCase
{
    private const IN_HOUSE_ID = 987654321;

    private const PAGE_SIZE = 3;

    private const LISTING_FIGURES = [
        'A' => ['products_count' => 5, 'orders_count' => 2, 'review_count' => 3, 'average_rating' => 4.3333, 'positive_review' => 100.0, 'total_rating' => 13],
        'B' => ['products_count' => 1, 'orders_count' => 5, 'review_count' => 4, 'average_rating' => 4.25, 'positive_review' => 75.0, 'total_rating' => 17],
        'C' => ['products_count' => 2, 'orders_count' => 1, 'review_count' => 2, 'average_rating' => 2.5, 'positive_review' => 0.0, 'total_rating' => 5],
        'D' => ['products_count' => 4, 'orders_count' => 0, 'review_count' => 1, 'average_rating' => 1.0, 'positive_review' => 0.0, 'total_rating' => 1],
        'E' => ['products_count' => 3, 'orders_count' => 3, 'review_count' => 6, 'average_rating' => 4.1667, 'positive_review' => 100.0, 'total_rating' => 25],
        'G' => ['products_count' => 0, 'orders_count' => 4, 'review_count' => 0, 'average_rating' => 0.0, 'positive_review' => 0.0, 'total_rating' => 0],
    ];

    public static function orderings(): array
    {
        return [
            'no order' => [null, ['A', 'B', 'C', 'D', 'E', 'G'], ['H', 'A', 'B', 'C', 'D', 'E', 'G']],
            'unknown order' => ['unsupported', ['A', 'B', 'C', 'D', 'E', 'G'], ['H', 'A', 'B', 'C', 'D', 'E', 'G']],
            'name ascending' => [ShopService::VENDOR_ORDER_NAME_ASC, ['B', 'D', 'E', 'G', 'C', 'A'], ['B', 'D', 'E', 'G', 'H', 'C', 'A']],
            'name descending' => [ShopService::VENDOR_ORDER_NAME_DESC, ['A', 'C', 'G', 'E', 'D', 'B'], ['A', 'C', 'H', 'G', 'E', 'D', 'B']],
            'most products' => [ShopService::VENDOR_ORDER_PRODUCTS_DESC, ['A', 'D', 'E', 'C', 'B', 'G'], ['H', 'A', 'D', 'E', 'C', 'B', 'G']],
            'fewest products' => [ShopService::VENDOR_ORDER_PRODUCTS_ASC, ['G', 'B', 'C', 'E', 'D', 'A'], ['G', 'B', 'C', 'E', 'D', 'A', 'H']],
            'rating high to low' => [ShopService::VENDOR_ORDER_RATING_DESC, ['A', 'B', 'E', 'C', 'D', 'G'], ['A', 'H', 'B', 'E', 'C', 'D', 'G']],
            'rating low to high' => [ShopService::VENDOR_ORDER_RATING_ASC, ['G', 'D', 'C', 'E', 'B', 'A'], ['G', 'D', 'C', 'E', 'B', 'H', 'A']],
        ];
    }

    public static function inHouseOrderings(): array
    {
        return array_map(static fn (array $case): array => [$case[0], $case[2]], self::orderings());
    }

    public function test_listing_carries_the_rating_review_and_positive_figures_of_each_shop(): void
    {
        $cast = $this->seedCast();

        $listing = $this->listing(self::NAME_PROBE);

        $figures = [];
        foreach ($listing as $shop) {
            $label = array_search($shop->id, $this->ownIds($cast, ...array_keys($cast)), true);
            $figures[array_keys($cast)[$label]] = [
                'products_count' => (int) $shop->products_count,
                'orders_count' => (int) $shop->orders_count,
                'review_count' => $shop->review_count,
                'average_rating' => round((float) $shop->average_rating, 4),
                'positive_review' => (float) $shop->positive_review,
                'total_rating' => (int) $shop->total_rating,
            ];
        }

        $this->assertSame(self::LISTING_FIGURES, $figures);
    }

    public function test_listing_leaves_out_shops_of_unapproved_sellers_and_matches_any_word_of_the_name(): void
    {
        $cast = $this->seedCast();

        $byProbe = $this->listing(self::NAME_PROBE);
        $byWords = $this->listing('Midway Nowhere');

        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'G'], $this->ownOrder($byProbe, $cast));
        $this->assertSame(['C'], $this->ownOrder($byWords, $cast));
    }

    public function test_listing_flags_the_shops_on_vacation_now(): void
    {
        $cast = $this->seedCast();

        $flags = $this->listing(self::NAME_PROBE)
            ->mapWithKeys(fn (Shop $shop): array => [$shop->id => (bool) $shop->is_vacation_mode_now]);

        $this->assertTrue($flags[$cast['D']->id]);
        $this->assertFalse($flags[$cast['A']->id]);
        $this->assertFalse($flags[$cast['B']->id]);
    }

    #[DataProvider('orderings')]
    public function test_ordering_without_the_in_house_shop(?string $orderBy, array $expected): void
    {
        $cast = $this->seedCast();

        $ordered = $this->directoryPage(orderBy: $orderBy, inHouseShop: null, perPage: 100, page: 1)->getCollection();

        $this->assertSame($expected, $this->ownOrder($ordered, $cast));
    }

    #[DataProvider('inHouseOrderings')]
    public function test_ordering_with_the_in_house_shop_prepended_and_across_pages(?string $orderBy, array $expected): void
    {
        $cast = $this->seedCast();
        $inHouse = $this->inHouseShop();
        $labelled = $cast + ['H' => $inHouse];

        $ordered = $this->directoryPage(orderBy: $orderBy, inHouseShop: $inHouse, perPage: 100, page: 1)->getCollection();

        $this->assertSame($expected, $this->ownOrder($ordered, $labelled));

        $first = $this->directoryPage(orderBy: $orderBy, inHouseShop: $inHouse, perPage: self::PAGE_SIZE, page: 1);
        $second = $this->directoryPage(orderBy: $orderBy, inHouseShop: $inHouse, perPage: self::PAGE_SIZE, page: 2);

        $this->assertSame(array_slice($expected, 0, self::PAGE_SIZE), $this->ownOrder($first->getCollection(), $labelled));
        $this->assertSame(array_slice($expected, self::PAGE_SIZE, self::PAGE_SIZE), $this->ownOrder($second->getCollection(), $labelled));
        $this->assertSame(7, $first->total());
    }

    public function test_prepending_the_in_house_shop_replaces_a_listed_row_of_the_same_owner(): void
    {
        $cast = $this->seedCast();
        $inHouse = $this->inHouseShop();

        $listing = $this->listing(self::NAME_PROBE);
        $listing->push($this->inHouseShop());

        $prepended = $this->service()->prependInHouseShop($listing, $inHouse);

        $this->assertSame([self::IN_HOUSE_ID], [$prepended->first()->id]);
        $this->assertSame(1, $prepended->where('author_type', ShopService::AUTHOR_TYPE_ADMIN)->count());
        $this->assertSame(7, $prepended->count());
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'G'], $this->ownOrder($prepended->slice(1), $cast));
    }

    public function test_prepending_nothing_returns_the_listing_untouched(): void
    {
        $cast = $this->seedCast();

        $listing = $this->listing(self::NAME_PROBE);

        $this->assertSame($this->ownOrder($listing, $cast), $this->ownOrder($this->service()->prependInHouseShop($listing, null), $cast));
    }

    private function service(): ShopService
    {
        return app(ShopService::class);
    }

    private function listing(string $shopName): Collection
    {
        return $this->service()->getCachedVendorDirectory(shopName: $shopName, orderBy: null, inHouseShop: null, perPage: 100, sellerOrderCounts: $this->sellerOrderCounts(), page: 1)->getCollection();
    }

    private function directoryPage(?string $orderBy, ?Shop $inHouseShop, int $perPage, int $page): LengthAwarePaginator
    {
        return $this->service()->getCachedVendorDirectory(
            shopName: self::NAME_PROBE,
            orderBy: $orderBy,
            inHouseShop: $inHouseShop,
            perPage: $perPage,
            sellerOrderCounts: $this->sellerOrderCounts(),
            page: $page,
        );
    }

    private function inHouseShop(): Shop
    {
        $shop = new Shop;
        $shop->forceFill([
            'id' => self::IN_HOUSE_ID,
            'seller_id' => 0,
            'author_type' => ShopService::AUTHOR_TYPE_ADMIN,
            'name' => self::NAME_PROBE.' Hub',
        ]);
        $shop->products_count = 6;
        $shop->average_rating = 4.3;
        $shop->review_count = 10;
        $shop->positive_review = 90;

        return $shop;
    }
}
