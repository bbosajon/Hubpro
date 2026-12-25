<?php

namespace Tests\Feature\Checkout;

use App\Services\New\CartService;
use Tests\TestCase;

class CashOnDeliveryPhysicalItemTest extends TestCase
{
    public function test_every_shop_needs_a_physical_item_for_cash_on_delivery(): void
    {
        $cartService = app(CartService::class);

        $this->assertFalse($cartService->hasPhysicalItemInEveryCartGroup(cartItems: [
            ['cart_group_id' => 'shop-a', 'product_type' => CartService::PRODUCT_TYPE_PHYSICAL],
            ['cart_group_id' => 'shop-b', 'product_type' => 'digital'],
        ]));
        $this->assertTrue($cartService->hasPhysicalItemInEveryCartGroup(cartItems: [
            ['cart_group_id' => 'shop-a', 'product_type' => CartService::PRODUCT_TYPE_PHYSICAL],
            ['cart_group_id' => 'shop-b', 'product_type' => 'digital'],
            ['cart_group_id' => 'shop-b', 'product_type' => CartService::PRODUCT_TYPE_PHYSICAL],
        ]));
        $this->assertFalse($cartService->hasPhysicalItemInEveryCartGroup(cartItems: []));
    }
}
