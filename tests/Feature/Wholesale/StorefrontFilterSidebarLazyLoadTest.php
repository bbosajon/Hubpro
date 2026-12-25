<?php

namespace Tests\Feature\Wholesale;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Http\Controllers\Web\Products\ProductListController;
use Modules\Wholesale\app\Http\Requests\Customer\Product\ListRequest;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class StorefrontFilterSidebarLazyLoadTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const THEMES = ['default', 'theme_aster'];

    private const AJAX_HEADERS = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private const CHECKED_BRANCH_LIMIT = 15;

    private const BRAND_PAGE_SIZE = 30;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->skipUnlessWholesaleAddonPublished();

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
    #[PreserveGlobalState(false)]
    public function test_the_list_prints_only_root_branches_and_each_lazy_branch_returns_the_full_tree_children(): void
    {
        foreach (self::THEMES as $theme) {
            $this->bootTheme(theme: $theme);

            $listUrl = route('wholesale.products.list');
            $fullTree = $this->getFullCategoryTree(url: $listUrl);

            if ($fullTree === []) {
                $this->markTestSkipped('The test database has no wholesale categories with active products.');
            }

            $page = $this->withSession(['local' => 'en'])->get($listUrl)->assertOk()->getContent();

            $this->assertSame(array_column($fullTree, 'id'), $this->getRootIds(html: $page), $theme);

            $lazyBranches = array_slice(array_filter($fullTree, fn (array $node): bool => $node['children'] !== []), 0, self::CHECKED_BRANCH_LIMIT);

            foreach ($lazyBranches as $branch) {
                $payload = $this->getChildren(url: $listUrl, parentId: $branch['id'])->json();

                $this->assertSame($this->expectedItems(nodes: $branch['children']), $payload['items'], $theme.' '.$branch['id']);
                $this->assertIsString($payload['html']);

                foreach ($branch['children'] as $child) {
                    $this->assertStringContainsString('data-category-id="'.$child['id'].'"', $payload['html']);
                }
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_search_and_price_lists_print_only_root_branches_and_lazy_branches_return_the_full_tree_children(): void
    {
        $keyword = $this->getCommonNameWord();

        foreach (self::THEMES as $theme) {
            $this->bootTheme(theme: $theme);

            foreach ($this->scopedListUrls(keyword: $keyword) as $label => $listUrl) {
                $fullTree = $this->getFullCategoryTree(url: $listUrl);
                $page = $this->withSession(['local' => 'en'])->get($listUrl)->assertOk()->getContent();

                $this->assertSame(array_column($fullTree, 'id'), $this->getRootIds(html: $page), "{$theme} {$label}");
                $this->assertSame(count($fullTree), substr_count($page, 'class="wholesale-category-branch'), "{$theme} {$label} prints only the roots");

                $lazyBranches = array_slice(array_filter($fullTree, fn (array $node): bool => $node['children'] !== []), 0, self::CHECKED_BRANCH_LIMIT);

                foreach ($lazyBranches as $branch) {
                    $this->assertSame(
                        $this->expectedItems(nodes: $branch['children']),
                        $this->getChildren(url: $listUrl, parentId: $branch['id'])->json('items'),
                        "{$theme} {$label} {$branch['id']}",
                    );
                }

                $fullBrandRows = $this->invokeController(url: $listUrl, method: 'getBrandFilterRows');

                $this->assertSame(min(count($fullBrandRows), self::BRAND_PAGE_SIZE), substr_count($page, 'name="brand_ids[]"'), "{$theme} {$label} brands");
                $this->assertSame(
                    array_map(fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'count' => $row['count'], 'checked' => $row['checked']], $fullBrandRows),
                    $this->collectBrandPages(url: $listUrl),
                    "{$theme} {$label} brand pages",
                );
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_selected_category_keeps_its_branch_rendered_and_checked_after_a_reload(): void
    {
        $this->bootTheme(theme: 'default');

        $fullTree = $this->getFullCategoryTree(url: route('wholesale.products.list'));
        $branch = collect($fullTree)->first(fn (array $node): bool => $node['children'] !== []);

        if ($branch === null) {
            $this->markTestSkipped('The test database has no wholesale category with children.');
        }

        $child = $branch['children'][0];
        $page = $this->withSession(['local' => 'en'])
            ->get(route('wholesale.products.list', [ListRequest::SUB_CATEGORY_SELECTION => [$child['id']]]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/value="'.$child['id'].'"[^>]*\n?[^>]*checked/', $page);
        $this->assertMatchesRegularExpression('/data-category-id="'.$branch['id'].'"(?:(?!data-category-id=).)*?data-children-loaded="1"/s', $page);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_children_fragment_rejects_an_unknown_parent_and_bad_input(): void
    {
        $this->bootTheme(theme: 'default');

        $listUrl = route('wholesale.products.list');

        $this->getChildren(url: $listUrl, parentId: PHP_INT_MAX, expectOk: false)->assertNotFound();
        $this->withSession(['local' => 'en'])
            ->get($listUrl.'?'.http_build_query([ListRequest::CATEGORY_CHILDREN_PARENT => 'abc']), self::AJAX_HEADERS)
            ->assertUnprocessable();
        $this->withSession(['local' => 'en'])
            ->get($listUrl.'?'.http_build_query([ListRequest::BRAND_OPTIONS_OFFSET => -1]), self::AJAX_HEADERS)
            ->assertUnprocessable();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_brand_pages_add_up_to_the_full_brand_filter_list_in_order(): void
    {
        $this->bootTheme(theme: 'theme_aster');

        $listUrl = route('wholesale.products.list');
        $fullRows = $this->invokeController(url: $listUrl, method: 'getBrandFilterRows');
        $collected = [];
        $offset = 0;

        do {
            $payload = $this->withSession(['local' => 'en'])
                ->get($listUrl.'?'.http_build_query([ListRequest::BRAND_OPTIONS_OFFSET => $offset]), self::AJAX_HEADERS)
                ->assertOk()
                ->assertJsonStructure(['html', 'items', 'total', 'next_offset', 'has_more'])
                ->json();

            $collected = [...$collected, ...$payload['items']];
            $offset = $payload['next_offset'];
        } while ($payload['has_more']);

        $this->assertSame(count($fullRows), $payload['total']);
        $this->assertSame(
            array_map(fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'count' => $row['count'], 'checked' => $row['checked']], $fullRows),
            $collected,
        );

        $page = $this->withSession(['local' => 'en'])->get($listUrl)->assertOk()->getContent();

        $this->assertSame(min(count($fullRows), self::BRAND_PAGE_SIZE), substr_count($page, 'name="brand_ids[]"'));
    }

    /** @return array<string, string> */
    private function scopedListUrls(string $keyword): array
    {
        return [
            'search' => route('wholesale.products.search', ['name' => $keyword]),
            'price range' => route('wholesale.products.list', ['min_price' => 1, 'max_price' => 500]),
            'search and price' => route('wholesale.products.search', ['name' => $keyword, 'max_price' => 1000]),
        ];
    }

    private function getCommonNameWord(): string
    {
        $words = [];

        foreach ($this->app->make(ProductWholesaleService::class)->getList(dataLimit: 200, page: 1, filters: [ProductWholesaleService::FILTER_ACTIVE => true])->getCollection() as $product) {
            foreach (preg_split('/\s+/u', mb_strtolower((string) $product->name)) as $word) {
                if (mb_strlen($word) >= 4 && preg_match('/^\p{L}+$/u', $word) === 1) {
                    $words[$word] = ($words[$word] ?? 0) + 1;
                }
            }
        }

        if ($words === []) {
            $this->markTestSkipped('The test database has no active wholesale product with a searchable name.');
        }

        arsort($words);

        return (string) array_key_first($words);
    }

    /** @return array<int, array<string, mixed>> */
    private function collectBrandPages(string $url): array
    {
        $collected = [];
        $offset = 0;

        do {
            $payload = $this->withSession(['local' => 'en'])
                ->get($this->withQuery(url: $url, query: [ListRequest::BRAND_OPTIONS_OFFSET => $offset]), self::AJAX_HEADERS)
                ->assertOk()
                ->json();

            $collected = [...$collected, ...$payload['items']];
            $offset = $payload['next_offset'];
        } while ($payload['has_more']);

        return $collected;
    }

    private function withQuery(string $url, array $query): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query);
    }

    private function getChildren(string $url, int $parentId, bool $expectOk = true): TestResponse
    {
        $response = $this->withSession(['local' => 'en'])
            ->get($this->withQuery(url: $url, query: [ListRequest::CATEGORY_CHILDREN_PARENT => $parentId]), self::AJAX_HEADERS);

        if ($expectOk) {
            $response->assertOk()->assertJsonStructure(['html', 'items']);
        }

        return $response;
    }

    /** @return array<int, array<string, mixed>> */
    private function getFullCategoryTree(string $url): array
    {
        return $this->invokeController(url: $url, method: 'getCategoryFilterTree');
    }

    private function invokeController(string $url, string $method): array
    {
        $baseRequest = Request::create($url);
        $this->app->instance('request', $baseRequest);

        $request = $this->app->make(ListRequest::class);
        $request->initialize($baseRequest->query->all(), [], [], [], [], $baseRequest->server->all());
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $request->validateResolved();
        $request->moveSingleFiltersToSelections();

        $controller = $this->app->make(ProductListController::class);
        $productFilters = [
            ...(new ReflectionMethod($controller, 'productFilters'))->invoke($controller, $request),
            ProductWholesaleService::FILTER_ACTIVE => true,
        ];

        return (new ReflectionMethod($controller, $method))->invoke($controller, $request, $productFilters);
    }

    /** @return array<int, array<string, mixed>> */
    private function expectedItems(array $nodes): array
    {
        return array_map(fn (array $node): array => [
            'id' => $node['id'],
            'name' => $node['name'],
            'count' => $node['count'],
            'checked' => $node['checked'],
            'has_children' => $node['children'] !== [],
        ], $nodes);
    }

    /** @return array<int, int> */
    private function getRootIds(string $html): array
    {
        $rootIds = [];
        $depth = 0;

        preg_match_all('/<li[^>]*class="[^"]*wholesale-category-branch[^"]*"[^>]*data-category-id="(\d+)"|<ul[^>]*wholesale-category-children[^>]*>|<\/ul>/', $html, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if (isset($match[1]) && $match[1] !== '') {
                if ($depth === 0) {
                    $rootIds[] = (int) $match[1];
                }

                continue;
            }

            $depth += str_starts_with($match[0], '</') ? -1 : 1;
            $depth = max($depth, 0);
        }

        return $rootIds;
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
