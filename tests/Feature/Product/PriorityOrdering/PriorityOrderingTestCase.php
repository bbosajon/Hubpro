<?php

namespace Tests\Feature\Product\PriorityOrdering;

use App\Enums\BusinessModule;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductRetailService;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
abstract class PriorityOrderingTestCase extends TestCase
{
    use DatabaseTransactions;

    protected const SEARCH_KEYWORD = 'item';

    protected const TRANSLATED_KEYWORD = 'zqxprio';

    protected const TRANSLATION_LOCALE = 'bn';

    protected const DEFAULT_SETTINGS = [
        'digital_product' => 1,
        'product_brand' => 1,
        'business_mode' => 'multi',
        'stock_clearance_vendor_offer_in_homepage' => 1,
    ];

    private const PRODUCTS = [
        'item10' => ['name' => 'Item 10', 'shop' => 'open', 'type' => 'physical', 'stock' => 5, 'price' => 300, 'reviews' => [4, 4], 'orders' => 2, 'wishlists' => 1, 'featured' => 1, 'translation' => 'পণ্য zqxprio দশ'],
        'item2lower' => ['name' => 'item 2', 'shop' => 'open', 'type' => 'physical', 'stock' => 0, 'price' => 100, 'reviews' => [4], 'orders' => 3, 'wishlists' => 0, 'featured' => 1, 'translation' => null],
        'item2upper' => ['name' => 'Item 2', 'shop' => 'closed', 'type' => 'physical', 'stock' => 3, 'price' => 100, 'reviews' => [5], 'orders' => 0, 'wishlists' => 2, 'featured' => 1, 'translation' => 'zqxprio পণ্য দুই'],
        'apple' => ['name' => 'apple', 'shop' => 'open', 'type' => 'physical', 'stock' => 7, 'price' => 50, 'reviews' => [], 'orders' => 2, 'wishlists' => 0, 'featured' => 1, 'translation' => 'আপেল ফল zqxprio'],
        'banana' => ['name' => 'Banana', 'shop' => 'open', 'type' => 'digital', 'stock' => 0, 'price' => 200, 'reviews' => [2], 'orders' => 1, 'wishlists' => 0, 'featured' => 0, 'translation' => null],
        'item1' => ['name' => 'Item 1', 'shop' => 'closed', 'type' => 'physical', 'stock' => 0, 'price' => 300, 'reviews' => [3, 4], 'orders' => 1, 'wishlists' => 0, 'featured' => 1, 'translation' => null],
    ];

    /**
     * @var array<string, int>
     */
    protected array $productIds = [];

    /**
     * @var array<string, int>
     */
    protected array $sellerIds = [];

    /**
     * @var array<string, int>
     */
    protected array $shopIds = [];

    protected int $brandId;

    protected int $featuredDealId;

