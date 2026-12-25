<?php

namespace Tests\Feature\Vendor\ShopRanking;

use App\Services\New\ShopService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class VendorPageRankingTest extends ShopRankingTestCase
{
    private const PAGE_SIZE = 12;

    public function test_name_ordering_is_paged_twelve_to_a_page(): void
    {
        $everyShop = $this->seedCast() + $this->seedPageShops();

        $ascending = ['B', 'D', 'E', 'G', 'C', 'P01', 'P02', 'P03', 'P04', 'P05', 'P06', 'P07', 'P08', 'A'];

        $first = $this->vendorsPage(orderBy: ShopService::VENDOR_ORDER_NAME_ASC, page: 1);
        $second = $this->vendorsPage(orderBy: ShopService::VENDOR_ORDER_NAME_ASC, page: 2);

        $this->assertSame(array_slice($ascending, 0, self::PAGE_SIZE), $this->ownOrder($first->getCollection(), $everyShop));
        $this->assertSame(array_slice($ascending, self::PAGE_SIZE), $this->ownOrder($second->getCollection(), $everyShop));
        $this->assertSame(14, $first->total());
    }

    public function test_descending_name_ordering_is_paged_twelve_to_a_page(): void
    {
        $everyShop = $this->seedCast() + $this->seedPageShops();

        $descending = ['A', 'P08', 'P07', 'P06', 'P05', 'P04', 'P03', 'P02', 'P01', 'C', 'G', 'E', 'D', 'B'];

        $first = $this->vendorsPage(orderBy: ShopService::VENDOR_ORDER_NAME_DESC, page: 1);
        $second = $this->vendorsPage(orderBy: ShopService::VENDOR_ORDER_NAME_DESC, page: 2);

        $this->assertSame(array_slice($descending, 0, self::PAGE_SIZE), $this->ownOrder($first->getCollection(), $everyShop));
        $this->assertSame(array_slice($descending, self::PAGE_SIZE), $this->ownOrder($second->getCollection(), $everyShop));
    }

    public function test_unordered_listing_is_paged_in_creation_order(): void
    {
        $everyShop = $this->seedCast() + $this->seedPageShops();

        $creation = ['A', 'B', 'C', 'D', 'E', 'G', 'P01', 'P02', 'P03', 'P04', 'P05', 'P06', 'P07', 'P08'];

        $first = $this->vendorsPage(orderBy: null, page: 1);
        $second = $this->vendorsPage(orderBy: null, page: 2);

        $this->assertSame(array_slice($creation, 0, self::PAGE_SIZE), $this->ownOrder($first->getCollection(), $everyShop));
        $this->assertSame(array_slice($creation, self::PAGE_SIZE), $this->ownOrder($second->getCollection(), $everyShop));
    }

    public function test_the_second_page_follows_the_same_rating_ranking(): void
    {
        $cast = $this->seedCast();

        $first = $this->vendorsPage(orderBy: ShopService::VENDOR_ORDER_RATING_DESC, page: 1, perPage: 4);
        $second = $this->vendorsPage(orderBy: ShopService::VENDOR_ORDER_RATING_DESC, page: 2, perPage: 4);

        $this->assertSame(['A', 'B', 'E', 'C'], $this->ownOrder($first->getCollection(), $cast));
        $this->assertSame(['D', 'G'], $this->ownOrder($second->getCollection(), $cast));
    }

    private function seedPageShops(): array
    {
        $shops = [];

        foreach (range(1, 8) as $number) {
            $suffix = str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            $shops['P'.$suffix] = $this->seedShop(name: self::NAME_PROBE.' Page '.$suffix);
        }

        return $shops;
    }

    private function vendorsPage(?string $orderBy, int $page, int $perPage = self::PAGE_SIZE): LengthAwarePaginator
    {
        $service = $this->app->make(ShopService::class);

        return $service->getCachedVendorDirectory(
            shopName: self::NAME_PROBE,
            orderBy: $orderBy,
            inHouseShop: null,
            perPage: $perPage,
            sellerOrderCounts: $this->sellerOrderCounts(),
            page: $page,
        );
    }
}
