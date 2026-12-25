<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use ArrayObject;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class KeywordDeepPageRankingTest extends TestCase
{
    private const SLUG_PREFIX = 'kw-deep-page-';

    private const KEYWORD = 'Vexquorin';

    private const PAGE_SIZE = 2;

    private const NAME_MATCH_COUNT = 7;

    private const TRANSLATED_MATCH_COUNT = 5;

    private const LAST_PAGE_CHECKED = 9;

    private array $nameMatchIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeFixtures();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();

        parent::tearDown();
    }

    public static function matchLimits(): array
    {
        return [
            'every match within the limit' => [50],
            'more matches than the limit' => [5],
        ];
    }

    #[DataProvider('matchLimits')]
    public function test_every_cached_search_page_matches_the_page_ranked_on_its_own(int $matchLimit): void
    {
        $this->useMatchLimit(limit: $matchLimit);

        foreach (range(1, self::LAST_PAGE_CHECKED) as $page) {
            $cachedPage = $this->cachedSearchPage(page: $page);
            $rankedAlone = $this->searchPageRankedAlone(page: $page);

            $this->assertSame($this->idsOf($rankedAlone), $this->idsOf($cachedPage), 'page '.$page);
            $this->assertSame($rankedAlone->total(), $cachedPage->total(), 'page '.$page);
            $this->assertSame($rankedAlone->isTotalCapped(), $cachedPage->isTotalCapped(), 'page '.$page);
        }
    }

    public function test_deep_search_pages_are_sliced_from_one_name_ranking_and_one_translated_ranking(): void
    {
        $this->useMatchLimit(limit: 50);
        $this->cachedSearchPage(page: 1);
        $queries = $this->recordQueries();

        foreach (range(2, self::LAST_PAGE_CHECKED) as $page) {
            $this->cachedSearchPage(page: $page);
        }

        $rankingQueries = array_values(array_filter($queries->getArrayCopy(), fn (string $sql): bool => stripos($sql, self::KEYWORD) !== false));

        $this->assertCount(1, $rankingQueries);
        $this->assertStringContainsString('from `translations`', $rankingQueries[0]);
    }

    public function test_deep_storefront_keyword_pages_are_sliced_from_one_cached_ranking(): void
    {
        $this->useMatchLimit(limit: 50);
        $expectedIds = $this->nameMatchesByPriceDescending();
        $listedIds = $this->idsOf($this->storefrontPage(page: 1));
        $queries = $this->recordQueries();

        foreach (range(2, (int) ceil(self::NAME_MATCH_COUNT / self::PAGE_SIZE) + 1) as $page) {
            $listedIds = [...$listedIds, ...$this->idsOf($this->storefrontPage(page: $page))];
        }

        $this->assertSame($expectedIds, $listedIds);
        $this->assertNoQueryMatchesTheKeyword(queries: $queries->getArrayCopy());
    }

    private function assertNoQueryMatchesTheKeyword(array $queries): void
    {
        foreach ($queries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase(self::KEYWORD, $sql, 'A deep page ranked the matches again: '.$sql);
        }
    }

    private function nameMatchesByPriceDescending(): array
    {
        return DB::table('products')
            ->whereIn('id', $this->nameMatchIds)
            ->orderByDesc('unit_price')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function recordQueries(): ArrayObject
    {
        $queries = new ArrayObject;

        DB::listen(function (QueryExecuted $query) use ($queries): void {
            $queries->append($query->connection->getQueryGrammar()->substituteBindingsIntoRawSql($query->sql, $query->connection->prepareBindings($query->bindings)));
        });

        return $queries;
    }

    private function useMatchLimit(int $limit): void
    {
        config(['product.keyword_match_limit' => $limit, 'search.driver' => 'like']);
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    private function searchFilters(): array
    {
        return [
            ProductRetailService::FILTER_SEARCH => self::KEYWORD,
            ProductRetailService::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS => [],
            ProductRetailService::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS => [],
            ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => false,
        ];
    }

    private function cachedSearchPage(int $page): LengthAwarePaginator
    {
        return app(ProductRetailService::class)->getCachedSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: $this->searchFilters(),
            dataLimit: self::PAGE_SIZE,
            page: $page,
        );
    }

    private function searchPageRankedAlone(int $page): LengthAwarePaginator
    {
        return app(ProductRetailService::class)->getSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: $this->searchFilters(),
            dataLimit: self::PAGE_SIZE,
            page: $page,
        );
    }

    private function storefrontPage(int $page): LengthAwarePaginator
    {
        $service = app(ProductRetailService::class);

        return $service->getStorefrontList(
            filters: [
                ...$service->getStorefrontFilters([
                    ProductRetailService::FILTER_NAME => self::KEYWORD,
                    ProductRetailService::FILTER_SEARCH => self::KEYWORD,
                ]),
                ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH,
            ],
            sortBy: 'high-low',
            dataLimit: self::PAGE_SIZE,
            page: $page,
        );
    }

    private function idsOf(LengthAwarePaginator $page): array
    {
        return $page->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    private function seedFixtures(): void
    {
        foreach (range(1, self::NAME_MATCH_COUNT) as $position) {
            $this->nameMatchIds[] = $this->insertProduct(name: 'Lamp '.$position.' '.self::KEYWORD, unitPrice: 10 + $position * 3 % 11);
        }

        foreach (range(1, self::TRANSLATED_MATCH_COUNT) as $position) {
            $productId = $this->insertProduct(name: 'Bowl '.$position, unitPrice: 20 + $position);

            DB::table('translations')->insert([
                'translationable_type' => Product::class,
                'translationable_id' => $productId,
                'locale' => 'bn',
                'key' => 'name',
                'value' => self::KEYWORD.' বাটি '.$position,
            ]);
        }
    }

    private function insertProduct(string $name, int $unitPrice): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => $name,
            'slug' => self::SLUG_PREFIX.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'brand_id' => null,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => $unitPrice,
            'discounted_unit_price' => $unitPrice,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function removeFixtures(): void
    {
        $productIds = DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->pluck('id');

        DB::table('translations')->where('translationable_type', Product::class)->whereIn('translationable_id', $productIds)->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();
    }
}
