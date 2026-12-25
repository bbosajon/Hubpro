<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\ClearanceDiscountType;
use App\Models\Product;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

#[Group('serial')]
class DiscountedPriceSortTest extends TestCase
{
    use DatabaseTransactions;
    use PinsCurrencies;

    private const SETTINGS = ['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi'];

    private int $brandId;

    private array $productIds = [];

    private bool $previousKeyPermissions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;

        foreach (self::SETTINGS as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'USD');

        $this->brandId = DB::table('brands')->insertGetId([
            'name' => 'Discounted price brand '.uniqid(),
            'image' => 'def.png',
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->productIds = [
            'plain' => $this->createProduct(label: 'plain', unitPrice: 1200),
            'flat' => $this->createProduct(label: 'flat', unitPrice: 1300, discount: 110.85, discountType: 'flat'),
            'percent' => $this->createProduct(label: 'percent', unitPrice: 1250, discount: 10, discountType: 'percent'),
        ];
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->previousKeyPermissions;

        parent::tearDown();
    }

    public function test_the_stored_price_is_the_price_after_the_product_discount(): void
    {
        $this->assertStoredPrice(label: 'plain', price: 1200.0);
        $this->assertStoredPrice(label: 'flat', price: 1189.15);
        $this->assertStoredPrice(label: 'percent', price: 1125.0);
    }

    public function test_the_v6_price_sort_follows_the_price_shown_on_the_card(): void
    {
        $this->assertSame(['percent', 'flat', 'plain'], $this->filterLabels(sortBy: ProductRetailService::SORT_PRICE_LOW_HIGH));
        $this->assertSame(['plain', 'flat', 'percent'], $this->filterLabels(sortBy: ProductRetailService::SORT_PRICE_HIGH_LOW));
    }

    public function test_the_storefront_price_sort_follows_the_price_shown_on_the_card(): void
    {
        $this->assertSame(['percent', 'flat', 'plain'], $this->storefrontLabels(sortBy: ProductRetailService::SORT_PRICE_LOW_HIGH));
        $this->assertSame(['plain', 'flat', 'percent'], $this->storefrontLabels(sortBy: ProductRetailService::SORT_PRICE_HIGH_LOW));
    }

    public function test_the_price_range_filter_reads_the_price_after_discount(): void
    {
        $response = $this->postJson('api/v6/products/filter', [
            'brand' => [$this->brandId],
            'price_min' => 1100,
            'price_max' => 1190,
            'sort_by' => ProductRetailService::SORT_PRICE_LOW_HIGH,
        ])->assertOk()->assertJsonPath('identical_code', 'data_fetched_200');

        $this->assertSame([$this->productIds['percent'], $this->productIds['flat']], array_column($response->json('content.data'), 'id'));
        $this->assertSame(['percent', 'flat'], $this->storefrontLabels(sortBy: ProductRetailService::SORT_PRICE_LOW_HIGH, filters: ['min_price' => 1100, 'max_price' => 1190]));
    }

    public function test_editing_the_price_or_the_discount_updates_the_stored_price(): void
    {
        Product::query()->findOrFail($this->productIds['plain'])->update(['discount' => 15, 'discount_type' => 'percent']);

        $this->assertStoredPrice(label: 'plain', price: 1020.0);
        $this->assertSame(['plain', 'percent', 'flat'], $this->filterLabels(sortBy: ProductRetailService::SORT_PRICE_LOW_HIGH));

        Product::query()->findOrFail($this->productIds['plain'])->update(['unit_price' => 1400]);

        $this->assertStoredPrice(label: 'plain', price: 1190.0);
    }

    public function test_a_running_clearance_sale_sets_the_stored_price_and_its_removal_restores_it(): void
    {
        $clearanceService = app(StockClearanceProductService::class);
        $setup = app(StockClearanceSetupService::class)->find(id: $this->createClearanceSetup(), relations: []);

        $clearanceService->attach(
            product: Product::query()->findOrFail($this->productIds['plain']),
            config: $setup,
            addedBy: 'admin',
            vendorId: null,
            shopId: 0,
            discountType: ClearanceDiscountType::PERCENTAGE,
            discountAmount: 20,
        );

        $this->assertStoredPrice(label: 'plain', price: 960.0);
        $this->assertSame(['plain', 'percent', 'flat'], $this->filterLabels(sortBy: ProductRetailService::SORT_PRICE_LOW_HIGH));
        $this->assertSame(['plain', 'percent', 'flat'], $this->storefrontLabels(sortBy: ProductRetailService::SORT_PRICE_LOW_HIGH));

        $clearanceService->updateDiscount(productId: $this->productIds['plain'], discountType: ClearanceDiscountType::PERCENTAGE, discountAmount: 5);

        $this->assertStoredPrice(label: 'plain', price: 1140.0);

        $clearanceService->updateStatus(productId: $this->productIds['plain'], status: false);

        $this->assertStoredPrice(label: 'plain', price: 1200.0);

        $clearanceService->updateStatus(productId: $this->productIds['plain'], status: true);
        $clearanceService->detach(productId: $this->productIds['plain']);

        $this->assertStoredPrice(label: 'plain', price: 1200.0);
    }

    public function test_turning_a_clearance_setup_off_restores_the_product_price(): void
    {
        $setupId = $this->createClearanceSetup();

        app(StockClearanceProductService::class)->attach(
            product: Product::query()->findOrFail($this->productIds['flat']),
            config: app(StockClearanceSetupService::class)->find(id: $setupId, relations: []),
            addedBy: 'admin',
            vendorId: null,
            shopId: 0,
            discountType: ClearanceDiscountType::PERCENTAGE,
            discountAmount: 50,
        );

        $this->assertStoredPrice(label: 'flat', price: 650.0);

        app(StockClearanceSetupService::class)->updateStatus(id: $setupId, status: false);

        $this->assertStoredPrice(label: 'flat', price: 1189.15);
    }

    public function test_a_setup_wide_flat_discount_and_detaching_every_product_refresh_the_stored_price(): void
    {
        $setupId = $this->createClearanceSetup();
        $clearanceService = app(StockClearanceProductService::class);

        foreach (['plain', 'flat'] as $label) {
            $clearanceService->attach(
                product: Product::query()->findOrFail($this->productIds[$label]),
                config: app(StockClearanceSetupService::class)->find(id: $setupId, relations: []),
                addedBy: 'admin',
                vendorId: null,
                shopId: 0,
                discountType: ClearanceDiscountType::PERCENTAGE,
                discountAmount: 10,
            );
        }

        $clearanceService->applyFlatDiscountToProducts(setupId: $setupId, discountAmount: 25);

        $this->assertStoredPrice(label: 'plain', price: 900.0);
        $this->assertStoredPrice(label: 'flat', price: 975.0);

        $clearanceService->detachAll(addedBy: 'admin');

        $this->assertStoredPrice(label: 'plain', price: 1200.0);
        $this->assertStoredPrice(label: 'flat', price: 1189.15);
    }

    public function test_the_scheduled_refresh_picks_up_a_clearance_window_that_ended(): void
    {
        $setupId = $this->createClearanceSetup();

        app(StockClearanceProductService::class)->attach(
            product: Product::query()->findOrFail($this->productIds['percent']),
            config: app(StockClearanceSetupService::class)->find(id: $setupId, relations: []),
            addedBy: 'admin',
            vendorId: null,
            shopId: 0,
            discountType: ClearanceDiscountType::PERCENTAGE,
            discountAmount: 40,
        );

        $this->assertStoredPrice(label: 'percent', price: 750.0);

        DB::table('stock_clearance_setups')->where('id', $setupId)->update(['duration_end_date' => Carbon::yesterday()]);

        $this->assertStoredPrice(label: 'percent', price: 750.0);

        $this->artisan('products:refresh-clearance-prices')->assertSuccessful();

        $this->assertStoredPrice(label: 'percent', price: 1125.0);
    }

    public function test_the_aggregate_backfill_recomputes_a_stale_stored_price(): void
    {
        DB::table('products')->where('id', $this->productIds['flat'])->update(['discounted_unit_price' => 0]);

        $this->artisan('products:reconcile-aggregates')->assertSuccessful();

        $this->assertStoredPrice(label: 'flat', price: 1189.15);
    }

    private function createProduct(string $label, float $unitPrice, float $discount = 0, string $discountType = 'flat'): int
    {
        return (int) Product::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Discounted price '.$label,
            'slug' => 'discounted-price-'.$label.'-'.uniqid(),
            'code' => 'DSC'.strtoupper(substr(md5(uniqid($label, true)), 0, 8)),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'brand_id' => $this->brandId,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => $unitPrice,
            'discount' => $discount,
            'discount_type' => $discountType,
            'tax' => 0,
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => 1,
            'details' => 'Discounted price '.$label,
        ])->id;
    }

    private function createClearanceSetup(): int
    {
        return DB::table('stock_clearance_setups')->insertGetId([
            'setup_by' => 'admin',
            'is_active' => 1,
            'discount_type' => ClearanceDiscountType::PRODUCT_WISE,
            'discount_amount' => 0,
            'offer_active_time' => 'always',
            'show_in_homepage' => 1,
            'show_in_homepage_once' => 0,
            'show_in_shop' => 1,
            'duration_start_date' => Carbon::now()->subDay(),
            'duration_end_date' => Carbon::now()->addDays(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertStoredPrice(string $label, float $price): void
    {
        $this->assertEqualsWithDelta($price, (float) DB::table('products')->where('id', $this->productIds[$label])->value('discounted_unit_price'), 0.000001);
    }

    private function filterLabels(string $sortBy): array
    {
        $response = $this->postJson('api/v6/products/filter', ['brand' => [$this->brandId], 'sort_by' => $sortBy])->assertOk();

        return $this->labelsOf(array_column($response->json('content.data'), 'id'));
    }

    private function storefrontLabels(string $sortBy, array $filters = []): array
    {
        $products = app(ProductRetailService::class)->getStorefrontList(filters: ['brand_ids' => [$this->brandId], ...$filters], sortBy: $sortBy);

        return $this->labelsOf(array_map(fn ($product): int => (int) $product->id, $products->items()));
    }

    private function labelsOf(array $ids): array
    {
        $labels = array_flip($this->productIds);

        return array_values(array_map(fn (int $id): string => $labels[$id] ?? (string) $id, array_map('intval', $ids)));
    }
}
