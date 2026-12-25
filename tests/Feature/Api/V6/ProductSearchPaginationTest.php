<?php

namespace Tests\Feature\Api\V6;

use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\Feature\Concerns\SkipsWithoutWindowFunctions;
use Tests\Feature\Product\PriorityOrdering\PriorityOrderingTestCase;

#[RunTestsInSeparateProcesses]
class ProductSearchPaginationTest extends PriorityOrderingTestCase
{
    use PinsActiveLanguages;
    use SkipsWithoutWindowFunctions;

    private const SEARCH_PRIORITY = 'searched_product_list_priority';

    public function test_filter_section_without_a_keyword_selects_one_page_in_sql(): void
    {
        $filters = $this->brandFilters([ProductRetailService::FILTER_SORT_BY => ProductRetailService::SORT_PRICE_LOW_HIGH]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $page = $this->service()->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 2, page: 2);

        $queries = array_column(DB::getQueryLog(), 'query');
        $pageIdSelects = array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select `products`.`id` from'));
        $productSelects = array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select `products`.*'));

        $this->assertInstanceOf(LengthAwarePaginator::class, $page);
        $this->assertSame(6, $page->total());
        $this->assertSame(3, $page->lastPage());
        $this->assertCount(2, $page->items());
        $this->assertCount(1, $pageIdSelects);
        $this->assertStringContainsString('limit 2 offset 2', reset($pageIdSelects));
        $this->assertCount(1, $productSelects);
        $this->assertStringNotContainsString('limit', reset($productSelects));
        $this->assertSame($this->allPagesOf(ProductRetailService::SECTION_FILTER, $filters), $this->idsOf(
            $this->service()->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 'all'),
        ));
    }

    public function test_filter_section_keeps_in_stock_ahead_of_the_requested_sort(): void
    {
        $this->applySettings([self::SEARCH_PRIORITY => [
            'custom_sorting_status' => 1,
            'out_of_stock_product' => 'desc',
            'temporary_close_sorting' => 'default',
        ]]);

        $products = $this->service()->getSectionList(
            section: ProductRetailService::SECTION_FILTER,
            filters: $this->brandFilters([ProductRetailService::FILTER_SORT_BY => ProductRetailService::SORT_PRICE_LOW_HIGH]),
            dataLimit: 10,
        );

        $this->assertSame(['apple', 'item2upper', 'banana', 'item10', 'item2lower', 'item1'], $this->labels($products));
    }

    public function test_search_section_pages_concatenate_to_the_full_ordering(): void
    {
        $this->applySettings([self::SEARCH_PRIORITY => [
            'custom_sorting_status' => 1,
            'out_of_stock_product' => 'desc',
            'temporary_close_sorting' => 'desc',
        ]]);

        $filters = [ProductRetailService::FILTER_SEARCH => self::SEARCH_KEYWORD];

        $this->assertSame(
            $this->idsOf($this->service()->getSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: 'all')),
            $this->allPagesOf(ProductRetailService::SECTION_SEARCH, $filters),
        );
        $this->assertSame(
            ['item10', 'item2lower', 'item2upper', 'item1'],
            $this->labels($this->service()->getSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: 'all')),
        );
    }

    public function test_translated_name_position_ranks_ahead_of_stock_placement(): void
    {
        $this->applySettings([self::SEARCH_PRIORITY => [
            'custom_sorting_status' => 1,
            'out_of_stock_product' => 'desc',
            'temporary_close_sorting' => 'default',
        ]]);

        DB::table('translations')->insert([
            'translationable_type' => 'App\Models\Product',
            'translationable_id' => $this->productIds['item2lower'],
            'locale' => self::TRANSLATION_LOCALE,
            'key' => 'name',
            'value' => self::TRANSLATED_KEYWORD.' দুই',
        ]);

        $this->activateLanguages(codes: [self::TRANSLATION_LOCALE]);

        session()->put('local', self::TRANSLATION_LOCALE);

        $products = $this->service()->getSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: [
                ProductRetailService::FILTER_SEARCH => self::TRANSLATED_KEYWORD,
                ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => true,
            ],
            dataLimit: 2,
            page: 1,
        );

        $this->assertSame(4, $products->total());
        $this->assertSame(['item2upper', 'item2lower'], $this->labels($products));
    }

    public function test_storefront_keyword_search_paginates_in_sql(): void
    {
        $this->skipWithoutWindowFunctions();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $products = $this->service()->searchForStorefront(keyword: 'Item 1', limit: 1, page: 2);

        $queries = DB::getQueryLog();
        $productSelects = array_values(array_filter($queries, fn (array $query): bool => str_starts_with($query['query'], 'select `products`.*')));
        $pageQueries = array_values(array_filter(array_column($queries, 'query'), fn (string $sql): bool => str_contains($sql, 'COUNT(*) OVER ()')));

        $this->assertCount(1, $products);
        $this->assertCount(1, $pageQueries);
        $this->assertStringContainsString('limit 1 offset 1', $pageQueries[0]);
        $this->assertCount(1, $productSelects);
        $this->assertStringContainsString('`products`.`id` in (?)', $productSelects[0]['query']);
        $this->assertSame([(int) $products[0]->id], array_values(array_filter($productSelects[0]['bindings'], fn (mixed $binding): bool => $binding === (int) $products[0]->id)));
    }

    public function test_search_endpoint_returns_data_and_sql_pagination(): void
    {
        $firstPage = $this->getJson('api/v6/products/search?name='.self::TRANSLATED_KEYWORD.'&limit=2&offset=1')->assertOk();
        $secondPage = $this->getJson('api/v6/products/search?name='.self::TRANSLATED_KEYWORD.'&limit=2&offset=2')->assertOk();

        $this->assertSame(3, $firstPage->json('content.pagination.total'));
        $this->assertSame(2, $firstPage->json('content.pagination.per_page'));
        $this->assertCount(2, $firstPage->json('content.data'));
        $this->assertCount(1, $secondPage->json('content.data'));

        $listedIds = [...array_column($firstPage->json('content.data'), 'id'), ...array_column($secondPage->json('content.data'), 'id')];

        sort($listedIds);

        $expectedIds = [$this->productIds['item10'], $this->productIds['item2upper'], $this->productIds['apple']];

        sort($expectedIds);

        $this->assertSame($expectedIds, $listedIds);
    }

    public function test_filter_section_with_a_keyword_pages_over_every_keyword_match(): void
    {
        $keywordMatches = $this->service()->getSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: [ProductRetailService::FILTER_SEARCH => self::SEARCH_KEYWORD],
            dataLimit: 'all',
        );
        $filters = $this->brandFilters([ProductRetailService::FILTER_SEARCH => self::SEARCH_KEYWORD]);

        $firstPage = $this->service()->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 2, page: 1);
        $secondPage = $this->service()->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 2, page: 2);

        $this->assertSame(count($this->idsOf($keywordMatches)), $firstPage->total());
        $this->assertSame($firstPage->total(), $secondPage->total());
        $this->assertCount(2, $secondPage->items());

        $pagedIds = $this->allPagesOf(ProductRetailService::SECTION_FILTER, $filters);
        $matchedIds = $this->idsOf($keywordMatches);

        sort($pagedIds);
        sort($matchedIds);

        $this->assertSame($matchedIds, $pagedIds);
    }

    public function test_filter_endpoint_with_a_keyword_returns_the_second_page(): void
    {
        $payload = ['search' => base64_encode(self::SEARCH_KEYWORD), 'brand' => json_encode([$this->brandId]), 'limit' => 2];

        $firstPage = $this->postJson('api/v6/products/filter', [...$payload, 'offset' => 1])->assertOk();
        $secondPage = $this->postJson('api/v6/products/filter', [...$payload, 'offset' => 2])->assertOk();

        $this->assertSame(4, $firstPage->json('content.pagination.total'));
        $this->assertSame(4, $secondPage->json('content.pagination.total'));
        $this->assertCount(2, $secondPage->json('content.data'));

        $listedIds = [...array_column($firstPage->json('content.data'), 'id'), ...array_column($secondPage->json('content.data'), 'id')];
        $expectedIds = [$this->productIds['item10'], $this->productIds['item2lower'], $this->productIds['item2upper'], $this->productIds['item1']];

        sort($listedIds);
        sort($expectedIds);

        $this->assertSame($expectedIds, $listedIds);
    }

    public function test_search_and_filter_items_carry_the_seller_and_shop_whatever_the_cache_state(): void
    {
        foreach ($this->sellerIds as $sellerId) {
            $this->app->make(ShopService::class)->getCachedTemporaryClose(sellerId: $sellerId);
        }

        $searchItems = $this->getJson('api/v6/products/search?name='.self::SEARCH_KEYWORD.'&limit=10&offset=1')->assertOk()->json('content.data');
        $filterItems = $this->postJson('api/v6/products/filter', ['brand' => json_encode([$this->brandId]), 'limit' => 10, 'offset' => 1])->assertOk()->json('content.data');

        foreach ([...$searchItems, ...$filterItems] as $item) {
            $this->assertSame('seller', $item['added_by']);
            $this->assertSame($item['user_id'], $item['seller']['id']);
            $this->assertSame($item['shop_id'], $item['seller']['shop']['id']);
            $this->assertSame(['id' => $item['shop_id'], 'name' => $item['seller']['shop']['name']], $item['shop']);
        }

        $this->assertNotEmpty($searchItems);
        $this->assertCount(count($this->productIds), $filterItems);
    }

    private function brandFilters(array $filters): array
    {
        return [ProductRetailService::FILTER_BRAND_IDS => [$this->brandId], ...$filters];
    }

    /**
     * @return array<int, int>
     */
    private function allPagesOf(string $section, array $filters): array
    {
        $ids = [];
        $page = 1;

        do {
            $paginator = $this->service()->getSectionList(section: $section, filters: $filters, dataLimit: 2, page: $page);
            $ids = [...$ids, ...$this->idsOf($paginator)];
            $page++;
        } while ($page <= $paginator->lastPage());

        return $ids;
    }

    /**
     * @return array<int, int>
     */
    private function idsOf(iterable $products): array
    {
        $ids = [];

        foreach ($products instanceof LengthAwarePaginator ? $products->items() : $products as $product) {
            $ids[] = (int) $product->id;
        }

        return $ids;
    }
}
