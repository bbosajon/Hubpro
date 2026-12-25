<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Modules\Wholesale\app\Services\Dashboard\DashboardService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DashboardInHouseTopProductsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DELIVERED_QUANTITY = 900001;

    private const PENDING_QUANTITY = 900002;

    private const VENDOR_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_in_house_top_products_name_the_in_house_shop_not_a_vendor(): void
    {
        $product = $this->inHouseProduct();
        $this->orderLine(product: $product, orderStatus: 'delivered', quantity: self::DELIVERED_QUANTITY);

        $row = $this->findTopProductRow(productId: $product->id);

        $this->assertNotNull($row);
        $this->assertSame(getInHouseShopConfig(key: 'name'), $row['shop_name']);
    }

    public function test_top_products_count_delivered_sales_only_like_the_product_details(): void
    {
        $product = $this->inHouseProduct();
        $this->orderLine(product: $product, orderStatus: 'pending', quantity: self::PENDING_QUANTITY);

        $this->assertNull($this->findTopProductRow(productId: $product->id));

        $this->orderLine(product: $product, orderStatus: 'delivered', quantity: self::DELIVERED_QUANTITY);

        $row = $this->findTopProductRow(productId: $product->id);

        $this->assertNotNull($row);
        $this->assertSame(self::DELIVERED_QUANTITY, $row['sold_quantity']);
        $this->assertSame(self::DELIVERED_QUANTITY, $this->soldQuantityOnProductDetails(productId: $product->id));
    }

    private function findTopProductRow(int $productId): ?array
    {
        Cache::flush();
        RequestMemo::flush();

        return collect(app(DashboardService::class)->getTopProducts(addedBy: DashboardService::ADDED_BY_ADMIN))
            ->first(fn (array $row): bool => $row['product']->id === $productId);
    }

    private function soldQuantityOnProductDetails(int $productId): int
    {
        return app(ProductWholesaleService::class)->getSoldSummary(id: $productId)['quantity'];
    }

    private function inHouseProduct(): Product
    {
        $template = Product::query()->withoutGlobalScopes()->orderBy('id')->first();

        if ($template === null) {
            $this->markTestSkipped('Needs a product to copy.');
        }

        $product = $template->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::WHOLESALE,
            'added_by' => DashboardService::ADDED_BY_ADMIN,
            'user_id' => self::VENDOR_ID,
            'slug' => $template->slug.'-in-house-top-'.uniqid(),
        ])->save();

        return $product;
    }

    private function orderLine(Product $product, string $orderStatus, int $quantity): void
    {
        $order = (new Order)->forceFill([
            'customer_id' => 0,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'business_module' => BusinessModule::WHOLESALE,
            'order_status' => $orderStatus,
            'order_amount' => $quantity,
        ]);
        $order->save();

        (new OrderDetail)->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => 1,
            'qty' => $quantity,
            'price' => 1,
            'tax' => 0,
            'discount' => 0,
            'delivery_status' => $orderStatus === 'delivered' ? 'delivered' : 'pending',
            'payment_status' => 'unpaid',
            'product_details' => '{}',
        ])->save();
    }
}
