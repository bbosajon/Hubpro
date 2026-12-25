<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Product\PriorityOrdering\PriorityOrderingTestCase;

use function Illuminate\Support\defer;

#[RunTestsInSeparateProcesses]
class ProductRecommendationScaleTest extends PriorityOrderingTestCase
{
    private const PAGE_SIZE = 2;

    private const PREFERRED_CATEGORY_ID = 987654;

    private const SEARCH_AGGREGATES = ['order_details_count', 'reviews_count', 'wish_list_count', 'reviews_avg_rating'];

    private const PAGINATION_KEYS = ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'];

    protected function setUp(): void
    {
        parent::setUp();

        Passport::$validateKeyPermissions = false;
        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        AppCache::forgetAll();
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_search_pages_match_the_full_ordering_with_the_same_aggregates(): void
    {
        $filters = [ProductRetailService::FILTER_SEARCH => self::SEARCH_KEYWORD];
        $everyMatch = $this->service()->getSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: 'all');
        $expected = $everyMatch->mapWithKeys(fn (Product $product): array => [$product->id => $this->aggregatesOf($product)])->all();

        $pagedIds = [];
        $page = 1;

        do {
            $paginator = $this->service()->getSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: self::PAGE_SIZE, page: $page);

            foreach ($paginator->items() as $product) {
                $pagedIds[] = $product->id;
                $this->assertSame($expected[$product->id], $this->aggregatesOf($product));
            }

            $this->assertSame(count($expected), $paginator->total());
            $page++;
        } while ($page <= $paginator->lastPage());

