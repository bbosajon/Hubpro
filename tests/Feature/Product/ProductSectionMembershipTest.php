<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\New\ProductCategoryFacetCountService;
use App\Services\New\ProductRetailService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class ProductSectionMembershipTest extends TestCase
{
    use DatabaseTransactions;

    private const PAGE_SIZE = 2;

    private const PRIORITY_SETTINGS = [
        'featured_product_priority',
        'top_rated_product_list_priority',
        'best_selling_product_list_priority',
        'new_arrival_product_list_priority',
    ];

    private const FEATURED_FLAGS = [
        'one' => '1',
        'leading_zero' => '01',
        'leading_space' => ' 1',
        'decimal' => '1.0',
        'trailing_text' => '1abc',
        'plus_sign' => '+1',
        'zero' => '0',
        'ten' => '10',
        'word' => 'Alpha',
        'empty' => '',
        'missing' => null,
    ];

    private const NUMERICALLY_FEATURED = ['one', 'leading_zero', 'leading_space', 'decimal', 'trailing_text', 'plus_sign'];

    private array $productIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['search.driver' => 'like', 'product.sort_source' => 'denormalized']);

        foreach (['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi'] as $type => $value) {
            $this->putSetting(type: $type, value: $value);
        }

        foreach (self::PRIORITY_SETTINGS as $type) {
            $this->putSetting(type: $type, value: ['custom_sorting_status' => 0]);
        }

        foreach (self::FEATURED_FLAGS as $label => $flag) {
            $this->productIds[$label] = $this->insertProduct(label: $label, featured: $flag);
        }

        $this->insertOrderLines(productId: $this->productIds['one'], deliveryStatuses: ['delivered', 'delivered', 'delivered']);
        $this->insertOrderLines(productId: $this->productIds['decimal'], deliveryStatuses: ['delivered']);
        $this->insertOrderLines(productId: $this->productIds['zero'], deliveryStatuses: ['pending', 'canceled']);
        $this->insertOrderLines(productId: $this->productIds['ten'], deliveryStatuses: ['delivered', 'delivered']);

        $this->insertReview(productId: $this->productIds['one'], rating: 5, status: 1);
        $this->insertReview(productId: $this->productIds['word'], rating: 4, status: 1);
        $this->insertReview(productId: $this->productIds['empty'], rating: 5, status: 0);

        $this->insertWishlists(productId: $this->productIds['ten'], count: 3);
        $this->insertWishlists(productId: $this->productIds['zero'], count: 1);
        $this->insertWishlists(productId: $this->productIds['word'], count: 3);

        app(ProductRetailService::class)->refreshAggregates(productIds: array_values($this->productIds));
        app(ProductRetailService::class)->refreshWishlistAggregates(productIds: array_values($this->productIds));
        app(ProductCategoryFacetCountService::class)->rebuild();
    }

    public function test_featured_lists_keep_every_flag_mysql_compares_equal_to_one(): void
    {
        $service = app(ProductRetailService::class);
        $expected = $this->labelsToIds(self::NUMERICALLY_FEATURED);
        rsort($expected);

        $this->assertSame($expected, $this->ownIds($this->numericallyFeaturedReferenceIds()));
        $this->assertSame($expected, $this->ownIds($this->pagedPrioritySection(section: ProductRetailService::SECTION_FEATURED)['ids']));
        $this->assertSame($expected, $this->ownIds($service->getSectionList(section: ProductRetailService::SECTION_FEATURED, dataLimit: 'all')->pluck('id')->all()));
        $this->assertSame($expected, $this->ownIds($this->storefrontIds(list: ProductRetailService::LIST_FEATURED)));
        $this->assertNotContains($this->productIds['zero'], $this->storefrontIds(list: ProductRetailService::LIST_FEATURED));
        $this->assertNotContains($this->productIds['ten'], $this->storefrontIds(list: ProductRetailService::LIST_FEATURED));
    }

    public function test_best_selling_lists_keep_products_ordered_but_not_yet_delivered(): void
    {
        $listed = $this->ownIds($this->storefrontIds(list: ProductRetailService::LIST_BEST_SELLING));
        $section = $this->ownIds($this->pagedPrioritySection(section: ProductRetailService::SECTION_BEST_SELLING)['ids']);
        $expected = [$this->productIds['one'], $this->productIds['ten'], $this->productIds['decimal'], $this->productIds['zero']];

        $this->assertSame(0, (int) DB::table('products')->where('id', $this->productIds['zero'])->value('order_count'));
        $this->assertSame($expected, $listed);
        $this->assertSame($expected, $section);
    }

    public function test_top_rated_lists_skip_products_whose_only_review_is_hidden(): void
    {
        $expected = [$this->productIds['one'], $this->productIds['word']];

        $this->assertSame($expected, $this->ownIds($this->storefrontIds(list: ProductRetailService::LIST_TOP_RATED)));
        $this->assertSame($expected, $this->ownIds($this->pagedPrioritySection(section: ProductRetailService::SECTION_TOP_RATED)['ids']));
        $this->assertSame($expected, $this->ownIds(app(ProductRetailService::class)->getSectionList(section: ProductRetailService::SECTION_TOP_RATED, dataLimit: 'all')->pluck('id')->all()));
    }

    public static function relatedRowLists(): array
    {
        return [
            'best selling' => [ProductRetailService::LIST_BEST_SELLING, 'order_details'],
            'top rated' => [ProductRetailService::LIST_TOP_RATED, 'reviews'],
        ];
    }

    #[DataProvider('relatedRowLists')]
    public function test_ranked_lists_match_related_rows_through_a_semi_join_instead_of_a_materialized_distinct_set(string $list, string $relatedTable): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->storefrontIds(list: $list);

        $queries = implode(';', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertStringContainsString("`products`.`id` in (select /*+ SEMIJOIN(FIRSTMATCH) */ `{$relatedTable}`.`product_id` from `{$relatedTable}`", $queries);
        $this->assertStringNotContainsString("select distinct `product_id` from `{$relatedTable}`", $queries);
    }

    public static function windowedRankedLists(): array
    {
        return [
            'best selling' => [ProductRetailService::LIST_BEST_SELLING, 'sold_qty'],
            'top rated' => [ProductRetailService::LIST_TOP_RATED, 'rating_avg'],
            'most favorite' => [ProductRetailService::LIST_MOST_FAVORITE, 'wishlist_count'],
        ];
    }

    #[DataProvider('windowedRankedLists')]
    public function test_ranked_list_pages_read_within_their_leading_sort_window_and_keep_the_full_sort_order(string $list, string $sortColumn): void
    {
        config(['product.sort_window_min_total' => PHP_INT_MAX]);
        $unwindowed = $this->storefrontPages(list: $list);

        config(['product.sort_window_min_total' => 0]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $windowed = $this->storefrontPages(list: $list);
        $queries = implode(';', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertNotEmpty($this->ownIds($unwindowed));
        $this->assertSame($unwindowed, $windowed);
        $this->assertStringContainsString("`products`.`{$sortColumn}` >= ?", $queries);
    }

    public function test_list_cards_read_their_rating_from_a_review_summary_with_the_figures_the_review_rows_give(): void
    {
        $productId = $this->productIds['one'];
        $this->insertReview(productId: $productId, rating: 2, status: 1);
        $this->insertReview(productId: $productId, rating: 4, status: 0);
        DB::table('reviews')->insert(['product_id' => $productId, 'customer_id' => 0, 'delivery_man_id' => 1, 'comment' => 'Delivery review', 'rating' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $listed = collect(app(ProductRetailService::class)->getStorefrontList(dataLimit: 100)->items());
        $queries = implode(';', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $card = $listed->firstWhere('id', $productId);
        $displayedReviews = Product::query()->find($productId)->reviews;

        $this->assertFalse($card->relationLoaded('reviews'));
        $this->assertStringNotContainsString('select * from `reviews` where `reviews`.`product_id` in', $queries);
        $this->assertSame(['3.50', 2], $card->overall_rating);
        $this->assertSame(getOverallRating($displayedReviews), $card->overall_rating);
        $this->assertSame($displayedReviews->count(), $card->total_reviews);
        $this->assertSame([0, 0], $listed->firstWhere('id', $this->productIds['ten'])->overall_rating);
        $this->assertSame(0, $listed->firstWhere('id', $this->productIds['ten'])->total_reviews);
    }

    public function test_most_favorite_reads_the_stored_wishlist_count_in_the_order_counting_rows_gives(): void
    {
        $stored = $this->ownIds($this->storefrontIds(list: ProductRetailService::LIST_MOST_FAVORITE));

        config(['product.sort_source' => 'computed']);
        $counted = $this->ownIds($this->storefrontIds(list: ProductRetailService::LIST_MOST_FAVORITE));

        $this->assertSame([$this->productIds['ten'], $this->productIds['word'], $this->productIds['zero']], $stored);
        $this->assertSame($stored, $counted);
    }

    public static function pagedSections(): array
    {
        return [
            'featured' => [ProductRetailService::SECTION_FEATURED],
            'top rated' => [ProductRetailService::SECTION_TOP_RATED],
            'best selling' => [ProductRetailService::SECTION_BEST_SELLING],
            'new arrival' => [ProductRetailService::SECTION_NEW_ARRIVAL],
        ];
    }

    #[DataProvider('pagedSections')]
    public function test_priority_section_pages_concatenate_to_one_full_read_with_the_same_total(string $section): void
    {
        $service = app(ProductRetailService::class);
        $full = $service->getPrioritySectionList(section: $section, dataLimit: 'all');
        $paged = $this->pagedPrioritySection(section: $section);

        $this->assertNotEmpty($paged['ids']);
        $this->assertSame($full->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(), $paged['ids']);
        $this->assertSame($full->total(), $paged['total']);
        $this->assertSame($paged, $this->pagedPrioritySection(section: $section, isCached: true));
    }

    #[DataProvider('pagedSections')]
    public function test_a_priority_section_page_picks_its_ids_before_loading_card_aggregates(string $section): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(ProductRetailService::class)->getPrioritySectionList(section: $section, dataLimit: self::PAGE_SIZE, page: 1);

        $queries = array_column(DB::getQueryLog(), 'query');
        $idQueries = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select `products`.`id`')));
        $aggregateQueries = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select `products`.*')));

        $this->assertNotEmpty($idQueries);
        $this->assertStringContainsString('limit '.self::PAGE_SIZE.' offset 0', end($idQueries));
        $this->assertCount(1, $aggregateQueries);
        $this->assertStringNotContainsString('limit', $aggregateQueries[0]);
        $this->assertStringNotContainsString('exists (select * from `order_details`', implode(';', $queries));
        $this->assertStringNotContainsString('exists (select * from `reviews`', implode(';', $queries));
    }

    public function test_latest_and_new_arrival_totals_are_the_active_catalogue_count(): void
    {
        $service = app(ProductRetailService::class);
        $activeCount = Product::query()->active()->where('business_module', BusinessModule::RETAIL)->count();

        $this->assertSame($activeCount, $service->getActiveTotal());
        $this->assertSame($activeCount, $service->getSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: self::PAGE_SIZE)->total());
        $this->assertSame($activeCount, $service->getSectionList(section: ProductRetailService::SECTION_NEW_ARRIVAL, dataLimit: self::PAGE_SIZE)->total());
        $this->assertSame($activeCount, $service->getPrioritySectionList(section: ProductRetailService::SECTION_NEW_ARRIVAL, dataLimit: self::PAGE_SIZE)->total());
    }

    private function pagedPrioritySection(string $section, bool $isCached = false): array
    {
        $service = app(ProductRetailService::class);
        $ids = [];
        $total = null;

        for ($page = 1; $total === null || $page <= intdiv($total, self::PAGE_SIZE) + 2; $page++) {
            $products = $isCached
                ? $service->getCachedPrioritySectionList(section: $section, dataLimit: self::PAGE_SIZE, page: $page)
                : $service->getPrioritySectionList(section: $section, dataLimit: self::PAGE_SIZE, page: $page);
            $total ??= $products->total();
            $pageIds = collect($products->items())->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            if ($pageIds === []) {
                break;
            }

            $ids = [...$ids, ...$pageIds];
        }

        return ['ids' => $ids, 'total' => $total];
    }

    private function storefrontIds(string $list): array
    {
        return collect(app(ProductRetailService::class)->getStorefrontList(filters: [ProductRetailService::FILTER_DATA_FROM => $list], dataLimit: 100)->items())
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function storefrontPages(string $list): array
    {
        $service = app(ProductRetailService::class);
        $ids = [];

        for ($page = 1; ; $page++) {
            $products = $service->getStorefrontList(filters: [ProductRetailService::FILTER_DATA_FROM => $list], dataLimit: self::PAGE_SIZE, page: $page);
            $pageIds = collect($products->items())->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            if ($pageIds === [] || $page > intdiv($products->total(), self::PAGE_SIZE) + 1) {
                return $ids;
            }

            $ids = [...$ids, ...$pageIds];
        }
    }

    private function numericallyFeaturedReferenceIds(): array
    {
        return Product::query()
            ->active()
            ->whereHas('retailDetail', fn (Builder $detail) => $detail->where('featured', 1))
            ->orderByDesc('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function ownIds(array $ids): array
    {
        return array_values(array_intersect($ids, $this->productIds));
    }

    private function labelsToIds(array $labels): array
    {
        return array_map(fn (string $label): int => $this->productIds[$label], $labels);
    }

    private function putSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);

        forgetWebConfig();
    }

    private function insertProduct(string $label, ?string $featured): int
    {
        $id = DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Section membership '.$label,
            'slug' => 'section-membership-'.$label.'-'.uniqid(),
            'code' => 'SM'.strtoupper(substr(md5(uniqid($label, true)), 0, 8)),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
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
            'details' => 'Section membership',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_retail')->insert(['product_id' => $id, 'featured' => $featured, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function insertOrderLines(int $productId, array $deliveryStatuses): void
    {
        foreach ($deliveryStatuses as $deliveryStatus) {
            DB::table('order_details')->insert([
                'product_id' => $productId,
                'seller_id' => 1,
                'qty' => 1,
                'price' => 10,
                'tax' => 0,
                'discount' => 0,
                'delivery_status' => $deliveryStatus,
                'payment_status' => 'paid',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function insertReview(int $productId, int $rating, int $status): void
    {
        DB::table('reviews')->insert([
            'product_id' => $productId,
            'customer_id' => 0,
            'comment' => 'Section membership review',
            'rating' => $rating,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertWishlists(int $productId, int $count): void
    {
        for ($customer = 1; $customer <= $count; $customer++) {
            DB::table('wishlists')->insert([
                'customer_id' => $customer,
                'product_id' => $productId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
