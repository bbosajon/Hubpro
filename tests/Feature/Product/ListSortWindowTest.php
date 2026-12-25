<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class ListSortWindowTest extends TestCase
{
    use DatabaseTransactions;

    private const PAGE_SIZE = 4;

    private const NAMES = ['Bravo', 'alpha', 'Charlie'];

    private const PRICES = [30, 10, 20, 10];

    private int $brandId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['search.driver' => 'like', 'product.sort_window_min_total' => 0]);

        foreach (['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi'] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();

        $this->brandId = DB::table('brands')->insertGetId([
            'name' => 'Sort window brand '.uniqid(),
            'image' => 'def.png',
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productIds = [];

        for ($index = 0; $index < 19; $index++) {
            $productIds[] = $this->insertProduct(index: $index, name: self::NAMES[$index % count(self::NAMES)]);
        }

        app(ProductRetailService::class)->syncDiscountedUnitPrices(productIds: $productIds);
    }

    public static function filterSorts(): array
    {
        return [
            'no sort' => [null],
            'latest' => [ProductRetailService::SORT_LATEST],
            'a to z' => [ProductRetailService::SORT_NAME_A_TO_Z],
            'z to a' => [ProductRetailService::SORT_NAME_Z_TO_A],
            'price low to high' => [ProductRetailService::SORT_PRICE_LOW_HIGH],
            'price high to low' => [ProductRetailService::SORT_PRICE_HIGH_LOW],
        ];
    }

    public static function storefrontSorts(): array
    {
        return [
            ...self::filterSorts(),
            'rating high to low' => [ProductRetailService::SORT_RATING_HIGH_LOW],
            'rating low to high' => [ProductRetailService::SORT_RATING_LOW_HIGH],
        ];
    }

    #[DataProvider('filterSorts')]
    public function test_v6_filter_pages_concatenate_to_the_unpaged_ordering_with_ties(?string $sortBy): void
    {
        $filters = [ProductRetailService::FILTER_BRAND_IDS => [$this->brandId], ProductRetailService::FILTER_SORT_BY => $sortBy];
        $service = app(ProductRetailService::class);

        $expected = $service->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 'all')->pluck('id')->all();
        $paged = [];

        for ($page = 1; $page <= 5; $page++) {
            $products = $service->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: self::PAGE_SIZE, page: $page);
            $this->assertSame(19, $products->total());
            $paged = [...$paged, ...collect($products->items())->pluck('id')->all()];
        }

        $this->assertCount(19, $expected);
        $this->assertSame($expected, $paged);
    }

    #[DataProvider('storefrontSorts')]
    public function test_storefront_pages_concatenate_to_a_single_page_ordering_with_ties(?string $sortBy): void
    {
        $service = app(ProductRetailService::class);
        $filters = ['brand_ids' => [$this->brandId]];

        $expected = collect($service->getStorefrontList(filters: $filters, sortBy: $sortBy, dataLimit: 100)->items())->pluck('id')->all();
        $paged = [];

        for ($page = 1; $page <= 5; $page++) {
            $products = $service->getStorefrontList(filters: $filters, sortBy: $sortBy, dataLimit: self::PAGE_SIZE, page: $page);
            $this->assertSame(19, $products->total());
            $paged = [...$paged, ...collect($products->items())->pluck('id')->all()];
        }

        $this->assertCount(19, $expected);
        $this->assertSame($expected, $paged);
    }

    public function test_a_page_selects_its_ids_in_sql_and_loads_only_those_rows(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $products = app(ProductRetailService::class)->getSectionList(
            section: ProductRetailService::SECTION_FILTER,
            filters: [ProductRetailService::FILTER_BRAND_IDS => [$this->brandId], ProductRetailService::FILTER_SORT_BY => ProductRetailService::SORT_PRICE_LOW_HIGH],
            dataLimit: self::PAGE_SIZE,
            page: 2,
        );

        $queries = array_column(DB::getQueryLog(), 'query');
        $idQueries = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select `products`.`id` from')));
        $rowQueries = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select `products`.*')));

        $this->assertCount(self::PAGE_SIZE, $products->items());
        $this->assertCount(1, $idQueries);
        $this->assertStringContainsString('`products`.`discounted_unit_price` <= ?', $idQueries[0]);
        $this->assertStringContainsString('limit '.self::PAGE_SIZE.' offset '.self::PAGE_SIZE, $idQueries[0]);
        $this->assertCount(1, $rowQueries);
        $this->assertStringNotContainsString('limit', $rowQueries[0]);
    }

    public function test_products_without_a_name_keep_their_place_in_every_name_sort(): void
    {
        $unnamedIds = [$this->insertProduct(index: 40, name: null), $this->insertProduct(index: 41, name: null)];
        $service = app(ProductRetailService::class);

        foreach ([ProductRetailService::SORT_NAME_A_TO_Z, ProductRetailService::SORT_NAME_Z_TO_A] as $sortBy) {
            $filters = [ProductRetailService::FILTER_BRAND_IDS => [$this->brandId], ProductRetailService::FILTER_SORT_BY => $sortBy];
            $expected = $service->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: 'all')->pluck('id')->all();
            $paged = [];

            for ($page = 1; $page <= 6; $page++) {
                $paged = [...$paged, ...collect($service->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: $filters, dataLimit: self::PAGE_SIZE, page: $page)->items())->pluck('id')->all()];
            }

            $this->assertCount(21, $expected);
            $this->assertSame($expected, $paged, $sortBy);
            $this->assertEqualsCanonicalizing($unnamedIds, $sortBy === ProductRetailService::SORT_NAME_A_TO_Z ? array_slice($paged, 0, 2) : array_slice($paged, -2));
        }
    }

    public function test_the_active_scope_drops_inactive_brands_and_unapproved_sellers_and_keeps_admin_products(): void
    {
        $pendingSellerId = DB::table('sellers')->insertGetId([
            'f_name' => 'Pending',
            'l_name' => 'Seller',
            'email' => 'sort-window-pending-'.uniqid().'@example.test',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $inactiveBrandId = DB::table('brands')->insertGetId([
            'name' => 'Inactive sort window brand '.uniqid(),
            'image' => 'def.png',
            'status' => 0,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pendingSellerProductId = $this->insertProduct(index: 50, attributes: ['added_by' => 'seller', 'user_id' => $pendingSellerId]);
        $adminProductId = $this->insertProduct(index: 51, attributes: ['user_id' => $pendingSellerId]);
        $inactiveBrandProductId = $this->insertProduct(index: 52, attributes: ['brand_id' => $inactiveBrandId]);

        $listedIds = app(ProductRetailService::class)
            ->getSectionList(section: ProductRetailService::SECTION_FILTER, filters: [ProductRetailService::FILTER_BRAND_IDS => [$this->brandId, $inactiveBrandId]], dataLimit: 'all')
            ->pluck('id')
            ->all();

        $this->assertContains($adminProductId, $listedIds);
        $this->assertNotContains($pendingSellerProductId, $listedIds);
        $this->assertNotContains($inactiveBrandProductId, $listedIds);
        $this->assertCount(20, $listedIds);
    }

    private function insertProduct(int $index, ?string $name = self::NAMES[0], array $attributes = []): int
    {
        $id = DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => $name,
            'slug' => 'sort-window-'.$index.'-'.uniqid(),
            'code' => 'SW'.$index.strtoupper(substr(md5(uniqid((string) $index, true)), 0, 6)),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'brand_id' => $this->brandId,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => self::PRICES[$index % count(self::PRICES)],
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'rating_avg' => [0, 4.5, 3][$index % 3],
            'rating_count' => $index % 3,
            'status' => 1,
            'request_status' => 1,
            'details' => 'Sort window',
            'created_at' => Carbon::parse('2026-01-01 10:00:00')->addHours(intdiv($index, 5)),
            'updated_at' => now(),
            ...$attributes,
        ]);

        DB::table('products_retail')->insert(['product_id' => $id, 'featured' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
