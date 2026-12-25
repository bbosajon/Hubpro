<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Events\ProductFacetsChangedEvent;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\CategoryService;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class ProductCategoryFacetCountTest extends TestCase
{
    use DatabaseTransactions;

    private int $brandId;

    private int $categoryId;

    private int $otherCategoryId;

    private int $subCategoryId;

    private int $subSubCategoryId;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi'] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();

        $this->brandId = $this->insertBrand(status: 1);
        $this->categoryId = $this->insertCategory(position: CategoryService::POSITION_CATEGORY, parentId: 0);
        $this->otherCategoryId = $this->insertCategory(position: CategoryService::POSITION_CATEGORY, parentId: 0);
        $this->subCategoryId = $this->insertCategory(position: CategoryService::POSITION_SUB_CATEGORY, parentId: $this->categoryId);
        $this->subSubCategoryId = $this->insertCategory(position: CategoryService::POSITION_SUB_SUB_CATEGORY, parentId: $this->subCategoryId);

        app(ProductCategoryFacetCountService::class)->rebuild();
    }

    public function test_a_saved_product_is_counted_under_its_category_sub_category_and_sub_sub_category(): void
    {
        $this->createProduct(attributes: ['discount' => 5]);
        $this->createProduct(attributes: ['sub_sub_category_id' => null]);

        $this->assertSame(2, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertSame(2, $this->summaryCount(column: 'sub_category_id', categoryId: $this->subCategoryId));
        $this->assertSame(1, $this->summaryCount(column: 'sub_sub_category_id', categoryId: $this->subSubCategoryId));
        $this->assertSame(1, (int) DB::table(ProductCategoryFacetCountService::TABLE)->where(['category_column' => 'category_id', 'category_id' => $this->categoryId])->sum('discounted_count'));
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_moving_a_product_to_another_category_moves_its_count(): void
    {
        $product = $this->createProduct();

        $product->update(['category_id' => $this->otherCategoryId, 'sub_category_id' => null, 'sub_sub_category_id' => null]);

        $this->assertSame(0, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertSame(1, $this->summaryCount(column: 'category_id', categoryId: $this->otherCategoryId));
        $this->assertSame(0, $this->summaryCount(column: 'sub_category_id', categoryId: $this->subCategoryId));
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_a_status_toggle_and_a_delete_refresh_the_visible_counts(): void
    {
        $product = $this->createProduct();
        $this->createProduct();
        $productService = app(ProductRetailService::class);

        $productService->updateStatus(id: $product->id, status: false);

        $this->assertSame(1, $this->visibleCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertStorefrontCountsMatchALiveCount();

        $product->delete();

        $this->assertSame(1, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_category_and_brand_shifts_refresh_the_counts(): void
    {
        $this->createProduct();
        $this->createProduct();
        $productService = app(ProductRetailService::class);

        $productService->updateShift(type: ProductRetailService::SHIFT_CATEGORY, fromId: $this->categoryId, toId: $this->otherCategoryId);

        $this->assertSame(0, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertSame(2, $this->summaryCount(column: 'category_id', categoryId: $this->otherCategoryId));
        $this->assertSame(0, $this->summaryCount(column: 'sub_category_id', categoryId: $this->subCategoryId));
        $this->assertStorefrontCountsMatchALiveCount();

        $productService->updateShift(type: ProductRetailService::SHIFT_BRAND, fromId: $this->brandId, toId: $this->insertBrand(status: 0));

        $this->assertSame(0, $this->visibleCount(column: 'category_id', categoryId: $this->otherCategoryId));
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_sub_category_moves_refresh_the_old_and_new_paths(): void
    {
        $this->createProduct(attributes: ['sub_sub_category_id' => null]);
        $this->createProduct(attributes: ['sub_sub_category_id' => null]);
        $productService = app(ProductRetailService::class);

        $productService->updateCategoryPathShift(type: ProductRetailService::SHIFT_SUB_CATEGORY, fromId: $this->subCategoryId, categoryPath: [$this->otherCategoryId, $this->subCategoryId]);

        $this->assertSame(0, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertSame(2, $this->summaryCount(column: 'category_id', categoryId: $this->otherCategoryId));
        $this->assertSame(2, $this->summaryCount(column: 'sub_category_id', categoryId: $this->subCategoryId));
        $this->assertStorefrontCountsMatchALiveCount();

        $productService->updateParentCategory(subCategoryId: $this->subCategoryId, parentCategoryId: $this->categoryId);

        $this->assertSame(2, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertSame(0, $this->summaryCount(column: 'category_id', categoryId: $this->otherCategoryId));
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_bulk_create_and_bulk_delete_refresh_the_counts(): void
    {
        $productService = app(ProductRetailService::class);
        $codes = ['FCA'.random_int(1000, 9999), 'FCB'.random_int(1000, 9999)];

        $productService->createMany(
            products: array_map(fn (string $code): array => $this->productAttributes(attributes: ['code' => $code]), $codes),
            codes: $codes,
        );

        $this->assertSame(2, $this->summaryCount(column: 'sub_sub_category_id', categoryId: $this->subSubCategoryId));
        $this->assertStorefrontCountsMatchALiveCount();

        $productService->deleteMany(filters: ['category_id' => $this->categoryId]);

        $this->assertSame(0, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_a_discount_change_inside_a_transaction_refreshes_the_discounted_count(): void
    {
        $product = $this->createProduct();

        DB::transaction(fn () => $product->update(['discount' => 2]));

        $this->assertSame(1, (int) DB::table(ProductCategoryFacetCountService::TABLE)->where(['category_column' => 'category_id', 'category_id' => $this->categoryId])->sum('discounted_count'));
        $this->assertSame(1, app(ProductRetailService::class)->getActiveCountsByCategory(column: 'sub_category_id', categoryIds: [$this->subCategoryId], isDiscountedOnly: true)[$this->subCategoryId] ?? 0);
    }

    public function test_a_product_without_a_sub_category_adds_no_uncategorised_sub_rows(): void
    {
        $this->createProduct(attributes: ['sub_category_id' => null, 'sub_sub_category_id' => null]);

        $this->assertSame(1, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertSame(0, DB::table(ProductCategoryFacetCountService::TABLE)->where('category_column', '!=', 'category_id')->where(fn ($query) => $query->whereNull('category_id')->orWhere('category_id', 0))->count());
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_a_refresh_that_changes_counts_drops_counts_cached_from_the_old_summary(): void
    {
        $product = $this->createProduct();
        $productService = app(ProductRetailService::class);

        DB::table('products')->where('id', $product->id)->update(['status' => 0]);
        AppCache::forgetGroup(CacheGroup::PRODUCTS);
        $this->assertSame(1, $productService->getActiveCountsByCategory(column: 'category_id', categoryIds: [$this->categoryId])[$this->categoryId] ?? 0);

        event(ProductFacetsChangedEvent::forProductRows(productRows: [$product->getAttributes()]));

        $this->assertSame(0, $productService->getActiveCountsByCategory(column: 'category_id', categoryIds: [$this->categoryId])[$this->categoryId] ?? 0);
    }

    public function test_the_first_refresh_into_an_empty_summary_rebuilds_every_category(): void
    {
        $this->createProduct();
        DB::table('products')->insert($this->productAttributes(attributes: ['category_id' => $this->otherCategoryId, 'sub_category_id' => null, 'sub_sub_category_id' => null]));
        DB::table(ProductCategoryFacetCountService::TABLE)->delete();

        app(ProductCategoryFacetCountService::class)->refreshCategories(categoryIdsByColumn: ['category_id' => [$this->categoryId]]);

        $this->assertSame(1, $this->summaryCount(column: 'category_id', categoryId: $this->otherCategoryId));
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_a_rebuild_reports_and_repairs_the_drift_a_raw_insert_leaves(): void
    {
        $this->createProduct();
        DB::table('products')->insert($this->productAttributes());

        $service = app(ProductCategoryFacetCountService::class);

        $this->assertGreaterThan(0, $service->rebuild());
        $this->assertSame(2, $this->summaryCount(column: 'category_id', categoryId: $this->categoryId));
        $this->assertSame(0, $service->rebuild());
        $this->assertStorefrontCountsMatchALiveCount();
    }

    public function test_storefront_counts_read_the_summary_instead_of_grouping_products(): void
    {
        $this->createProduct();
        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        DB::flushQueryLog();
        DB::enableQueryLog();

        app(ProductRetailService::class)->getActiveCountsByCategory(column: 'category_id', categoryIds: [$this->categoryId]);
        app(ProductRetailService::class)->getActiveTotal();

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $groupedProductScans = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'force index (`idx_products_'));
        $summaryReads = array_filter($queries, fn (string $sql): bool => str_contains($sql, '`'.ProductCategoryFacetCountService::TABLE.'`'));

        $this->assertSame([], array_values($groupedProductScans));
        $this->assertNotSame([], $summaryReads);
    }

    public function test_storefront_counts_group_the_summary_rows_once_instead_of_regrouping_every_visibility_group(): void
    {
        $this->createProduct();
        $this->createProduct(['discount' => 5]);
        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $categoryCounts = app(ProductRetailService::class)->getActiveCountsByCategory(column: 'sub_category_id', categoryIds: [$this->subCategoryId]);
        $discountedCounts = app(ProductRetailService::class)->getActiveCountsByCategory(column: 'sub_category_id', categoryIds: [$this->subCategoryId], isDiscountedOnly: true);
        app(ProductRetailService::class)->getActiveBrandCounts();

        $summaryReads = array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql): bool => str_contains($sql, '`'.ProductCategoryFacetCountService::TABLE.'`') && str_contains($sql, 'SUM(product_count)'),
        ));
        DB::disableQueryLog();

        $this->assertSame([$this->subCategoryId => 2], $categoryCounts);
        $this->assertSame([$this->subCategoryId => 1], $discountedCounts);
        $this->assertCount(2, $summaryReads);

        foreach ($summaryReads as $sql) {
            $this->assertStringNotContainsString('from (select', $sql);
            $this->assertStringContainsString('from `'.ProductCategoryFacetCountService::TABLE.'` as `products`', $sql);
        }

        $this->assertStringEndsWith('group by `category_id`', $summaryReads[0]);
        $this->assertStorefrontCountsMatchALiveCount();
    }

    private function assertStorefrontCountsMatchALiveCount(): void
    {
        $productService = app(ProductRetailService::class);
        $categoryIds = [$this->categoryId, $this->otherCategoryId, $this->subCategoryId, $this->subSubCategoryId];

        AppCache::forgetGroup(CacheGroup::PRODUCTS);
        $fromSummary = [
            ...array_map(fn (string $column): array => $productService->getActiveCountsByCategory(column: $column, categoryIds: $categoryIds), array_keys(ProductCategoryFacetCountService::CATEGORY_COLUMN_INDEXES)),
            $productService->getActiveBrandCounts(),
            $productService->getActiveTotal(),
        ];

        DB::table(ProductCategoryFacetCountService::TABLE)->delete();
        AppCache::forgetGroup(CacheGroup::PRODUCTS);
        $live = [
            ...array_map(fn (string $column): array => $productService->getActiveCountsByCategory(column: $column, categoryIds: $categoryIds), array_keys(ProductCategoryFacetCountService::CATEGORY_COLUMN_INDEXES)),
            $productService->getActiveBrandCounts(),
            $productService->getActiveTotal(),
        ];

        app(ProductCategoryFacetCountService::class)->rebuild();
        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->assertSame($this->sortedByKey(figures: $live), $this->sortedByKey(figures: $fromSummary));
    }

    private function sortedByKey(array $figures): array
    {
        return array_map(function (mixed $figure): mixed {
            if (is_array($figure)) {
                ksort($figure);
            }

            return $figure;
        }, $figures);
    }

    private function summaryCount(string $column, int $categoryId): int
    {
        return (int) DB::table(ProductCategoryFacetCountService::TABLE)
            ->where(['category_column' => $column, 'category_id' => $categoryId])
            ->sum('product_count');
    }

    private function visibleCount(string $column, int $categoryId): int
    {
        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        return app(ProductRetailService::class)->getActiveCountsByCategory(column: $column, categoryIds: [$categoryId])[$categoryId] ?? 0;
    }

    private function createProduct(array $attributes = []): Product
    {
        return Product::query()->forceCreate($this->productAttributes(attributes: $attributes));
    }

    private function insertBrand(int $status): int
    {
        return DB::table('brands')->insertGetId([
            'name' => 'Facet summary brand '.uniqid(),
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
            'name' => 'Facet summary category '.$position.' '.uniqid(),
            'slug' => 'facet-summary-category-'.$position.'-'.uniqid(),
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

    private function productAttributes(array $attributes = []): array
    {
        return [
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Facet summary product '.uniqid(),
            'slug' => 'facet-summary-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => $this->categoryId,
            'sub_category_id' => $this->subCategoryId,
            'sub_sub_category_id' => $this->subSubCategoryId,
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
