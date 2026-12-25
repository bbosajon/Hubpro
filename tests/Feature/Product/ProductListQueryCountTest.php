<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Http\Resources\V6\Customer\ProductResource;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductListQueryCountTest extends TestCase
{
    use DatabaseTransactions;

    private const CARD_COUNT = 24;

    private const WATCHED_TABLES = ['products_retail', 'sellers', 'shops'];

    private int $brandId;

    /**
     * @var array<int, int>
     */
    private array $temporaryCloseByProductId = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['product.sort_source' => 'computed', 'search.driver' => 'like']);

        DB::table('business_settings')->updateOrInsert(['type' => 'product_brand'], ['value' => json_encode(1), 'updated_at' => now()]);
        DB::table('business_settings')->updateOrInsert(['type' => 'business_mode'], ['value' => json_encode('multi'), 'updated_at' => now()]);
        forgetWebConfig();

        $this->brandId = DB::table('brands')->insertGetId([
            'name' => 'Query count brand',
            'slug' => 'query-count-brand-'.uniqid(),
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        for ($card = 0; $card < self::CARD_COUNT; $card++) {
            $this->seedVendorProduct(card: $card, temporaryClose: $card % 2);
        }
    }

    public function test_a_24_card_retail_list_issues_no_per_row_retail_seller_or_shop_queries(): void
    {
        $this->service()->getStorefrontList(filters: ['brand_ids' => [$this->brandId]], dataLimit: self::CARD_COUNT);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $products = $this->service()->getStorefrontList(filters: ['brand_ids' => [$this->brandId]], dataLimit: self::CARD_COUNT);
        $serialized = $products->getCollection()->toArray();
        $resources = ProductResource::collection($products->getCollection())->resolve(Request::create('/'));

        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertCount(self::CARD_COUNT, $serialized);
        $this->assertCount(self::CARD_COUNT, $resources);

        foreach (self::WATCHED_TABLES as $table) {
            $this->assertLessThanOrEqual(
                1,
                count($this->queriesReading($queries, $table)),
                "The list read `{$table}` once per row:\n".implode("\n", $this->queriesReading($queries, $table)),
            );
        }

        foreach ($serialized as $index => $product) {
            $expected = $this->temporaryCloseByProductId[$product['id']];

            $this->assertSame($expected, $product['is_shop_temporary_close']);
            $this->assertSame($expected, $resources[$index]['is_shop_temporary_close']);
        }
    }

    public function test_temporary_close_without_a_loaded_seller_reads_the_cached_flag_without_lazy_loading(): void
    {
        $closedProductId = array_search(1, $this->temporaryCloseByProductId, true);

        $product = $this->service()->find(id: $closedProductId);

        $this->assertSame(1, $product->is_shop_temporary_close);
        $this->assertFalse($product->relationLoaded('seller'));
    }

    public function test_retail_detail_is_no_longer_eager_loaded_by_default_and_still_resolves(): void
    {
        $productId = array_key_first($this->temporaryCloseByProductId);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $product = $this->service()->find(id: $productId);

        $this->assertFalse($product->relationLoaded('retailDetail'));
        $this->assertSame([], $this->queriesReading(array_column(DB::getQueryLog(), 'query'), 'products_retail'));
        $this->assertSame(1, $product->featured);
        $this->assertSame(1, $product->toArray()['featured']);
    }

    public function test_retail_detail_requested_by_the_list_is_loaded_in_one_query(): void
    {
        $products = $this->service()->getStorefrontList(filters: ['brand_ids' => [$this->brandId]], dataLimit: self::CARD_COUNT);

        foreach ($products as $product) {
            $this->assertTrue($product->relationLoaded('retailDetail'));
            $this->assertTrue($product->relationLoaded('seller'));
            $this->assertTrue($product->seller->relationLoaded('shop'));
        }
    }

    /**
     * @param  array<int, string>  $queries
     * @return array<int, string>
     */
    private function queriesReading(array $queries, string $table): array
    {
        return array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), 'select')
                && str_contains($this->withoutSubqueries($sql), 'from `'.$table.'`'),
        ));
    }

    private function withoutSubqueries(string $sql): string
    {
        do {
            $sql = preg_replace('/\([^()]*\)/', '', $sql, -1, $replaced);
        } while ($replaced > 0);

        return $sql;
    }

    private function seedVendorProduct(int $card, int $temporaryClose): void
    {
        $sellerId = DB::table('sellers')->insertGetId([
            'f_name' => 'Query',
            'l_name' => 'Count '.$card,
            'email' => 'query-count-'.$card.'-'.uniqid().'@example.test',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shopId = DB::table('shops')->insertGetId([
            'seller_id' => $sellerId,
            'name' => 'Query count shop '.$card,
            'slug' => 'query-count-shop-'.$card.'-'.uniqid(),
            'address' => 'Query count street',
            'contact' => '0100000000',
            'banner' => '',
            'temporary_close' => $temporaryClose,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'seller',
            'user_id' => $sellerId,
            'shop_id' => $shopId,
            'name' => 'Query count item '.$card,
            'slug' => 'query-count-item-'.$card.'-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'brand_id' => $this->brandId,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 100 + $card,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => 1,
            'code' => 'QC'.$card.strtoupper(uniqid()),
            'details' => 'Query count item',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_retail')->insert([
            'product_id' => $productId,
            'featured' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->temporaryCloseByProductId[$productId] = $temporaryClose;
    }

    private function service(): ProductRetailService
    {
        return app(ProductRetailService::class);
    }
}
