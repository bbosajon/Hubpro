<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class WebCataloguePagesCacheTest extends TestCase
{
    use DatabaseTransactions;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const UNKNOWN_OFFER_TYPE = 'not-a-real-offer';

    private const UNKNOWN_FLASH_DEAL_IDS = [999999901, 999999902];

    private const FACET_TABLES = [
        'categories',
        'brands',
        'authors',
        'publishing_houses',
        'flash_deals',
        'flash_deal_products',
        'digital_product_authors',
        'digital_product_publishing_houses',
    ];

    private const WARM_PRODUCT_DETAIL_QUERIES = 48;

    /**
     * @var array<string, string>
     */
    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_warm_list_page_runs_no_facet_queries(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);

        $this->get(route('products'))->assertOk();

        $this->assertSame([], $this->facetQueries(fn () => $this->get(route('products'))->assertOk()));
    }

    public function test_warm_filter_ajax_call_runs_no_facet_queries(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);

        $filterRequest = fn () => $this->post(
            route('products.filter'),
            [
                ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_FEATURED_DEAL,
                ProductRetailService::FILTER_PUBLISHING_HOUSE_ID => 0,
                ProductRetailService::FILTER_AUTHOR_ID => 0,
            ],
            ['X-Requested-With' => 'XMLHttpRequest'],
        )->assertOk();

        $filterRequest();

        $this->assertSame([], $this->facetQueries($filterRequest));
    }

    public function test_unknown_flash_deal_ids_share_the_no_deal_facet_entry(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);

        [$firstUnknownId, $secondUnknownId] = self::UNKNOWN_FLASH_DEAL_IDS;

        $this->get($this->flashDealListUrl($firstUnknownId))->assertOk();

        $this->assertSame([], $this->facetQueries(fn () => $this->get($this->flashDealListUrl($secondUnknownId))->assertOk()));
    }

    public function test_unknown_offer_type_reuses_the_default_facet_key(): void
    {
        $categoryService = $this->app->make(CategoryService::class);
        $brandService = $this->app->make(BrandService::class);

        $defaultCategories = $categoryService->getCachedFacetTree();
        $defaultBrands = $brandService->getCachedFacetList();

        $unknownOfferResults = [];
        $queries = $this->queries(function () use ($categoryService, $brandService, &$unknownOfferResults): void {
            $unknownOfferResults = [
                $categoryService->getCachedFacetTree(offerType: self::UNKNOWN_OFFER_TYPE),
                $brandService->getCachedFacetList(offerType: self::UNKNOWN_OFFER_TYPE),
            ];
        });

        $this->assertSame([], $queries);
        $this->assertSame($defaultCategories->pluck('id')->all(), $unknownOfferResults[0]->pluck('id')->all());
        $this->assertSame($defaultBrands->pluck('id')->all(), $unknownOfferResults[1]->pluck('id')->all());
    }

    public function test_warm_product_detail_runs_the_recorded_query_count(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $product = $this->retailProduct();

        $this->get(route('product', $product->slug))->assertOk();

        $warmQueries = $this->queries(fn () => $this->get(route('product', $product->slug))->assertOk());

        $this->assertCount(self::WARM_PRODUCT_DETAIL_QUERIES, $warmQueries);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_default_theme_renders_list_and_detail(): void
    {
        $this->assertListAndDetailRender(self::DEFAULT_THEME);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_theme_aster_renders_list_and_detail(): void
    {
        $this->assertListAndDetailRender(self::ASTER_THEME);
    }

    private function assertListAndDetailRender(string $theme): void
    {
        $this->bootTheme($theme);
        $product = $this->retailProduct();

        foreach ([route('products'), route('products'), route('product', $product->slug), route('product', $product->slug)] as $url) {
            $this->get($url)->assertOk();
        }
    }

    private function flashDealListUrl(int $flashDealId): string
    {
        return route('products', [
            ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_FLASH_DEALS,
            ProductRetailService::FILTER_FLASH_DEALS_ID => $flashDealId,
        ]);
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

    private function retailProduct(): Product
    {
        $product = Product::query()->active()->businessModule(BusinessModule::RETAIL)->whereNotNull('slug')->orderBy('id')->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail product.');
        }

        return $product;
    }

    /**
     * @return array<int, string>
     */
    private function facetQueries(Closure $callback): array
    {
        return array_values(array_filter(
            $this->queries($callback),
            fn (string $sql): bool => in_array($this->getMainTable($sql), self::FACET_TABLES, true)
                && ! $this->isRelationEagerLoad($sql),
        ));
    }

    private function getMainTable(string $sql): ?string
    {
        $depth = 0;
        $length = strlen($sql);

        for ($position = 0; $position < $length; $position++) {
            $character = $sql[$position];

            if ($character === '(') {
                $depth++;
            } elseif ($character === ')') {
                $depth--;
            } elseif ($depth === 0 && preg_match('/\G from [`"]?(\w+)[`"]?/i', $sql, $match, 0, $position) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    private function isRelationEagerLoad(string $sql): bool
    {
        return preg_match('/^select \* from `(\w+)` where `\1`\.`(id|product_id)` in \(/i', $sql) === 1;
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

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{new-messages,messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
