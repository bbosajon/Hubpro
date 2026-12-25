<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderItemPreviewThumbnailTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STALE_HOST = 'http://stale-host.invalid';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_order_list_item_preview_uses_the_live_product_image_not_the_frozen_snapshot_url(): void
    {
        $product = Product::query()->withoutGlobalScopes()->whereNotNull('thumbnail')->where('thumbnail', '!=', '')->orderBy('id')->first();

        if ($product === null) {
            $this->markTestSkipped('Needs a product with a thumbnail.');
        }

        $order = $this->orderWithLine(productId: $product->id, snapshotThumbnailUrl: self::STALE_HOST.'/storage/product/thumbnail/'.$product->thumbnail);

        $preview = app(OrderService::class)->getItemPreviews(orders: [$order->load('details')])[$order->id][0];

        $this->assertStringNotContainsString(self::STALE_HOST, $preview['thumbnail']);
    }

    public function test_a_deleted_product_falls_back_to_the_snapshot_image(): void
    {
        $order = $this->orderWithLine(productId: 0, snapshotThumbnailUrl: self::STALE_HOST.'/storage/product/thumbnail/missing.webp');

        $preview = app(OrderService::class)->getItemPreviews(orders: [$order->load('details')])[$order->id][0];

        $this->assertNotSame('', $preview['thumbnail']);
    }

    private function orderWithLine(int $productId, string $snapshotThumbnailUrl): Order
    {
        $order = (new Order)->forceFill([
            'customer_id' => 0,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'business_module' => BusinessModule::RETAIL,
            'order_status' => 'pending',
            'order_amount' => 10,
        ]);
        $order->save();

        (new OrderDetail)->forceFill([
            'order_id' => $order->id,
            'product_id' => $productId,
            'seller_id' => 1,
            'qty' => 1,
            'price' => 10,
            'tax' => 0,
            'discount' => 0,
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'product_details' => json_encode([
                'name' => 'Snapshot product',
                'thumbnail_full_url' => ['key' => 'x.webp', 'path' => $snapshotThumbnailUrl, 'status' => 200],
            ]),
        ])->save();

        return $order;
    }
}
