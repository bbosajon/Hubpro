<?php

namespace Tests\Feature\Product;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorTopSellingApiTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ENDPOINT = 'api/v6/seller/products/top-selling';

    private Seller $seller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $sellerId = (int) DB::table('sellers')->insertGetId([
            'f_name' => 'Top',
            'l_name' => 'Seller',
            'phone' => '+17005'.random_int(100000, 999999),
            'email' => 'top.selling.'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt('password'),
            'status' => 'approved',
            'auth_token' => Str::random(50),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->seller = Seller::query()->findOrFail($sellerId);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_each_row_counts_the_delivered_quantity_sold(): void
    {
        $top = $this->createProduct();
        $low = $this->createProduct();
        $this->createDetail(product: $top, qty: 3);
        $this->createDetail(product: $top, qty: 4);
        $this->createDetail(product: $top, qty: 9, deliveryStatus: 'pending');
        $this->createDetail(product: $low, qty: 2);

        $response = $this->getJson(self::ENDPOINT, [...$this->sellerHeaders($this->seller), 'lang' => 'en']);

        $response->assertOk()->assertJsonPath('identical_code', 'data_fetched_200');
        $this->assertSame(
            [['product_id' => $top->id, 'count' => '7'], ['product_id' => $low->id, 'count' => '2']],
            array_map(static fn (array $row): array => ['product_id' => $row['product_id'], 'count' => $row['count']], $response->json('content.data')),
        );
    }

    public function test_a_newly_delivered_sale_reaches_the_next_ranking(): void
    {
        $order = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order->forceFill(['seller_id' => $this->seller->id, 'seller_is' => 'seller'])->saveQuietly();
        $product = $this->createProduct();
        $this->createDetail(product: $product, qty: 2);
        $headers = [...$this->sellerHeaders($this->seller), 'lang' => 'en'];

        $this->assertSame('2', $this->getJson(self::ENDPOINT, $headers)->json('content.data.0.count'));

        $this->createDetail(product: $product, qty: 5);

        $this->assertSame('7', $this->getJson(self::ENDPOINT, $headers)->json('content.data.0.count'));
        $this->assertSame(1, $this->getJson(self::ENDPOINT.'?limit=1&offset=1', $headers)->json('content.pagination.total'));
    }

    private function createProduct(): Product
    {
        $template = $this->requireFixture(Product::query()->withoutGlobalScopes()->where('business_module', 'retail')->orderBy('id')->first(), 'product');
        $product = $template->replicate();
        $product->forceFill([
            'added_by' => ProductService::ADDED_BY_SELLER,
            'user_id' => $this->seller->id,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'status' => 1,
            'slug' => 'top-selling-api-'.Str::lower(Str::random(12)),
            'code' => 'TOPAPI'.random_int(10000, 99999),
        ])->save();

        return $product;
    }

    private function createDetail(Product $product, int $qty, string $deliveryStatus = 'delivered'): void
    {
        $order = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');

        $detail = new OrderDetail;
        $detail->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $this->seller->id,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Top selling fixture', 'product_type' => 'physical']),
            'qty' => $qty,
            'price' => 10,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => null,
            'variation' => [],
            'delivery_status' => $deliveryStatus,
            'payment_status' => 'paid',
            'refund_request' => 0,
        ])->save();
    }
}
