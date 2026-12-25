<?php

namespace Tests\Feature\Promotion;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\BannerService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BannerOptionSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/banner-option-search-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const REFUSED_STATUSES = [301, 302, 303, 307, 401, 403, 404];

    private const OPTION_ROUTES = [
        'admin.retail.banner.product-option-search',
        'admin.retail.banner.category-option-search',
        'admin.retail.banner.brand-option-search',
        'admin.retail.banner.shop-option-search',
        'admin.wholesale.banner.category-option-search',
        'admin.wholesale.banner.brand-option-search',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['search.driver' => 'like']);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        parent::tearDown();
    }

    public function test_the_product_search_returns_matching_active_retail_products_only(): void
    {
        $product = $this->requireFixture(app(ProductRetailService::class)->getActiveOptions()->first(), 'active retail product');

        $options = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.banner.product-option-search', ['searchValue' => $product->name]))
            ->assertOk()
            ->json();

        $this->assertLessThanOrEqual(20, count($options));
        $this->assertContains($product->id, array_column($options, 'id'));
        $this->assertSame(['id', 'text'], array_keys($options[0]));
        $this->assertSame([], DB::table('products')->whereIn('id', array_column($options, 'id'))->where('business_module', '!=', 'retail')->pluck('id')->all());
    }

    public function test_the_category_and_brand_searches_stay_inside_their_business_module(): void
    {
        $token = Str::lower(Str::random(10));
        $retailBrandId = $this->insertBrand(name: 'Retail '.$token, businessModule: 'retail');
        $wholesaleBrandId = $this->insertBrand(name: 'Wholesale '.$token, businessModule: 'wholesale');
        $retailCategoryId = $this->insertCategory(name: 'Retail '.$token, businessModule: 'retail');
        $wholesaleCategoryId = $this->insertCategory(name: 'Wholesale '.$token, businessModule: 'wholesale');
        $admin = $this->admin();

        $this->assertSame([$retailBrandId], $this->optionIds(admin: $admin, routeName: 'admin.retail.banner.brand-option-search', searchValue: $token));
        $this->assertSame([$wholesaleBrandId], $this->optionIds(admin: $admin, routeName: 'admin.wholesale.banner.brand-option-search', searchValue: $token));
        $this->assertSame([$retailCategoryId], $this->optionIds(admin: $admin, routeName: 'admin.retail.banner.category-option-search', searchValue: $token));
        $this->assertSame([$wholesaleCategoryId], $this->optionIds(admin: $admin, routeName: 'admin.wholesale.banner.category-option-search', searchValue: $token));
    }

    public function test_the_shop_search_lists_approved_vendor_shops_and_never_the_in_house_shop(): void
    {
        $shop = $this->requireFixture(
            app(ShopService::class)->getList(dataLimit: 1, filters: [ShopService::FILTER_SELLER_APPROVED => true, 'author_type' => ShopService::AUTHOR_TYPE_VENDOR])->first(),
            'approved vendor shop',
        );
        $inHouseShop = getInHouseShopConfig();

        $options = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.banner.shop-option-search', ['searchValue' => $shop->name]))
            ->assertOk()
            ->json();

        $this->assertContains($shop->id, array_column($options, 'id'));
        $this->assertNotContains($inHouseShop['id'], array_column($options, 'id'));
    }

    public function test_a_guest_and_a_vendor_session_cannot_read_any_banner_option_search(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->first(), 'approved seller');

        foreach (self::OPTION_ROUTES as $routeName) {
            $this->assertContains($this->get(route($routeName))->getStatusCode(), self::REFUSED_STATUSES);
            $this->assertContains($this->actingAs($seller, 'seller')->get(route($routeName))->getStatusCode(), self::REFUSED_STATUSES);
        }
    }

    public function test_an_employee_without_marketing_access_cannot_search_banner_resources(): void
    {
        $employee = $this->employeeHolding(permissions: ['retail.catalog']);

        foreach (self::OPTION_ROUTES as $routeName) {
            $this->assertContains($this->actingAs($employee, 'admin')->get(route($routeName))->getStatusCode(), self::REFUSED_STATUSES);
        }
    }

    public function test_the_banner_list_renders_only_the_saved_resource_instead_of_every_brand(): void
    {
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $savedBrandId = $this->insertBrand(name: 'Saved brand '.Str::random(6), businessModule: 'retail');
        $otherBrandName = 'Unsaved brand '.Str::random(6);
        $this->insertBrand(name: $otherBrandName, businessModule: 'retail');
        $bannerId = $this->insertBanner(resourceType: BannerService::RESOURCE_BRAND, resourceId: $savedBrandId);

        $response = $this->actingAs($this->admin(), 'admin')->get(route('admin.retail.banner.update', ['id' => $bannerId]))->assertOk();

        $data = $response->original->getData();
        foreach (['products', 'categories', 'brands', 'shops'] as $removedKey) {
            $this->assertArrayNotHasKey($removedKey, $data);
        }
        $this->assertSame([$savedBrandId], array_keys($data['resourceLabels'][BannerService::RESOURCE_BRAND]));
        $response->assertSee('value="'.$savedBrandId.'" selected', false);
        $response->assertSee(route('admin.retail.banner.brand-option-search'), false);
        $response->assertDontSee($otherBrandName);
    }

    public function test_the_wholesale_banner_list_and_edit_pages_render_only_the_saved_category(): void
    {
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $savedCategoryId = $this->insertCategory(name: 'Saved category '.Str::random(6), businessModule: 'wholesale');
        $otherCategoryName = 'Unsaved category '.Str::random(6);
        $this->insertCategory(name: $otherCategoryName, businessModule: 'wholesale');
        $bannerId = $this->insertBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $savedCategoryId, businessModule: 'wholesale');

        foreach ([route('admin.wholesale.banner.list'), route('admin.wholesale.banner.update', ['id' => $bannerId])] as $url) {
            $response = $this->actingAs($this->admin(), 'admin')->get($url)->assertOk();

            $response->assertSee(route('admin.wholesale.banner.category-option-search'), false);
            $response->assertSee(route('admin.wholesale.banner.brand-option-search'), false);
            $response->assertDontSee($otherCategoryName);
        }

        $response->assertSee('value="'.$savedCategoryId.'" selected', false);
    }

    private function optionIds(Admin $admin, string $routeName, string $searchValue): array
    {
        return array_column($this->actingAs($admin, 'admin')->getJson(route($routeName, ['searchValue' => $searchValue]))->assertOk()->json(), 'id');
    }

    private function insertBrand(string $name, string $businessModule): int
    {
        return (int) DB::table('brands')->insertGetId([
            'business_module' => $businessModule,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'image' => 'def.png',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertCategory(string $name, string $businessModule): int
    {
        return (int) DB::table('categories')->insertGetId([
            'business_module' => $businessModule,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'parent_id' => 0,
            'position' => 0,
            'home_status' => 1,
            'priority' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBanner(string $resourceType, int $resourceId, string $businessModule = 'retail'): int
    {
        return (int) DB::table('banners')->insertGetId([
            'photo' => 'banner.webp',
            'banner_type' => 'Main Banner',
            'theme' => theme_root_path(),
            'business_module' => $businessModule,
            'published' => 1,
            'url' => 'https://example.com/linked',
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'banner option fixture '.uniqid(),
            'status' => 1,
            'module_access' => json_encode(array_values($permissions)),
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'banner option employee',
            'email' => uniqid('bo').'@example.test',
            'password' => bcrypt('secret'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