        $this->assertSame(array_keys($expected), $pagedIds);
    }

    public function test_search_aggregates_are_computed_for_the_returned_page_only(): void
    {
        $queries = $this->queries(fn () => $this->service()->getSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: [ProductRetailService::FILTER_SEARCH => self::SEARCH_KEYWORD],
            dataLimit: self::PAGE_SIZE,
        ));

        $aggregateSelects = array_filter($queries, fn (string $sql): bool => Str::contains($sql, 'as `order_details_count`'));

        $this->assertNotEmpty($aggregateSelects);

        foreach ($aggregateSelects as $sql) {
            $this->assertStringContainsString('`products`.`id` in (', $sql);
            $this->assertStringNotContainsString(' limit ', $sql);
        }
    }

    public function test_cached_search_returns_the_live_page_and_drops_a_product_after_it_is_saved(): void
    {
        $filters = [ProductRetailService::FILTER_SEARCH => self::SEARCH_KEYWORD];
        $live = $this->service()->getSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: self::PAGE_SIZE);
        $cached = $this->service()->getCachedSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: self::PAGE_SIZE);

        $this->assertSame($this->idsOf($live), $this->idsOf($cached));
        $this->assertSame($live->total(), $cached->total());
        $this->assertSame(
            array_map($this->aggregatesOf(...), $live->items()),
            array_map($this->aggregatesOf(...), $cached->items()),
        );

        $warmQueries = $this->queries(fn () => $this->service()->getCachedSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: self::PAGE_SIZE));

        $this->assertSame([], array_values(array_filter($warmQueries, fn (string $sql): bool => Str::startsWith($sql, 'select count(*)'))));

        $firstId = $this->idsOf($cached)[0];
        Product::query()->find($firstId)->update(['status' => 0]);

        $rebuilt = $this->service()->getCachedSectionList(section: ProductRetailService::SECTION_SEARCH, filters: $filters, dataLimit: self::PAGE_SIZE);

        $this->assertCount(0, defer(), 'The first read after a save must rebuild the slice.');

        $this->assertNotContains($firstId, $this->idsOf($rebuilt));
        $this->assertSame($live->total() - 1, $rebuilt->total());
    }

    public function test_most_searched_serves_the_best_selling_list_without_an_order_details_exists_scan(): void
    {
        $expectedIds = Product::query()->businessModule(BusinessModule::RETAIL)->active()->whereHas('orderDetails')->pluck('id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();

        $queries = $this->queries(function () use (&$mostSearched): void {
            $mostSearched = $this->service()->getCachedSectionList(section: ProductRetailService::SECTION_MOST_SEARCHED, dataLimit: count($this->productIds));
        });
        $bestSelling = $this->service()->getCachedSectionList(section: ProductRetailService::SECTION_BEST_SELLING, dataLimit: count($this->productIds));
        $everyBestSeller = $this->service()->getSectionList(section: ProductRetailService::SECTION_BEST_SELLING, dataLimit: 'all');

        $this->assertSame($this->idsOf($bestSelling), $this->idsOf($mostSearched));
        $this->assertSame($expectedIds, collect($this->idsOf($everyBestSeller))->sort()->values()->all());
        $this->assertSame(count($expectedIds), $mostSearched->total());
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => Str::contains($sql, 'exists (select * from `order_details`'))));
    }

    public function test_discounted_total_matches_the_live_count_and_is_counted_once_until_a_product_saves(): void
    {
        $clearanceIds = [$this->productIds['apple']];
        DB::table('products')->where('id', $this->productIds['item10'])->update(['discount' => 5]);
        $filters = [ProductRetailService::FILTER_CLEARANCE_PRODUCT_IDS => $clearanceIds];
        $liveCount = fn (): int => Product::query()
            ->businessModule(BusinessModule::RETAIL)
            ->active()
            ->where(fn ($query) => $query->where('discount', '!=', 0)->orWhereIn('id', $clearanceIds))
            ->count();

        $first = $this->service()->getSectionList(section: ProductRetailService::SECTION_DISCOUNTED, filters: $filters, dataLimit: self::PAGE_SIZE);
        $warmQueries = $this->queries(fn () => $this->service()->getSectionList(section: ProductRetailService::SECTION_DISCOUNTED, filters: $filters, dataLimit: self::PAGE_SIZE));

        $this->assertSame($liveCount(), $first->total());
        $this->assertContains($this->productIds['item10'], collect($this->service()->getSectionList(section: ProductRetailService::SECTION_DISCOUNTED, filters: $filters, dataLimit: 'all'))->pluck('id')->all());
        $this->assertSame([], array_values(array_filter($warmQueries, fn (string $sql): bool => Str::startsWith($sql, 'select count(*)'))));

        Product::query()->find($this->productIds['item2lower'])->update(['discount' => 7]);

        $this->assertSame($first->total() + 1, $this->service()->getSectionList(section: ProductRetailService::SECTION_DISCOUNTED, filters: $filters, dataLimit: self::PAGE_SIZE)->total(), 'The first read after a save must show the new total.');
        $this->assertCount(0, defer());
    }

    public function test_just_for_you_samples_active_products_without_ordering_the_catalogue_randomly(): void
    {
        $activeIds = Product::query()->businessModule(BusinessModule::RETAIL)->active()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        $queries = $this->queries(function () use (&$products): void {
            $products = $this->service()->getSectionList(section: ProductRetailService::SECTION_JUST_FOR_YOU, dataLimit: self::PAGE_SIZE);
        });
        $pastLastPage = $this->service()->getSectionList(
            section: ProductRetailService::SECTION_JUST_FOR_YOU,
            dataLimit: self::PAGE_SIZE,
            page: intdiv(count($activeIds), self::PAGE_SIZE) + 2,
        );

        $this->assertSame(count($activeIds), $products->total());
        $this->assertCount(min(self::PAGE_SIZE, count($activeIds)), $products->items());
        $this->assertSame([], array_diff($this->idsOf($products), $activeIds));
        $this->assertSame(count($this->idsOf($products)), count(array_unique($this->idsOf($products))));
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => Str::contains(strtolower($sql), 'order by rand()'))));
        $this->assertSame([], $pastLastPage->items());
        $this->assertSame(count($activeIds), $pastLastPage->total());
    }

    public function test_just_for_you_keeps_to_the_preferred_categories(): void
    {
        DB::table('products')->where('id', $this->productIds['item10'])->update(['category_id' => self::PREFERRED_CATEGORY_ID]);
        DB::table('products')->where('id', $this->productIds['apple'])->update(['sub_category_id' => self::PREFERRED_CATEGORY_ID]);

        $products = $this->service()->getSectionList(
            section: ProductRetailService::SECTION_JUST_FOR_YOU,
            filters: [ProductRetailService::FILTER_PREFERRED_CATEGORY_IDS => [self::PREFERRED_CATEGORY_ID]],
            dataLimit: 10,
        );

        $expectedIds = [$this->productIds['item10'], $this->productIds['apple']];
        $listedIds = $this->idsOf($products);

        sort($expectedIds);
        sort($listedIds);

        $this->assertSame(2, $products->total());
        $this->assertSame($expectedIds, $listedIds);
    }

    public function test_recommendation_and_search_endpoints_keep_the_v6_envelope_and_pagination_keys(): void
    {
        $endpoints = [
            'api/v6/products/just-for-you?limit=2',
            'api/v6/products/discounted?limit=2',
            'api/v6/products/most-searched?limit=2',
            'api/v6/products/search?name='.self::SEARCH_KEYWORD.'&limit=2',
            'api/v6/products/suggestions?name='.self::SEARCH_KEYWORD.'&limit=2',
        ];

        foreach ($endpoints as $endpoint) {
            $response = $this->getJson($endpoint)->assertOk();

            $this->assertNotNull($response->json('identical_code'), $endpoint);
            $this->assertIsArray($response->json('content.data'), $endpoint);
            $this->assertSame(self::PAGINATION_KEYS, array_keys($response->json('content.pagination')), $endpoint);
        }

        $searchIds = array_column($this->getJson('api/v6/products/search?name='.self::SEARCH_KEYWORD.'&limit=2')->json('content.data'), 'id');
        $suggestionIds = array_column($this->getJson('api/v6/products/suggestions?name='.self::SEARCH_KEYWORD.'&limit=2')->json('content.data'), 'id');
        $liveIds = $this->idsOf($this->service()->getSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: [ProductRetailService::FILTER_SEARCH => self::SEARCH_KEYWORD],
            dataLimit: 2,
        ));

        $this->assertSame($liveIds, $searchIds);
        $this->assertSame($liveIds, $suggestionIds);
    }

    /**
     * @return array<int, int>
     */
    private function idsOf(iterable $products): array
    {
        $ids = [];

        foreach ($products as $product) {
            $ids[] = (int) $product->id;
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function aggregatesOf(Product $product): array
    {
        return array_combine(self::SEARCH_AGGREGATES, array_map(fn (string $attribute): mixed => $product->getAttribute($attribute), self::SEARCH_AGGREGATES));
    }

    /**
     * @return array<int, string>
     */
    private function queries(Closure $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $queries = array_column(DB::getQueryLog(), 'query');

        DB::disableQueryLog();

        return $queries;
    }
}
