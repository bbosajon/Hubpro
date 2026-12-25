<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Attribute;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Enums\CampaignShopStatus;
use Modules\Wholesale\app\Http\Controllers\Web\Products\CategoryController as WebCategoryController;
use Modules\Wholesale\app\Http\Resources\V6\Customer\AttributeResource;
use Modules\Wholesale\app\Http\Resources\V6\Customer\BannerResource;
use Modules\Wholesale\app\Http\Resources\V6\Customer\BrandResource;
use Modules\Wholesale\app\Http\Resources\V6\Customer\CategoryResource;
use Modules\Wholesale\app\Models\Campaign;
use Modules\Wholesale\app\Models\CampaignShop;
use Modules\Wholesale\app\Models\CampaignShopProduct;
use Modules\Wholesale\app\Services\AttributeService;
use Modules\Wholesale\app\Services\BannerService;
use Modules\Wholesale\app\Services\BrandService;
use Modules\Wholesale\app\Services\CategoryService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Cache\Concerns\PhaseSevenBaselines;
use Tests\Feature\Cache\Concerns\PinsBaselineScheduleWindows;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class WholesaleCatalogueApiCacheTest extends TestCase
{
    use DatabaseTransactions;
    use PhaseSevenBaselines;
    use PinsActiveLanguages;
    use PinsBaselineScheduleWindows;
    use RequiresWholesaleAddon;

    private const LOCALES = ['en', 'ar'];

    private const VOLATILE_KEYS = ['created_at', 'updated_at', '_volatile_fields_stripped'];

    private const CAMPAIGNS_URI = 'api/v6/wholesale/campaigns';

    private const RETAIL_WARM_URIS = ['api/v6/attributes', 'api/v6/categories?limit=all', 'api/v6/banners', 'api/v6/brands'];

    private const WHOLESALE_LIST_TABLES = [
        'api/v6/wholesale/brands?sort_by=priority&limit=all' => 'brands',
        'api/v6/wholesale/attributes?limit=all' => 'attributes',
        'api/v6/wholesale/banners?limit=all' => 'banners',
        'api/v6/wholesale/categories?limit=all' => 'categories',
        'api/v6/wholesale/campaigns?limit=100' => 'campaigns',
    ];

    private const OLD_HERO_SEARCH_CATEGORY_QUERY = 'order by `priority` asc limit 20 offset 0';

    private const OLD_HOME_SECTION_CATEGORY_QUERY = 'and `home_status` = ? order by `id` asc';

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetAll();
    }

    public static function cachedEndpoints(): array
    {
        $endpoints = [
            'brands by priority' => ['api/v6/wholesale/brands?sort_by=priority', 'brands', ['sort_by' => 'priority', 'limit' => 25, 'offset' => 1]],
            'brands by priority page two' => ['api/v6/wholesale/brands?sort_by=priority&limit=3&offset=2', 'brands', ['sort_by' => 'priority', 'limit' => 3, 'offset' => 2]],
            'attributes' => ['api/v6/wholesale/attributes', 'attributes', ['sort_by' => AttributeService::SORT_LATEST, 'limit' => 25, 'offset' => 1]],
            'attributes all by name' => ['api/v6/wholesale/attributes?sort_by=a-z&limit=all', 'attributes', ['sort_by' => AttributeService::SORT_NAME_ASC, 'limit' => 'all', 'offset' => 1]],
            'attributes page two' => ['api/v6/wholesale/attributes?limit=5&offset=2', 'attributes', ['sort_by' => AttributeService::SORT_LATEST, 'limit' => 5, 'offset' => 2]],
            'banners' => ['api/v6/wholesale/banners', 'banners', ['banner_type' => null, 'limit' => 25, 'offset' => 1]],
            'banners page two' => ['api/v6/wholesale/banners?limit=2&offset=2', 'banners', ['banner_type' => null, 'limit' => 2, 'offset' => 2]],
            'main banners' => ['api/v6/wholesale/banners?banner_type=Main%20Banner', 'banners', ['banner_type' => 'Main Banner', 'limit' => 25, 'offset' => 1]],
            'categories' => ['api/v6/wholesale/categories', 'categories', ['sort_by' => CategoryService::SORT_PRIORITY, 'limit' => 25, 'offset' => 1, 'position' => CategoryService::POSITION_CATEGORY]],
            'categories all by name' => ['api/v6/wholesale/categories?sort_by=a-z&limit=all', 'categories', ['sort_by' => CategoryService::SORT_NAME_ASC, 'limit' => 'all', 'offset' => 1, 'position' => CategoryService::POSITION_CATEGORY]],
            'sub categories' => ['api/v6/wholesale/categories/sub-categories/{parent}', 'categories', ['sort_by' => CategoryService::SORT_PRIORITY, 'limit' => 25, 'offset' => 1, 'position' => CategoryService::POSITION_SUB_CATEGORY]],
            'sub categories page two' => ['api/v6/wholesale/categories/sub-categories/{parent}?limit=3&offset=2', 'categories', ['sort_by' => CategoryService::SORT_PRIORITY, 'limit' => 3, 'offset' => 2, 'position' => CategoryService::POSITION_SUB_CATEGORY]],
        ];

        $cases = [];

        foreach ($endpoints as $name => $endpoint) {
            foreach (self::LOCALES as $locale) {
                $cases[$name.' '.$locale] = [...$endpoint, $locale];
            }
        }

        return $cases;
    }

    #[DataProvider('cachedEndpoints')]
    public function test_cold_and_warm_responses_equal_the_uncached_service_result(string $uri, string $entity, array $args, string $locale): void
    {
        $parentId = $this->subCategoryParentId();
        $uri = str_replace('{parent}', (string) $parentId, $uri);

        $expected = useContentLanguage($locale, fn (): array => $this->uncachedContent(entity: $entity, args: [...$args, 'parent_id' => $parentId]));

        foreach (['cold', 'warm'] as $pass) {
            $content = $this->normalize($this->getJson($uri, ['lang' => $locale])->assertOk()->json('content'));

            $this->assertSame($expected['data'], $content['data'], "{$pass} {$locale} {$uri}: data");
            $this->assertSame($expected['pagination'], $content['pagination'], "{$pass} {$locale} {$uri}: pagination");
        }
    }

    public function test_campaign_list_equals_the_phase_seven_baseline_in_english_and_arabic(): void
    {
        $this->pinScheduleWindowsAsRecorded();
        $this->activateLanguages(codes: self::LOCALES);

        foreach (self::LOCALES as $locale) {
            $expected = $this->campaignBaseline(locale: $locale);
            $pageTwo = array_slice($expected['content']['data'], 5, 5);

            foreach (['cold', 'warm'] as $pass) {
                $this->assertSame($expected, $this->normalize($this->getJson(self::CAMPAIGNS_URI, ['lang' => $locale])->assertOk()->json()), "{$pass} {$locale}");

                $paged = $this->normalize($this->getJson(self::CAMPAIGNS_URI.'?limit=5&offset=2', ['lang' => $locale])->assertOk()->json('content'));

                $this->assertSame($pageTwo, $paged['data'], "{$pass} {$locale}: page two");
                $this->assertSame(['current_page' => 2, 'per_page' => 5, 'total' => count($expected['content']['data'])], array_intersect_key($paged['pagination'], array_flip(['current_page', 'per_page', 'total'])));
            }
        }
    }

    public function test_no_retail_row_appears_in_any_wholesale_list_after_the_retail_lists_are_cached(): void
    {
        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $businessModule) {
            $this->createCatalogueRows(businessModule: $businessModule);
        }

        $this->createRunningCampaign();

        foreach (self::RETAIL_WARM_URIS as $retailUri) {
            $this->getJson($retailUri)->assertOk();
        }

        foreach (self::WHOLESALE_LIST_TABLES as $uri => $table) {
            foreach (['cold', 'warm'] as $pass) {
                $ids = array_column($this->getJson($uri)->assertOk()->json('content.data'), 'id');

                $this->assertNotEmpty($ids, "{$pass} {$uri} returned no rows");
                $this->assertSame(
                    [BusinessModule::WHOLESALE],
                    DB::table($table)->whereIn('id', $ids)->distinct()->pluck('business_module')->all(),
                    "{$pass} {$uri} leaked a row from another business module",
                );
                $this->assertCount(count($ids), array_unique($ids));
            }
        }
    }

    #[RunInSeparateProcess]
    public function test_default_theme_wholesale_home_renders_warm_from_the_cached_category_lists(): void
    {
        $this->assertWholesaleHomeServedFromCache(theme: 'default');
    }

    #[RunInSeparateProcess]
    public function test_theme_aster_wholesale_home_renders_warm_from_the_cached_category_lists(): void
    {
        $this->assertWholesaleHomeServedFromCache(theme: 'theme_aster');
    }

    private function assertWholesaleHomeServedFromCache(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $cold = $this->get(route('wholesale.products.index'))->assertOk();
        $coldQueries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $warm = $this->get(route('wholesale.products.index'))->assertOk();
        $warmQueries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertLessThan(count($coldQueries), count($warmQueries));
        $this->assertSame(0, $this->countQueriesContaining(queries: $warmQueries, fragment: self::OLD_HERO_SEARCH_CATEGORY_QUERY));
        $this->assertSame(0, $this->countQueriesContaining(queries: $warmQueries, fragment: self::OLD_HOME_SECTION_CATEGORY_QUERY));

        $categoryService = $this->app->make(CategoryService::class);

        $expectedHeroCategoryIds = $categoryService->getList(
            dataLimit: WebCategoryController::OPTION_LIMIT,
            sortBy: CategoryService::SORT_PRIORITY,
            position: CategoryService::POSITION_CATEGORY,
        )->getCollection()->pluck('id')->all();

        $homeCategoryIds = $categoryService->getList(
            dataLimit: 'all',
            filters: [CategoryService::STATUS_TYPE_HOME => true],
            sortBy: CategoryService::SORT_OLDEST_ID,
            position: CategoryService::POSITION_CATEGORY,
        )->pluck('id')->all();

        $categoriesWithProducts = $this->app->make(ProductWholesaleService::class)
            ->getCachedActiveListGroupedByCategory(categoryIds: $homeCategoryIds, limitPerCategory: 6)
            ->keys()
            ->all();

        $expectedSectionIds = array_values(array_filter($homeCategoryIds, fn (int $id): bool => in_array($id, $categoriesWithProducts)));
        $sectionsPerPage = max(1, (int) config('storefront.home_category_sections_per_page'));

        foreach (['cold' => $cold, 'warm' => $warm] as $pass => $response) {
            $data = $this->viewData(response: $response);

            $this->assertSame($expectedHeroCategoryIds, $data['heroSearch']['categories']->pluck('id')->all(), "{$theme} {$pass}: hero search categories");
            $this->assertSame(array_slice($expectedSectionIds, 0, $sectionsPerPage), array_column($data['homeCategorySections'], 'id'), "{$theme} {$pass}: home category sections");
            $this->assertSame(max(0, count($expectedSectionIds) - $sectionsPerPage), array_sum($data['homeCategorySectionsRemainingPages']), "{$theme} {$pass}: reserved home category sections");

            $sectionProductIds = collect($data['homeCategorySections'])->flatMap(fn (array $section) => $section['products']->pluck('id'))->all();

            if ($sectionProductIds !== []) {
                $this->assertSame([BusinessModule::WHOLESALE], DB::table('products')->whereIn('id', $sectionProductIds)->distinct()->pluck('business_module')->all());
            }
        }
    }

    private function uncachedContent(string $entity, array $args): array
    {
        $rows = match ($entity) {
            'brands' => BrandResource::collection($this->app->make(BrandService::class)->getList(
                dataLimit: $args['limit'],
                page: $args['offset'],
                relations: ['translations' => fn ($query) => $query->where('locale', app()->getLocale())],
                withCount: [BrandService::COUNT_RELATION_PRODUCTS],
                filters: ['status' => 1],
                sortBy: $args['sort_by'],
            )),
            'attributes' => AttributeResource::collection($this->app->make(AttributeService::class)->getList(
                dataLimit: $args['limit'],
                page: $args['offset'],
                relations: ['translations' => fn ($query) => $query->where('locale', app()->getLocale())->where('key', 'name')],
                sortBy: $args['sort_by'],
            )),
            'banners' => BannerResource::collection($this->uncachedBanners(args: $args)),
            'categories' => CategoryResource::collection($this->app->make(CategoryService::class)->getListWithActiveProductCounts(
                dataLimit: $args['limit'],
                page: $args['offset'],
                relations: ['translations' => fn ($query) => $query->where('locale', app()->getLocale())],
                sortBy: $args['sort_by'],
                position: $args['position'],
                parentIds: $args['position'] === CategoryService::POSITION_CATEGORY ? [] : [$args['parent_id']],
            )),
        };

        return [
            'data' => $this->normalize(json_decode(json_encode($rows), true)),
            'pagination' => $this->pagination(rows: $rows->resource),
        ];
    }

    private function uncachedBanners(array $args): LengthAwarePaginator
    {
        $banners = $this->app->make(BannerService::class)->getList(
            dataLimit: $args['limit'],
            page: $args['offset'],
            relations: ['storage'],
            filters: ['published' => 1, ...($args['banner_type'] === null ? [] : ['banner_type' => $args['banner_type']])],
        );

        foreach ($banners as $banner) {
            $banner->setRelation('linkedResource', match ($banner->resource_type) {
                BannerService::RESOURCE_CATEGORY => empty($banner->resource_id) ? null : $this->app->make(CategoryService::class)->find(id: $banner->resource_id, relations: []),
                BannerService::RESOURCE_BRAND => empty($banner->resource_id) ? null : $this->app->make(BrandService::class)->find(id: $banner->resource_id, relations: []),
                default => null,
            });
        }

        return $banners;
    }

    private function pagination(mixed $rows): ?array
    {
        if (! $rows instanceof LengthAwarePaginator) {
            return null;
        }

        return [
            'current_page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
            'per_page' => (int) $rows->perPage(),
            'total' => $rows->total(),
            'from' => $rows->firstItem(),
            'to' => $rows->lastItem(),
        ];
    }

    private function subCategoryParentId(): int
    {
        $parentId = DB::table('categories')
            ->where('business_module', BusinessModule::WHOLESALE)
            ->where('position', CategoryService::POSITION_SUB_CATEGORY)
            ->groupBy('parent_id')
            ->havingRaw('COUNT(*) >= 4')
            ->orderBy('parent_id')
            ->value('parent_id');

        if ($parentId === null) {
            $this->markTestSkipped('No wholesale category with four sub categories in the test database.');
        }

        return (int) $parentId;
    }

    private function campaignBaseline(string $locale): array
    {
        return $this->normalize($this->phaseSevenBaseline(
            name: 'wholesale-campaigns-'.$locale,
            capture: fn (): array => $this->getJson(self::CAMPAIGNS_URI, ['lang' => $locale])->assertOk()->json(),
        ));
    }

    private function createCatalogueRows(string $businessModule): void
    {
        $suffix = $businessModule.'-'.uniqid();

        Brand::create(['name' => 'Catalogue brand '.$suffix, 'slug' => 'catalogue-brand-'.$suffix, 'image' => 'def.png', 'status' => 1, 'business_module' => $businessModule]);
        Attribute::create(['name' => 'Catalogue attribute '.$suffix, 'business_module' => $businessModule]);
        Category::create(['name' => 'Catalogue category '.$suffix, 'slug' => 'catalogue-category-'.$suffix, 'icon' => 'def.png', 'parent_id' => 0, 'position' => 0, 'status' => 1, 'business_module' => $businessModule]);
        Banner::create([
            'banner_type' => 'Main Banner',
            'business_module' => $businessModule,
            'theme' => theme_root_path(),
            'published' => 1,
            'resource_type' => BannerService::RESOURCE_CUSTOM,
            'url' => 'https://example.com',
        ]);
    }

    private function createRunningCampaign(): void
    {
        $suffix = uniqid();
        $sellerId = DB::table('sellers')->insertGetId([
            'f_name' => 'Campaign',
            'l_name' => 'Vendor',
            'email' => 'campaign-vendor-'.$suffix.'@example.test',
            'password' => bcrypt('password'),
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Shop::create(['seller_id' => $sellerId, 'name' => 'Campaign shop '.$suffix, 'address' => 'Address', 'contact' => '0100000000', 'banner' => 'def.png', 'image' => 'def.png']);

        $product = Product::create([
            'name' => 'Campaign product '.$suffix,
            'slug' => 'campaign-product-'.$suffix,
            'added_by' => 'seller',
            'user_id' => $sellerId,
            'unit_price' => 100,
            'current_stock' => 100,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
            'product_type' => 'physical',
        ]);

        $campaign = Campaign::create([
            'business_module' => BusinessModule::WHOLESALE,
            'title' => 'Catalogue campaign '.$suffix,
            'slug' => 'catalogue-campaign-'.$suffix,
            'min_discount' => 0,
            'max_discount' => 100,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDays(2),
            'status' => true,
        ]);

        $campaignShop = CampaignShop::create([
            'campaign_id' => $campaign->id,
            'seller_id' => $sellerId,
            'status' => CampaignShopStatus::APPROVED,
            'is_active' => true,
            'joined_at' => now()->subDay(),
        ]);

        CampaignShopProduct::create(['campaign_shop_id' => $campaignShop->id, 'product_id' => $product->id, 'discount' => 20]);
    }

    private function countQueriesContaining(array $queries, string $fragment): int
    {
        return count(array_filter($queries, fn (string $query): bool => str_contains($query, '`categories`') && str_contains($query, $fragment)));
    }

    private function viewData(TestResponse $response): array
    {
        return $response->original->getData();
    }

    private function bootTheme(string $theme): void
    {
        RequestMemo::flush();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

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

    private function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            return preg_replace('#^https?://[^/]+#', '', $value);
        }

        if (! is_array($value)) {
            return $value;
        }

        return array_map(fn (mixed $item): mixed => $this->normalize($item), array_diff_key($value, array_flip(self::VOLATILE_KEYS)));
    }
}
