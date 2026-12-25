<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\Tag;
use App\Models\Translation;
use App\Services\Cache\AppCache;
use App\Services\New\AttributeService;
use App\Services\New\AuthorService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\ColorService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use App\Services\New\TagService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\BrandService as WholesaleBrandService;
use Modules\Wholesale\app\Services\CategoryService as WholesaleCategoryService;
use Modules\Wholesale\app\Services\TagService as WholesaleTagService;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\TestCase;

class TaxonomyCacheTest extends TestCase
{
    use DatabaseTransactions;
    use PinsActiveLanguages;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        contentLanguageOverride(code: null, replace: true);

        parent::tearDown();
    }

    public function test_retail_and_wholesale_category_lists_use_separate_keys_and_never_share_rows(): void
    {
        $retailCategory = $this->createCategory(BusinessModule::RETAIL);
        $wholesaleCategory = $this->createCategory(BusinessModule::WHOLESALE);

        $retailService = app(CategoryService::class);
        $wholesaleService = app(WholesaleCategoryService::class);

        $retailIds = $retailService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)->pluck('id')->all();
        $wholesaleIds = $wholesaleService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)->pluck('id')->all();

        $this->assertContains($retailCategory->id, $retailIds);
        $this->assertNotContains($wholesaleCategory->id, $retailIds);
        $this->assertContains($wholesaleCategory->id, $wholesaleIds);
        $this->assertNotContains($retailCategory->id, $wholesaleIds);

        $warmRetailIds = [];
        $warmWholesaleIds = [];

        $this->assertSame(0, $this->countQueries(function () use ($retailService, $wholesaleService, &$warmRetailIds, &$warmWholesaleIds): void {
            $warmRetailIds = $retailService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)->pluck('id')->all();
            $warmWholesaleIds = $wholesaleService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)->pluck('id')->all();
        }));
        $this->assertSame($retailIds, $warmRetailIds);
        $this->assertSame($wholesaleIds, $warmWholesaleIds);
    }

    public function test_a_parents_child_list_reads_only_that_parents_rows_in_the_full_list_order(): void
    {
        $parent = $this->createCategory(BusinessModule::RETAIL);
        $otherParent = $this->createCategory(BusinessModule::RETAIL);
        $children = collect([3, 1, 2])->map(fn (int $priority): Category => $this->createChildCategory(parent: $parent, priority: $priority));
        $this->createChildCategory(parent: $otherParent, priority: 0);
        $this->createProduct(categoryId: $parent->id)->update(['sub_category_id' => $children[1]->id]);

        $service = app(CategoryService::class);
        $fullListChildren = $service->getCachedPositionList(position: CategoryService::POSITION_SUB_CATEGORY)
            ->where('parent_id', $parent->id)
            ->map(fn (Category $child): array => [$child->id, (int) $child->product_count])
            ->values()
            ->all();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $parentChildren = $service->getCachedPositionList(position: CategoryService::POSITION_SUB_CATEGORY, parentId: $parent->id);
        $categoryQueries = array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql): bool => str_starts_with($sql, 'select `categories`.*'),
        ));
        DB::disableQueryLog();

        $this->assertSame($fullListChildren, $parentChildren->map(fn (Category $child): array => [$child->id, (int) $child->product_count])->all());
        $this->assertSame([$children[1]->id, $children[2]->id, $children[0]->id], $parentChildren->pluck('id')->all());
        $this->assertSame([1, 0, 0], $parentChildren->map(fn (Category $child): int => (int) $child->product_count)->all());
        $this->assertCount(1, $categoryQueries);
        $this->assertStringContainsString('`parent_id` in (?)', $categoryQueries[0]);
        $this->assertSame([], $service->getCachedPositionList(position: CategoryService::POSITION_SUB_SUB_CATEGORY, parentId: $parent->id)->all());
        $this->assertSame(0, $this->countQueries(fn () => $service->getCachedPositionList(position: CategoryService::POSITION_SUB_CATEGORY, parentId: $parent->id)));
    }

    public function test_inherited_wholesale_brand_and_tag_caches_key_on_their_own_scope(): void
    {
        $retailBrand = $this->createBrand(BusinessModule::RETAIL);
        $wholesaleBrand = $this->createBrand(BusinessModule::WHOLESALE);

        $retailBrandIds = app(BrandService::class)->getCachedActiveList()->pluck('id')->all();
        $wholesaleBrandIds = app(WholesaleBrandService::class)->getCachedActiveList()->pluck('id')->all();

        $this->assertContains($retailBrand->id, $retailBrandIds);
        $this->assertNotContains($wholesaleBrand->id, $retailBrandIds);
        $this->assertContains($wholesaleBrand->id, $wholesaleBrandIds);
        $this->assertNotContains($retailBrand->id, $wholesaleBrandIds);

        $unusedTag = Tag::create(['tag' => 'taxonomy-cache-'.Str::random(8), 'visit_count' => PHP_INT_MAX]);

        $this->assertContains($unusedTag->id, app(TagService::class)->getCachedPopularList(limit: 5)->pluck('id')->all());
        $this->assertNotContains($unusedTag->id, app(WholesaleTagService::class)->getCachedPopularList(limit: 5)->pluck('id')->all());
    }

    public function test_each_locale_gets_its_own_key_and_translated_names(): void
    {
        $this->activateLanguages(codes: ['bn']);
        $category = $this->createCategory(BusinessModule::RETAIL, name: 'Taxonomy cache english');

        Translation::create([
            'translationable_type' => Category::class,
            'translationable_id' => $category->id,
            'locale' => 'bn',
            'key' => 'name',
            'value' => 'Taxonomy cache bangla',
        ]);

        $englishName = app(CategoryService::class)->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)->firstWhere('id', $category->id)?->name;

        $banglaName = useContentLanguage('bn', fn () => app(CategoryService::class)
            ->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)
            ->firstWhere('id', $category->id)?->name);

        $this->assertSame('Taxonomy cache english', $englishName);
        $this->assertSame('Taxonomy cache bangla', $banglaName);

        $warmNames = [];

        $this->assertSame(0, $this->countQueries(function () use ($category, &$warmNames): void {
            $warmNames = [
                app(CategoryService::class)->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)->firstWhere('id', $category->id)?->name,
                useContentLanguage('bn', fn () => app(CategoryService::class)
                    ->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)
                    ->firstWhere('id', $category->id)?->name),
            ];
        }));
        $this->assertSame(['Taxonomy cache english', 'Taxonomy cache bangla'], $warmNames);
    }

    public function test_warm_category_reads_run_no_queries_and_a_category_save_refreshes_them(): void
    {
        $category = $this->createCategory(BusinessModule::RETAIL, name: 'Taxonomy cache before');
        $categoryService = app(CategoryService::class);

        $categoryService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY);
        $categoryService->getCachedHomeList();
        $categoryService->getCachedMenuRoots();
        $categoryService->getFindWhatYouNeedPage(page: 1);
        $categoryService->getCachedFindWhatYouNeedList();
        $categoryService->getCachedTree(withProductCounts: true);
        $categoryService->getCachedHomeCategorySectionIds();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $categoryService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY);
        $categoryService->getCachedHomeList();
        $categoryService->getCachedMenuRoots();
        $categoryService->getFindWhatYouNeedPage(page: 1);
        $categoryService->getCachedFindWhatYouNeedList();
        $categoryService->getCachedTree(withProductCounts: true);
        $categoryService->getCachedHomeCategorySectionIds();

        $warmQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $warmQueryCount);

        $category->update(['name' => 'Taxonomy cache after']);

        $servedRightAfterWrite = $categoryService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY)->pluck('name', 'id');

        $this->assertSame('Taxonomy cache after', $servedRightAfterWrite[$category->id], 'The first read after a write must show the new name.');
        $this->assertCount(0, defer());
    }

    public function test_home_section_ids_hold_category_and_product_ids_only(): void
    {
        $category = $this->createCategory(BusinessModule::RETAIL);
        $product = $this->createProduct(categoryId: $category->id);

        $sectionIds = app(CategoryService::class)->getCachedHomeCategorySectionIds();

        $this->assertArrayHasKey($category->id, $sectionIds);
        $this->assertSame([$product->id], $sectionIds[$category->id]);
        $this->assertContains($category->id, app(CategoryService::class)->getCachedHomeList()->pluck('id')->all());
    }

    public function test_color_name_map_is_served_warm_and_refreshed_by_a_color_save(): void
    {
        $color = Color::create(['name' => 'Taxonomy cache colour', 'code' => '#'.strtoupper(Str::random(6))]);
        $colorService = app(ColorService::class);

        $this->assertSame('Taxonomy cache colour', $colorService->getCachedNameMap()[$color->code]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $colorService->getCachedNameMap();
        $warmQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $warmQueryCount);

        $color->update(['name' => 'Taxonomy cache colour renamed']);

        $this->assertSame('Taxonomy cache colour renamed', $colorService->getCachedNameMap()[$color->code]);
    }

    public function test_unknown_offer_types_share_the_default_facet_entry(): void
    {
        $brandService = app(BrandService::class);

        $brandService->getCachedFacetList(offerType: 'not-an-offer');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $brandService->getCachedFacetList(offerType: 'another-unknown-offer');
        $brandService->getCachedFacetList();
        $warmQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $warmQueryCount);
    }

    public function test_offer_facets_are_served_warm_until_the_promotions_group_rotates(): void
    {
        $facetReads = $this->offerFacetReads();

        foreach ($facetReads as $read) {
            $read();
        }

        foreach ($facetReads as $name => $read) {
            $this->assertSame(0, $this->countQueries($read), "{$name} should be served warm");
        }

        AppCache::forgetGroup(CacheGroup::PROMOTIONS);

        foreach ($facetReads as $name => $read) {
            $this->assertGreaterThan(0, $this->countQueries(fn () => $this->readThenFinishResponse(read: $read)), "{$name} should rebuild after a promotions rotation");
            $this->assertSame(0, $this->countQueries($read), "{$name} should be served warm after its rebuild");
        }
    }

    public function test_product_dependent_taxonomy_lists_rebuild_when_the_products_group_rotates(): void
    {
        $categoryService = app(CategoryService::class);
        $brandService = app(BrandService::class);
        $authorService = app(AuthorService::class);
        $publishingHouseService = app(PublishingHouseService::class);

        $reads = [
            'category home list' => fn () => $categoryService->getCachedHomeList(),
            'category menu roots' => fn () => $categoryService->getCachedMenuRoots(),
            'category find what you need page' => fn () => $categoryService->getFindWhatYouNeedPage(page: 1),
            'category header list' => fn () => $categoryService->getCachedHeaderList(limit: 5),
            'category position list' => fn () => $categoryService->getCachedPositionList(position: CategoryService::POSITION_CATEGORY),
            'category find what you need' => fn () => $categoryService->getCachedFindWhatYouNeedList(),
            'category tree with counts' => fn () => $categoryService->getCachedTree(withProductCounts: true),
            'category home section ids' => fn () => $categoryService->getCachedHomeCategorySectionIds(),
            'brand active list' => fn () => $brandService->getCachedActiveList(),
            'brand menu list' => fn () => $brandService->getCachedMenuList(limit: 5),
            'popular tags' => fn () => app(TagService::class)->getCachedPopularList(limit: 5),
            'ranked authors' => fn () => $authorService->getCachedListRankedByProducts(),
            'ranked publishing houses' => fn () => $publishingHouseService->getCachedListRankedByProducts(),
            ...$this->offerFacetReads(),
        ];

        foreach ($reads as $read) {
            $read();
        }

        foreach ($reads as $name => $read) {
            $this->assertSame(0, $this->countQueries($read), "{$name} should be served warm");
        }

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        foreach ($reads as $name => $read) {
            $this->assertGreaterThan(0, $this->countQueries(fn () => $this->readThenFinishResponse(read: $read)), "{$name} should rebuild after a products rotation");
            $this->assertSame(0, $this->countQueries($read), "{$name} should be served warm after its rebuild");
        }
    }

    public function test_attribute_list_is_served_warm_and_refreshed_by_a_query_builder_rename(): void
    {
        $attribute = Attribute::create(['name' => 'Taxonomy cache attribute '.Str::random(8), 'business_module' => BusinessModule::RETAIL]);
        $attributeService = app(AttributeService::class);

        $this->assertContains($attribute->id, $attributeService->getCachedList()->pluck('id')->all());
        $this->assertSame(0, $this->countQueries(fn () => $attributeService->getCachedList()));

        $renamed = 'Taxonomy cache attribute renamed '.Str::random(8);
        $attributeService->updateWhere(params: ['id' => $attribute->id], data: ['name' => $renamed]);

        $this->assertSame($renamed, $attributeService->getCachedList()->firstWhere('id', $attribute->id)?->getRawOriginal('name'));
    }

    public function test_ranked_author_list_appends_the_unknown_row_per_call_without_storing_it(): void
    {
        $authorService = app(AuthorService::class);

        $withUnknown = $authorService->getCachedListRankedByProducts(unattachedProductCount: 3);
        $withoutUnknown = $authorService->getCachedListRankedByProducts();

        $this->assertSame(AuthorService::UNKNOWN_ID, $withUnknown->last()->id);
        $this->assertSame($withUnknown->count() - 1, $withoutUnknown->count());
        $this->assertNotContains(AuthorService::UNKNOWN_ID, $withoutUnknown->pluck('id')->all());
    }

    /**
     * @return array<string, callable>
     */
    private function offerFacetReads(): array
    {
        $categoryService = app(CategoryService::class);
        $brandService = app(BrandService::class);

        return [
            'category facet tree' => fn () => $categoryService->getCachedFacetTree(
                offerType: ProductRetailService::OFFER_FLASH_DEALS,
                filters: [CategoryService::FILTER_HAS_FLASH_DEAL_PRODUCTS => true],
                productCountFilters: [CategoryService::COUNT_FILTER_FLASH_DEAL_ONLY => true],
            ),
            'brand facet list' => fn () => $brandService->getCachedFacetList(
                offerType: ProductRetailService::OFFER_FLASH_DEALS,
                filters: [BrandService::FILTER_HAS_FLASH_DEAL_PRODUCTS => true],
                productCountFilters: [BrandService::COUNT_FILTER_FLASH_DEAL_ONLY => true],
            ),
            'author offer facets' => fn () => app(AuthorService::class)->getCachedOfferFacetList(offerType: ProductRetailService::OFFER_FLASH_DEALS, dealId: null, productIds: [1, 2]),
            'publishing house offer facets' => fn () => app(PublishingHouseService::class)->getCachedOfferFacetList(offerType: ProductRetailService::OFFER_FLASH_DEALS, dealId: null, productIds: [1, 2]),
        ];
    }

    private function readThenFinishResponse(callable $read): void
    {
        $read();

        defer()->invoke();
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function createCategory(string $businessModule, ?string $name = null): Category
    {
        $name ??= 'Taxonomy cache '.Str::random(8);

        return Category::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'icon' => 'def.png',
            'parent_id' => 0,
            'position' => CategoryService::POSITION_CATEGORY,
            'priority' => 0,
            'home_status' => 1,
            'business_module' => $businessModule,
        ]);
    }

    private function createChildCategory(Category $parent, int $priority): Category
    {
        $name = 'Taxonomy cache child '.Str::random(8);

        return Category::create([
            'name' => $name,
            'slug' => Str::slug($name),
            'icon' => 'def.png',
            'parent_id' => $parent->id,
            'position' => CategoryService::POSITION_SUB_CATEGORY,
            'priority' => $priority,
            'home_status' => 1,
            'business_module' => $parent->business_module,
        ]);
    }

    private function createBrand(string $businessModule): Brand
    {
        $name = 'Taxonomy cache brand '.Str::random(8);

        return Brand::create([
            'name' => $name,
            'slug' => Str::slug($name),
            'image' => 'def.png',
            'status' => 1,
            'business_module' => $businessModule,
        ]);
    }

    private function createProduct(int $categoryId): Product
    {
        $name = 'Taxonomy cache product '.Str::random(8);

        return Product::create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'shop_id' => 1,
            'name' => $name,
            'slug' => Str::slug($name),
            'category_id' => $categoryId,
            'unit' => 'pc',
            'product_type' => 'physical',
            'unit_price' => 10,
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
        ]);
    }
}
