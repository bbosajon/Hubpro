<?php

namespace Tests\Feature\Category;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\Cache\AppCache;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\Web\HeaderComposer;
use App\View\Composers\WebConfigComposer;
use Closure;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Fluent;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class HomeCategoryMenuTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const FULL_TREE_CACHE_KEYS = [':categories.menu:', ':categories.facet-tree:'];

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

    public function test_menu_roots_and_branches_equal_the_full_menu_tree(): void
    {
        $fullMenu = $this->getFullMenuTree();
        $roots = $this->categoryService()->getCachedMenuRoots(productCounts: $this->categoryCounts());

        if ($fullMenu->isEmpty()) {
            $this->markTestSkipped('No category with active products in the test database.');
        }

        $this->assertSame($fullMenu->pluck('id')->all(), $roots->pluck('id')->all());

        foreach ($fullMenu->values() as $index => $node) {
            $root = $roots[$index];

            $this->assertSame($node->childes->count(), $root[CategoryService::CHILD_COUNT_ATTRIBUTE]);
            $this->assertTrue($root['childes']->isEmpty());
            $this->assertSame(
                json_encode([...$node->getAttributes(), 'childes' => []]),
                json_encode([...array_diff_key($root->getAttributes(), [CategoryService::CHILD_COUNT_ATTRIBUTE => true]), 'childes' => []]),
            );
            $this->assertSame(json_encode($node), json_encode($this->categoryService()->getCachedMenuBranch(rootId: (int) $node->id, productCounts: $this->categoryCounts())));
        }
    }

    public function test_find_what_you_need_pages_together_equal_every_root_with_children(): void
    {
        $expected = $this->getFullMenuTree()
            ->filter(fn (Fluent $node): bool => $node->childes->isNotEmpty())
            ->values()
            ->map(fn (Fluent $node): array => [
                ...$node->toArray(),
                'childes' => $node->childes->take(CategoryService::FIND_WHAT_YOU_NEED_CHILD_LIMIT)
                    ->map(fn (Fluent $child): array => $child->toArray() + ['subCategoryProduct_count' => $child->sub_category_product_count ?? 0])
                    ->values()
                    ->all(),
            ])
            ->all();

        $firstPage = $this->categoryService()->getFindWhatYouNeedPage(page: 1, productCounts: $this->categoryCounts());
        $pages = [$firstPage['categories']];

        for ($page = 2; $page <= $firstPage['last_page']; $page++) {
            $pages[] = $this->categoryService()->getFindWhatYouNeedPage(page: $page, productCounts: $this->categoryCounts())['categories'];
        }

        $this->assertSame((int) max(1, ceil(count($expected) / CategoryService::FIND_WHAT_YOU_NEED_PAGE_SIZE)), $firstPage['last_page']);
        $this->assertSame(json_encode($expected), json_encode(array_replace(...$pages)));
        $this->assertSame(array_keys($expected), array_keys(array_replace(...$pages)));
    }

    #[RunInSeparateProcess]
    public function test_default_home_reads_no_full_tree_and_the_branch_endpoint_returns_each_full_panel(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $readKeys = $this->recordCacheReads();

        $home = $this->get(route('home'))->assertOk();
        $categories = $home->original->getData()['categories'];

        $this->assertSame([], $this->getFullTreeReads(keys: $readKeys));
        $this->assertTrue($categories->every(fn (Fluent $root): bool => $root['childes']->isEmpty()));

        $fullMenu = $this->getFullMenuTree()->keyBy('id');
        $rootWithChildren = $categories->first(fn (Fluent $root): bool => $root[CategoryService::CHILD_COUNT_ATTRIBUTE] > 0);

        if ($rootWithChildren === null) {
            $this->markTestSkipped('No menu root has children in the test database.');
        }

        $html = $this->getJson(route('categories.menu-branch', ['id' => $rootWithChildren['id']]))->assertOk()->json('html');
        $expectedLinks = [];

        foreach ($fullMenu[$rootWithChildren['id']]->childes as $child) {
            $expectedLinks[] = route('category-products', ['slug' => $child['slug']]);

            foreach ($child->childes as $grandChild) {
                $expectedLinks[] = route('category-products', ['slug' => $grandChild['slug']]);
            }
        }

        preg_match_all('/href="([^"]+)"/', $html, $links);
        $this->assertSame($expectedLinks, array_map(html_entity_decode(...), $links[1]));
        $this->assertSame(count($fullMenu[$rootWithChildren['id']]->childes), substr_count($html, 'class="mega_menu_inner"'));
    }

    #[RunInSeparateProcess]
    public function test_default_home_sidebar_lists_the_header_categories_and_the_header_button_is_not_clickable_there(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);

        $headerCategories = $this->categoryService()->getCachedHeaderList(limit: HeaderComposer::CATEGORY_LIMIT, productCounts: $this->categoryCounts());

        if ($headerCategories->isEmpty()) {
            $this->markTestSkipped('No header category in the test database.');
        }

        $home = $this->get(route('home'))->assertOk();

        $this->assertSame($headerCategories->pluck('id')->all(), $home->original->getData()['heroCategories']->pluck('id')->all());
        $home->assertSee('class="sh-catalog sh-catalog--static"', false);
        $home->assertDontSee('category-menu-toggle-btn"', false);
        $home->assertDontSee('class="megamenu-wrap"', false);

        foreach ($headerCategories as $category) {
            $home->assertSee('href="'.e(route('category-products', ['slug' => $category['slug']])).'"', false);
        }

        $products = $this->get(route('products'))->assertOk();
        $products->assertSee('category-menu-toggle-btn', false);
        $products->assertSee('class="megamenu-wrap"', false);
        $products->assertDontSee('sh-catalog--static', false);
    }

    #[RunInSeparateProcess]
    public function test_the_branch_endpoint_rejects_an_unknown_root_and_a_malformed_id(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);

        $this->getJson(route('categories.menu-branch', ['id' => 999999999]))->assertNotFound();
        $this->getJson(route('categories.menu-branch', ['id' => 'abc']))->assertUnprocessable();
        $this->getJson(route('categories.menu-branch'))->assertUnprocessable();
        $this->getJson(route('categories.find-what-you-need', ['page' => 2]))->assertNotFound();
        $this->getJson(route('publishing-houses.header-menu'))->assertNotFound();
    }

    #[RunInSeparateProcess]
    public function test_aster_home_prints_the_first_pages_and_the_endpoints_return_the_rest(): void
    {
        $this->bootTheme(self::ASTER_THEME);
        $readKeys = $this->recordCacheReads();

        $data = $this->get(route('home'))->assertOk()->original->getData();

        $this->assertSame([], $this->getFullTreeReads(keys: $readKeys));
        $this->assertLessThanOrEqual(CategoryService::FIND_WHAT_YOU_NEED_PAGE_SIZE, count($data['final_category']));

        if ($data['findWhatYouNeedLastPage'] > 1) {
            $slides = $this->getJson(route('categories.find-what-you-need', ['page' => 2]))->assertOk();
            $this->assertSame($data['findWhatYouNeedLastPage'], $slides->json('last_page'));
            $this->assertNotSame('', trim($slides->json('slides')));
            $this->assertNotSame('', trim($slides->json('slider_slides')));
        }

        $this->getJson(route('categories.find-what-you-need', ['page' => $data['findWhatYouNeedLastPage'] + 1]))->assertNotFound();

        if (getWebConfig(name: 'digital_product')) {
            $rows = $data['web_config']['publishing_houses_header'] ?? collect();
            $html = $this->getJson(route('publishing-houses.header-menu'))->assertOk()->json('html');
            $expectedCount = $rows->slice(HeaderComposer::PUBLISHING_HOUSE_LIMIT)->reject(fn ($row): bool => $row['name'] == 'Unknown')->count();

            $this->assertSame($expectedCount, substr_count($html, 'class="media gap-3 align-items-center border-bottom"'));
        }
    }

    private function getFullMenuTree(): Collection
    {
        $service = $this->categoryService();

        return (new ReflectionMethod($service, 'getFacetNodes'))->invoke($service, $service->getList(
            dataLimit: 'all',
            filters: [CategoryService::FILTER_HAS_ACTIVE_PRODUCTS => true],
            sortBy: CategoryService::SORT_LIST_PRIORITY,
            withProductCounts: true,
            productCounts: $this->categoryCounts(),
        ));
    }

    private function recordCacheReads(): Collection
    {
        $keys = new Collection;

        Event::listen([CacheHit::class, CacheMissed::class], fn (CacheHit|CacheMissed $event) => $keys->push($event->key));

        return $keys;
    }

    /** @return array<int, string> */
    private function getFullTreeReads(Collection $keys): array
    {
        return $keys->filter(fn (string $key): bool => collect(self::FULL_TREE_CACHE_KEYS)->contains(fn (string $tree): bool => str_contains($key, $tree)))->values()->all();
    }

    private function categoryService(): CategoryService
    {
        return app(CategoryService::class);
    }

    private function categoryCounts(): Closure
    {
        return app(ProductRetailService::class)->getActiveCategoryCountResolver();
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
