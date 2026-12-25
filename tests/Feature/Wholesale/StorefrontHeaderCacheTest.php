<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\CustomerService;
use App\Services\New\ProductCategoryFacetCountService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\BrandService;
use Modules\Wholesale\app\Services\CategoryService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\ShopService;
use Modules\Wholesale\app\View\Composers\Web\HeaderComposer;
use ReflectionMethod;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class StorefrontHeaderCacheTest extends TestCase
{
    use DatabaseTransactions;
    use RequiresWholesaleAddon;

    private const HEADER_TABLES = ['products', 'product_category_facet_counts', 'categories', 'brands', 'shops', 'sellers', 'translations'];

    private Seller $seller;

    private Category $category;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['search.driver' => 'like']);

        $user = User::create([
            'name' => 'Header Cache Seller',
            'email' => 'header-cache-seller@example.test',
            'phone' => '10000000917',
            'password' => bcrypt('password'),
            'user_type' => 'seller',
        ]);

        $this->seller = Seller::create([
            'id' => $user->id,
            'email' => 'header-cache-seller@example.test',
            'f_name' => 'Header',
            'l_name' => 'Cache',
            'phone' => '10000000917',
            'password' => bcrypt('password'),
            'status' => 'approved',
            'is_verified' => 1,
        ]);

        Shop::create([
            'seller_id' => $this->seller->id,
            'name' => 'Header Cache Shop',
            'slug' => 'header-cache-shop-'.uniqid(),
            'address' => 'Header Cache Address',
            'contact' => '10000000917',
            'banner' => 'banner.png',
            'image' => 'shop.png',
        ]);

        $this->category = Category::create([
            'name' => 'Header Cache Category',
            'slug' => 'header-cache-category-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'priority' => 0,
            'status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
        ]);

        Category::create([
            'name' => 'Header Cache Sub Category',
            'slug' => 'header-cache-sub-category-'.uniqid(),
            'parent_id' => $this->category->id,
            'position' => 1,
            'priority' => 0,
            'status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
        ]);

        $this->brand = Brand::create([
            'name' => 'Header Cache Brand',
            'slug' => 'header-cache-brand-'.uniqid(),
            'image' => 'brand.png',
            'status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
        ]);

        $this->createWholesaleProduct(name: 'Header Cache Product A');
        $this->createWholesaleProduct(name: 'Header Cache Product B');
        $this->app->make(ProductCategoryFacetCountService::class)->rebuild();
    }

    public function test_header_lists_equal_the_uncached_queries(): void
    {
        $header = $this->buildHeader();

        $this->assertSame($this->expectedCategoryTree(), $this->categoryTree(categories: $header['headerWholesaleCategories']));
        $this->assertSame($this->expectedBrandRows(), $header['headerWholesaleBrands']->map(fn ($brand): array => [
            'id' => (int) $brand['id'],
            'name' => $brand['name'],
            'slug' => $brand['slug'],
            'image_full_url' => $brand['image_full_url'],
            'brand_products_count' => (int) $brand['brand_products_count'],
        ])->all());
        $this->assertSame($header['headerWholesaleBrands']->isNotEmpty(), $header['hasHeaderWholesaleBrands']);
        $this->assertSame($this->expectedManufacturerRows(), $header['headerWholesaleManufacturers']->map(fn ($shop): array => [
            'id' => (int) $shop->id,
            'name' => $shop->name,
            'slug' => $shop->slug,
            'has_verified_shop_badge' => $shop->has_verified_shop_badge,
        ])->all());
    }

    public function test_the_header_lists_show_the_first_page_whatever_page_the_product_list_is_on(): void
    {
        foreach (range(1, 12) as $index) {
            Category::create([
                'name' => "Header Page Category {$index}",
                'slug' => "header-page-category-{$index}-".uniqid(),
                'parent_id' => 0,
                'position' => 0,
                'priority' => 0,
                'status' => 1,
                'business_module' => BusinessModule::WHOLESALE,
            ]);

            Brand::create([
                'name' => "Header Page Brand {$index}",
                'slug' => "header-page-brand-{$index}-".uniqid(),
                'image' => 'brand.png',
                'status' => 1,
                'business_module' => BusinessModule::WHOLESALE,
            ]);
        }

        $expectedCategories = $this->expectedCategoryTree();
        $expectedBrandIds = array_column($this->expectedBrandRows(), 'id');

        $this->app['request']->query->set('page', '2');
        $header = $this->buildHeader();

        $this->assertSame($expectedCategories, $this->categoryTree(categories: $header['headerWholesaleCategories']));
        $this->assertSame($expectedBrandIds, $header['headerWholesaleBrands']->map(fn ($brand): int => (int) $brand['id'])->all());
    }

    public function test_a_warm_header_build_runs_no_catalogue_count_query(): void
    {
        $this->buildHeader();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->buildHeader();

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => $this->touchesHeaderTables(sql: $sql))));
    }

    public function test_a_new_product_shows_in_the_next_header_build(): void
    {
        $before = $this->buildHeader()['headerWholesaleBrands']->firstWhere('id', $this->brand->id)['brand_products_count'] ?? 0;

        $this->createWholesaleProduct(name: 'Header Cache Product C');

        $after = $this->buildHeader()['headerWholesaleBrands']->firstWhere('id', $this->brand->id)['brand_products_count'] ?? 0;

        $this->assertSame((int) $before + 1, (int) $after);
    }

    public function test_storefront_avatar_preview_equals_the_uncached_queries_and_follows_a_customer_write(): void
    {
        $service = $this->app->make(CustomerService::class);
        $activeCustomers = [CustomerService::FILTER_EXCLUDE_WALKING_CUSTOMER => true, 'is_active' => 1];

        $preview = $service->getCachedStorefrontAvatarPreview(avatarLimit: 4);

        $expected = $service->getList(dataLimit: 4, filters: $activeCustomers + [CustomerService::FILTER_WITH_IMAGE => true], sortBy: CustomerService::SORT_NEWEST)->getCollection();
        $this->assertSame($expected->map(fn (Model $customer): array => $customer->image_full_url)->all(), $preview['avatars']->map(fn ($avatar): array => $avatar->image_full_url)->all());
        $this->assertSame($service->count(filters: $activeCustomers), $preview['total']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->getCachedStorefrontAvatarPreview(avatarLimit: 4);
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        $customer = User::create([
            'f_name' => 'Avatar',
            'l_name' => 'Preview',
            'email' => 'avatar-preview@example.test',
            'phone' => '10000000918',
            'password' => bcrypt('password'),
        ]);
        $customer->forceFill(['image' => 'avatar-preview.png', 'is_active' => 1, 'created_at' => now()->addYear()])->save();

        $after = $service->getCachedStorefrontAvatarPreview(avatarLimit: 4);

        $this->assertSame($service->count(filters: $activeCustomers), $after['total']);
        $this->assertSame($preview['total'] + 1, $after['total']);
        $this->assertSame((int) $customer->id, (int) $after['avatars']->first()->id);
    }

    public function test_grouped_wholesale_order_counts_equal_the_per_shop_count(): void
    {
        $service = $this->app->make(ShopService::class);
        $perShopCount = (new ReflectionMethod($service, 'orderCountExpression'))->invoke($service, BusinessModule::WHOLESALE);
        $groupedCount = (new ReflectionMethod($service, 'wholesaleOrderCountExpression'))->invoke($service);

        $expected = Shop::query()->select('shops.id')->selectRaw($perShopCount.' AS order_count')->orderBy('shops.id')->toBase()->pluck('order_count', 'id')->map(fn ($count): int => (int) $count)->all();
        $actual = Shop::query()->select('shops.id')->selectRaw($groupedCount.' AS order_count')->orderBy('shops.id')->toBase()->pluck('order_count', 'id')->map(fn ($count): int => (int) $count)->all();

        $this->assertNotSame([], $expected);
        $this->assertSame($expected, $actual);
    }

    /** @return array<string, mixed> */
    private function buildHeader(): array
    {
        $this->app->forgetInstance(HeaderComposer::class);
        $composer = $this->app->make(HeaderComposer::class);

        return (new ReflectionMethod($composer, 'build'))->invoke($composer);
    }

    /** @return array<int, array<string, mixed>> */
    private function expectedCategoryTree(): array
    {
        return $this->categoryTree(categories: $this->app->make(CategoryService::class)->getList(
            dataLimit: 11,
            page: 1,
            relations: [...$this->nameTranslationRelation(), 'childes.childes'],
            sortBy: CategoryService::SORT_LIST_PRIORITY,
            position: CategoryService::POSITION_CATEGORY,
            withProductCounts: true,
        )->getCollection());
    }

    /** @return array<int, array<string, mixed>> */
    private function categoryTree(iterable $categories): array
    {
        $tree = [];

        foreach ($categories as $category) {
            $tree[] = [
                'id' => (int) $category['id'],
                'name' => $category['name'],
                'slug' => $category['slug'],
                'icon_full_url' => $category['icon_full_url'],
                'childes' => $this->categoryTree(categories: $category['childes']),
            ];
        }

        return $tree;
    }

    /** @return array<int, array<string, mixed>> */
    private function expectedBrandRows(): array
    {
        return $this->app->make(BrandService::class)->getList(
            dataLimit: 9,
            page: 1,
            relations: $this->nameTranslationRelation(),
            withCount: ['brandProducts' => fn (Builder $builder) => $builder->active()],
            filters: ['status' => 1],
            sortBy: BrandService::SORT_ACTIVE_PRODUCTS_FIRST,
        )->getCollection()->map(fn (Model $brand): array => [
            'id' => (int) $brand->id,
            'name' => $brand->name,
            'slug' => $brand->slug,
            'image_full_url' => $brand->image_full_url,
            'brand_products_count' => (int) $brand->brand_products_count,
        ])->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function expectedManufacturerRows(): array
    {
        $service = $this->app->make(ShopService::class);
        $hasActiveInHouseProducts = $this->app->make(ProductWholesaleService::class)->count(filters: [
            ProductWholesaleService::FILTER_ACTIVE => true,
            'added_by' => ProductWholesaleService::ADDED_BY_ADMIN,
        ]) > 0;

        return (new ReflectionMethod($service, 'getStorefrontWholesalers'))->invoke($service, 9, $hasActiveInHouseProducts)
            ->map(fn (Model $shop): array => [
                'id' => (int) $shop->id,
                'name' => $shop->name,
                'slug' => $shop->slug,
                'has_verified_shop_badge' => $shop->hasVerifiedShopBadge(),
            ])->all();
    }

    private function nameTranslationRelation(): array
    {
        return ['translations' => fn ($translations) => $translations->where('locale', getDefaultLanguage())->where('key', 'name')];
    }

    private function touchesHeaderTables(string $sql): bool
    {
        foreach (self::HEADER_TABLES as $table) {
            if (str_contains($sql, '`'.$table.'`')) {
                return true;
            }
        }

        return false;
    }

    private function createWholesaleProduct(string $name): Product
    {
        $product = Product::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'added_by' => 'seller',
            'user_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'category_ids' => json_encode([['id' => (string) $this->category->id, 'position' => 1]]),
            'brand_id' => $this->brand->id,
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
            'current_stock' => 500,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
            'product_type' => 'physical',
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
        ]);

        return $product->fresh();
    }
}
