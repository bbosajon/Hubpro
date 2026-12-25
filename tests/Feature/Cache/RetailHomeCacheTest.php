<?php

namespace Tests\Feature\Cache;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Category;
use App\Models\Translation;
use App\Services\Cache\AppCache;
use App\Services\New\CategoryService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RetailHomeCacheTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const PRODUCT_LIST_SECTIONS = ['featuredProductsList', 'newArrivalProducts', 'clearanceSaleProducts', 'latestProductsList'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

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

    #[RunInSeparateProcess]
    public function test_warm_default_theme_home_page_runs_fewer_queries_and_keeps_sections_stable(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $cold = $this->get(route('home'))->assertOk();
        $coldQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $warm = $this->get(route('home'))->assertOk();
        $warmQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan($coldQueries, $warmQueries);

        $coldData = $this->viewData($cold);
        $warmData = $this->viewData($warm);

        foreach (self::PRODUCT_LIST_SECTIONS as $section) {
            $this->assertSame(
                $coldData[$section]->pluck('id')->all(),
                $warmData[$section]->pluck('id')->all(),
                $section.' changed between the cold and warm request',
            );
        }

        $this->assertSame(
            $coldData['homeCategories']->pluck('id')->all(),
            $warmData['homeCategories']->pluck('id')->all(),
        );
    }

    #[RunInSeparateProcess]
    public function test_theme_aster_home_page_renders_ok_warm_and_cold(): void
    {
        $this->bootTheme(self::ASTER_THEME);

        $this->get(route('home'))->assertOk();
        $this->get(route('home'))->assertOk();
    }

    #[RunInSeparateProcess]
    public function test_theme_aster_home_categories_never_load_every_product_of_a_category(): void
    {
        $this->bootTheme(self::ASTER_THEME);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->get(route('home'))->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $homeCategories = $this->viewData($response)['homeCategories'];

        if ($homeCategories->every(fn (Category $category): bool => $category->product->isEmpty())) {
            $this->markTestSkipped('No home category with products in the test database.');
        }

        $this->assertSame([], array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_starts_with($sql, 'select * from `products` where `products`.`category_id` in'),
        )));

        foreach ($homeCategories as $category) {
            $this->assertLessThanOrEqual(CategoryService::HOME_PRODUCT_LIMIT, $category->product->count());
        }
    }

    #[RunInSeparateProcess]
    public function test_home_mega_menu_links_equal_the_category_route_for_every_menu_category(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        DB::beginTransaction();

        try {
            $menuCategoryId = $this->viewData($this->get(route('home'))->assertOk())['heroCategories']->first()?->id;

            if ($menuCategoryId === null) {
                $this->markTestSkipped('No menu category in the test database.');
            }

            DB::table('categories')->where('id', $menuCategoryId)->update(['slug' => 'মেনু ক্যাটাগরি+'.uniqid()]);
            AppCache::forgetAll();
            RequestMemo::flush();

            $data = $this->viewData($this->get(route('home'))->assertOk());
            $pending = $data['heroCategories']->all();
            $checkedSlugs = [];

            while ($pending !== []) {
                $category = array_pop($pending);
                array_push($pending, ...$category->childes->all());
                $this->assertSame(route('category-products', ['slug' => $category->slug]), $data['categoryUrls'][$category->slug]);
                $checkedSlugs[] = $category->slug;
            }

            $this->assertContains($data['heroCategories']->firstWhere('id', $menuCategoryId)->slug, $checkedSlugs);
        } finally {
            DB::rollBack();
        }
    }

    #[RunInSeparateProcess]
    public function test_home_page_renders_translated_category_names_in_a_second_locale(): void
    {
        $translation = Translation::query()
            ->where('translationable_type', Category::class)
            ->where('locale', 'ar')
            ->where('key', 'name')
            ->first();

        if ($translation === null) {
            $this->markTestSkipped('No Arabic category translation in the test database.');
        }

        $this->bootTheme(self::DEFAULT_THEME);

        $englishData = $this->viewData($this->get(route('home'))->assertOk());
        $englishCategory = $englishData['categories']->firstWhere('id', $translation->translationable_id);

        if ($englishCategory === null) {
            $this->markTestSkipped('Translated category is not part of the rendered home category tree.');
        }

        $arabicData = $this->viewData($this->withSession(['local' => 'ar'])->get(route('home'))->assertOk());
        $arabicCategory = $arabicData['categories']->firstWhere('id', $translation->translationable_id);

        $this->assertNotNull($arabicCategory);
        $this->assertSame($translation->value, $arabicCategory->name);
        $this->assertNotSame($englishCategory->name, $arabicCategory->name);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(TestResponse $response): array
    {
        return $response->original->getData();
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
}
