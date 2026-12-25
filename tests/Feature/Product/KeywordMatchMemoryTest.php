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
class KeywordMatchMemoryTest extends TestCase
{
    private const SLUG_PREFIX = 'kw-match-memory-';

    private const TAG_PREFIX = 'kwmatchmemory';

    private const KEYWORD = 'Qorvitrax';

    private const INSIDE_WORD_KEYWORD = 'orvitra';

    private const MATCH_LIMIT = 3;

    private const PAGE_SIZE = 2;

    private const TRANSLATED_KEYWORD = 'সোফাকোর্ভিট';

    private array $nameMatchIds = [];

    private int $taggedId = 0;

    private int $hiddenId = 0;

    private array $translatedOnlyIds = [];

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

    public static function keywordsReadThroughLike(): array
    {
        return [
            'like driver' => [self::KEYWORD, 'like'],
            'fulltext driver, keyword inside a word' => [self::INSIDE_WORD_KEYWORD, 'fulltext'],
        ];
    }

    #[DataProvider('keywordsReadThroughLike')]
    public function test_a_keyword_with_more_matches_than_the_limit_is_matched_in_sql_without_reading_its_ids(string $keyword, string $driver): void
    {
        $this->useMatchLimit(limit: self::MATCH_LIMIT, driver: $driver);
        $firstMatches = $this->firstMatchesInNameOrder();
        $queries = $this->recordQueries();

        $pages = [$this->searchPage(keyword: $keyword, page: 1), $this->searchPage(keyword: $keyword, page: 2)];
        $listedIds = [...$this->idsOf($pages[0]), ...$this->idsOf($pages[1])];

        $this->assertSame(self::MATCH_LIMIT, $pages[0]->total());
        $this->assertTrue($pages[0]->isTotalCapped());
        $this->assertCount(self::MATCH_LIMIT, $listedIds);
        $this->assertSame([], array_diff($listedIds, $firstMatches));
        $this->assertNotContains($this->hiddenId, $listedIds);
        $this->assertNoQueryReadsEveryMatchedId(queries: $queries->getArrayCopy());
        $this->assertNotEmpty(array_filter($queries->getArrayCopy(), fn (string $sql): bool => str_contains($sql, 'capped_matches')));
    }

    #[DataProvider('keywordsReadThroughLike')]
    public function test_a_keyword_list_above_the_limit_caps_the_first_matches_in_name_order(string $keyword, string $driver): void
    {
        $this->useMatchLimit(limit: self::MATCH_LIMIT, driver: $driver);

        $listedIds = [];

        foreach ([1, 2] as $page) {
            $listedIds = [...$listedIds, ...$this->idsOf($this->storefrontPage(keyword: $keyword, page: $page))];
        }

        $this->assertCount(self::MATCH_LIMIT, $listedIds);
        $this->assertSame([], array_diff($listedIds, $this->firstMatchesInNameOrder()));
    }

    #[DataProvider('keywordsReadThroughLike')]
    public function test_a_keyword_within_the_limit_lists_every_name_and_tag_match(string $keyword, string $driver): void
    {
        $this->useMatchLimit(limit: 50, driver: $driver);
        $queries = $this->recordQueries();

        $listedIds = [];

        foreach ([1, 2, 3, 4] as $page) {
            $listedIds = [...$listedIds, ...$this->idsOf($this->searchPage(keyword: $keyword, page: $page))];
        }

        $this->assertEqualsCanonicalizing([...$this->nameMatchIds, $this->taggedId], $listedIds);
        $this->assertSame([], array_filter($queries->getArrayCopy(), fn (string $sql): bool => str_contains($sql, 'capped_matches')));
    }

    public static function translatedMatchLimits(): array
    {
        return [
            'more translated matches than the limit' => [2],
            'translated matches within the limit' => [50],
        ];
    }

    #[DataProvider('translatedMatchLimits')]
    public function test_a_panel_search_finds_every_translated_name_match_without_a_placeholder_per_match(int $limit): void
    {
        $this->useMatchLimit(limit: $limit, driver: 'like');
        $queries = $this->recordQueries();

        $listedIds = app(ProductRetailService::class)
            ->getList(searchValue: self::TRANSLATED_KEYWORD, dataLimit: 'all')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing($this->translatedOnlyIds, $listedIds);

        if ($limit < count($this->translatedOnlyIds)) {
            $this->assertNoQueryReadsEveryTranslatedId(queries: $queries->getArrayCopy());
        }
    }

