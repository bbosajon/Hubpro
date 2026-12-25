<?php

namespace Tests\Feature\Promotion;

use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\BannerService;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BannerResourceLinkTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private bool $validatesPassportKeyPermissions = false;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('public');
        Storage::fake('s3');

        $this->validatesPassportKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatesPassportKeyPermissions;

        parent::tearDown();
    }

    public function test_admin_product_delete_unpublishes_its_banners_in_every_theme(): void
    {
        $product = $this->retailProduct(addedBy: null);
        $bannerIds = [
            $this->insertBanner(theme: 'default', productId: $product->id),
            $this->insertBanner(theme: 'theme_aster', productId: $product->id),
        ];

        $this->actingAs($this->admin(), 'admin')
            ->delete('admin/retail/products/delete/'.$product->id)
            ->assertRedirect();

        $this->assertNull(Product::query()->withoutGlobalScopes()->find($product->id));
        $this->assertBannersUnlinked($bannerIds);
    }

    public function test_vendor_product_delete_unpublishes_its_banners(): void
    {
        $product = $this->retailProduct(addedBy: ProductRetailService::ADDED_BY_SELLER);
        $bannerIds = [$this->insertBanner(theme: 'default', productId: $product->id)];

        $this->actingAs(Seller::query()->findOrFail($product->user_id), 'seller')
            ->delete('vendor/retail/products/delete/'.$product->id)
            ->assertRedirect();

        $this->assertNull(Product::query()->withoutGlobalScopes()->find($product->id));
        $this->assertBannersUnlinked($bannerIds);
    }

    public function test_brand_delete_unpublishes_its_banners_in_every_theme(): void
    {
        $brandId = $this->insertBrand(businessModule: 'retail');
        $bannerIds = [
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_BRAND, resourceId: $brandId, theme: 'default'),
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_BRAND, resourceId: $brandId, theme: 'theme_aster'),
        ];

        $this->actingAs($this->admin(), 'admin')
            ->post('admin/retail/brand/delete', ['id' => $brandId])
            ->assertSessionHasNoErrors();

        $this->assertFalse(DB::table('brands')->where('id', $brandId)->exists());
        $this->assertBannersUnlinked($bannerIds);
    }

    public function test_category_delete_unpublishes_banners_of_the_category_and_its_descendants(): void
    {
        $rootId = $this->insertCategory(parentId: 0, position: 0);
        $subId = $this->insertCategory(parentId: $rootId, position: 1);
        $leafId = $this->insertCategory(parentId: $subId, position: 2);
        $bannerIds = [
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $rootId, theme: 'default'),
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $subId, theme: 'theme_aster'),
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $leafId, theme: 'default'),
        ];

        $this->actingAs($this->admin(), 'admin')
            ->post('admin/retail/category/delete', ['id' => $rootId])
            ->assertSessionHasNoErrors();

        $this->assertFalse(DB::table('categories')->whereIn('id', [$rootId, $subId, $leafId])->exists());
        $this->assertBannersUnlinked($bannerIds);
    }

    public function test_sub_and_sub_sub_category_delete_unpublish_their_banners(): void
    {
        $rootId = $this->insertCategory(parentId: 0, position: 0);
        $subId = $this->insertCategory(parentId: $rootId, position: 1);
        $leafId = $this->insertCategory(parentId: $subId, position: 2);
        $otherLeafId = $this->insertCategory(parentId: $subId, position: 2);
        $leafBannerId = $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $leafId, theme: 'default');
        $subBannerId = $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $subId, theme: 'theme_aster');
        $otherLeafBannerId = $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $otherLeafId, theme: 'default');
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post('admin/retail/sub-sub-category/delete', ['id' => $leafId])
            ->assertSessionHasNoErrors();

        $this->assertBannersUnlinked([$leafBannerId]);
        $this->assertSame(1, (int) DB::table('banners')->where('id', $subBannerId)->value('published'));

        $this->actingAs($admin, 'admin')
            ->post('admin/retail/sub-category/delete', ['id' => $subId])
            ->assertSessionHasNoErrors();

        $this->assertBannersUnlinked([$subBannerId, $otherLeafBannerId]);
    }

    public function test_wholesale_brand_and_category_delete_unpublish_wholesale_banners(): void
    {
        $brandId = $this->insertBrand(businessModule: 'wholesale');
        $categoryId = $this->insertCategory(parentId: 0, position: 0, businessModule: 'wholesale');
        $bannerIds = [
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_BRAND, resourceId: $brandId, theme: 'default', businessModule: 'wholesale'),
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_CATEGORY, resourceId: $categoryId, theme: 'default', businessModule: 'wholesale'),
        ];
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post('admin/wholesale/brand/delete', ['id' => $brandId])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin, 'admin')
            ->post('admin/wholesale/category/delete', ['id' => $categoryId])
            ->assertSessionHasNoErrors();

        $this->assertBannersUnlinked($bannerIds);
    }

    public function test_vendor_account_delete_unpublishes_its_shop_banners(): void
    {
        $sellerId = (int) DB::table('sellers')->insertGetId([
            'f_name' => 'Banner',
            'l_name' => 'Seller',
            'phone' => '+1700'.random_int(1000000, 9999999),
            'email' => 'banner.seller.'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('password'),
            'status' => 'approved',
            'auth_token' => Str::random(50),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $shopId = (int) DB::table('shops')->insertGetId([
            'seller_id' => $sellerId,
            'name' => 'Banner shop',
            'slug' => 'banner-shop-'.Str::lower(Str::random(6)),
            'address' => 'Street 1',
            'contact' => '+17001234567',
            'banner' => 'def.png',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $bannerIds = [
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_SHOP, resourceId: $shopId, theme: 'default'),
            $this->insertLinkedBanner(resourceType: BannerService::RESOURCE_SHOP, resourceId: $shopId, theme: 'theme_aster'),
        ];

        $this->deleteJson('api/v6/seller/account', [], [...$this->sellerHeaders(Seller::query()->findOrFail($sellerId)), 'lang' => 'en'])
            ->assertOk();

        $this->assertFalse(DB::table('sellers')->where('id', $sellerId)->exists());
        $this->assertBannersUnlinked($bannerIds);
    }

    public function test_switching_a_banner_to_custom_drops_the_old_resource(): void
    {
        $product = $this->retailProduct(addedBy: null);
        $bannerId = $this->insertBanner(theme: theme_root_path(), productId: $product->id);

        $banner = app(BannerService::class)->update(
            id: $bannerId,
            data: ['banner_type' => 'Main Banner', 'resource_type' => BannerService::RESOURCE_CUSTOM],
            bannerUrl: 'https://example.com/sale',
        );

        $this->assertSame(BannerService::RESOURCE_CUSTOM, $banner->resource_type);
        $this->assertNull($banner->resource_id);
        $this->assertSame('https://example.com/sale', $banner->url);
    }

    public function test_switching_a_banner_to_a_missing_url_clears_the_stored_url(): void
    {
        $bannerId = $this->insertBanner(theme: theme_root_path(), productId: null, url: 'https://example.com/old');

        $banner = app(BannerService::class)->update(
            id: $bannerId,
            data: ['banner_type' => 'Main Banner', 'resource_type' => BannerService::RESOURCE_CUSTOM],
            bannerUrl: null,
        );

        $this->assertNull($banner->url);
    }

    private function insertLinkedBanner(string $resourceType, int $resourceId, string $theme, string $businessModule = 'retail'): int
    {
        return (int) DB::table('banners')->insertGetId([
            'photo' => 'banner.webp',
            'banner_type' => 'Main Banner',
            'theme' => $theme,
            'business_module' => $businessModule,
            'published' => 1,
            'url' => 'https://example.com/linked',
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBrand(string $businessModule): int
    {
        return (int) DB::table('brands')->insertGetId([
            'business_module' => $businessModule,
            'name' => 'Banner brand '.Str::random(6),
            'slug' => 'banner-brand-'.Str::lower(Str::random(8)),
            'image' => 'def.png',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertCategory(int $parentId, int $position, string $businessModule = 'retail'): int
    {
        return (int) DB::table('categories')->insertGetId([
            'business_module' => $businessModule,
            'name' => 'Banner category '.Str::random(6),
            'slug' => 'banner-category-'.Str::lower(Str::random(8)),
            'parent_id' => $parentId,
            'position' => $position,
            'home_status' => 1,
            'priority' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(): Admin
    {
        return Admin::query()->orderBy('id')->firstOrFail();
    }

    private function assertBannersUnlinked(array $bannerIds): void
    {
        foreach (DB::table('banners')->whereIn('id', $bannerIds)->get() as $banner) {
            $this->assertSame(0, (int) $banner->published);
            $this->assertNull($banner->resource_id);
        }

        $this->assertCount(count($bannerIds), DB::table('banners')->whereIn('id', $bannerIds)->get());
    }

    private function insertBanner(string $theme, ?int $productId, ?string $url = null): int
    {
        return (int) DB::table('banners')->insertGetId([
            'photo' => 'banner.webp',
            'banner_type' => 'Main Banner',
            'theme' => $theme,
            'business_module' => 'retail',
            'published' => 1,
            'url' => $url ?? 'https://example.com/product',
            'resource_type' => $productId === null ? BannerService::RESOURCE_CUSTOM : BannerService::RESOURCE_PRODUCT,
            'resource_id' => $productId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function retailProduct(?string $addedBy): Product
    {
        $product = Product::query()->withoutGlobalScopes()
            ->where('business_module', 'retail')
            ->when($addedBy !== null, fn ($query) => $query->where('added_by', $addedBy)->whereIn('user_id', Seller::query()->select('id')))
            ->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no matching retail product.');
        }

        return $product;
    }
}
