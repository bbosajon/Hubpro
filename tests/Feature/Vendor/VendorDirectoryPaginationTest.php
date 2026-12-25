<?php

namespace Tests\Feature\Vendor;

use App\Models\Shop;
use App\Services\New\ShopService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Vendor\ShopRanking\ShopRankingTestCase;

class VendorDirectoryPaginationTest extends ShopRankingTestCase
{
    private const IN_HOUSE_ID = 987654322;

    private const ORDERINGS = [
        null,
        ShopService::VENDOR_ORDER_NAME_ASC,
        ShopService::VENDOR_ORDER_NAME_DESC,
        ShopService::VENDOR_ORDER_PRODUCTS_DESC,
        ShopService::VENDOR_ORDER_PRODUCTS_ASC,
        ShopService::VENDOR_ORDER_RATING_DESC,
        ShopService::VENDOR_ORDER_RATING_ASC,
    ];

    public function test_a_directory_page_is_one_limited_slice_and_one_page_hydrate_without_loading_products_or_reviews(): void
    {
        $this->seedCast();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $page = $this->directoryPage(orderBy: ShopService::VENDOR_ORDER_RATING_DESC, inHouseShop: null, perPage: 2, page: 2);

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $shopSelects = array_values(array_filter($queries, static fn (string $sql): bool => Str::startsWith($sql, 'select `shops`.*')));

        $this->assertCount(2, $shopSelects);
        $this->assertStringContainsString('limit 2 offset 2', $shopSelects[0]);
        $this->assertStringContainsString('`shops`.`id` in (?, ?)', $shopSelects[1]);
        $this->assertSame([], array_values(array_filter(
            $queries,
            static fn (string $sql): bool => Str::startsWith($sql, ['select * from `products`', 'select * from `reviews`']),
        )));
        $this->assertCount(2, $page->items());
        $this->assertSame(6, $page->total());
    }

    public function test_page_links_keep_the_sort_and_the_shop_name(): void
    {
        $this->seedCast();
        $this->app->instance('request', Request::create('/vendors', 'GET', [
            'order_by' => ShopService::VENDOR_ORDER_NAME_ASC,
            'shop_name' => self::NAME_PROBE,
            'page' => 2,
        ]));

        $page = $this->directoryPage(orderBy: ShopService::VENDOR_ORDER_NAME_ASC, inHouseShop: $this->inHouseShop(), perPage: 2, page: 2)
            ->withQueryString();

        foreach ([$page->nextPageUrl(), $page->previousPageUrl()] as $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            $this->assertSame(ShopService::VENDOR_ORDER_NAME_ASC, $query['order_by']);
            $this->assertSame(self::NAME_PROBE, $query['shop_name']);
        }

        $this->assertStringContainsString('page=3', $page->nextPageUrl());
        $this->assertStringContainsString('page=1', $page->previousPageUrl());
    }

    public function test_the_in_house_shop_keeps_its_ranked_place_at_every_page_size(): void
    {
        $cast = $this->seedCast();
        $labelled = $cast + ['H' => $this->inHouseShop()];

        foreach (self::ORDERINGS as $orderBy) {
            $everyRow = $this->ownOrder(
                $this->directoryPage(orderBy: $orderBy, inHouseShop: $labelled['H'], perPage: 100, page: 1)->getCollection(),
                $labelled,
            );

            $this->assertCount(7, $everyRow, (string) $orderBy);

            foreach (range(1, 7) as $perPage) {
                $concatenated = [];
                $lastPage = (int) ceil(7 / $perPage);

                foreach (range(1, $lastPage) as $pageNumber) {
                    $page = $this->directoryPage(orderBy: $orderBy, inHouseShop: $labelled['H'], perPage: $perPage, page: $pageNumber);

                    $this->assertSame(7, $page->total());
                    $this->assertLessThanOrEqual($perPage, count($page->items()));
                    $concatenated = [...$concatenated, ...$this->ownOrder($page->getCollection(), $labelled)];
                }

                $this->assertSame($everyRow, $concatenated, ($orderBy ?? 'none').' / '.$perPage);
            }
        }
    }

    public function test_a_page_past_the_end_is_empty_but_keeps_the_total(): void
    {
        $this->seedCast();

        $page = $this->directoryPage(orderBy: ShopService::VENDOR_ORDER_NAME_DESC, inHouseShop: $this->inHouseShop(), perPage: 4, page: 3);

        $this->assertSame([], $page->items());
        $this->assertSame(7, $page->total());
    }

    public function test_the_shop_api_ranks_the_priority_setup_in_sql_and_selects_one_page(): void
    {
        $cast = $this->seedCast();
        $this->useVendorPriority(['custom_sorting_status' => 1, 'sort_by' => 'rating', 'minimum_rating_point' => '2', 'vacation_mode_sorting' => 'desc']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson('api/v6/shops?'.http_build_query(['type' => 'all', 'search' => self::NAME_PROBE, 'limit' => 2, 'offset' => 2]));

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $response->assertOk();
        $this->assertSame(['E', 'C'], $this->ownOrder(array_column($response->json('content.data'), 'id'), $cast));
        $this->assertSame(4, $response->json('content.pagination.total'));

        $unlimitedShopSelects = array_filter(
            $queries,
            static fn (string $sql): bool => Str::startsWith($sql, ['select * from `shops`', 'select `shops`.*'])
                && ! Str::contains($sql, ' limit '),
        );

        $this->assertSame([], array_values($unlimitedShopSelects));
    }

    private function directoryPage(?string $orderBy, ?Shop $inHouseShop, int $perPage, int $page): LengthAwarePaginator
    {
        $service = $this->app->make(ShopService::class);

        return $service->getCachedVendorDirectory(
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
        $shop->products_count = 3;
        $shop->average_rating = 4.25;
        $shop->review_count = 8;
        $shop->positive_review = 75;

        return $shop;
    }
}
