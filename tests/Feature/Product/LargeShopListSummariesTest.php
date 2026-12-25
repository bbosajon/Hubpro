<?php

namespace Tests\Feature\Product;

use App\Models\Product;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use App\Services\New\ReviewService;
use App\Services\New\ShopService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LargeShopListSummariesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const MYSQL_PLACEHOLDER_LIMIT = 65535;

    private const CLONED_PRODUCTS = 70000;

    private int $largestBindingCount = 0;

    private Shop $inHouseShop;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        RequestMemo::flush();
        AppCache::forgetAll();
        $this->rememberLanguageFiles();

        $this->inHouseShop = $this->requireFixture(
            Shop::query()->where('author_type', ShopService::AUTHOR_TYPE_ADMIN)->whereNotNull('slug')->first(),
            'in-house shop with a slug',
        );
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;
        AppCache::forgetAll();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_grouped_owner_figures_match_the_per_product_figures(): void
    {
        $productService = app(ProductRetailService::class);
        $reviewService = app(ReviewService::class);
        $sellerIds = Shop::query()
            ->where('author_type', '!=', ShopService::AUTHOR_TYPE_ADMIN)
            ->pluck('seller_id')
            ->map(fn (mixed $sellerId): int => (int) $sellerId)
            ->all();

        $productIdsByOwner = $productService->getActiveIdsBySellers(sellerIds: $sellerIds, includeInHouse: true);
        $expectedRatings = array_filter(
            $reviewService->getRatingSummaryByGroup(productIdsByGroup: $productIdsByOwner),
            fn (array $summary): bool => $summary['total_review'] > 0,
        );
        $this->requireFixture($expectedRatings === [] ? null : $expectedRatings, 'reviewed active products');

        $ratings = $reviewService->getCachedRatingSummaryByOwners(
            productOwnerQueries: $productService->getActiveOwnerQueries(sellerIds: $sellerIds, includeInHouse: true),
        );
        $productCounts = $productService->getCachedActiveCountsByOwners(sellerIds: $sellerIds, includeInHouse: true);

        $expectedCounts = array_filter(array_map(count(...), $productIdsByOwner));
        $this->assertArrayHasKey(ProductRetailService::OWNER_IN_HOUSE, $expectedCounts);

        ksort($expectedRatings);
        ksort($ratings);
        ksort($expectedCounts);
        ksort($productCounts);
        $this->assertSame($expectedRatings, $ratings);
        $this->assertSame($expectedCounts, $productCounts);
    }

    public function test_the_shop_list_answers_for_an_in_house_shop_above_the_placeholder_limit(): void
    {
        $this->cloneInHouseProducts();
        $this->recordLargestBindingCount();

        $response = $this->getJson('api/v6/shops?limit=all')
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');

        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);

        $inHouseRow = collect($response->json('content.data'))->firstWhere('id', $this->inHouseShop->id);
        $this->assertNotNull($inHouseRow);
        $this->assertGreaterThanOrEqual(self::CLONED_PRODUCTS, $inHouseRow['total_product']);
    }

    public function test_the_shop_details_answer_for_an_in_house_shop_above_the_placeholder_limit(): void
    {
        $this->cloneInHouseProducts();
        $this->recordLargestBindingCount();

        $this->getJson('api/v6/shops/'.$this->inHouseShop->slug)
            ->assertOk()
            ->assertJsonPath('content.data.id', $this->inHouseShop->id)
            ->assertJsonPath('content.data.total_product', app(ProductRetailService::class)->countActive(filters: ['added_by' => ProductRetailService::ADDED_BY_IN_HOUSE]));

        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);
    }

    private function recordLargestBindingCount(): void
    {
        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            $this->largestBindingCount = max($this->largestBindingCount, count($bindings));
        });
    }

    private function cloneInHouseProducts(): void
    {
        $sourceProduct = $this->requireFixture(
            Product::query()
                ->where(['added_by' => 'admin', 'status' => 1, 'request_status' => 1, 'product_type' => 'physical', 'business_module' => 'retail'])
                ->orderBy('id')
                ->first(),
            'active in-house physical retail product',
        );

        $columns = array_values(array_diff(DB::getSchemaBuilder()->getColumnListing('products'), ['id', 'name', 'slug']));
        $columnList = implode(', ', array_map(static fn (string $column): string => '`'.$column.'`', $columns));
        $sourceColumns = implode(', ', array_map(static fn (string $column): string => 'p.`'.$column.'`', $columns));

        DB::statement('SET SESSION cte_max_recursion_depth = '.(self::CLONED_PRODUCTS + 1));
        DB::insert(
            'INSERT INTO products (`name`, `slug`, '.$columnList.')
             WITH RECURSIVE sequence (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM sequence WHERE n < ?)
             SELECT CONCAT("Shop list clone ", sequence.n), CONCAT("shop-list-clone-", sequence.n), '.$sourceColumns.'
             FROM sequence CROSS JOIN products p WHERE p.id = ?',
            [self::CLONED_PRODUCTS, $sourceProduct->id],
        );
    }
}
