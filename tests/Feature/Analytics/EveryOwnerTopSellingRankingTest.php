<?php

namespace Tests\Feature\Analytics;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EveryOwnerTopSellingRankingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public static function owners(): array
    {
        return [
            'in-house products' => [ProductService::ADDED_BY_IN_HOUSE],
            'every vendor product' => [ProductService::ADDED_BY_SELLER],
        ];
    }

    #[DataProvider('owners')]
    public function test_the_ranking_of_every_owner_matches_the_line_by_line_definition(string $addedBy): void
    {
        $this->seedRankingEdgeCases(addedBy: $addedBy);

        $ranking = $this->rankingRows(addedBy: $addedBy);

        $this->assertNotEmpty($ranking);
        $this->assertSame($this->expectedRankingRows(addedBy: $addedBy), $ranking);
    }

    #[DataProvider('owners')]
    public function test_a_product_counts_while_one_delivered_line_has_no_approved_refund(string $addedBy): void
    {
        $products = $this->seedRankingEdgeCases(addedBy: $addedBy);

        $ranking = collect($this->rankingRows(addedBy: $addedBy))->keyBy('product_id');

        $this->assertSame('7', (string) $ranking[$products['partly_refunded']]['total_qty_sold'], 'Every delivered line counts, the refunded one included.');
        $this->assertSame('3', (string) $ranking[$products['pending_refund']]['total_qty_sold']);
        $this->assertFalse($ranking->has($products['fully_refunded']), 'A product whose every delivered line was refunded is not ranked.');
        $this->assertFalse($ranking->has($products['not_delivered']));
        $this->assertFalse($ranking->has($products['other_owner']));
    }

    public function test_the_every_owner_ranking_aggregates_lines_once_instead_of_checking_refunds_per_line(): void
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->rankingRows(addedBy: ProductService::ADDED_BY_SELLER);

        $rankingQuery = collect($queries)->first(fn (string $sql): bool => str_contains($sql, 'total_qty_sold'));

        $this->assertNotNull($rankingQuery);
        $this->assertStringContainsString('left join `refund_statuses`', $rankingQuery);
        $this->assertStringNotContainsString('not exists', $rankingQuery);
    }

    private function rankingRows(string $addedBy): array
    {
        return app(ProductRetailService::class)
            ->getSellerTopSellingList(sellerId: null, dataLimit: 100000, addedBy: $addedBy)
            ->getCollection()
            ->map(fn (Product $product): array => [
                'product_id' => $product->id,
                'total_qty_sold' => (string) $product->total_qty_sold,
                'totalSoldAmount' => (string) $product->totalSoldAmount,
            ])
            ->all();
    }

    private function expectedRankingRows(string $addedBy): array
    {
        $ownedProductIds = DB::table('products')
            ->select('id')
            ->where('business_module', 'retail')
            ->where('added_by', $this->addedByColumnValue(addedBy: $addedBy))
            ->when($addedBy === ProductService::ADDED_BY_SELLER, fn ($query) => $query->where('request_status', ProductService::REQUEST_STATUS_APPROVED));
        $unrefundedSoldProductIds = DB::table('order_details')
            ->select('product_id')
            ->where('delivery_status', ProductService::DELIVERY_STATUS_DELIVERED)
            ->whereNotExists(fn ($query) => $query->from('refund_statuses')->whereColumn('order_details.refund_request', 'refund_statuses.id')->where('status', ProductService::REFUND_STATUS_APPROVED));
        $rows = DB::table('order_details')
            ->selectRaw('product_id, SUM(qty) AS total_qty_sold, SUM(price * qty) - SUM(discount) AS totalSoldAmount')
            ->where('delivery_status', ProductService::DELIVERY_STATUS_DELIVERED)
            ->whereIn('product_id', $ownedProductIds)
            ->whereIn('product_id', $unrefundedSoldProductIds)
            ->groupBy('product_id')
            ->orderByDesc('total_qty_sold')
            ->orderBy('product_id')
            ->get();
        $visibleProductIds = Product::query()->businessModule('retail')->whereIn('id', $rows->pluck('product_id')->all())->pluck('id')->map(intval(...))->all();

        return $rows
            ->filter(fn (object $row): bool => in_array((int) $row->product_id, $visibleProductIds, true))
            ->map(fn (object $row): array => ['product_id' => (int) $row->product_id, 'total_qty_sold' => (string) $row->total_qty_sold, 'totalSoldAmount' => (string) $row->totalSoldAmount])
            ->values()
            ->all();
    }

    private function seedRankingEdgeCases(string $addedBy): array
    {
        $approvedRefund = $this->createRefundStatus(status: ProductService::REFUND_STATUS_APPROVED);
        $pendingRefund = $this->createRefundStatus(status: 'pending');
        $products = [
            'partly_refunded' => $this->createProduct(addedBy: $addedBy),
            'pending_refund' => $this->createProduct(addedBy: $addedBy),
            'fully_refunded' => $this->createProduct(addedBy: $addedBy),
            'not_delivered' => $this->createProduct(addedBy: $addedBy),
            'other_owner' => $this->createProduct(addedBy: $addedBy === ProductService::ADDED_BY_SELLER ? ProductService::ADDED_BY_IN_HOUSE : ProductService::ADDED_BY_SELLER),
        ];

        $this->createDetail(productId: $products['partly_refunded'], qty: 5, refundRequest: $approvedRefund, discount: 2);
        $this->createDetail(productId: $products['partly_refunded'], qty: 2);
        $this->createDetail(productId: $products['partly_refunded'], qty: 4, deliveryStatus: 'canceled');
        $this->createDetail(productId: $products['pending_refund'], qty: 3, refundRequest: $pendingRefund);
        $this->createDetail(productId: $products['fully_refunded'], qty: 50, refundRequest: $approvedRefund);
        $this->createDetail(productId: $products['not_delivered'], qty: 60, deliveryStatus: 'pending');
        $this->createDetail(productId: $products['other_owner'], qty: 70);

        return $products;
    }

    private function createProduct(string $addedBy): int
    {
        $template = $this->requireProductTemplate();
        $product = $template->replicate();
        $product->forceFill([
            'business_module' => 'retail',
            'added_by' => $this->addedByColumnValue(addedBy: $addedBy),
            'user_id' => $addedBy === ProductService::ADDED_BY_SELLER ? 1 : 0,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'status' => 1,
            'slug' => 'top-selling-ranking-'.Str::lower(Str::random(12)),
            'code' => 'TOPRANK'.random_int(10000, 99999),
        ])->save();

        return (int) $product->id;
    }

    private function addedByColumnValue(string $addedBy): string
    {
        return $addedBy === ProductService::ADDED_BY_IN_HOUSE ? ProductService::ADDED_BY_ADMIN : $addedBy;
    }

    private function requireProductTemplate(): Product
    {
        $template = Product::query()->withoutGlobalScopes()->where('business_module', 'retail')->orderBy('id')->first();

        if ($template === null) {
            $this->markTestSkipped('The test database has no retail product to copy.');
        }

        return $template;
    }

    private function createDetail(int $productId, int $qty, string $deliveryStatus = ProductService::DELIVERY_STATUS_DELIVERED, int $refundRequest = 0, float $discount = 0): void
    {
        $order = Order::query()->orderBy('id')->first();

        if ($order === null) {
            $this->markTestSkipped('The test database has no order to attach lines to.');
        }

        (new OrderDetail)->forceFill([
            'order_id' => $order->id,
            'product_id' => $productId,
            'seller_id' => 1,
            'product_details' => json_encode(['id' => $productId, 'name' => 'Top selling ranking fixture', 'product_type' => 'physical']),
            'qty' => $qty,
            'price' => 10,
            'discount' => $discount,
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

    private function createRefundStatus(string $status): int
    {
        return DB::table('refund_statuses')->insertGetId([
            'refund_request_id' => null,
            'change_by' => 'admin',
            'change_by_id' => 1,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
