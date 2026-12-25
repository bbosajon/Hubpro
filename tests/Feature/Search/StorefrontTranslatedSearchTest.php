<?php

namespace Tests\Feature\Search;

use App\Enums\BusinessModule;
use App\Http\Controllers\Web\v6\RestockRequestController;
use App\Http\Requests\Customer\RestockRequest\ListRequest as RestockListRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use App\Services\New\RestockProductService;
use App\Services\New\WishlistService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Blog\app\Models\Blog;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Services\New\BlogService;
use Modules\Wholesale\app\Services\BrandService as WholesaleBrandService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

#[Group('serial')]
class StorefrontTranslatedSearchTest extends TestCase
{
    use DatabaseTransactions;
    use PinsActiveLanguages;
    use PinsBusinessSettings;

    private const TRANSLATED_NAMES = [
        'ar' => ['brand' => 'قنطرةزجاجية', 'category' => 'منارةفضية', 'product' => 'مصباحزمردي', 'blog' => 'رحلةالنجوم', 'blog_category' => 'حكاياتالبحر'],
        'bn' => ['brand' => 'ঝিনুকমালা', 'category' => 'নীলকান্তমণি', 'product' => 'প্রবালদীপ', 'blog' => 'তারাভ্রমণ', 'blog_category' => 'সাগরগল্প'],
    ];

    private string $suffix;

    private int $brandId;

    private int $wholesaleBrandId;

    private int $categoryId;

    private int $productId;

    private int $customerId;

    private int $blogId;

