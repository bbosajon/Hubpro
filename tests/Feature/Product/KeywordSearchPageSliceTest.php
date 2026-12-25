<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\SkipsWithoutWindowFunctions;
use Tests\TestCase;

#[Group('serial')]
class KeywordSearchPageSliceTest extends TestCase
{
    private const PAGE_ID_STATEMENT_MARKER = 'NO_MERGE(products)';

    use SkipsWithoutWindowFunctions;

    private const SLUG_PREFIX = 'kw-page-slice-';

    private const TAG = 'quilbexware';

    private const SEARCH_PRIORITY_SETTING = 'searched_product_list_priority';

    private const PAGE_SIZE = 3;

    private const PRODUCTS = [
        'exact' => ['name' => 'Vexmora', 'price' => 40],
        'exact twin' => ['name' => 'Vexmora', 'price' => 15],
        'leading' => ['name' => 'Vexmora Lamp', 'price' => 25],
        'middle' => ['name' => 'Blue Vexmora Lamp', 'price' => 60],
        'trailing' => ['name' => 'Red Vexmora', 'price' => 5],
        'lower case' => ['name' => 'vexmora lowercase', 'price' => 33],
        'phrase' => ['name' => 'Vexmora Quilbex Mug', 'price' => 70],
        'reversed phrase' => ['name' => 'Quilbex Vexmora Cup', 'price' => 12],
        'second word only' => ['name' => 'Quilbex Plate', 'price' => 18],
        'tagged' => ['name' => 'Plain Ceramic Bowl', 'price' => 21],
        'out of stock' => ['name' => 'Vexmora Empty Shelf', 'price' => 9, 'current_stock' => 0],
        'inactive' => ['name' => 'Vexmora Hidden', 'price' => 30, 'status' => 0],
        'unapproved vendor' => ['name' => 'Vexmora Vendor Draft', 'price' => 30, 'added_by' => 'seller', 'user_id' => 987654321],
        'wholesale' => ['name' => 'Vexmora Wholesale Crate', 'price' => 30, 'business_module' => BusinessModule::WHOLESALE],
    ];

    private array $productIds = [];

    private mixed $originalSearchPriority = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalSearchPriority = DB::table('business_settings')->where('type', self::SEARCH_PRIORITY_SETTING)->value('value');

        $this->removeFixtures();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        $this->restoreSearchPriority();

