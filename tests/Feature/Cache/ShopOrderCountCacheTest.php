<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\ShopService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\TestCase;

class ShopOrderCountCacheTest extends TestCase
{
    use DatabaseTransactions;
    use ResolvesShopFigures;

    private const SELLER_ID = 987654322;

    private const OTHER_SELLER_ID = 987654323;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public function test_a_placed_order_shows_in_the_shop_order_count_on_the_next_read(): void
    {
        $shop = $this->vendorShop(sellerId: self::SELLER_ID);
        $shopService = $this->app->make(ShopService::class);

        $this->assertSame(0, $shopService->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);

        $this->placeOrder(sellerId: self::SELLER_ID);

        $this->assertSame(1, $shopService->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);
    }

    public function test_a_status_change_keeps_the_cached_count_and_a_deleted_order_leaves_it(): void
    {
        $shop = $this->vendorShop(sellerId: self::SELLER_ID);
        $shopService = $this->app->make(ShopService::class);
        $order = $this->placeOrder(sellerId: self::SELLER_ID);

        $this->assertSame(1, $shopService->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);

        $order->update(['order_status' => 'confirmed']);
        $this->assertSame(1, $shopService->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);

        $order->delete();
        $this->assertSame(0, $shopService->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);
    }

    public function test_an_order_moved_to_another_vendor_refreshes_both_shops(): void
    {
        $shop = $this->vendorShop(sellerId: self::SELLER_ID);
        $otherShop = $this->vendorShop(sellerId: self::OTHER_SELLER_ID);
        $shopService = $this->app->make(ShopService::class);
        $order = $this->placeOrder(sellerId: self::SELLER_ID);

        $this->assertSame(1, $shopService->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);
        $this->assertSame(0, $shopService->getCachedShopFigures(shop: $otherShop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);

        $order->update(['seller_id' => self::OTHER_SELLER_ID]);

        $this->assertSame(0, $shopService->getCachedShopFigures(shop: $shop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);
        $this->assertSame(1, $shopService->getCachedShopFigures(shop: $otherShop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);
    }

    public function test_an_in_house_order_refreshes_the_in_house_shop_count(): void
    {
        $inHouseShop = getInHouseShopConfig();
        $shopService = $this->app->make(ShopService::class);
        $before = $shopService->getCachedShopFigures(shop: $inHouseShop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count'];

        $this->placeOrder(sellerId: 1, sellerIs: ShopService::AUTHOR_TYPE_ADMIN);

        $this->assertSame($before + 1, $shopService->getCachedShopFigures(shop: $inHouseShop, ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount())['orders_count']);
    }

    private function vendorShop(int $sellerId): Shop
    {
        return Shop::create([
            'seller_id' => $sellerId,
            'author_type' => 'vendor',
            'name' => 'Order Count Cache Shop '.$sellerId,
            'slug' => 'order-count-cache-shop-'.$sellerId,
            'address' => 'Order count street',
            'contact' => '01700000000',
        ]);
    }

    private function placeOrder(int $sellerId, string $sellerIs = ShopService::AUTHOR_TYPE_SELLER): Order
    {
        $order = new Order;
        $order->forceFill([
            'customer_id' => 0,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'business_module' => BusinessModule::RETAIL,
            'order_status' => 'pending',
            'order_amount' => 10,
        ])->save();

        return $order;
    }
}
