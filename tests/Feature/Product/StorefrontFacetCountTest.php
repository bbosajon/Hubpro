<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Brand;
use App\Models\Product;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

use function Illuminate\Support\defer;

#[Group('serial')]
class StorefrontFacetCountTest extends TestCase
{
    use DatabaseTransactions;

    private const KEYWORD = 'Qzxlumen';

    private int $brandId;

    private int $inactiveBrandId;

    private int $categoryId;

    private int $subCategoryId;

    private int $subSubCategoryId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['search.driver' => 'like']);

        foreach (['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi'] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();

        $this->brandId = $this->insertBrand(status: 1);
        $this->inactiveBrandId = $this->insertBrand(status: 0);
        $this->categoryId = $this->insertCategory(position: CategoryService::POSITION_CATEGORY, parentId: 0);
        $this->subCategoryId = $this->insertCategory(position: CategoryService::POSITION_SUB_CATEGORY, parentId: $this->categoryId);
        $this->subSubCategoryId = $this->insertCategory(position: CategoryService::POSITION_SUB_SUB_CATEGORY, parentId: $this->subCategoryId);

        $this->insertProduct(label: 'full-path', attributes: ['sub_category_id' => $this->subCategoryId, 'sub_sub_category_id' => $this->subSubCategoryId, 'discount' => 5]);
        $this->insertProduct(label: 'sub-only', attributes: ['sub_category_id' => $this->subCategoryId]);
        $this->insertProduct(label: 'top-only');
        $this->insertProduct(label: 'inactive', attributes: ['status' => 0, 'sub_category_id' => $this->subCategoryId]);
        $this->insertProduct(label: 'hidden-brand', attributes: ['brand_id' => $this->inactiveBrandId, 'sub_sub_category_id' => $this->subSubCategoryId]);
        $this->insertProduct(label: 'digital', attributes: ['product_type' => 'digital', 'brand_id' => null, 'discount' => 3]);

        app(ProductCategoryFacetCountService::class)->refreshCategories(categoryIdsByColumn: [
            'category_id' => [$this->categoryId],
            'sub_category_id' => [$this->subCategoryId],
            'sub_sub_category_id' => [$this->subSubCategoryId],
        ]);
    }

    public function test_category_trees_stamp_the_counts_the_per_category_subqueries_give(): void
    {
        $categoryService = app(CategoryService::class);
        $productService = app(ProductRetailService::class);

        foreach ([[], [CategoryService::COUNT_FILTER_DISCOUNTED_ONLY => true]] as $countFilters) {
            $expected = $categoryService->getList(dataLimit: 'all', sortBy: CategoryService::SORT_LIST_PRIORITY, withProductCounts: true, productCountFilters: $countFilters);
            $stamped = $categoryService->getList(
                dataLimit: 'all',
                sortBy: CategoryService::SORT_LIST_PRIORITY,
                withProductCounts: true,
                productCounts: $productService->getActiveCategoryCountResolver(isDiscountedOnly: $countFilters !== []),
            );

            $this->assertSame($this->treeCounts($expected), $this->treeCounts($stamped));
        }

        $counts = $this->treeCounts($categoryService->getList(dataLimit: 'all', withProductCounts: true, productCounts: $productService->getActiveCategoryCountResolver()));

        $this->assertSame(4, $counts['0:'.$this->categoryId]);
        $this->assertSame(2, $counts['1:'.$this->subCategoryId]);
        $this->assertSame(1, $counts['2:'.$this->subSubCategoryId]);
    }

    public function test_brand_lists_stamp_the_counts_the_brand_product_subquery_gives(): void
    {
        $brandService = app(BrandService::class);

        $expected = $brandService->getList(dataLimit: 'all', withCount: [BrandService::COUNT_RELATION_PRODUCTS], filters: ['status' => 1], sortBy: BrandService::SORT_PRIORITY);
        $stamped = $brandService->getList(dataLimit: 'all', filters: ['status' => 1], sortBy: BrandService::SORT_PRIORITY, productCounts: app(ProductRetailService::class)->getActiveBrandCounts());

        $this->assertSame(
            $expected->mapWithKeys(fn (Model $brand): array => [$brand->id => (int) $brand->brand_products_count])->all(),
            $stamped->mapWithKeys(fn (Model $brand): array => [$brand->id => (int) $brand->brand_products_count])->all(),
        );
        $this->assertSame(3, (int) $stamped->firstWhere('id', $this->brandId)->brand_products_count);
    }

    public function test_the_plain_and_discounted_list_totals_match_a_live_count_without_counting_the_list(): void
    {
        $service = app(ProductRetailService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $plain = $service->getStorefrontList(dataLimit: 2);
        $discounted = $service->getStorefrontList(
            filters: [ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_DISCOUNTED, ProductRetailService::FILTER_CLEARANCE_PRODUCT_IDS => []],
            dataLimit: 2,
        );

        $listCounts = array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql): bool => str_starts_with($sql, 'select count(*) as aggregate from `products`'),
        );

        DB::disableQueryLog();

        $this->assertSame(Product::query()->active()->where('business_module', BusinessModule::RETAIL)->count(), $plain->total());
        $this->assertSame(Product::query()->active()->where('business_module', BusinessModule::RETAIL)->where('discount', '!=', 0)->count(), $discounted->total());
        $this->assertSame([], array_values($listCounts));
    }

    public function test_cached_facet_counts_follow_a_product_and_a_brand_change(): void
    {
        $categoryService = app(CategoryService::class);
        $brandService = app(BrandService::class);
        $productService = app(ProductRetailService::class);
        $categoryCount = fn (): int => (int) $categoryService->getCachedFacetTree(productCounts: $productService->getActiveCategoryCountResolver())
            ->firstWhere('id', $this->categoryId)->product_count;
        $brandCount = fn (): int => (int) $brandService->getCachedFacetList(productCounts: $productService->getActiveBrandCountResolver())
            ->firstWhere('id', $this->brandId)->brand_products_count;

        $this->assertSame(4, $categoryCount());
        $this->assertSame(3, $brandCount());

        Product::query()->forceCreate($this->productAttributes(label: 'added-later'));

        $this->assertSame(5, $categoryCount(), 'The first read after a product change is exact.');
        $this->assertSame(4, $brandCount());

        defer()->invoke();

        $this->assertSame(5, $categoryCount());
        $this->assertSame(4, $brandCount());

        Brand::query()->whereKey($this->brandId)->firstOrFail()->update(['status' => 0]);

        $this->assertSame(1, $categoryCount(), 'The first read after a brand change is exact.');

        defer()->invoke();

        $this->assertSame(1, $categoryCount());
    }

    public function test_a_keyword_list_matches_names_once_per_request_and_not_at_all_when_warm(): void
    {
        $service = app(ProductRetailService::class);
        $filters = [ProductRetailService::FILTER_SEARCH => self::KEYWORD];

        DB::flushQueryLog();
        DB::enableQueryLog();

        $firstPage = $service->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 2, page: 1);
        $coldMatches = $this->nameMatchQueries();

        DB::flushQueryLog();

        $warmPage = app(ProductRetailService::class)->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 2, page: 1);
        $warmMatches = $this->nameMatchQueries();

        DB::disableQueryLog();

        $expected = $service->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 'all')->pluck('id')->all();

        $this->assertCount(1, $coldMatches);
        $this->assertSame([], $warmMatches);
        $this->assertSame(4, $firstPage->total());
        $this->assertSame(array_slice($expected, 0, 2), collect($firstPage->items())->pluck('id')->all());
        $this->assertSame(collect($firstPage->items())->pluck('id')->all(), collect($warmPage->items())->pluck('id')->all());
    }

    public function test_a_storefront_keyword_list_matches_names_once_and_keeps_its_order_and_total(): void
    {
        $service = app(ProductRetailService::class);
        $filters = [ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH, ProductRetailService::FILTER_SEARCH => self::KEYWORD];

        $expected = collect($service->getStorefrontList(filters: $filters, dataLimit: 50)->items())->pluck('id')->all();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $pages = [
            ...collect(app(ProductRetailService::class)->getStorefrontList(filters: $filters, dataLimit: 2, page: 1)->items())->pluck('id')->all(),
            ...collect(app(ProductRetailService::class)->getStorefrontList(filters: $filters, dataLimit: 2, page: 2)->items())->pluck('id')->all(),
        ];
        $matches = $this->nameMatchQueries();

        DB::disableQueryLog();

        $this->assertCount(4, $expected);
        $this->assertSame($expected, $pages);
        $this->assertSame([], $matches);
    }

    private function nameMatchQueries(): array
    {
        return array_values(array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_contains($query['query'], '`name` like') && in_array('%'.self::KEYWORD.'%', $query['bindings'], true),
        ));
    }

    /**
     * @return array<string, int>
     */
    private function treeCounts(Collection $categories): array
    {
        $counts = [];

        foreach ($categories as $category) {
            $counts['0:'.$category->id] = (int) $category->product_count;

            foreach ($category->childes as $subCategory) {
                $counts['1:'.$subCategory->id] = (int) $subCategory->sub_category_product_count;

                foreach ($subCategory->childes as $subSubCategory) {
                    $counts['2:'.$subSubCategory->id] = (int) $subSubCategory->sub_sub_category_product_count;
                }
            }
        }

        ksort($counts);

        return $counts;
    }

    private function insertBrand(int $status): int
    {
        return DB::table('brands')->insertGetId([
            'name' => 'Facet count brand '.uniqid(),
            'image' => 'def.png',
            'status' => $status,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertCategory(int $position, int $parentId): int
    {
        return DB::table('categories')->insertGetId([
            'name' => 'Facet count category '.$position.' '.uniqid(),
            'slug' => 'facet-count-category-'.$position.'-'.uniqid(),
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

    private function insertProduct(string $label, array $attributes = []): int
    {
        return DB::table('products')->insertGetId($this->productAttributes(label: $label, attributes: $attributes));
    }

    private function productAttributes(string $label, array $attributes = []): array
    {
        return [
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => self::KEYWORD.' '.$label,
            'slug' => 'facet-count-'.$label.'-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => $this->categoryId,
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
        ];
    }
}
