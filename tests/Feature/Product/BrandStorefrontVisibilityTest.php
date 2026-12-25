<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\BannerService;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

#[Group('serial')]
class BrandStorefrontVisibilityTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithWholesaleAddon;
    use PinsBusinessSettings;

    private const ROOT_URL = 'http://localhost';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => self::ROOT_URL]);
        URL::forceRootUrl(self::ROOT_URL);
    }

    public function test_the_retail_brand_page_redirects_home_while_show_brand_is_off(): void
    {
        $this->pinBusinessSettings(settings: ['product_brand' => 0, 'business_mode' => 'multi']);
        $brandSlug = $this->insertBrandSlug(module: BusinessModule::RETAIL, status: 1);

        $this->withSession(['local' => 'en'])->get(route('brand-products', ['slug' => $brandSlug]))->assertRedirect(route('home'));
    }

    public function test_an_inactive_retail_brand_page_redirects_home(): void
    {
        $this->pinBusinessSettings(settings: ['product_brand' => 1, 'business_mode' => 'multi']);
        $brandSlug = $this->insertBrandSlug(module: BusinessModule::RETAIL, status: 0);

        $this->withSession(['local' => 'en'])->get(route('brand-products', ['slug' => $brandSlug]))->assertRedirect(route('home'));
    }

    public function test_the_wholesale_brand_page_redirects_to_the_product_list_while_show_brand_is_off(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['wholesale_show_brand' => 0, 'business_mode' => 'multi']);
        $brandSlug = $this->insertBrandSlug(module: BusinessModule::WHOLESALE, status: 1);

        $this->withSession(['local' => 'en'])->get(route('wholesale.products.brand-products', ['slug' => $brandSlug]))->assertRedirect(route('wholesale.products.index'));
    }

    public function test_an_inactive_wholesale_brand_page_redirects_to_the_product_list(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['wholesale_show_brand' => 1, 'business_mode' => 'multi']);
        $brandSlug = $this->insertBrandSlug(module: BusinessModule::WHOLESALE, status: 0);

        $this->withSession(['local' => 'en'])->get(route('wholesale.products.brand-products', ['slug' => $brandSlug]))->assertRedirect(route('wholesale.products.index'));
    }

    public function test_an_inactive_brand_hides_its_products_in_both_business_modules(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['product_brand' => 1, 'wholesale_show_brand' => 1, 'digital_product' => 1, 'business_mode' => 'multi']);

        foreach ([BusinessModule::RETAIL => ProductRetailService::class, BusinessModule::WHOLESALE => ProductWholesaleService::class] as $module => $serviceClass) {
            $activeBrandProductId = $this->insertProduct(module: $module, brandId: $this->insertBrandId(module: $module, status: 1));
            $inactiveBrandProductId = $this->insertProduct(module: $module, brandId: $this->insertBrandId(module: $module, status: 0));

            $this->assertSame(
                [$activeBrandProductId],
                array_map('intval', app($serviceClass)->getActiveProductIds(productIds: [$activeBrandProductId, $inactiveBrandProductId])),
                $module,
            );
        }
    }

    public function test_a_branded_retail_product_page_redirects_home_while_show_brand_is_off(): void
    {
        $this->pinBusinessSettings(settings: ['product_brand' => 0, 'business_mode' => 'multi']);
        $productId = $this->insertProduct(module: BusinessModule::RETAIL, brandId: $this->insertBrandId(module: BusinessModule::RETAIL, status: 1));

        $this->withSession(['local' => 'en'])->get(route('product', ['slug' => $this->productSlug(productId: $productId)]))->assertRedirect(route('home'));
    }

    public function test_a_branded_wholesale_product_page_answers_not_found_while_show_brand_is_off(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['wholesale_show_brand' => 0, 'wholesale_feature_status' => 1, 'business_mode' => 'multi']);
        $productId = $this->insertProduct(module: BusinessModule::WHOLESALE, brandId: $this->insertBrandId(module: BusinessModule::WHOLESALE, status: 1));

        $this->withSession(['local' => 'en'])->get(route('wholesale.products.details', ['slug' => $this->productSlug(productId: $productId)]))->assertNotFound();
    }

    public function test_the_v6_product_details_answer_product_not_found_for_a_branded_product_while_show_brand_is_off(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['product_brand' => 0, 'wholesale_show_brand' => 0, 'wholesale_feature_status' => 1, 'business_mode' => 'multi']);

        $endpoints = [
            BusinessModule::RETAIL => 'api/v6/products/',
            BusinessModule::WHOLESALE => 'api/v6/wholesale/products/',
        ];

        foreach ($endpoints as $module => $endpoint) {
            $productId = $this->insertProduct(module: $module, brandId: $this->insertBrandId(module: $module, status: 1));

            $this->getJson($endpoint.$this->productSlug(productId: $productId), ['lang' => 'en'])
                ->assertNotFound()
                ->assertJsonPath('identical_code', config('response.product_not_found.identical_code'));
        }
    }

    public function test_the_v6_brand_endpoints_answer_an_empty_list_while_show_brand_is_off(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['product_brand' => 0, 'wholesale_show_brand' => 0, 'wholesale_feature_status' => 1, 'business_mode' => 'multi']);
        $retailBrandId = $this->insertBrandId(module: BusinessModule::RETAIL, status: 1);
        $this->insertProduct(module: BusinessModule::RETAIL, brandId: $retailBrandId);
        $this->insertProduct(module: BusinessModule::WHOLESALE, brandId: $this->insertBrandId(module: BusinessModule::WHOLESALE, status: 1));

        foreach (['api/v6/brands', 'api/v6/brands?limit=all', 'api/v6/brands/'.$retailBrandId.'/products', 'api/v6/wholesale/brands', 'api/v6/wholesale/brands?limit=all'] as $uri) {
            $this->getJson($uri, ['lang' => 'en'])
                ->assertOk()
                ->assertJsonPath('identical_code', config('response.data_fetched.identical_code'))
                ->assertJsonPath('content.data', []);
        }
    }

    public function test_the_v6_brand_lists_carry_active_brands_while_show_brand_is_on(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['product_brand' => 1, 'wholesale_show_brand' => 1, 'wholesale_feature_status' => 1, 'business_mode' => 'multi']);

        foreach ([BusinessModule::RETAIL => 'api/v6/brands', BusinessModule::WHOLESALE => 'api/v6/wholesale/brands'] as $module => $uri) {
            $brandId = $this->insertBrandId(module: $module, status: 1);

            $ids = array_column($this->getJson($uri.'?limit=all', ['lang' => 'en'])->assertOk()->json('content.data'), 'id');

            $this->assertContains($brandId, array_map('intval', $ids), $module);
        }
    }

    public static function brandSettings(): array
    {
        return ['show brand on' => [1], 'show brand off' => [0]];
    }

    #[DataProvider('brandSettings')]
    public function test_wholesale_banners_link_an_active_brand_only_while_show_brand_is_on(int $brandSetting): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['wholesale_show_brand' => $brandSetting, 'wholesale_feature_status' => 1, 'business_mode' => 'multi']);
        DB::table('banners')->where('business_module', BusinessModule::WHOLESALE)->update(['published' => 0]);
        AppCache::forgetGroup(...CacheGroup::ALL);
        $this->applyHttpViewSettings();

        $activeBrandId = $this->insertBrandId(module: BusinessModule::WHOLESALE, status: 1);
        $inactiveBrandId = $this->insertBrandId(module: BusinessModule::WHOLESALE, status: 0);
        $activeBannerId = $this->insertWholesaleBrandBanner(brandId: $activeBrandId);
        $inactiveBannerId = $this->insertWholesaleBrandBanner(brandId: $inactiveBrandId);
        $activeBrandUrl = route('wholesale.products.brand-products', ['slug' => DB::table('brands')->where('id', $activeBrandId)->value('slug')]);
        $inactiveBrandUrl = route('wholesale.products.brand-products', ['slug' => DB::table('brands')->where('id', $inactiveBrandId)->value('slug')]);

        $page = $this->withSession(['local' => 'en'])->get(route('wholesale.products.index'))->assertOk();
        $brandSetting === 1 ? $page->assertSee($activeBrandUrl, false) : $page->assertDontSee($activeBrandUrl, false);
        $page->assertDontSee($inactiveBrandUrl, false);

        $resources = collect($this->getJson('api/v6/wholesale/banners?limit=all', ['lang' => 'en'])->assertOk()->json('content.data'))->pluck('resource', 'id');

        $this->assertSame($brandSetting === 1 ? $activeBrandId : null, $resources[$activeBannerId]['id'] ?? null);
        $this->assertNull($resources[$inactiveBannerId]);
    }

    private function insertWholesaleBrandBanner(int $brandId): int
    {
        return DB::table('banners')->insertGetId([
            'photo' => 'def.png',
            'banner_type' => 'Main Banner',
            'theme' => 'default',
            'business_module' => BusinessModule::WHOLESALE,
            'published' => 1,
            'resource_type' => BannerService::RESOURCE_BRAND,
            'resource_id' => $brandId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function productSlug(int $productId): string
    {
        return (string) DB::table('products')->where('id', $productId)->value('slug');
    }

    private function insertBrandSlug(string $module, int $status): string
    {
        return (string) DB::table('brands')->where('id', $this->insertBrandId(module: $module, status: $status))->value('slug');
    }

    private function insertBrandId(string $module, int $status): int
    {
        $suffix = uniqid();

        return DB::table('brands')->insertGetId([
            'name' => 'Storefront visibility brand '.$suffix,
            'slug' => 'storefront-visibility-brand-'.$suffix,
            'image' => 'def.png',
            'status' => $status,
            'business_module' => $module,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(string $module, int $brandId): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => $module,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Storefront visibility product '.uniqid(),
            'slug' => 'storefront-visibility-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'brand_id' => $brandId,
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
}