    protected int $flashDealId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['product.sort_source' => 'computed', 'search.driver' => 'like']);

        foreach (self::DEFAULT_SETTINGS as $type => $value) {
            $this->putSetting(type: $type, value: $value);
        }

        $this->seedBrand();
        $this->seedShops();
        $this->seedProducts();
        $this->seedDeals();
        $this->seedClearance();
        $this->service()->syncDiscountedUnitPrices(
            productIds: $this->productIds,
            runningClearanceDiscounts: app(StockClearanceProductService::class)->getRunningDiscountQuery(),
        );
    }

    protected function putSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);

        forgetWebConfig();
    }

    protected function applySettings(array $settings): void
    {
        foreach ($settings as $type => $value) {
            $this->putSetting(type: $type, value: is_array($value) && array_is_list($value)
                ? array_map(fn (string $shop): int => $this->shopIds[$shop], $value)
                : $value);
        }
    }

    protected function assertOrderWithTies(array $expected, array $actual, string $surface): void
    {
        $this->assertSame(
            $this->tieGroupSizes($expected),
            array_values(array_map('count', $this->chunkByGroups($expected, $actual))),
            "{$surface}: the number of listed products changed",
        );

        foreach ($this->chunkByGroups($expected, $actual) as $position => $chunk) {
            $group = (array) $expected[$position];

            sort($group);
            sort($chunk);

            $this->assertSame($group, $chunk, "{$surface}: position group {$position} changed");
        }
    }

    /**
     * @return array<int, int>
     */
    private function tieGroupSizes(array $expected): array
    {
        return array_map(fn (string|array $group): int => count((array) $group), $expected);
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function chunkByGroups(array $expected, array $actual): array
    {
        $chunks = [];
        $offset = 0;

        foreach ($expected as $group) {
            $chunks[] = array_slice($actual, $offset, count((array) $group));
            $offset += count((array) $group);
        }

        if ($offset < count($actual)) {
            $chunks[] = array_slice($actual, $offset);
        }

        return $chunks;
    }

    protected function service(): ProductRetailService
    {
        return app(ProductRetailService::class);
    }

    /**
     * @return array<int, string>
     */
    protected function labels(mixed $products): array
    {
        if ($products instanceof Paginator) {
            $products = $products->items();
        }

        $labelsById = array_flip($this->productIds);
        $labels = [];

        foreach ($products as $product) {
            $id = (int) data_get($product, 'id');

            if (isset($labelsById[$id])) {
                $labels[] = $labelsById[$id];
            }
        }

        return $labels;
    }

    /**
     * @return array<int, string>
     */
    protected function storefront(array $filters, ?string $sortBy = null, ?int $sellerId = null, ?string $addedBy = null, ?string $type = null): array
    {
        return $this->labels($this->service()->getStorefrontList(
            filters: ['brand_ids' => [$this->brandId], ...$filters],
            sortBy: $sortBy,
            sellerId: $sellerId,
            addedBy: $addedBy,
            type: $type,
        ));
    }

    /**
     * @return array<int, string>
     */
    protected function shopGrid(array $requestData, ?int $sellerId = null, ?string $addedBy = null): array
    {
        return $this->labels($this->service()->getShopProductList(
            requestData: ['brand_ids' => [$this->brandId], ...$requestData],
            sellerId: $sellerId,
            addedBy: $addedBy,
        ));
    }

    /**
     * @return array<int, string>
     */
    protected function section(string $section, array $filters = []): array
    {
        return $this->labels($this->service()->getSectionList(section: $section, filters: $filters, dataLimit: 'all'));
    }

    /**
     * @return array<int, string>
     */
    protected function homeFeaturedRail(): array
    {
        return $this->labels($this->service()->getPrioritySectionList(section: ProductRetailService::SECTION_FEATURED, dataLimit: 'all'));
    }

    /**
     * @return array<int, string>
     */
    protected function homeNewArrivalRail(): array
    {
        return $this->labels($this->service()->getPrioritySectionList(section: ProductRetailService::SECTION_NEW_ARRIVAL, dataLimit: 'all'));
    }

    /**
     * @return array<int, string>
     */
    protected function homeClearanceRail(): array
    {
        return $this->labels($this->service()->getPrioritySectionList(
            section: ProductRetailService::SECTION_CLEARANCE,
            dataLimit: 'all',
            productIds: app(StockClearanceProductService::class)->getProductIds(shownInHomepage: true),
            relations: ['reviews', 'rating', 'seller.shop', 'clearanceSale' => fn ($query) => $query->active()],
        ));
    }

    private function seedBrand(): void
    {
        $this->brandId = DB::table('brands')->insertGetId([
            'name' => 'Priority ordering brand',
            'slug' => 'priority-ordering-brand-'.uniqid(),
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedShops(): void
    {
        foreach (['open' => 0, 'closed' => 1] as $key => $temporaryClose) {
            $sellerId = DB::table('sellers')->insertGetId([
                'f_name' => 'Priority',
                'l_name' => ucfirst($key),
                'email' => 'priority-ordering-'.$key.'-'.uniqid().'@example.test',
                'status' => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->sellerIds[$key] = $sellerId;
            $this->shopIds[$key] = DB::table('shops')->insertGetId([
                'seller_id' => $sellerId,
                'name' => 'Priority shop '.$key,
                'slug' => 'priority-shop-'.$key.'-'.uniqid(),
                'address' => 'Priority street',
                'contact' => '0100000000',
                'banner' => '',
                'temporary_close' => $temporaryClose,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function seedProducts(): void
    {
        foreach (self::PRODUCTS as $label => $product) {
            $reviewCount = count($product['reviews']);

            $id = DB::table('products')->insertGetId([
                'business_module' => BusinessModule::RETAIL,
                'added_by' => 'seller',
                'user_id' => $this->sellerIds[$product['shop']],
                'shop_id' => $this->shopIds[$product['shop']],
                'name' => $product['name'],
                'slug' => 'priority-ordering-'.$label.'-'.uniqid(),
                'product_type' => $product['type'],
                'category_ids' => json_encode([]),
                'category_id' => 0,
                'brand_id' => $this->brandId,
                'unit' => 'pc',
                'images' => json_encode([]),
                'colors' => json_encode([]),
                'attributes' => json_encode([]),
                'choice_options' => json_encode([]),
                'unit_price' => $product['price'],
                'discount' => 0,
                'discount_type' => 'flat',
                'tax' => 0,
                'current_stock' => $product['stock'],
                'minimum_order_qty' => 1,
                'shipping_cost' => 0,
                'rating_avg' => $reviewCount === 0 ? 0 : array_sum($product['reviews']) / $reviewCount,
                'rating_count' => $reviewCount,
                'order_count' => $product['orders'],
                'status' => 1,
                'request_status' => 1,
                'code' => 'PRIO'.strtoupper($label),
                'details' => 'Priority ordering '.$label,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->productIds[$label] = $id;

            DB::table('products_retail')->insert([
                'product_id' => $id,
                'featured' => $product['featured'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($product['reviews'] as $rating) {
                DB::table('reviews')->insert([
                    'product_id' => $id,
                    'customer_id' => 0,
                    'comment' => 'Priority ordering review',
                    'rating' => $rating,
                    'status' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            for ($order = 0; $order < $product['orders']; $order++) {
                DB::table('order_details')->insert([
                    'product_id' => $id,
                    'seller_id' => $this->sellerIds[$product['shop']],
                    'qty' => 1,
                    'price' => $product['price'],
                    'tax' => 0,
                    'discount' => 0,
                    'delivery_status' => 'delivered',
                    'payment_status' => 'paid',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            for ($wish = 0; $wish < $product['wishlists']; $wish++) {
                DB::table('wishlists')->insert([
                    'customer_id' => $wish + 1,
                    'product_id' => $id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($product['translation'] !== null) {
                DB::table('translations')->insert([
                    'translationable_type' => 'App\Models\Product',
                    'translationable_id' => $id,
                    'locale' => self::TRANSLATION_LOCALE,
                    'key' => 'name',
                    'value' => $product['translation'],
                ]);
            }
        }
    }

    private function seedDeals(): void
    {
        foreach (['feature_deal' => 'featuredDealId', 'flash_deal' => 'flashDealId'] as $dealType => $property) {
            $this->{$property} = DB::table('flash_deals')->insertGetId([
                'title' => 'Priority '.$dealType,
                'start_date' => Carbon::today()->subDay()->toDateString(),
                'end_date' => Carbon::today()->addDays(3)->toDateString(),
                'status' => 1,
                'featured' => 0,
                'slug' => 'priority-'.$dealType.'-'.uniqid(),
                'deal_type' => $dealType,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($this->productIds as $productId) {
                DB::table('flash_deal_products')->insert([
                    'flash_deal_id' => $this->{$property},
                    'product_id' => $productId,
                    'discount' => 0,
                    'discount_type' => 'flat',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function seedClearance(): void
    {
        $setupIds = [];

        foreach (['open' => 5, 'closed' => 2] as $key => $daysLeft) {
            $setupIds[$key] = DB::table('stock_clearance_setups')->insertGetId([
                'setup_by' => 'vendor',
                'user_id' => $this->sellerIds[$key],
                'shop_id' => $this->shopIds[$key],
                'is_active' => 1,
                'discount_type' => 'flat',
                'discount_amount' => 0,
                'offer_active_time' => 'always',
                'show_in_homepage' => 1,
                'show_in_homepage_once' => 0,
                'show_in_shop' => 1,
                'duration_start_date' => Carbon::now()->subDay(),
                'duration_end_date' => Carbon::now()->addDays($daysLeft),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (self::PRODUCTS as $label => $product) {
            DB::table('stock_clearance_products')->insert([
                'added_by' => 'vendor',
                'product_id' => $this->productIds[$label],
                'setup_id' => $setupIds[$product['shop']],
                'user_id' => $this->sellerIds[$product['shop']],
                'shop_id' => $this->shopIds[$product['shop']],
                'is_active' => 1,
                'discount_type' => 'flat',
                'discount_amount' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
