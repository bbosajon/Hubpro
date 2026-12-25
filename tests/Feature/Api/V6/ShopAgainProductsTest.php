<?php

namespace Tests\Feature\Api\V6;

use App\Models\Product;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ShopAgainProductsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PRODUCT_DISCOUNT_PERCENT = 12;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Cache::flush();
        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    #[Test]
    public function shop_again_returns_full_pricing_and_the_in_house_shop_for_admin_products(): void
    {
        $customerId = $this->requireFixture($this->getCustomerIdWithOrderedAdminProduct(), 'customer who ordered an active admin product');
        $customer = User::query()->findOrFail($customerId);

        $adminProductId = (int) DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->join('products', 'products.id', '=', 'order_details.product_id')
            ->where('orders.customer_id', $customerId)
            ->where('products.added_by', 'admin')
            ->where('products.status', 1)
            ->value('products.id');

        Product::query()->whereKey($adminProductId)->update(['discount' => self::PRODUCT_DISCOUNT_PERCENT, 'discount_type' => 'percent']);

        $products = collect($this->getJson('api/v6/customer/products/shop-again', [...$this->actingAsCustomer($customer), 'lang' => 'en'])
            ->assertOk()
            ->json('content.data'));

        $inHouseShop = getInHouseShopConfig();
        $adminProduct = $products->firstWhere('id', $adminProductId);

        $this->assertNotNull($adminProduct);
        $this->assertEquals(self::PRODUCT_DISCOUNT_PERCENT, $adminProduct['discount']);
        $this->assertSame('percent', $adminProduct['discount_type']);
        $this->assertSame($inHouseShop->id, $adminProduct['shop']['id']);
        $this->assertSame($inHouseShop->name, $adminProduct['shop']['name']);
        $this->assertNull($adminProduct['seller']);

        $storedRows = Product::query()->whereIn('id', $products->pluck('id'))->get()->keyBy('id');

        foreach ($products as $product) {
            $stored = $storedRows[$product['id']];

            $this->assertNotNull($product['discount_type'], 'product '.$product['id'].' lost its discount type');
            $this->assertEquals($stored->current_stock, $product['current_stock'], 'product '.$product['id'].' lost its stock');
            $this->assertSame($stored->product_type, $product['product_type'], 'product '.$product['id'].' lost its type');
        }
    }

    private function getCustomerIdWithOrderedAdminProduct(): ?int
    {
        $customerId = DB::table('orders')
            ->join('order_details', 'order_details.order_id', '=', 'orders.id')
            ->join('products', 'products.id', '=', 'order_details.product_id')
            ->join('users', 'users.id', '=', 'orders.customer_id')
            ->where('orders.is_guest', 0)
            ->where('products.status', 1)
            ->groupBy('orders.customer_id')
            ->havingRaw('sum(products.added_by = ?) > 0', ['admin'])
            ->havingRaw('count(distinct products.id) <= ?', [ProductRetailService::SHOP_AGAIN_LIMIT])
            ->orderBy('orders.customer_id')
            ->value('orders.customer_id');

        return $customerId === null ? null : (int) $customerId;
    }
}
