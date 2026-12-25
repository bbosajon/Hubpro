<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

#[Group('serial')]
class BrandVisibilitySettingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithWholesaleAddon;
    use PinsBusinessSettings;

    private const MODULE_SETTINGS = [
        BusinessModule::RETAIL => 'product_brand',
        BusinessModule::AUCTION => 'product_brand',
        BusinessModule::WHOLESALE => 'wholesale_show_brand',
    ];

    public static function modules(): array
    {
        return [
            'retail' => [BusinessModule::RETAIL],
            'auction' => [BusinessModule::AUCTION],
            'wholesale' => [BusinessModule::WHOLESALE],
        ];
    }

    #[DataProvider('modules')]
    public function test_turning_the_brand_setting_off_hides_every_branded_product_and_keeps_unbranded_ones(string $module): void
    {
        $this->pinBusinessSettings(settings: ['digital_product' => 1, 'business_mode' => 'multi', self::MODULE_SETTINGS[$module] => 0]);

        $activeBrandId = $this->insertBrand(module: $module, status: 1);
        $inactiveBrandId = $this->insertBrand(module: $module, status: 0);
        $brandedIds = [
            $this->insertProduct(module: $module, brandId: $activeBrandId, productType: 'physical'),
            $this->insertProduct(module: $module, brandId: $activeBrandId, productType: 'digital'),
            $this->insertProduct(module: $module, brandId: $inactiveBrandId, productType: 'physical'),
        ];
        $unbrandedIds = [
            $this->insertProduct(module: $module, brandId: null, productType: 'physical'),
            $this->insertProduct(module: $module, brandId: null, productType: 'digital'),
        ];

        $ids = [...$brandedIds, ...$unbrandedIds];

        $this->assertSame($unbrandedIds, $this->visibleIds(ids: $ids));
        $this->assertSame($unbrandedIds, $this->moduleScopedVisibleIds(module: $module, ids: $ids));
    }

    #[DataProvider('modules')]
    public function test_with_the_brand_setting_on_an_inactive_brand_hides_its_products_and_an_active_brand_keeps_them(string $module): void
    {
        $this->pinBusinessSettings(settings: ['digital_product' => 1, 'business_mode' => 'multi', self::MODULE_SETTINGS[$module] => 1]);

        $inactiveBrandId = $this->insertBrand(module: $module, status: 0);
        $inactivePhysicalId = $this->insertProduct(module: $module, brandId: $inactiveBrandId, productType: 'physical');
        $inactiveDigitalId = $this->insertProduct(module: $module, brandId: $inactiveBrandId, productType: 'digital');
        $activeBrandedId = $this->insertProduct(module: $module, brandId: $this->insertBrand(module: $module, status: 1), productType: 'physical');
        $unbrandedDigitalId = $this->insertProduct(module: $module, brandId: null, productType: 'digital');

        $ids = [$inactivePhysicalId, $inactiveDigitalId, $activeBrandedId, $unbrandedDigitalId];

        $this->assertSame([$activeBrandedId, $unbrandedDigitalId], $this->visibleIds(ids: $ids));
        $this->assertSame([$activeBrandedId, $unbrandedDigitalId], $this->moduleScopedVisibleIds(module: $module, ids: $ids));
    }

    public static function crossModuleSettings(): array
    {
        return [
            'wholesale off, retail on' => [0, 1],
            'wholesale on, retail off' => [1, 0],
        ];
    }

    #[DataProvider('crossModuleSettings')]
    public function test_each_module_follows_only_its_own_brand_setting(int $wholesaleSetting, int $retailSetting): void
    {
        $this->pinBusinessSettings(settings: [
            'digital_product' => 1,
            'business_mode' => 'multi',
            'wholesale_show_brand' => $wholesaleSetting,
            'product_brand' => $retailSetting,
        ]);

        $brandedIds = [];
        $unbrandedIds = [];

        foreach (array_keys(self::MODULE_SETTINGS) as $module) {
            $brandedIds[$module] = $this->insertProduct(module: $module, brandId: $this->insertBrand(module: $module, status: 1), productType: 'physical');
            $unbrandedIds[$module] = $this->insertProduct(module: $module, brandId: null, productType: 'physical');
        }

        $expected = [];

        foreach (array_keys(self::MODULE_SETTINGS) as $module) {
            $isBrandVisible = ($module === BusinessModule::WHOLESALE ? $wholesaleSetting : $retailSetting) === 1;
            $expectedForModule = $isBrandVisible ? [$brandedIds[$module], $unbrandedIds[$module]] : [$unbrandedIds[$module]];

            $this->assertSame($expectedForModule, $this->moduleScopedVisibleIds(module: $module, ids: [$brandedIds[$module], $unbrandedIds[$module]]), $module);

            $expected = [...$expected, ...$expectedForModule];
        }

        sort($expected);

        $this->assertSame($expected, $this->visibleIds(ids: [...array_values($brandedIds), ...array_values($unbrandedIds)]));
    }

    public function test_module_services_report_their_own_brand_setting(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['wholesale_show_brand' => 0, 'product_brand' => 1]);

        $this->assertTrue(app(ProductRetailService::class)->isBrandVisible());
        $this->assertFalse(app(ProductWholesaleService::class)->isBrandVisible());

        $this->pinBusinessSettings(settings: ['wholesale_show_brand' => 1, 'product_brand' => 0]);

        $this->assertFalse(app(ProductRetailService::class)->isBrandVisible());
        $this->assertTrue(app(ProductWholesaleService::class)->isBrandVisible());
    }

    public function test_service_lookups_hide_branded_products_while_the_setting_is_off(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->pinBusinessSettings(settings: ['digital_product' => 1, 'business_mode' => 'multi', 'product_brand' => 0, 'wholesale_show_brand' => 0]);

        foreach ([BusinessModule::RETAIL => ProductRetailService::class, BusinessModule::WHOLESALE => ProductWholesaleService::class] as $module => $serviceClass) {
            $brandedId = $this->insertProduct(module: $module, brandId: $this->insertBrand(module: $module, status: 1), productType: 'physical');
            $unbrandedId = $this->insertProduct(module: $module, brandId: null, productType: 'physical');
            $service = app($serviceClass);

            $this->assertSame([$unbrandedId], array_map('intval', $service->getActiveProductIds(productIds: [$brandedId, $unbrandedId])), $module);
            $this->assertNull($service->findActiveBy(filters: ['id' => $brandedId]), $module);
            $this->assertSame($unbrandedId, (int) $service->findActiveBy(filters: ['id' => $unbrandedId])?->id, $module);
        }

        $this->pinBusinessSettings(settings: ['product_brand' => 1, 'wholesale_show_brand' => 1]);

        foreach ([BusinessModule::RETAIL => ProductRetailService::class, BusinessModule::WHOLESALE => ProductWholesaleService::class] as $module => $serviceClass) {
            $brandedId = $this->insertProduct(module: $module, brandId: $this->insertBrand(module: $module, status: 1), productType: 'physical');

            $this->assertSame($brandedId, (int) app($serviceClass)->findActiveBy(filters: ['id' => $brandedId])?->id, $module);
        }
    }

    private function visibleIds(array $ids): array
    {
        return Product::query()->active()->whereIn('id', $ids)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function moduleScopedVisibleIds(string $module, array $ids): array
    {
        return Product::query()->businessModule($module)->active()->whereIn('id', $ids)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function insertBrand(string $module, int $status): int
    {
        $suffix = uniqid();

        return DB::table('brands')->insertGetId([
            'name' => 'Brand visibility brand '.$suffix,
            'slug' => 'brand-visibility-brand-'.$suffix,
            'image' => 'def.png',
            'status' => $status,
            'business_module' => $module,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(string $module, ?int $brandId, string $productType): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => $module,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Brand visibility product '.uniqid(),
            'slug' => 'brand-visibility-'.uniqid(),
            'product_type' => $productType,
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