        parent::tearDown();
    }

    public static function keywords(): array
    {
        return [
            'one word with many matches' => ['Vexmora'],
            'two words matching either word' => ['Vexmora Quilbex'],
            'word that also matches a tag' => ['Quilbex'],
        ];
    }

    public static function storefrontSorts(): array
    {
        return [
            'relevance' => [null],
            'latest' => [ProductRetailService::SORT_LATEST],
            'price low to high' => [ProductRetailService::SORT_PRICE_LOW_HIGH],
            'price high to low' => [ProductRetailService::SORT_PRICE_HIGH_LOW],
            'name a to z' => [ProductRetailService::SORT_NAME_A_TO_Z],
            'name z to a' => [ProductRetailService::SORT_NAME_Z_TO_A],
            'rating low to high' => [ProductRetailService::SORT_RATING_LOW_HIGH],
            'rating high to low' => [ProductRetailService::SORT_RATING_HIGH_LOW],
        ];
    }

    #[DataProvider('keywords')]
    public function test_storefront_fulltext_pages_match_the_like_pages(string $keyword): void
    {
        foreach (array_column(self::storefrontSorts(), 0) as $sortBy) {
            $this->assertSame(
                $this->storefrontPages(driver: 'like', keyword: $keyword, sortBy: $sortBy),
                $this->storefrontPages(driver: 'fulltext', keyword: $keyword, sortBy: $sortBy),
                "storefront {$keyword} sorted by ".($sortBy ?? 'relevance'),
            );
        }
    }

    #[DataProvider('keywords')]
    public function test_api_filter_fulltext_pages_match_the_like_pages(string $keyword): void
    {
        foreach ([null, ProductRetailService::SORT_LATEST, ProductRetailService::SORT_PRICE_LOW_HIGH, ProductRetailService::SORT_PRICE_HIGH_LOW, ProductRetailService::SORT_NAME_A_TO_Z, ProductRetailService::SORT_NAME_Z_TO_A] as $sortBy) {
            $this->assertSame(
                $this->filterPages(driver: 'like', keyword: $keyword, sortBy: $sortBy),
                $this->filterPages(driver: 'fulltext', keyword: $keyword, sortBy: $sortBy),
                "api filter {$keyword} sorted by ".($sortBy ?? 'relevance'),
            );
        }
    }

    public function test_search_pages_keep_relevance_order_and_skip_hidden_products(): void
    {
        $pages = $this->storefrontPages(driver: 'fulltext', keyword: 'Vexmora', sortBy: null);

        $this->assertSame(9, $pages['total']);
        $this->assertSame(
            $this->idsOf(['exact twin', 'exact', 'out of stock', 'leading', 'lower case', 'phrase', 'trailing', 'middle', 'reversed phrase']),
            $pages['ids'],
        );
    }

    public function test_search_priority_filters_and_ordering_survive_the_fulltext_page(): void
    {
        $this->putSearchPriority(['custom_sorting_status' => 1, 'sort_by' => 'a_to_z', 'out_of_stock_product' => 'hide', 'temporary_close_sorting' => 'desc']);

        foreach (['Vexmora', 'Quilbex'] as $keyword) {
            $storefront = $this->storefrontPages(driver: 'fulltext', keyword: $keyword, sortBy: null);

            $this->assertSame($this->storefrontPages(driver: 'like', keyword: $keyword, sortBy: null), $storefront, "storefront {$keyword}");
            $this->assertSame($this->filterPages(driver: 'like', keyword: $keyword, sortBy: null), $this->filterPages(driver: 'fulltext', keyword: $keyword, sortBy: null), "api filter {$keyword}");
            $this->assertNotContains($this->productIds['out of stock'], $storefront['ids']);
        }
    }

    public function test_a_server_without_window_functions_pages_search_results_with_a_separate_total(): void
    {
        $this->skipWithWindowFunctions();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $pages = $this->storefrontPages(driver: 'fulltext', keyword: 'Vexmora', sortBy: null);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame(9, $pages['total']);
        $this->assertSame(
            $this->idsOf(['exact twin', 'exact', 'out of stock', 'leading', 'lower case', 'phrase', 'trailing', 'middle', 'reversed phrase']),
            $pages['ids'],
        );
        $this->assertSame([], array_filter($queries, fn (string $query): bool => stripos($query, ' OVER (') !== false));
    }

    public function test_fulltext_page_reads_matches_and_visibility_in_one_statement(): void
    {
        $this->skipWithoutWindowFunctions();

        $queries = $this->pageQueries(fn () => $this->storefrontPages(driver: 'fulltext', keyword: 'Vexmora', sortBy: null, pages: 1));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('NO_MERGE(products)', $queries[0]);
        $this->assertStringContainsString('match (`name`) against (? in boolean mode)', $queries[0]);
        $this->assertSame(1, substr_count($queries[0], '`request_status` = ?'), 'the active scope is applied once');
        $this->assertStringNotContainsString((string) $this->productIds['exact'], $queries[0], 'matched ids are not sent back as a literal list');
    }

    public function test_api_filter_page_reads_matches_and_visibility_in_one_statement(): void
    {
        $this->skipWithoutWindowFunctions();

        $queries = $this->pageQueries(fn () => $this->filterPages(driver: 'fulltext', keyword: 'Vexmora', sortBy: null, pages: 1));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('match (`name`) against (? in boolean mode)', $queries[0]);
        $this->assertSame(1, substr_count($queries[0], '`request_status` = ?'), 'the active scope is applied once');
    }

    public function test_tag_matches_join_the_fulltext_matches_without_a_literal_id_list(): void
    {
        $this->skipWithoutWindowFunctions();

        $queries = $this->pageQueries(fn () => $this->storefrontPages(driver: 'fulltext', keyword: 'Quilbex', sortBy: null, pages: 1));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('`product_tag`', $queries[0]);
        $this->assertStringContainsString('match (`name`) against (? in boolean mode)', $queries[0]);
        $this->assertSame(1, substr_count($queries[0], '`request_status` = ?'), 'the active scope is applied once');
        $this->assertContains($this->productIds['tagged'], $this->storefrontPages(driver: 'fulltext', keyword: 'Quilbex', sortBy: null)['ids']);
    }

    private function storefrontPages(string $driver, string $keyword, ?string $sortBy, ?int $pages = null): array
    {
        config(['search.driver' => $driver]);
        AppCache::forgetAll();

        return $this->collectPages(fn (int $page): LengthAwarePaginator => app(ProductRetailService::class)->getStorefrontList(
            filters: [
                ...app(ProductRetailService::class)->getStorefrontFilters([
                    ProductRetailService::FILTER_NAME => $keyword,
                    ProductRetailService::FILTER_SEARCH => $keyword,
                ]),
                ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH,
            ],
            sortBy: $sortBy,
            dataLimit: self::PAGE_SIZE,
            page: $page,
        ), $pages);
    }

    private function filterPages(string $driver, string $keyword, ?string $sortBy, ?int $pages = null): array
    {
        config(['search.driver' => $driver]);
        AppCache::forgetAll();

        return $this->collectPages(fn (int $page): LengthAwarePaginator => app(ProductRetailService::class)->getSectionList(
            section: ProductRetailService::SECTION_FILTER,
            filters: [
                ProductRetailService::FILTER_SEARCH => $keyword,
                ProductRetailService::FILTER_SORT_BY => $sortBy,
                ProductRetailService::FILTER_BRAND_IDS => [],
                ProductRetailService::FILTER_CATEGORY_IDS => [],
                ProductRetailService::FILTER_SUB_CATEGORY_IDS => [],
                ProductRetailService::FILTER_SUB_SUB_CATEGORY_IDS => [],
            ],
            dataLimit: self::PAGE_SIZE,
            page: $page,
        ), $pages);
    }

    private function collectPages(callable $loadPage, ?int $pages): array
    {
        $first = $loadPage(1);
        $ids = $first->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        foreach (range(2, max(2, $pages ?? $first->lastPage())) as $page) {
            if ($page > ($pages ?? $first->lastPage())) {
                break;
            }

            $paginator = $loadPage($page);

            $this->assertSame($first->total(), $paginator->total(), "total on page {$page}");

            $ids = [...$ids, ...$paginator->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()];
        }

        return ['total' => $first->total(), 'ids' => $ids];
    }

    private function pageQueries(callable $search): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $search();

        $queries = array_column(DB::getQueryLog(), 'query');

        DB::disableQueryLog();

        return array_values(array_filter($queries, fn (string $query): bool => str_contains($query, self::PAGE_ID_STATEMENT_MARKER)));
    }

    private function idsOf(array $labels): array
    {
        return array_map(fn (string $label): int => $this->productIds[$label], $labels);
    }

    private function seedFixtures(): void
    {
        $createdAt = now()->subDays(count(self::PRODUCTS));

        foreach (self::PRODUCTS as $label => $product) {
            $createdAt = $createdAt->copy()->addDay();

            $this->productIds[$label] = DB::table('products')->insertGetId([
                'business_module' => $product['business_module'] ?? BusinessModule::RETAIL,
                'added_by' => $product['added_by'] ?? 'admin',
                'user_id' => $product['user_id'] ?? 1,
                'name' => $product['name'],
                'slug' => self::SLUG_PREFIX.str_replace(' ', '-', $label).'-'.uniqid(),
                'product_type' => 'physical',
                'category_ids' => json_encode([]),
                'category_id' => 0,
                'brand_id' => null,
                'unit' => 'pc',
                'images' => json_encode([]),
                'colors' => json_encode([]),
                'attributes' => json_encode([]),
                'choice_options' => json_encode([]),
                'unit_price' => $product['price'],
                'discounted_unit_price' => $product['price'],
                'discount' => 0,
                'discount_type' => 'flat',
                'tax' => 0,
                'current_stock' => $product['current_stock'] ?? 5,
                'minimum_order_qty' => 1,
                'shipping_cost' => 0,
                'status' => $product['status'] ?? 1,
                'request_status' => 1,
                'rating_avg' => fmod($product['price'], 5),
                'rating_count' => (int) $product['price'] % 3,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $tagId = DB::table('tags')->insertGetId(['tag' => self::TAG, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('product_tag')->insert(['product_id' => $this->productIds['tagged'], 'tag_id' => $tagId]);
    }

    private function removeFixtures(): void
    {
        $productIds = DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->pluck('id')->all();

        DB::table('product_tag')->whereIn('product_id', $productIds)->delete();
        DB::table('tags')->where('tag', self::TAG)->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();
    }

    private function putSearchPriority(array $priority): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => self::SEARCH_PRIORITY_SETTING], ['value' => json_encode($priority), 'updated_at' => now()]);

        forgetWebConfig();
    }

    private function restoreSearchPriority(): void
    {
        if ($this->originalSearchPriority === null) {
            DB::table('business_settings')->where('type', self::SEARCH_PRIORITY_SETTING)->delete();
        } else {
            DB::table('business_settings')->updateOrInsert(['type' => self::SEARCH_PRIORITY_SETTING], ['value' => $this->originalSearchPriority]);
        }

        forgetWebConfig();
    }
}
