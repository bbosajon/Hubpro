<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\StorefrontFilterOption;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\Cache\AppCache;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class StorefrontFilterOptionTest extends TestCase
{
    use DatabaseTransactions;

    private const AJAX_HEADERS = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private const LEVEL_COUNT_KEYS = StorefrontFilterOption::LEVEL_COUNT_KEYS;

    private int $rootId;

    private int $subCategoryId;

    private int $emptySubCategoryId;

    private int $subSubCategoryId;

    private int $brandId;

    /**
     * @var array<string, string>
     */
    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['product_brand' => 1, 'digital_product' => 1, 'business_mode' => 'multi'] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $this->brandId = (int) DB::table('brands')->insertGetId([
            'name' => 'Filter option brand '.uniqid(),
            'slug' => 'filter-option-brand-'.uniqid(),
            'image' => 'def.png',
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->rootId = $this->insertCategory(position: CategoryService::POSITION_CATEGORY, parentId: 0);
        $this->subCategoryId = $this->insertCategory(position: CategoryService::POSITION_SUB_CATEGORY, parentId: $this->rootId);
        $this->emptySubCategoryId = $this->insertCategory(position: CategoryService::POSITION_SUB_CATEGORY, parentId: $this->rootId);
        $this->subSubCategoryId = $this->insertCategory(position: CategoryService::POSITION_SUB_SUB_CATEGORY, parentId: $this->subCategoryId);

        $this->insertProduct(attributes: ['sub_category_id' => $this->subCategoryId, 'sub_sub_category_id' => $this->subSubCategoryId]);
        $this->insertProduct(attributes: ['sub_category_id' => $this->subCategoryId]);
        $this->insertProduct(attributes: ['sub_category_id' => $this->subCategoryId, 'discount' => 5]);
        $this->insertProduct(attributes: []);

        app(ProductCategoryFacetCountService::class)->rebuild();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_category_children_endpoint_returns_the_full_tree_children_with_their_counts(): void
    {
        $this->bootTheme(theme: 'default');
        $tree = $this->getFullTree();
        $root = $tree->firstWhere('id', $this->rootId);

        $this->assertNotNull($root);

        $response = $this->withSession(['local' => 'en'])
            ->getJson(route('products.filter-options', ['type' => StorefrontFilterOption::CATEGORIES, 'parent_id' => $this->rootId]), self::AJAX_HEADERS)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure(['type', 'depth', 'html', 'items' => [['id', 'name', 'count', 'has_children']]]);

        $this->assertSame(1, $response->json('depth'));
        $this->assertSame($this->expectedItems(children: $root['childes'], depth: 1), $response->json('items'));
        $this->assertSame([$this->subCategoryId => 3, $this->emptySubCategoryId => 0], array_column($response->json('items'), 'count', 'id'));
        $this->assertStringContainsString('data-category-id="'.$this->subCategoryId.'"', $response->json('html'));

        $subCategory = collect($root['childes'])->firstWhere('id', $this->subCategoryId);
        $grandChildren = $this->withSession(['local' => 'en'])
            ->getJson(route('products.filter-options', ['type' => StorefrontFilterOption::CATEGORIES, 'parent_id' => $this->subCategoryId]), self::AJAX_HEADERS)
            ->assertOk();

        $this->assertSame(2, $grandChildren->json('depth'));
        $this->assertSame($this->expectedItems(children: $subCategory['childes'], depth: 2), $grandChildren->json('items'));
        $this->assertSame([1], array_column($grandChildren->json('items'), 'count'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_discounted_list_children_carry_the_discounted_counts_of_the_full_tree(): void
    {
        $this->bootTheme(theme: 'theme_aster');
        $tree = app(CategoryService::class)->getCachedFacetTree(
            offerType: ProductRetailService::OFFER_DISCOUNTED,
            productCountFilters: [CategoryService::COUNT_FILTER_DISCOUNTED_ONLY => true],
            productCounts: app(ProductRetailService::class)->getActiveCategoryCountResolver(isDiscountedOnly: true),
        );
        $root = $tree->firstWhere('id', $this->rootId);

        $response = $this->withSession(['local' => 'en'])
            ->getJson(route('products.filter-options', [
                'type' => StorefrontFilterOption::CATEGORIES,
                'parent_id' => $this->rootId,
                'offer_type' => ProductRetailService::OFFER_DISCOUNTED,
            ]), self::AJAX_HEADERS)
            ->assertOk();

        $this->assertSame($this->expectedItems(children: $root['childes'], depth: 1), $response->json('items'));
        $this->assertSame([$this->subCategoryId => 1, $this->emptySubCategoryId => 0], array_column($response->json('items'), 'count', 'id'));
        $this->assertStringContainsString('name="sub_category_ids[]" value="'.$this->subCategoryId.'"', $response->json('html'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_invalid_requests_are_rejected(): void
    {
        $this->bootTheme(theme: 'default');

        $this->getJson(route('products.filter-options', ['type' => StorefrontFilterOption::CATEGORIES, 'parent_id' => 999999999]), self::AJAX_HEADERS)->assertNotFound();
        $this->getJson(route('products.filter-options', ['type' => StorefrontFilterOption::CATEGORIES]), self::AJAX_HEADERS)->assertUnprocessable();
        $this->getJson(route('products.filter-options', ['type' => 'colors']), self::AJAX_HEADERS)->assertUnprocessable();
        $this->getJson(route('products.filter-options', ['type' => StorefrontFilterOption::BRANDS, 'offset' => -1]), self::AJAX_HEADERS)->assertUnprocessable();
        $this->getJson(route('flash-deals.filter-options', ['id' => 999999999, 'type' => StorefrontFilterOption::BRANDS]), self::AJAX_HEADERS)->assertNotFound();
        $this->getJson(route('vendor-shop.filter-options', ['slug' => 'no-such-shop-'.uniqid(), 'type' => StorefrontFilterOption::BRANDS]), self::AJAX_HEADERS)->assertNotFound();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_brand_pages_add_up_to_the_full_brand_list_in_order(): void
    {
        $this->bootTheme(theme: 'default');
        $fullList = app(BrandService::class)->getCachedFacetList(productCounts: app(ProductRetailService::class)->getActiveBrandCountResolver());
        $collected = [];
        $offset = 0;

        do {
            $page = $this->withSession(['local' => 'en'])
                ->getJson(route('products.filter-options', ['type' => StorefrontFilterOption::BRANDS, 'offset' => $offset]), self::AJAX_HEADERS)
                ->assertOk()
                ->assertJsonStructure(['type', 'html', 'items', 'total', 'next_offset', 'has_more']);

            $this->assertLessThanOrEqual(StorefrontFilterOption::PAGE_SIZE, count($page->json('items')));
            $collected = [...$collected, ...$page->json('items')];
            $offset = $page->json('next_offset');
        } while ($page->json('has_more'));

        $this->assertSame($fullList->count(), $page->json('total'));
        $this->assertSame(
            $fullList->map(fn ($brand): array => ['id' => (int) $brand['id'], 'name' => $brand['name'], 'count' => (int) $brand['brand_products_count']])->values()->all(),
            $collected,
        );

        $search = $this->withSession(['local' => 'en'])
            ->getJson(route('products.filter-options', ['type' => StorefrontFilterOption::BRANDS, 'search' => 'filter option brand']), self::AJAX_HEADERS)
            ->assertOk();

        $this->assertContains($this->brandId, array_column($search->json('items'), 'id'));
    }

    public function test_branches_keep_only_the_selected_path_and_every_root(): void
    {
        $categoryService = app(CategoryService::class);
        $countResolver = app(ProductRetailService::class)->getActiveCategoryCountResolver();
        $tree = $categoryService->getCachedFacetTree(productCounts: $countResolver);

        $roots = $categoryService->getCachedFacetBranches(productCounts: $countResolver);
        $this->assertSame($tree->pluck('id')->all(), $roots->pluck('id')->all());
        $this->assertSame($tree->pluck('product_count')->all(), $roots->pluck('product_count')->all());
        $this->assertSame($tree->map(fn ($node): int => count($node['childes']))->all(), $roots->pluck('child_count')->all());
        $this->assertTrue($roots->every(fn ($node): bool => $node['childes']->isEmpty()));

        $selected = $categoryService->getCachedFacetBranches(selectedIds: [(string) $this->subSubCategoryId], productCounts: $countResolver);
        $root = $selected->firstWhere('id', $this->rootId);

        $this->assertSame(collect($tree->firstWhere('id', $this->rootId)['childes'])->pluck('id')->all(), $root['childes']->pluck('id')->all());
        $this->assertSame([$this->subSubCategoryId], $root['childes']->firstWhere('id', $this->subCategoryId)['childes']->pluck('id')->all());
        $this->assertTrue($selected->where('id', '!=', $this->rootId)->every(fn ($node): bool => $node['childes']->isEmpty()));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_aster_product_list_sidebar_uses_the_product_list_context_not_a_flash_deal(): void
    {
        $this->bootTheme(theme: 'theme_aster');

        $listPage = html_entity_decode($this->withSession(['local' => 'en'])->get(route('products'))->assertOk()->getContent());

        $this->assertStringContainsString('data-category-id="'.$this->rootId.'"', $listPage);
        $this->assertStringNotContainsString('link_mode='.StorefrontFilterOption::LINK_FLASH_DEALS, $listPage);
        $this->assertStringNotContainsString(route('flash-deals', ['id' => 0]), $listPage);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_list_page_prints_roots_and_keeps_the_selected_branch_open(): void
    {
        $this->bootTheme(theme: 'default');
        $subSlug = (string) DB::table('categories')->where('id', $this->subCategoryId)->value('slug');

        $listPage = $this->withSession(['local' => 'en'])->get(route('products'))->assertOk()->getContent();

        $this->assertStringContainsString('data-category-id="'.$this->rootId.'"', $listPage);
        $this->assertStringNotContainsString('data-category-id="'.$this->subCategoryId.'"', $listPage);
        $this->assertStringContainsString(route('products.filter-options'), html_entity_decode($listPage));

        $categoryPage = $this->withSession(['local' => 'en'])->get(route('category-products', ['slug' => $subSlug]))->assertOk()->getContent();

        $this->assertStringContainsString('data-category-id="'.$this->subCategoryId.'"', $categoryPage);
        $this->assertMatchesRegularExpression('/menu--caret-accordion open" data-category-id="'.$this->rootId.'"/', $categoryPage);
    }

    private function getFullTree(): Collection
    {
        return app(CategoryService::class)->getCachedFacetTree(productCounts: app(ProductRetailService::class)->getActiveCategoryCountResolver());
    }

    /**
     * @return array<int, array{id: int, name: string, count: int, has_children: bool}>
     */
    private function expectedItems(iterable $children, int $depth): array
    {
        return collect($children)->map(fn ($child): array => [
            'id' => (int) $child['id'],
            'name' => $child['name'],
            'count' => (int) ($child[self::LEVEL_COUNT_KEYS[$depth]] ?? 0),
            'has_children' => count($child['childes']) > 0,
        ])->values()->all();
    }

    private function insertCategory(int $position, int $parentId): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => 'Filter option category '.$position.' '.uniqid(),
            'slug' => 'filter-option-category-'.$position.'-'.uniqid(),
            'icon' => 'def.png',
            'parent_id' => $parentId,
            'position' => $position,
            'priority' => 0,
            'home_status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(array $attributes): void
    {
        DB::table('products')->insert([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Filter option product '.uniqid(),
            'slug' => 'filter-option-product-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => $this->rootId,
            'brand_id' => $this->brandId,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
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
