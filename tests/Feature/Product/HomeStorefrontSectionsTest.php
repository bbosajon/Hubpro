<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class HomeStorefrontSectionsTest extends TestCase
{
    use DatabaseTransactions;

    private const HOME_LIMIT = 3;

    private int $categoryId;

    private int $sparseCategoryId;

    private int $brandId;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi', 'category_wise_product_list_priority' => ['custom_sorting_status' => 0]] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();
        Cache::flush();

        $this->categoryId = $this->insertCategory();
        $this->sparseCategoryId = $this->insertCategory();
        $this->brandId = DB::table('brands')->insertGetId([
            'name' => 'Home sections brand '.uniqid(),
            'image' => 'def.png',
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_home_category_rows_rank_ordered_products_by_order_lines_and_fill_with_the_newest_unordered_ones(): void
    {
        $twoLines = $this->insertProduct(categoryId: $this->categoryId);
        $fiveLines = $this->insertProduct(categoryId: $this->categoryId);
        $olderTie = $this->insertProduct(categoryId: $this->categoryId);
        $newerTie = $this->insertProduct(categoryId: $this->categoryId);
        $this->insertProduct(categoryId: $this->categoryId);
        $this->insertOrderLines(productId: $twoLines, count: 2);
        $this->insertOrderLines(productId: $fiveLines, count: 5);
        $this->insertOrderLines(productId: $olderTie, count: 1);
        $this->insertOrderLines(productId: $newerTie, count: 1);

        $sparseOrdered = $this->insertProduct(categoryId: $this->sparseCategoryId);
        $sparseOlder = $this->insertProduct(categoryId: $this->sparseCategoryId);
        $sparseNewer = $this->insertProduct(categoryId: $this->sparseCategoryId);
        $this->insertProduct(categoryId: $this->sparseCategoryId, attributes: ['status' => 0]);
        $this->insertOrderLines(productId: $sparseOrdered, count: 1);

        $sectionIds = app(CategoryService::class)->getCachedHomeCategorySectionIds(productLimit: self::HOME_LIMIT);

        $this->assertSame([$fiveLines, $twoLines, $newerTie], $sectionIds[$this->categoryId]);
        $this->assertSame([$sparseOrdered, $sparseNewer, $sparseOlder], $sectionIds[$this->sparseCategoryId]);
    }

    public function test_the_recommended_discounted_product_is_always_an_active_discounted_one(): void
    {
        DB::table('products')->where('business_module', BusinessModule::RETAIL)->where('discount', '!=', 0)->update(['discount' => 0]);

        $discounted = [
            $this->insertProduct(categoryId: $this->categoryId, attributes: ['discount' => 5]),
            $this->insertProduct(categoryId: $this->categoryId, attributes: ['discount' => 1]),
        ];
        $this->insertProduct(categoryId: $this->categoryId, attributes: ['discount' => 7, 'status' => 0]);
        $this->insertProduct(categoryId: $this->categoryId);

        $service = app(ProductRetailService::class);

        foreach (range(1, 6) as $attempt) {
            Cache::flush();
            $this->assertContains((int) $service->getCachedRandomDiscountedProduct()?->id, $discounted);
        }
    }

    public function test_the_home_brand_list_counts_equal_the_per_brand_product_subquery(): void
    {
        $this->insertProduct(categoryId: $this->categoryId, attributes: ['brand_id' => $this->brandId]);
        $this->insertProduct(categoryId: $this->sparseCategoryId, attributes: ['brand_id' => $this->brandId]);
        $this->insertProduct(categoryId: $this->categoryId, attributes: ['brand_id' => $this->brandId, 'status' => 0]);
        app(ProductCategoryFacetCountService::class)->rebuild();

        $brandService = app(BrandService::class);
        $expected = $brandService->getCachedActiveList()->mapWithKeys(fn (Model $brand): array => [$brand->id => (int) $brand->brand_products_count])->all();

        Cache::flush();
        $stamped = $brandService->getCachedActiveList(productCounts: app(ProductRetailService::class)->getActiveBrandCountResolver())
            ->mapWithKeys(fn (Model $brand): array => [$brand->id => (int) $brand->brand_products_count])
            ->all();

        $this->assertSame($expected, $stamped);
        $this->assertSame(2, $stamped[$this->brandId]);
    }

    private function insertCategory(): int
    {
        return DB::table('categories')->insertGetId([
            'name' => 'Home sections category '.uniqid(),
            'slug' => 'home-sections-category-'.uniqid(),
            'icon' => 'def.png',
            'parent_id' => 0,
            'position' => CategoryService::POSITION_CATEGORY,
            'priority' => 0,
            'home_status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(int $categoryId, array $attributes = []): int
    {
        $id = DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Home sections product '.uniqid(),
            'slug' => 'home-sections-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([['id' => (string) $categoryId, 'position' => 1]]),
            'category_id' => $categoryId,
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

        DB::table('products_retail')->insert(['product_id' => $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function insertOrderLines(int $productId, int $count): void
    {
        foreach (range(1, $count) as $line) {
            DB::table('order_details')->insert([
                'product_id' => $productId,
                'seller_id' => 1,
                'qty' => 1,
                'price' => 10,
                'tax' => 0,
                'discount' => 0,
                'delivery_status' => 'pending',
                'payment_status' => 'unpaid',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
