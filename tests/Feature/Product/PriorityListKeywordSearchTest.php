<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class PriorityListKeywordSearchTest extends TestCase
{
    use DatabaseTransactions;
    use PinsBusinessSettings;

    private const KEYWORD = 'Quorbelt';

    private const PAGE_SIZE = 10;

    private const MATCHES_PER_OWNER = 2;

    private const PRIORITY_SETTING = ['custom_sorting_status' => '1', 'sort_by' => 'most_order', 'out_of_stock_product' => 'desc', 'temporary_close_sorting' => 'desc'];

    private const PRIORITY_SETTINGS = [
        'stock_clearance_product_list_priority',
        'top_rated_product_list_priority',
        'best_selling_product_list_priority',
        'featured_product_priority',
        'feature_deal_priority',
        'flash_deal_priority',
    ];

    private array $adminProductIds = [];

    private array $sellerProductIds = [];

    private int $sellerId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $sellerId = DB::table('sellers')->where('status', 'approved')->orderBy('id')->value('id');

        if ($sellerId === null) {
            $this->markTestSkipped('Test database has no approved seller.');
        }

        $this->sellerId = (int) $sellerId;

        foreach (range(1, self::MATCHES_PER_OWNER) as $position) {
            $this->adminProductIds[] = $this->insertProduct(name: self::KEYWORD.' Admin '.$position, addedBy: 'admin', userId: 1);
            $this->sellerProductIds[] = $this->insertProduct(name: self::KEYWORD.' Seller '.$position, addedBy: 'seller', userId: $this->sellerId);
        }

        $this->insertRunningFeaturedDeal(productIds: $this->adminProductIds);

        $this->pinBusinessSettings(settings: [
            ...array_fill_keys(self::PRIORITY_SETTINGS, self::PRIORITY_SETTING),
            'stock_clearance_vendor_priority' => ['0', (string) $this->sellerId],
        ]);
        config(['search.driver' => 'like']);
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public function test_a_clearance_keyword_search_with_vendor_priority_lists_every_match(): void
    {
        $clearanceIds = [...$this->adminProductIds, ...$this->sellerProductIds];

        $products = $this->searchClearance(clearanceIds: $clearanceIds, sellerId: null, addedBy: null);

        $this->assertEqualsCanonicalizing($clearanceIds, $products->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    public function test_a_shop_clearance_keyword_search_with_vendor_priority_lists_only_that_shops_matches(): void
    {
        $products = $this->searchClearance(
            clearanceIds: [...$this->adminProductIds, ...$this->sellerProductIds],
            sellerId: $this->sellerId,
            addedBy: ProductRetailService::ADDED_BY_SELLER,
        );

        $this->assertEqualsCanonicalizing($this->sellerProductIds, $products->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    #[DataProvider('priorityLists')]
    public function test_a_priority_list_selects_each_computed_column_once(array $filters, ?string $type): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(ProductRetailService::class)->getStorefrontList(
            filters: [
                ProductRetailService::FILTER_CLEARANCE_PRODUCT_IDS => $this->adminProductIds,
                ProductRetailService::FILTER_FEATURED_DEAL_PRODUCT_IDS => $this->adminProductIds,
                ...$filters,
            ],
            type: $type,
            dataLimit: self::PAGE_SIZE,
        );

        $listQueries = array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $query): bool => str_contains($query, 'from `products`') && str_contains($query, 'as `reviews_avg_rating`'),
        ));
        DB::disableQueryLog();

        $this->assertNotSame([], $listQueries);

        foreach ($listQueries as $query) {
            preg_match_all('/\sas\s+`(\w+)`/i', $query, $aliases);
            $repeatedAliases = array_keys(array_filter(array_count_values($aliases[1]), fn (int $count): bool => $count > 1));

            $this->assertSame([], $repeatedAliases, $query);
        }
    }

    public static function priorityLists(): array
    {
        return [
            'clearance' => [[ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_CLEARANCE_SALE], ProductRetailService::OFFER_CLEARANCE_SALE],
            'top rated' => [[ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_TOP_RATED], null],
            'best selling' => [[ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_BEST_SELLING], null],
            'featured' => [[ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_FEATURED], null],
            'featured deal' => [[ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_FEATURED_DEAL], ProductRetailService::OFFER_FEATURED_DEAL],
            'flash deal' => [[ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_FLASH_DEALS], ProductRetailService::OFFER_FLASH_DEALS],
        ];
    }

    private function searchClearance(array $clearanceIds, ?int $sellerId, ?string $addedBy): Collection
    {
        return collect(app(ProductRetailService::class)->getStorefrontList(
            filters: [
                ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_CLEARANCE_SALE,
                ProductRetailService::FILTER_CLEARANCE_PRODUCT_IDS => $clearanceIds,
                ProductRetailService::FILTER_NAME => self::KEYWORD,
                ProductRetailService::FILTER_SEARCH => self::KEYWORD,
            ],
            sellerId: $sellerId,
            addedBy: $addedBy,
            type: ProductRetailService::OFFER_CLEARANCE_SALE,
            dataLimit: self::PAGE_SIZE,
        )->items());
    }

    private function insertRunningFeaturedDeal(array $productIds): void
    {
        $dealId = DB::table('flash_deals')->insertGetId([
            'title' => self::KEYWORD.' deal',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'status' => 1,
            'featured' => 0,
            'deal_type' => 'feature_deal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('flash_deal_products')->insert(array_map(fn (int $productId): array => [
            'flash_deal_id' => $dealId,
            'product_id' => $productId,
            'discount' => 0,
            'discount_type' => 'flat',
            'created_at' => now(),
            'updated_at' => now(),
        ], $productIds));
    }

    private function insertProduct(string $name, string $addedBy, int $userId): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => $addedBy,
            'user_id' => $userId,
            'name' => $name,
            'slug' => 'priority-keyword-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'brand_id' => null,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discounted_unit_price' => 10,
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
