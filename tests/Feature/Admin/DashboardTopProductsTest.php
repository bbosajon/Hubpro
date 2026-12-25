<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Review;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DashboardTopProductsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $sellerId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->sellerId = (int) Product::query()->withoutGlobalScopes()->max('user_id') + random_int(100000, 900000);
    }

    public function test_top_selling_orders_by_quantity_and_paginates_in_sql(): void
    {
        $low = $this->createProduct();
        $tiedFirst = $this->createProduct();
        $tiedSecond = $this->createProduct();
        $top = $this->createProduct();
        $this->createDetail(product: $low, qty: 2);
        $this->createDetail(product: $tiedFirst, qty: 5);
        $this->createDetail(product: $tiedSecond, qty: 5);
        $this->createDetail(product: $top, qty: 9);
        $this->createDetail(product: $top, qty: 1, deliveryStatus: 'pending');

        $service = app(ProductRetailService::class);

        DB::enableQueryLog();
        $firstPage = $service->getSellerTopSellingList(sellerId: $this->sellerId, dataLimit: 2, page: 1);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame([$top->id, $tiedFirst->id], $firstPage->pluck('id')->all());
        $this->assertSame(4, $firstPage->total());
        $this->assertSame(2, $firstPage->lastPage());
        $this->assertSame('9', (string) $firstPage->first()->total_qty_sold);
        $this->assertTrue($queries->filter(fn (string $sql) => str_starts_with($sql, 'select * from `order_details`'))->isEmpty());

        $secondPage = $service->getSellerTopSellingList(sellerId: $this->sellerId, dataLimit: 2, page: 2);
        $this->assertSame([$tiedSecond->id, $low->id], $secondPage->pluck('id')->all());
    }

    public function test_top_selling_skips_products_without_delivered_sales(): void
    {
        $sold = $this->createProduct();
        $unsold = $this->createProduct();
        $this->createDetail(product: $sold, qty: 1);
        $this->createDetail(product: $unsold, qty: 4, deliveryStatus: 'pending');

        $ids = app(ProductRetailService::class)->getSellerTopSellingList(sellerId: $this->sellerId)->pluck('id')->all();

        $this->assertSame([$sold->id], $ids);
    }

    public function test_most_popular_orders_by_review_count_and_paginates_in_sql(): void
    {
        $few = $this->createProduct();
        $many = $this->createProduct();
        $none = $this->createProduct();
        $this->createReview(product: $few);
        $this->createReview(product: $many);
        $this->createReview(product: $many);

        $service = app(ProductRetailService::class);

        $firstPage = $service->getSellerMostPopularList(sellerId: $this->sellerId, dataLimit: 1, page: 1);
        $secondPage = $service->getSellerMostPopularList(sellerId: $this->sellerId, dataLimit: 1, page: 2);

        $this->assertSame([$many->id], $firstPage->pluck('id')->all());
        $this->assertSame([$few->id], $secondPage->pluck('id')->all());
        $this->assertSame(2, $firstPage->total());
        $this->assertSame(2, (int) $firstPage->first()->reviews_count);
        $this->assertNotContains($none->id, array_merge($firstPage->pluck('id')->all(), $secondPage->pluck('id')->all()));
    }

    public function test_top_selling_counts_every_delivered_line_but_needs_one_that_was_not_refunded(): void
    {
        $refundedOnly = $this->createProduct();
        $partlyRefunded = $this->createProduct();
        $approvedRefundId = $this->createApprovedRefundStatus();
        $this->createDetail(product: $refundedOnly, qty: 7, refundRequest: $approvedRefundId);
        $this->createDetail(product: $partlyRefunded, qty: 3, refundRequest: $approvedRefundId);
        $this->createDetail(product: $partlyRefunded, qty: 2);

        $list = app(ProductRetailService::class)->getSellerTopSellingList(sellerId: $this->sellerId);

        $this->assertSame([$partlyRefunded->id], $list->pluck('id')->all());
        $this->assertSame('5', (string) $list->first()->total_qty_sold);
        $this->assertEquals(50, (float) $list->first()->totalSoldAmount);
        $this->assertSame(1, $list->total());
    }

    public function test_top_selling_widget_returns_the_first_page_of_the_list_without_counting_it(): void
    {
        $first = $this->createProduct();
        $second = $this->createProduct();
        $third = $this->createProduct();
        $this->createDetail(product: $first, qty: 9);
        $this->createDetail(product: $second, qty: 4);
        $this->createDetail(product: $third, qty: 1);

        $service = app(ProductRetailService::class);
        $list = $service->getSellerTopSellingList(sellerId: $this->sellerId, dataLimit: 2);

        DB::enableQueryLog();
        $widget = $service->getRankedDisplayProducts(rankedRows: $service->getSellerTopSellingRanks(sellerId: $this->sellerId, limit: 2));
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame($list->pluck('id')->all(), $widget->pluck('id')->all());
        $this->assertSame($list->pluck('total_qty_sold')->all(), $widget->pluck('total_qty_sold')->all());
        $this->assertSame($list->pluck('totalSoldAmount')->all(), $widget->pluck('totalSoldAmount')->all());
        $this->assertSame([$first->id, $second->id], $widget->pluck('id')->all());
        $this->assertTrue($queries->filter(fn (string $sql) => str_contains($sql, 'count(*) as aggregate'))->isEmpty());
    }

    public function test_most_popular_counts_customer_reviews_only_and_averages_their_rating(): void
    {
        $reviewed = $this->createProduct();
        $this->createReview(product: $reviewed, rating: 4);
        $this->createReview(product: $reviewed, rating: 2);
        $this->createDeliveryManReview(product: $reviewed);

        $service = app(ProductRetailService::class);
        $widget = $service->getRankedDisplayProducts(rankedRows: $service->getSellerMostPopularRanks(sellerId: $this->sellerId, limit: 5));
        $list = $service->getSellerMostPopularList(sellerId: $this->sellerId, dataLimit: 5);

        $this->assertSame([$reviewed->id], $widget->pluck('id')->all());
        $this->assertSame(2, (int) $widget->first()->reviews_count);
        $this->assertEquals(3, round((float) $widget->first()->ratings_average, 2));
        $this->assertSame($widget->pluck('id')->all(), $list->pluck('id')->all());
    }

    public function test_seller_scope_keeps_other_owners_products_out(): void
    {
        $own = $this->createProduct();
        $foreign = $this->createProduct();
        $foreign->forceFill(['user_id' => $this->sellerId + 1])->save();
        $this->createDetail(product: $own, qty: 1);
        $this->createDetail(product: $foreign, qty: 50);
        $this->createReview(product: $foreign);

        $service = app(ProductRetailService::class);

        $this->assertSame([$own->id], $service->getRankedDisplayProducts(rankedRows: $service->getSellerTopSellingRanks(sellerId: $this->sellerId, limit: 5))->pluck('id')->all());
        $this->assertSame([], $service->getRankedDisplayProducts(rankedRows: $service->getSellerMostPopularRanks(sellerId: $this->sellerId, limit: 5))->pluck('id')->all());
    }

    public function test_dashboard_widgets_cache_ranked_rows_and_load_products_without_their_reviews(): void
    {
        $sold = $this->createProduct();
        $reviewed = $this->createProduct();
        $this->createDetail(product: $sold, qty: 3);
        $this->createReview(product: $reviewed, rating: 4);
        $this->createReview(product: $reviewed, rating: 2);
        $this->createReview(product: $sold, rating: 5);

        $service = app(ProductRetailService::class);
        $topSellRanks = $service->getSellerTopSellingRanks(sellerId: $this->sellerId, limit: 5);
        $mostPopularRanks = $service->getSellerMostPopularRanks(sellerId: $this->sellerId, limit: 5);

        $this->assertSame([$sold->id], array_map(fn (array $row): int => (int) $row['product_id'], $topSellRanks));
        $this->assertSame([$reviewed->id, $sold->id], array_map(fn (array $row): int => (int) $row['product_id'], $mostPopularRanks));

        DB::enableQueryLog();
        $topSell = $service->getRankedDisplayProducts(rankedRows: $topSellRanks);
        $mostPopular = $service->getRankedDisplayProducts(rankedRows: $mostPopularRanks);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame([$sold->id], $topSell->pluck('id')->all());
        $this->assertSame('3', (string) $topSell->first()->total_qty_sold);
        $this->assertEquals(30, (float) $topSell->first()->totalSoldAmount);
        $this->assertSame([$reviewed->id, $sold->id], $mostPopular->pluck('id')->all());
        $this->assertSame(2, (int) $mostPopular->first()->reviews_count);
        $this->assertEquals(3, round((float) $mostPopular->first()->ratings_average, 2));
        $this->assertSame($sold->getRawOriginal('name'), $topSell->first()->getRawOriginal('name'));
        $this->assertTrue($topSell->first()->relationLoaded('translations'));
        $this->assertFalse($topSell->first()->relationLoaded('reviews'));
        $this->assertFalse($mostPopular->first()->relationLoaded('reviews'));
        $this->assertTrue($queries->filter(fn (string $sql): bool => str_contains($sql, 'from `reviews`'))->isEmpty());
        $this->assertCount(0, $service->getRankedDisplayProducts(rankedRows: []));
    }

    private function createProduct(): Product
    {
        $template = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $product = $template->replicate();
        $product->forceFill([
            'added_by' => ProductService::ADDED_BY_SELLER,
            'user_id' => $this->sellerId,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'status' => 1,
            'slug' => 'dashboard-top-'.Str::lower(Str::random(12)),
            'code' => 'DSHTOP'.random_int(10000, 99999),
        ])->save();

        return $product;
    }

    private function createDetail(Product $product, int $qty, string $deliveryStatus = 'delivered', int $refundRequest = 0): void
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');

        $detail = new OrderDetail;
        $detail->forceFill([
            'order_id' => $template->id,
            'product_id' => $product->id,
            'seller_id' => $this->sellerId,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Dashboard top fixture', 'product_type' => 'physical']),
            'qty' => $qty,
            'price' => 10,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => null,
            'variation' => [],
            'delivery_status' => $deliveryStatus,
            'payment_status' => 'paid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 0,
            'refund_request' => $refundRequest,
        ])->save();
    }

    private function createApprovedRefundStatus(): int
    {
        return DB::table('refund_statuses')->insertGetId([
            'refund_request_id' => null,
            'change_by' => 'admin',
            'change_by_id' => 1,
            'status' => ProductService::REFUND_STATUS_APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createDeliveryManReview(Product $product): void
    {
        $template = $this->requireFixture(Review::query()->withoutGlobalScopes()->orderBy('id')->first(), 'review');
        $review = $template->replicate();
        $review->forceFill(['product_id' => $product->id, 'delivery_man_id' => 1, 'rating' => 1, 'status' => 1])->save();
    }

    private function createReview(Product $product, int $rating = 5): void
    {
        $template = $this->requireFixture(Review::query()->whereNull('delivery_man_id')->orderBy('id')->first(), 'review');
        $review = $template->replicate();
        $review->forceFill(['product_id' => $product->id, 'rating' => $rating, 'status' => 1])->save();
    }
}