    private function assertNoQueryReadsEveryTranslatedId(array $queries): void
    {
        foreach (array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from `products`')) as $sql) {
            $listsEveryMatch = collect($this->translatedOnlyIds)->every(fn (int $id): bool => preg_match('/\b'.$id.'\b/', $sql) === 1);

            $this->assertFalse($listsEveryMatch, 'A query carried the whole translated id list: '.$sql);
        }
    }

    private function firstMatchesInNameOrder(): array
    {
        return DB::table('products')
            ->whereIn('id', [...$this->nameMatchIds, $this->taggedId])
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::MATCH_LIMIT + 1)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function assertNoQueryReadsEveryMatchedId(array $queries): void
    {
        foreach ($queries as $sql) {
            $listsEveryMatch = collect([...$this->nameMatchIds, $this->taggedId])
                ->every(fn (int $id): bool => preg_match('/\b'.$id.'\b/', $sql) === 1);

            $this->assertFalse($listsEveryMatch, 'A query carried the whole matched id list: '.$sql);
        }
    }

    private function recordQueries(): ArrayObject
    {
        $queries = new ArrayObject;

        DB::listen(function (QueryExecuted $query) use ($queries): void {
            $queries->append($query->connection->getQueryGrammar()->substituteBindingsIntoRawSql($query->sql, $query->connection->prepareBindings($query->bindings)));
        });

        return $queries;
    }

    private function useMatchLimit(int $limit, string $driver): void
    {
        config(['product.keyword_match_limit' => $limit, 'search.driver' => $driver]);
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    private function searchPage(string $keyword, int $page): LengthAwarePaginator
    {
        return app(ProductRetailService::class)->getCachedSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: [
                ProductRetailService::FILTER_SEARCH => $keyword,
                ProductRetailService::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS => [],
                ProductRetailService::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS => [],
                ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => false,
            ],
            dataLimit: self::PAGE_SIZE,
            page: $page,
        );
    }

    private function storefrontPage(string $keyword, int $page): LengthAwarePaginator
    {
        $service = app(ProductRetailService::class);

        return $service->getStorefrontList(
            filters: [
                ...$service->getStorefrontFilters([
                    ProductRetailService::FILTER_NAME => $keyword,
                    ProductRetailService::FILTER_SEARCH => $keyword,
                ]),
                ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH,
            ],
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
        foreach (['Zeta', 'Theta', 'Eta', 'Delta', 'Gamma', 'Beta'] as $prefix) {
            $this->nameMatchIds[] = $this->insertProduct(name: $prefix.' '.self::KEYWORD.' Lamp');
        }

        $this->hiddenId = $this->insertProduct(name: 'Alpha '.self::KEYWORD.' Hidden', attributes: ['status' => 0]);
        $this->taggedId = $this->insertProduct(name: 'Aardvark Ceramic Bowl');

        $tagId = DB::table('tags')->insertGetId(['tag' => self::TAG_PREFIX.' '.mb_strtolower(self::KEYWORD).' decor', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_tag')->insert(['product_id' => $this->taggedId, 'tag_id' => $tagId]);
        DB::table('product_tag')->insert(['product_id' => $this->hiddenId, 'tag_id' => $tagId]);

        foreach (['Sofa one', 'Sofa two', 'Sofa three'] as $name) {
            $productId = $this->insertProduct(name: $name.' '.self::TAG_PREFIX);
            $this->translatedOnlyIds[] = $productId;

            DB::table('translations')->insert([
                'translationable_type' => Product::class,
                'translationable_id' => $productId,
                'locale' => 'bn',
                'key' => 'name',
                'value' => self::TRANSLATED_KEYWORD.' '.$name,
            ]);
        }
    }

    private function insertProduct(string $name, array $attributes = []): int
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
            'unit_price' => 10,
            'discounted_unit_price' => 10,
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
            ...$attributes,
        ]);
    }

    private function removeFixtures(): void
    {
        $productIds = DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->pluck('id');

        DB::table('product_tag')->whereIn('product_id', $productIds)->delete();
        DB::table('translations')->where('translationable_type', Product::class)->whereIn('translationable_id', $productIds)->delete();
        DB::table('tags')->where('tag', 'like', self::TAG_PREFIX.'%')->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();
    }
}
