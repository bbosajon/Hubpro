<?php

namespace Tests\Unit\Order;

use App\Models\Order;
use App\Services\New\OrderSettlementService;
use ReflectionClass;
use Tests\TestCase;

class OrderSettlementDeltasTest extends TestCase
{
    private const ORDER_SUMMARY = ['subtotal' => 100, 'total_discount_on_product' => 0, 'total_tax' => 10];

    public function test_the_settlement_service_holds_only_its_own_model(): void
    {
        $parameters = (new ReflectionClass(OrderSettlementService::class))->getConstructor()->getParameters();

        $this->assertCount(1, $parameters);
        $this->assertSame(Order::class, $parameters[0]->getType()->getName());
    }

    public function test_an_inhouse_shipped_order_credits_goods_less_commission_plus_tax_and_ignores_edit_dues(): void
    {
        $deltas = $this->deltas(order: ['shipping_responsibility' => 'inhouse_shipping'], cashOnDeliveryEditDuePaid: 30);

        $this->assertEquals(['total_earning' => 105, 'commission_given' => 5, 'commission_due' => 0, 'collected_cash' => 0, 'delivery_charge_earned' => 0, 'total_tax_collected' => 10], $deltas);
    }

    public function test_a_seller_shipped_prepaid_order_credits_shipping_and_subtracts_cash_edit_dues(): void
    {
        $deltas = $this->deltas(order: ['payment_method' => 'ssl_commerz', 'shipping_cost' => 8], cashOnDeliveryEditDuePaid: 30);

        $this->assertEquals(['total_earning' => 83, 'commission_given' => 5, 'commission_due' => 0, 'collected_cash' => 30, 'delivery_charge_earned' => 8, 'total_tax_collected' => 10], $deltas);
    }

    public function test_a_seller_shipped_offline_order_credits_the_order_amount_less_dues_and_commission(): void
    {
        $deltas = $this->deltas(order: ['payment_method' => 'offline_payment', 'order_amount' => 118], cashOnDeliveryEditDuePaid: 30);

        $this->assertEquals(['total_earning' => 83, 'commission_given' => 5, 'commission_due' => 0, 'collected_cash' => 30, 'delivery_charge_earned' => 0, 'total_tax_collected' => 10], $deltas);
    }

    public function test_a_seller_shipped_cash_order_without_a_delivery_man_is_collected_by_the_seller_and_owes_the_commission(): void
    {
        $deltas = $this->deltas(order: ['payment_method' => 'cash_on_delivery', 'order_amount' => 118], cashOnDeliveryEditDuePaid: 0);

        $this->assertEquals(['total_earning' => 0, 'commission_given' => 0, 'commission_due' => 5, 'collected_cash' => 118, 'delivery_charge_earned' => 0, 'total_tax_collected' => 10], $deltas);
    }

    public function test_a_seller_shipped_cash_order_with_a_delivery_man_credits_nothing_but_commission_due_and_tax(): void
    {
        $deltas = $this->deltas(order: ['payment_method' => 'cash_on_delivery', 'order_amount' => 118, 'delivery_man_id' => 3], cashOnDeliveryEditDuePaid: 0);

        $this->assertEquals(['total_earning' => 0, 'commission_given' => 0, 'commission_due' => 5, 'collected_cash' => 0, 'delivery_charge_earned' => 0, 'total_tax_collected' => 10], $deltas);
    }

    public function test_an_inhouse_shipped_cash_order_is_collected_by_the_platform_so_the_commission_is_given(): void
    {
        $deltas = $this->deltas(order: ['payment_method' => 'cash_on_delivery', 'shipping_responsibility' => 'inhouse_shipping'], cashOnDeliveryEditDuePaid: 0);

        $this->assertEquals(5, $deltas['commission_given']);
        $this->assertEquals(0, $deltas['commission_due']);
    }

    private function deltas(array $order, float $cashOnDeliveryEditDuePaid): array
    {
        return app(OrderSettlementService::class)->getVendorWalletSettlementDeltas(
            order: (new Order)->forceFill($order + [
                'seller_is' => 'seller',
                'payment_method' => 'ssl_commerz',
                'shipping_responsibility' => 'sellerwise_shipping',
                'admin_commission' => 5,
                'discount_amount' => 0,
                'coupon_code' => null,
                'is_shipping_free' => 0,
                'shipping_cost' => 0,
                'order_amount' => 100,
                'delivery_man_id' => null,
            ]),
            orderSummary: self::ORDER_SUMMARY,
            cashOnDeliveryEditDuePaid: $cashOnDeliveryEditDuePaid,
        );
    }
}
