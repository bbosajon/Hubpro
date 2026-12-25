<?php

namespace Tests\Unit\Resources;

use App\Http\Resources\V6\Customer\OrderResource;
use App\Models\Order;
use App\Models\Seller;
use App\Models\Shop;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CustomerOrderResourceSellerTest extends TestCase
{
    private function orderFor(string $sellerIs): Order
    {
        $shop = new Shop(['name' => 'Bicycle Shop']);
        $shop->id = 1;
        $seller = new Seller(['f_name' => 'Bicycle']);
        $seller->id = 1;
        $seller->setRelation('shop', $shop);

        $order = new Order(['seller_is' => $sellerIs, 'seller_id' => 1]);
        $order->id = 100079;
        $order->setRelation('seller', $seller);

        return $order;
    }

    #[Test]
    public function an_in_house_order_carries_no_vendor_as_its_seller(): void
    {
        $data = (new OrderResource($this->orderFor('admin')))->resolve(Request::create('/'));

        $this->assertNull($data['seller']);
    }

    #[Test]
    public function a_vendor_order_keeps_its_seller(): void
    {
        $data = (new OrderResource($this->orderFor('seller')))->resolve(Request::create('/'));

        $this->assertSame(1, $data['seller']['id']);
    }
}
