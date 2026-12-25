<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Library\CappedTotalPaginator;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Concerns\SkipsWithoutWindowFunctions;
use Tests\TestCase;

#[Group('serial')]
class KeywordMatchLimitTest extends TestCase
{
    use SkipsWithoutWindowFunctions;

    private const SLUG_PREFIX = 'kw-match-limit-';

    private const KEYWORD = 'Zorvantel';

    private const VISIBLE_MATCHES = 6;

    private const PAGE_SIZE = 3;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const TRANSLATION_MARKER = 'kw-match-limit-translation';

    private const WISHLIST_CUSTOMER_ID = 987654321;

    private const TRANSLATED_KEYWORD = 'Qelmirast';

    private array $visibleIds = [];

    private int $unmatchedId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeFixtures();
        $this->seedFixtures();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();

        parent::tearDown();
    }

    public static function drivers(): array
    {
        return [
            'fulltext' => ['fulltext'],
            'like' => ['like'],
        ];
    }

    #[DataProvider('drivers')]
    public function test_a_keyword_with_more_matches_than_the_limit_pages_through_the_limit_and_marks_the_total_capped(string $driver): void
    {
        $this->useMatchLimit(limit: 4, driver: $driver);

        foreach (['storefront' => fn (int $page) => $this->storefrontPage($page), 'api filter' => fn (int $page) => $this->filterPage($page), 'api search' => fn (int $page) => $this->searchPage($page), 'api shop' => fn (int $page) => $this->shopPage($page)] as $list => $loadPage) {
            $pages = array_map($loadPage, [1, 2]);
            $ids = array_merge(...array_map(fn (LengthAwarePaginator $page): array => $this->idsOf($page), $pages));

            foreach ($pages as $page) {
                $this->assertInstanceOf(CappedTotalPaginator::class, $page, $list);
                $this->assertSame(4, $page->total(), $list);
                $this->assertTrue($page->isTotalCapped(), $list);
                $this->assertSame('4+', formatListTotal($page), $list);
            }

            $this->assertCount(4, $ids, $list);
            $this->assertSame($ids, array_values(array_unique($ids)), $list);
            $this->assertSame([], array_diff($ids, $this->visibleIds), $list);
            $this->assertSame([], $this->idsOf($loadPage(3)), $list);
        }
    }

    #[DataProvider('drivers')]
    public function test_a_keyword_at_the_limit_keeps_its_exact_total_and_every_match(string $driver): void
    {
        $this->useMatchLimit(limit: self::VISIBLE_MATCHES, driver: $driver);

        foreach (['storefront' => fn (int $page) => $this->storefrontPage($page), 'api filter' => fn (int $page) => $this->filterPage($page), 'api search' => fn (int $page) => $this->searchPage($page), 'api shop' => fn (int $page) => $this->shopPage($page)] as $list => $loadPage) {
            $first = $loadPage(1);
            $ids = [...$this->idsOf($first), ...$this->idsOf($loadPage(2))];

            $this->assertSame(self::VISIBLE_MATCHES, $first->total(), $list);
            $this->assertFalse($first->isTotalCapped(), $list);
            $this->assertSame((string) self::VISIBLE_MATCHES, formatListTotal($first), $list);
            $this->assertEqualsCanonicalizing($this->visibleIds, $ids, $list);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_default_storefront_shows_the_capped_total(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        $this->bootTheme(self::DEFAULT_THEME);

        $this->get($this->keywordListUrl())->assertOk()->assertSee('<span class="view-page-item-count clearance-sale-count fs-14-mobile">4+</span>', false);
        $this->getJson($this->keywordListUrl(), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJsonPath('total_product', '4+');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_aster_keyword_list_sends_the_capped_total(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        $this->bootTheme(self::ASTER_THEME);

        $this->get($this->keywordListUrl())->assertOk();
        $this->getJson($this->keywordListUrl(), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJsonPath('total_product', '4+');
    }

    public function test_the_api_search_responses_flag_the_capped_total(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');

        $this->postJson('api/v6/products/filter', ['search' => base64_encode(self::KEYWORD)])
            ->assertOk()
            ->assertJsonPath('content.pagination.total', 4)
            ->assertJsonPath('content.is_total_capped', true);

        $this->getJson('api/v6/products/search?name='.self::KEYWORD)
            ->assertOk()
            ->assertJsonPath('content.pagination.total', 4)
            ->assertJsonPath('content.is_total_capped', true);

        $this->getJson('api/v6/products/suggestions?name='.self::KEYWORD)
            ->assertOk()
            ->assertJsonPath('content.pagination.total', 4)
            ->assertJsonPath('content.is_total_capped', true);

        $inHouseShopSlug = DB::table('shops')->where('author_type', 'admin')->value('slug');

        if ($inHouseShopSlug !== null) {
            $this->getJson('api/v6/shops/'.$inHouseShopSlug.'/products?search='.self::KEYWORD)
                ->assertOk()
                ->assertJsonPath('content.pagination.total', 4)
                ->assertJsonPath('content.is_total_capped', true);
        }

        $this->getJson('api/v6/products/search?name=Plainbowlqx')
            ->assertOk()
            ->assertJsonPath('content.is_total_capped', false);
    }

    public function test_keyword_rating_counts_read_only_the_matches_the_list_ranks(): void
    {
        $this->useMatchLimit(limit: 100, driver: 'fulltext');
        $this->assertSame(self::VISIBLE_MATCHES, array_sum($this->keywordRatingCounts()));

        $this->useMatchLimit(limit: 2, driver: 'fulltext');
        $this->assertSame(3, array_sum($this->keywordRatingCounts()));
    }

    public function test_an_aster_keyword_list_hands_its_rating_counts_to_the_rating_facet(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        $filters = [ProductRetailService::FILTER_NAME => self::KEYWORD, ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH];
        $standaloneCounts = app(ProductRetailService::class)->getStorefrontRatingCounts(filters: $filters);

        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        $service = app(ProductRetailService::class);
        $service->getStorefrontList(filters: $filters, dataLimit: self::PAGE_SIZE, isRatingCounted: true);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $listedCounts = $service->getStorefrontRatingCounts(filters: $filters);
        $ratingQueries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_contains($query, 'rating_bucket'));
        DB::disableQueryLog();

        $this->assertSame($standaloneCounts, $listedCounts);
        $this->assertSame(5, $listedCounts['rating_4']);
        $this->assertSame([], $ratingQueries);
    }

    public function test_a_search_page_past_the_limit_stays_capped_instead_of_falling_back_to_translated_names(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        DB::table('translations')->insert([
            'translationable_type' => Product::class,
            'translationable_id' => $this->unmatchedId,
            'locale' => 'bn',
            'key' => 'name',
            'value' => self::KEYWORD.' '.self::TRANSLATION_MARKER,
        ]);

        $pastLimit = $this->searchPage(3);

        $this->assertSame([], $this->idsOf($pastLimit));
        $this->assertSame(4, $pastLimit->total());
        $this->assertTrue($pastLimit->isTotalCapped());
    }

    public function test_the_header_search_ranks_only_matches_within_the_limit(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        $service = app(ProductRetailService::class);

        $pages = array_map(
            fn (int $page): array => array_map(fn (Product $product): int => (int) $product->id, $service->searchForStorefront(keyword: self::KEYWORD, limit: self::PAGE_SIZE, page: $page)),
            [1, 2, 3],
        );

        $this->assertCount(self::PAGE_SIZE, $pages[0]);
        $this->assertCount(1, $pages[1]);
        $this->assertSame([], $pages[2]);
        $this->assertSame([], array_diff([...$pages[0], ...$pages[1]], $this->visibleIds));
    }

    public function test_the_shop_search_matches_whole_words_through_the_fulltext_index_and_falls_back_to_like_inside_words(): void
    {
        $this->skipWithoutWindowFunctions();

        $this->useMatchLimit(limit: 100, driver: 'fulltext');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $wordMatches = $this->idsOf($this->shopPage(page: 1, keyword: self::KEYWORD.' Lamp', perPage: 10));
        $wordQueries = array_column(DB::getQueryLog(), 'query');
        DB::flushQueryLog();
        $insideWordMatches = $this->idsOf($this->shopPage(page: 1, keyword: 'orvante', perPage: 10));
        $insideWordQueries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertEqualsCanonicalizing($this->visibleIds, $wordMatches);
        $this->assertNotSame([], array_filter($wordQueries, fn (string $query): bool => str_contains($query, 'COUNT(*) OVER ()') && str_contains($query, 'match (`name`) against')));
        $this->assertEqualsCanonicalizing($this->visibleIds, $insideWordMatches);
        $this->assertNotSame([], array_filter($insideWordQueries, fn (string $query): bool => str_contains($query, 'COUNT(*) OVER ()') && str_contains($query, '`name` like ?')));
    }

    public function test_clearance_keyword_lists_page_through_the_limit_and_mark_the_total_capped(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        $clearanceFilters = [
            ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_CLEARANCE_SALE,
            ProductRetailService::FILTER_CLEARANCE_PRODUCT_IDS => $this->visibleIds,
        ];

        foreach (['api filter' => ProductRetailService::SECTION_FILTER, 'api shop' => ProductRetailService::SECTION_SHOP] as $list => $section) {
            $pages = array_map(fn (int $page): LengthAwarePaginator => app(ProductRetailService::class)->getSectionList(
                section: $section,
                filters: [
                    ProductRetailService::FILTER_SEARCH => self::KEYWORD,
                    ProductRetailService::FILTER_ADDED_BY => ProductRetailService::ADDED_BY_ADMIN,
                    ProductRetailService::FILTER_BRAND_IDS => [],
                    ProductRetailService::FILTER_CATEGORY_IDS => [],
                    ...$clearanceFilters,
                ],
                dataLimit: self::PAGE_SIZE,
                page: $page,
            ), [1, 2, 3]);
            $ids = [...$this->idsOf($pages[0]), ...$this->idsOf($pages[1])];

            $this->assertInstanceOf(CappedTotalPaginator::class, $pages[0], $list);
            $this->assertSame(4, $pages[0]->total(), $list);
            $this->assertTrue($pages[0]->isTotalCapped(), $list);
            $this->assertCount(4, array_unique($ids), $list);
            $this->assertSame([], array_diff($ids, $this->visibleIds), $list);
            $this->assertSame([], $this->idsOf($pages[2]), $list);
        }
    }

    public function test_a_keyword_list_sorted_by_a_computed_column_ranks_only_the_capped_rows(): void
    {
        $this->skipWithoutWindowFunctions();

        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        config(['product.sort_source' => 'computed']);
        DB::table('wishlists')->insert(array_map(fn (int $productId): array => [
            'customer_id' => self::WISHLIST_CUSTOMER_ID,
            'product_id' => $productId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $this->visibleIds));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $list = app(ProductRetailService::class)->getStorefrontList(
            filters: [
                ProductRetailService::FILTER_NAME => self::KEYWORD,
                ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_MOST_FAVORITE,
            ],
            dataLimit: self::PAGE_SIZE,
        );
        $pageQueries = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_contains($query, 'NO_MERGE(products)')));
        DB::disableQueryLog();

        $this->assertSame(4, $list->total());
        $this->assertTrue($list->isTotalCapped());
        $this->assertCount(1, $pageQueries);
        $this->assertStringContainsString('wish_list_count', $pageQueries[0]);
        $this->assertStringContainsString('limit 5', $pageQueries[0]);
        $this->assertSame([], array_diff($this->idsOf($list), $this->visibleIds));
    }

    public function test_translated_name_searches_page_through_the_limit(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        DB::table('translations')->insert(array_map(fn (int $productId): array => [
            'translationable_type' => Product::class,
            'translationable_id' => $productId,
            'locale' => 'bn',
            'key' => 'name',
            'value' => self::TRANSLATED_KEYWORD.' '.self::TRANSLATION_MARKER,
        ], $this->visibleIds));

        $sectionPages = array_map(fn (int $page): LengthAwarePaginator => app(ProductRetailService::class)->getCachedSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: [
                ProductRetailService::FILTER_SEARCH => self::TRANSLATED_KEYWORD,
                ProductRetailService::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS => [],
                ProductRetailService::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS => [],
                ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => true,
            ],
            dataLimit: self::PAGE_SIZE,
            page: $page,
        ), [1, 2, 3]);
        $sectionIds = [...$this->idsOf($sectionPages[0]), ...$this->idsOf($sectionPages[1])];

        $this->assertSame(4, $sectionPages[0]->total());
        $this->assertTrue($sectionPages[0]->isTotalCapped());
        $this->assertCount(4, array_unique($sectionIds));
        $this->assertSame([], array_diff($sectionIds, $this->visibleIds));
        $this->assertSame([], $this->idsOf($sectionPages[2]));

        $headerPages = array_map(
            fn (int $page): array => array_map(fn (Product $product): int => (int) $product->id, app(ProductRetailService::class)->searchForStorefront(keyword: self::TRANSLATED_KEYWORD, limit: self::PAGE_SIZE, page: $page)),
            [1, 2, 3],
        );

        $this->assertCount(self::PAGE_SIZE, $headerPages[0]);
        $this->assertCount(1, $headerPages[1]);
        $this->assertSame([], $headerPages[2]);
        $this->assertSame([], array_diff([...$headerPages[0], ...$headerPages[1]], $this->visibleIds));
    }

    public function test_asking_for_every_keyword_match_returns_at_most_the_limit(): void
    {
        $this->useMatchLimit(limit: 4, driver: 'fulltext');
        $sections = [
            ProductRetailService::SECTION_SEARCH => [
                ProductRetailService::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS => [],
                ProductRetailService::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS => [],
                ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => false,
            ],
            ProductRetailService::SECTION_FILTER => [
                ProductRetailService::FILTER_BRAND_IDS => [],
                ProductRetailService::FILTER_CATEGORY_IDS => [],
            ],
            ProductRetailService::SECTION_SHOP => [ProductRetailService::FILTER_ADDED_BY => ProductRetailService::ADDED_BY_ADMIN],
        ];

        foreach ($sections as $section => $filters) {
            $matches = app(ProductRetailService::class)->getSectionList(
                section: $section,
                filters: [ProductRetailService::FILTER_SEARCH => self::KEYWORD, ...$filters],
                dataLimit: 'all',
            );
            $ids = $matches->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            $this->assertCount(4, $ids, $section);
            $this->assertSame([], array_diff($ids, $this->visibleIds), $section);
        }
    }

    public function test_a_list_without_a_keyword_keeps_its_exact_total_above_the_limit(): void
    {
        $this->useMatchLimit(limit: 1000000, driver: 'fulltext');
        $exactTotal = app(ProductRetailService::class)->getStorefrontList(dataLimit: self::PAGE_SIZE)->total();

        $this->useMatchLimit(limit: 2, driver: 'fulltext');
        $list = app(ProductRetailService::class)->getStorefrontList(dataLimit: self::PAGE_SIZE);

        $this->assertGreaterThan(2, $exactTotal);
        $this->assertSame($exactTotal, $list->total());
        $this->assertFalse($list->isTotalCapped());
        $this->assertSame((string) $exactTotal, formatListTotal($list));
    }

    private function useMatchLimit(int $limit, string $driver): void
    {
        config(['product.keyword_match_limit' => $limit, 'search.driver' => $driver]);
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    private function keywordListUrl(): string
    {
        return route('products', [ProductRetailService::FILTER_NAME => self::KEYWORD, ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH]);
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function storefrontPage(int $page): LengthAwarePaginator
    {
        return app(ProductRetailService::class)->getStorefrontList(
            filters: [
                ...app(ProductRetailService::class)->getStorefrontFilters([
                    ProductRetailService::FILTER_NAME => self::KEYWORD,
                    ProductRetailService::FILTER_SEARCH => self::KEYWORD,
                ]),
                ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH,
            ],
            dataLimit: self::PAGE_SIZE,
            page: $page,
        );
    }

    private function filterPage(int $page): LengthAwarePaginator
    {
        return app(ProductRetailService::class)->getSectionList(
            section: ProductRetailService::SECTION_FILTER,
            filters: [
                ProductRetailService::FILTER_SEARCH => self::KEYWORD,
                ProductRetailService::FILTER_BRAND_IDS => [],
                ProductRetailService::FILTER_CATEGORY_IDS => [],
                ProductRetailService::FILTER_SUB_CATEGORY_IDS => [],
                ProductRetailService::FILTER_SUB_SUB_CATEGORY_IDS => [],
            ],
            dataLimit: self::PAGE_SIZE,
            page: $page,
        );
    }

    private function searchPage(int $page): LengthAwarePaginator
    {
        return app(ProductRetailService::class)->getCachedSectionList(
            section: ProductRetailService::SECTION_SEARCH,
            filters: [
                ProductRetailService::FILTER_SEARCH => self::KEYWORD,
                ProductRetailService::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS => [],
                ProductRetailService::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS => [],
                ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => false,
            ],
            dataLimit: self::PAGE_SIZE,
            page: $page,
        );
    }

    private function shopPage(int $page, string $keyword = self::KEYWORD, int $perPage = self::PAGE_SIZE): LengthAwarePaginator
    {
        return app(ProductRetailService::class)->getSectionList(
            section: ProductRetailService::SECTION_SHOP,
            filters: [
                ProductRetailService::FILTER_SEARCH => $keyword,
                ProductRetailService::FILTER_ADDED_BY => ProductRetailService::ADDED_BY_ADMIN,
            ],
            dataLimit: $perPage,
            page: $page,
        );
    }

    private function keywordRatingCounts(): array
    {
        return app(ProductRetailService::class)->getStorefrontRatingCounts(filters: [
            ProductRetailService::FILTER_NAME => self::KEYWORD,
            ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH,
        ]);
    }

    private function idsOf(LengthAwarePaginator $page): array
    {
        return $page->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    private function seedFixtures(): void
    {
        foreach (range(1, self::VISIBLE_MATCHES) as $position) {
            $this->visibleIds[] = $this->insertProduct(name: self::KEYWORD.' Lamp '.$position);
        }

        $this->insertProduct(name: self::KEYWORD.' Hidden', attributes: ['status' => 0]);
        $this->unmatchedId = $this->insertProduct(name: 'Plainbowlqx');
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
            'rating_avg' => 4.5,
            'rating_count' => 2,
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);
    }

    private function removeFixtures(): void
    {
        DB::table('wishlists')->where('customer_id', self::WISHLIST_CUSTOMER_ID)->delete();
        DB::table('translations')->where('value', 'like', '%'.self::TRANSLATION_MARKER)->delete();
        DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->delete();
    }
}