    private int $otherBlogId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['search.driver' => 'like']);
        $this->suffix = uniqid();
        $this->pinBusinessSettings(settings: ['product_brand' => 1, 'business_mode' => 'multi']);
        $this->activateLanguages(codes: array_keys(self::TRANSLATED_NAMES));
        AppCache::forgetAll();

        $this->brandId = $this->insertBrand(module: BusinessModule::RETAIL);
        $this->wholesaleBrandId = $this->insertBrand(module: BusinessModule::WHOLESALE);
        $this->categoryId = $this->insertCategory();
        $this->productId = $this->insertProduct();
        $this->customerId = $this->insertWishlistOwner();
        $blogCategoryId = $this->insertBlogCategory();
        $this->blogId = $this->insertBlog(categoryId: null);
        $this->otherBlogId = $this->insertBlog(categoryId: $blogCategoryId);

        foreach (self::TRANSLATED_NAMES as $locale => $names) {
            $this->insertTranslation(type: Brand::class, id: $this->brandId, locale: $locale, value: $names['brand']);
            $this->insertTranslation(type: Brand::class, id: $this->wholesaleBrandId, locale: $locale, value: $names['brand']);
            $this->insertTranslation(type: Category::class, id: $this->categoryId, locale: $locale, value: $names['category']);
            $this->insertTranslation(type: Product::class, id: $this->productId, locale: $locale, value: $names['product']);
            $this->insertBlogTranslation(type: Blog::class, id: $this->blogId, locale: $locale, key: 'title', value: $names['blog'], isDraft: 0);
            $this->insertBlogTranslation(type: BlogCategory::class, id: $blogCategoryId, locale: $locale, key: 'name', value: $names['blog_category'], isDraft: 0);
        }

        $this->insertBlogTranslation(type: Blog::class, id: $this->otherBlogId, locale: 'ar', key: 'title', value: 'مسودةسرية', isDraft: 1);
        $this->insertTranslation(type: Product::class, id: $this->productId, locale: 'ar', value: 'وصفمخفيفقط', key: 'description');
        $this->insertRestockRequest();
    }

    public static function locales(): array
    {
        return ['arabic' => ['ar'], 'bengali' => ['bn']];
    }

    #[DataProvider('locales')]
    public function test_the_brand_page_finds_a_brand_by_its_name_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $this->assertContains($this->brandId, $this->searchBrands(service: app(BrandService::class), keyword: self::TRANSLATED_NAMES[$locale]['brand']));
    }

    #[DataProvider('locales')]
    public function test_the_wholesale_brand_page_finds_a_brand_by_its_name_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $this->assertContains($this->wholesaleBrandId, $this->searchBrands(service: app(WholesaleBrandService::class), keyword: self::TRANSLATED_NAMES[$locale]['brand']));
    }

    #[DataProvider('locales')]
    public function test_the_category_page_finds_a_category_by_its_name_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $this->assertContains($this->categoryId, $this->searchCategories(keyword: self::TRANSLATED_NAMES[$locale]['category']));
    }

    #[DataProvider('locales')]
    public function test_the_header_search_finds_a_product_by_its_name_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $products = app(ProductRetailService::class)->searchForStorefront(keyword: self::TRANSLATED_NAMES[$locale]['product']);

        $this->assertContains($this->productId, $this->ids($products));
    }

    #[DataProvider('locales')]
    public function test_the_product_list_finds_a_product_by_its_name_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $products = app(ProductRetailService::class)->getStorefrontList(filters: [
            ProductRetailService::FILTER_NAME => self::TRANSLATED_NAMES[$locale]['product'],
        ]);

        $this->assertContains($this->productId, $this->ids($products->getCollection()));
    }

    #[DataProvider('locales')]
    public function test_the_wishlist_search_finds_a_product_or_category_by_its_name_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $this->assertContains($this->productId, $this->searchWishlist(keyword: self::TRANSLATED_NAMES[$locale]['product'], filter: WishlistService::FILTER_HAS_PRODUCT));
        $this->assertContains($this->productId, $this->searchWishlist(keyword: self::TRANSLATED_NAMES[$locale]['category'], filter: WishlistService::FILTER_HAS_PRODUCT));
        $this->assertContains($this->productId, $this->searchWishlist(keyword: self::TRANSLATED_NAMES[$locale]['product'], filter: WishlistService::FILTER_HAS_PRODUCT_NAMED));
        $this->assertSame([], $this->searchWishlist(keyword: 'لا يوجد هذا الاسم', filter: WishlistService::FILTER_HAS_PRODUCT));
    }

    #[DataProvider('locales')]
    public function test_the_blog_search_finds_a_post_by_its_title_or_category_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $this->assertContains($this->blogId, $this->searchBlogs(keyword: self::TRANSLATED_NAMES[$locale]['blog']));
        $this->assertContains($this->otherBlogId, $this->searchBlogs(keyword: self::TRANSLATED_NAMES[$locale]['blog_category']));
        $this->assertNotContains($this->otherBlogId, $this->searchBlogs(keyword: self::TRANSLATED_NAMES[$locale]['blog']));
    }

    #[DataProvider('locales')]
    public function test_the_restock_request_list_finds_a_product_by_its_name_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $this->assertContains($this->productId, $this->searchRestockRequests(keyword: self::TRANSLATED_NAMES[$locale]['product']));
        $this->assertContains($this->productId, $this->searchRestockRequests(keyword: 'Lantern product '.$this->suffix));
        $this->assertSame([], $this->searchRestockRequests(keyword: 'لا يوجد هذا الاسم'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_storefront_restock_page_applies_its_search_keyword(): void
    {
        $this->loadDefaultThemeViewNames();
        session()->put('local', 'ar');
        auth('customer')->loginUsingId($this->customerId);
        $controller = app(RestockRequestController::class);

        $matched = $controller->index(RestockListRequest::create('/restock-requests', 'GET', ['searchValue' => self::TRANSLATED_NAMES['ar']['product']]))->getData()['productIdsArray'];
        $unmatched = $controller->index(RestockListRequest::create('/restock-requests', 'GET', ['searchValue' => 'لا يوجد هذا الاسم']))->getData()['productIdsArray'];

        $this->assertContains($this->productId, array_map('intval', $matched));
        $this->assertSame([], $unmatched);
    }

    public function test_the_product_id_query_matches_the_same_products_as_the_id_list(): void
    {
        session()->put('local', 'ar');
        $productService = app(ProductRetailService::class);
        $keyword = self::TRANSLATED_NAMES['ar']['product'];

        $this->assertSame(
            $productService->getIds(searchValue: $keyword),
            $productService->getIdQuery(searchValue: $keyword)->pluck('id')->all(),
        );
    }

    #[DataProvider('locales')]
    public function test_the_builder_search_finds_a_product_and_category_by_their_names_in_the_active_language(string $locale): void
    {
        session()->put('local', $locale);

        $this->assertContains($this->categoryId, app(CategoryService::class)->getIdsMatchingEveryWord(words: [self::TRANSLATED_NAMES[$locale]['category']]));
        $this->assertContains($this->categoryId, $this->ids(app(CategoryService::class)->getTopLevelListBySearch(searchValue: self::TRANSLATED_NAMES[$locale]['category'], dataLimit: 100)));
        $this->assertContains($this->productId, $this->searchBuilderProducts(words: [self::TRANSLATED_NAMES[$locale]['product']]));
    }

    public function test_the_builder_search_ignores_a_translated_description_and_matches_wildcards_literally(): void
    {
        session()->put('local', 'ar');

        $this->assertNotContains($this->productId, $this->searchBuilderProducts(words: ['وصفمخفيفقط']));
        $this->assertNotContains($this->productId, $this->searchBuilderProducts(words: ['مصباح%دي']));
        $this->assertNotContains($this->categoryId, app(CategoryService::class)->getIdsMatchingEveryWord(words: ['منارة_فضية']));
    }

    public function test_the_blog_search_ignores_a_draft_translation(): void
    {
        session()->put('local', 'ar');

        $this->assertNotContains($this->otherBlogId, $this->searchBlogs(keyword: 'مسودةسرية'));
    }

    public function test_the_base_brand_and_category_names_still_match_in_another_language(): void
    {
        session()->put('local', 'ar');

        $this->assertContains($this->brandId, $this->searchBrands(service: app(BrandService::class), keyword: 'Lantern brand '.$this->suffix));
        $this->assertContains($this->categoryId, $this->searchCategories(keyword: 'Lantern category '.$this->suffix));
    }

    public function test_like_wildcards_in_a_translated_keyword_are_matched_literally(): void
    {
        session()->put('local', 'ar');

        $this->assertNotContains($this->brandId, $this->searchBrands(service: app(BrandService::class), keyword: 'قنطرة%ية_'));
    }

    private function searchBrands(BrandService $service, string $keyword): array
    {
        return $this->ids($service->getList(
            dataLimit: 'all',
            filters: ['status' => 1, BrandService::FILTER_NAME_LIKE => $keyword],
            sortBy: BrandService::SORT_NAME_DESC_LATEST,
        ));
    }

    private function searchCategories(string $keyword): array
    {
        return $this->ids(app(CategoryService::class)->getList(
            dataLimit: 'all',
            filters: [CategoryService::FILTER_NAME_LIKE => $keyword],
            sortBy: CategoryService::SORT_LIST_PRIORITY,
        ));
    }

    private function searchWishlist(string $keyword, string $filter): array
    {
        $isNamedFilter = $filter === WishlistService::FILTER_HAS_PRODUCT_NAMED;

        return Collection::make(app(WishlistService::class)->getList(
            searchValue: $isNamedFilter ? null : $keyword,
            dataLimit: 'all',
            filters: ['customer_id' => $this->customerId, $filter => $isNamedFilter ? $keyword : true],
        ))->map(fn ($wishlist): int => (int) $wishlist['product_id'])->all();
    }

    private function loadDefaultThemeViewNames(): void
    {
        config(['app.theme' => 'default']);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/default/file_names.php'));
        }
    }

    private function searchRestockRequests(string $keyword): array
    {
        return Collection::make(app(RestockProductService::class)->getList(
            dataLimit: 'all',
            filters: [
                RestockProductService::FILTER_CUSTOMER_ID => $this->customerId,
                RestockProductService::FILTER_PRODUCT_IDS => app(ProductRetailService::class)->getIdQuery(searchValue: $keyword),
            ],
        ))->map(fn ($restockProduct): int => (int) $restockProduct['product_id'])->all();
    }

    private function searchBuilderProducts(array $words): array
    {
        return $this->ids(app(ProductRetailService::class)->getBuilderStorefrontList(dataLimit: 50, page: 1, searchWords: $words)->getCollection());
    }

    private function searchBlogs(string $keyword): array
    {
        return $this->ids(app(BlogService::class)->getActiveList(searchValue: $keyword, dataLimit: 50)->getCollection());
    }

    private function ids(iterable $rows): array
    {
        return Collection::make($rows)->map(fn ($row): int => (int) $row['id'])->all();
    }

    private function insertBrand(string $module): int
    {
        return DB::table('brands')->insertGetId([
            'name' => 'Lantern brand '.$this->suffix,
            'slug' => 'lantern-brand-'.$module.'-'.$this->suffix,
            'image' => 'def.png',
            'status' => 1,
            'business_module' => $module,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertCategory(): int
    {
        return DB::table('categories')->insertGetId([
            'name' => 'Lantern category '.$this->suffix,
            'slug' => 'lantern-category-'.$this->suffix,
            'icon' => 'def.png',
            'parent_id' => 0,
            'position' => CategoryService::POSITION_CATEGORY,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Lantern product '.$this->suffix,
            'slug' => 'lantern-product-'.$this->suffix,
            'product_type' => 'physical',
            'category_ids' => json_encode([['id' => (string) $this->categoryId, 'position' => 1]]),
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
        ]);
    }

    private function insertWishlistOwner(): int
    {
        $customerId = (int) DB::table('users')->insertGetId([
            'f_name' => 'Lantern',
            'l_name' => 'Shopper',
            'email' => 'lantern-'.$this->suffix.'@example.test',
            'phone' => '01'.substr((string) hexdec(substr($this->suffix, -8)), 0, 9),
            'password' => bcrypt('secret-password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('wishlists')->insert([
            'customer_id' => $customerId,
            'product_id' => $this->productId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $customerId;
    }

    private function insertBlogCategory(): int
    {
        return DB::table('blog_categories')->insertGetId([
            'name' => 'Lantern blog category '.$this->suffix,
            'slug' => 'lantern-blog-category-'.$this->suffix,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBlog(?int $categoryId): int
    {
        return DB::table('blogs')->insertGetId([
            'slug' => 'lantern-blog-'.uniqid(),
            'readable_id' => uniqid(),
            'category_id' => $categoryId,
            'writer' => 'Lantern writer',
            'title' => 'Lantern blog '.$this->suffix,
            'description' => 'Lantern blog body',
            'publish_date' => now()->subDay(),
            'is_published' => 1,
            'status' => 1,
            'is_draft' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBlogTranslation(string $type, int $id, string $locale, string $key, string $value, int $isDraft): void
    {
        DB::table('blog_translations')->insert([
            'translation_type' => $type,
            'translation_id' => $id,
            'locale' => $locale,
            'key' => $key,
            'value' => $value,
            'is_draft' => $isDraft,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertRestockRequest(): void
    {
        $restockProductId = DB::table('restock_products')->insertGetId([
            'product_id' => $this->productId,
            'business_module' => BusinessModule::RETAIL,
            'variant' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('restock_product_customers')->insert([
            'restock_product_id' => $restockProductId,
            'customer_id' => $this->customerId,
            'variant' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertTranslation(string $type, int $id, string $locale, string $value, string $key = 'name'): void
    {
        DB::table('translations')->insert([
            'translationable_type' => $type,
            'translationable_id' => $id,
            'locale' => $locale,
            'key' => $key,
            'value' => $value,
        ]);
    }
}
