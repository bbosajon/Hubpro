<?php

namespace Tests\Feature\Shipping;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class VendorShippingMethodCartCostTest extends ContractTestCase
{
    use SeedsMobileAuth;

    #[Test]
    public function a_seller_app_cost_change_reaches_the_carts_that_chose_the_method(): void
    {
        $seller = $this->seedApiSeller(['auth_token' => 'contractv6sellership'.str_pad((string) random_int(1, 99999999), 16, '0', STR_PAD_LEFT)]);
        $methodId = (int) DB::table('shipping_methods')->insertGetId([
            'creator_id' => $seller['id'],
            'creator_type' => 'seller',
            'title' => 'Courier',
            'cost' => 5,
            'duration' => '2 days',
            'status' => 1,
            'context' => 'retail',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $cartGroupId = 'cart-cost-'.Str::random(10);
        DB::table('cart_shippings')->insert(['cart_group_id' => $cartGroupId, 'shipping_method_id' => $methodId, 'shipping_cost' => 5, 'created_at' => now(), 'updated_at' => now()]);

        $this->putJson(
            $this->url("api/v6/seller/shipping/methods/{$methodId}"),
            ['title' => 'Courier', 'duration' => '2 days', 'cost' => 10],
            $this->bearer($seller['token']) + ['lang' => 'en'],
        )->assertOk();

        $storedCost = (float) DB::table('shipping_methods')->where('id', $methodId)->value('cost');
        $this->assertEqualsWithDelta($storedCost, (float) DB::table('cart_shippings')->where('cart_group_id', $cartGroupId)->value('shipping_cost'), 0.0001);
        $this->assertNotEqualsWithDelta(5, $storedCost, 0.0001);
    }
}
