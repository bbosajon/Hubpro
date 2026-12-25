<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Http\Resources\V6\Customer\BrandResource;
use Modules\Wholesale\app\Services\BrandService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class WholesaleBrandProductCountCacheTest extends TestCase
{
    use DatabaseTransactions;
    use RequiresWholesaleAddon;

    private const URI = 'api/v6/wholesale/brands';

    private const BRAND_COUNT = 4;

    private const PRODUCT_COUNT_SUBQUERY = '(select count(*) from `products`';

    private int $sellerId;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetAll();
        RequestMemo::flush();

        $this->sellerId = DB::table('sellers')->insertGetId([
            'f_name' => 'Brand count', 'l_name' => 'Seller',
            'email' => 'brand.count.'.uniqid().'@example.test',
            'password' => bcrypt('password'),
            'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function listQueries(): array
    {
        return [
            'latest' => [[]],
            'name ascending' => [['sort_by' => BrandService::SORT_NAME_ASC]],
            'oldest id page two' => [['sort_by' => BrandService::SORT_OLDEST_ID, 'limit' => 2, 'offset' => 2]],
            'search' => [['search' => 'Brand count cache']],
            'all' => [['limit' => 'all', 'sort_by' => BrandService::SORT_NEWEST_ID]],
        ];
    }

    #[DataProvider('listQueries')]
    public function test_cold_and_warm_product_counts_equal_the_uncached_count(array $query): void
    {
        $this->seedBrands();

        $expected = $this->uncachedRows(query: $query);

        foreach (['cold', 'warm'] as $pass) {
            $rows = $this->getJson(self::URI.'?'.http_build_query($query))->assertOk()->json('content.data');

            $this->assertSame($expected, $this->idsWithCounts(rows: $rows), $pass);
        }
    }

    public function test_cold_request_counts_in_one_query_and_warm_request_skips_counting(): void
    {
        $this->seedBrands();

        $coldQueries = $this->recordQueries(fn () => $this->getJson(self::URI.'?limit=all')->assertOk());
        $warmQueries = $this->recordQueries(fn () => $this->getJson(self::URI.'?limit=all')->assertOk());

        $this->assertSame(1, $this->countProductCountQueries(queries: $coldQueries));
        $this->assertSame(0, $this->countProductCountQueries(queries: $warmQueries));
    }

    public function test_a_product_status_change_refreshes_the_cached_count(): void
    {
        $brandIds = $this->seedBrands();
        $brandId = $brandIds[0];
        $before = $this->productCountOf(brandId: $brandId);

        $productId = (int) DB::table('products')
            ->where('brand_id', $brandId)
            ->where('added_by', 'admin')
            ->where('status', 1)
            ->value('id');

        $this->assertTrue($this->app->make(ProductWholesaleService::class)->updateStatus(id: $productId, status: false));
        RequestMemo::flush();

        $this->assertSame($before - 1, $this->productCountOf(brandId: $brandId), 'The first request after a write must show the new count.');
        $this->assertSame($this->uncachedRows(query: ['limit' => 'all']), $this->idsWithCounts(rows: $this->getJson(self::URI.'?limit=all')->assertOk()->json('content.data')));
    }

    private function productCountOf(int $brandId): int
    {
        $rows = $this->getJson(self::URI.'?limit=all')->assertOk()->json('content.data');

        return (int) collect($rows)->firstWhere('id', $brandId)['product_count'];
    }

    /** @return array<int, int> */
    private function seedBrands(): array
    {
        $brandIds = [];

        for ($brand = 1; $brand <= self::BRAND_COUNT; $brand++) {
            $brandId = DB::table('brands')->insertGetId([
                'name' => "Brand count cache {$brand}",
                'slug' => 'brand-count-cache-'.$brand.'-'.uniqid(),
                'status' => 1,
                'business_module' => BusinessModule::WHOLESALE,
                'created_at' => now()->subMinutes($brand),
                'updated_at' => now(),
            ]);

            $this->seedProducts(brandId: $brandId, activeAdminProducts: $brand + 1);
            $brandIds[] = $brandId;
        }

        return $brandIds;
    }

    private function seedProducts(int $brandId, int $activeAdminProducts): void
    {
        $variants = [
            ...array_fill(0, $activeAdminProducts, ['added_by' => 'admin', 'user_id' => 1, 'status' => 1, 'request_status' => 1]),
            ['added_by' => 'seller', 'user_id' => $this->sellerId, 'status' => 1, 'request_status' => 1],
            ['added_by' => 'admin', 'user_id' => 1, 'status' => 0, 'request_status' => 1],
            ['added_by' => 'seller', 'user_id' => $this->sellerId, 'status' => 1, 'request_status' => 0],
        ];

        foreach ($variants as $index => $variant) {
            DB::table('products')->insert([
                ...$variant,
                'name' => "Brand count product {$brandId}-{$index}",
                'slug' => "brand-count-product-{$brandId}-{$index}-".uniqid(),
                'product_type' => 'physical',
                'brand_id' => $brandId,
                'business_module' => BusinessModule::WHOLESALE,
                'unit_price' => 100,
                'current_stock' => 10,
                'discount' => 0,
                'discount_type' => 'flat',
                'thumbnail' => 'def.png',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** @return array<int, array{int, int}> */
    private function uncachedRows(array $query): array
    {
        $limit = $query['limit'] ?? DEFAULT_DATA_LIMIT;

        $brands = $this->app->make(BrandService::class)->getList(
            searchValue: $query['search'] ?? null,
            dataLimit: $limit,
            page: (int) ($query['offset'] ?? 1),
            withCount: [BrandService::COUNT_RELATION_PRODUCTS],
            filters: ['status' => 1],
            sortBy: $query['sort_by'] ?? null,
        );

        return $this->idsWithCounts(rows: json_decode(json_encode(BrandResource::collection($brands)), true));
    }

    /** @return array<int, array{int, int}> */
    private function idsWithCounts(array $rows): array
    {
        return array_map(fn (array $row): array => [$row['id'], $row['product_count']], $rows);
    }

    /** @return array<int, string> */
    private function recordQueries(callable $request): array
    {
        RequestMemo::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $queries;
    }

    private function countProductCountQueries(array $queries): int
    {
        return count(array_filter($queries, fn (string $query): bool => str_contains($query, self::PRODUCT_COUNT_SUBQUERY)));
    }
}
