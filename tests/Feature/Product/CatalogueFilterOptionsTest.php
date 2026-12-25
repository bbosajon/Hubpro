<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Category;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class CatalogueFilterOptionsTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private array $tree;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->rememberLanguageFiles();
        $this->tree = $this->insertCategoryTree();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_filter_tree_holds_children_only_under_ticked_categories(): void
    {
        $categories = app(CategoryService::class)->getFilterTree(expandedIds: [(string) $this->tree['main'], $this->tree['sub']])->keyBy('id');

        $main = $categories->get($this->tree['main']);
        $this->assertSame([$this->tree['sub'], $this->tree['secondSub']], $main->childes->pluck('id')->all());
        $this->assertSame([$this->tree['subSub']], $main->childes->first()->childes->pluck('id')->all());
        $this->assertSame([], $main->childes->last()->childes->pluck('id')->all());
        $this->assertSame([], $categories->get($this->tree['otherMain'])->childes->pluck('id')->all());
    }

    public function test_the_filter_tree_counts_the_children_of_every_category_like_the_full_tree(): void
    {
        $filterTree = app(CategoryService::class)->getFilterTree()->keyBy('id');
        $fullTree = app(CategoryService::class)->getList(dataLimit: 'all', relations: ['childes.childes'], position: CategoryService::POSITION_CATEGORY);

        $this->assertSame($fullTree->pluck('id')->all(), $filterTree->keys()->all());

        foreach ($fullTree as $category) {
            $this->assertSame($category->childes->count(), (int) $filterTree->get($category->id)->sub_category_count, 'child count of category '.$category->id);
            $this->assertSame([], $filterTree->get($category->id)->childes->all());
        }
    }

    public function test_a_child_option_lists_the_children_of_one_category_in_priority_order(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.products.category-child-options', ['parent_id' => $this->tree['main']]))
            ->assertOk()
            ->assertExactJson([
                ['id' => $this->tree['sub'], 'text' => 'Filter sub', 'has_children' => true],
                ['id' => $this->tree['secondSub'], 'text' => 'Filter second sub', 'has_children' => false],
            ]);
    }

    public function test_the_vendor_and_pos_child_options_answer_the_same_rows(): void
    {
        $expected = [['id' => $this->tree['subSub'], 'text' => 'Filter sub sub', 'has_children' => false]];
        $seller = $this->requireFixture(ApiTestData::sellerWithApiToken(), 'approved seller');

        $this->actingAs($seller, 'seller')
            ->getJson(route('vendor.retail.products.category-child-options', ['parent_id' => $this->tree['sub']]))
            ->assertOk()
            ->assertExactJson($expected);

        $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.pos.category-child-options', ['parent_id' => $this->tree['sub']]))
            ->assertOk()
            ->assertExactJson($expected);
    }

    public function test_the_admin_product_list_renders_only_the_ticked_branches_and_nine_brands(): void
    {
        $this->applyHttpViewSettings();
        $viewData = null;
        View::composer('admin-views.product.list', function ($view) use (&$viewData): void {
            $viewData = $view->getData();
        });

        $html = $this->actingAs($this->admin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.retail.products.list', ['type' => 'in-house', 'filter_category_ids' => [$this->tree['main']]]))
            ->assertSuccessful()
            ->getContent();

        $this->assertStringContainsString('data-children-url="'.e(route('admin.retail.products.category-child-options')).'"', $html);
        $this->assertStringContainsString('id="filter-category-id-'.$this->tree['sub'].'"', $html);
        $this->assertStringNotContainsString('id="filter-category-id-'.$this->tree['subSub'].'"', $html);
        $this->assertStringNotContainsString('id="filter-category-id-'.$this->tree['otherSub'].'"', $html);
        $this->assertSame(
            app(BrandService::class)->getList(dataLimit: 9, page: 1, sortBy: BrandService::SORT_NEWEST_ID)->pluck('id')->all(),
            $viewData['brands']->pluck('id')->all(),
        );
    }

    public function test_the_move_target_search_skips_the_deleted_category_and_matches_its_name(): void
    {
        $service = app(CategoryService::class);
        $everyOption = $service->getMoveTargetOptions(position: CategoryService::POSITION_SUB_CATEGORY);

        $this->assertSame(
            $everyOption->reject(fn (array $option): bool => $option['id'] === $this->tree['sub'])->take(3)->values()->all(),
            $service->getMoveTargetOptions(position: CategoryService::POSITION_SUB_CATEGORY, dataLimit: 3, excludeId: $this->tree['sub'])->all(),
        );

        $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.sub-category.move-target-option-search', ['searchValue' => 'Filter second', 'exclude_id' => $this->tree['sub']]))
            ->assertOk()
            ->assertExactJson([['id' => $this->tree['secondSub'], 'text' => 'Filter second sub (Filter main)']]);
    }

    private function insertCategoryTree(): array
    {
        $main = $this->insertCategory(name: 'Filter main', position: CategoryService::POSITION_CATEGORY, parentId: 0, priority: 1);
        $sub = $this->insertCategory(name: 'Filter sub', position: CategoryService::POSITION_SUB_CATEGORY, parentId: $main, priority: 1);
        $secondSub = $this->insertCategory(name: 'Filter second sub', position: CategoryService::POSITION_SUB_CATEGORY, parentId: $main, priority: 2);
        $subSub = $this->insertCategory(name: 'Filter sub sub', position: CategoryService::POSITION_SUB_SUB_CATEGORY, parentId: $sub, priority: 1);
        $otherMain = $this->insertCategory(name: 'Filter other main', position: CategoryService::POSITION_CATEGORY, parentId: 0, priority: 2);
        $otherSub = $this->insertCategory(name: 'Filter other sub', position: CategoryService::POSITION_SUB_CATEGORY, parentId: $otherMain, priority: 1);

        return compact('main', 'sub', 'secondSub', 'subSub', 'otherMain', 'otherSub');
    }

    private function insertCategory(string $name, int $position, int $parentId, int $priority): int
    {
        return (int) Category::query()->insertGetId([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'icon' => 'def.png',
            'parent_id' => $parentId,
            'position' => $position,
            'business_module' => BusinessModule::RETAIL,
            'priority' => $priority,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail();
    }
}
