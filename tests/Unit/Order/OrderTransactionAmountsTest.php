<?php

namespace Tests\Unit\Order;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Services\New\OrderTransactionService;
use Tests\TestCase;

class OrderTransactionAmountsTest extends TestCase
{
    public function test_a_prepaid_vendor_order_records_the_grand_total_and_the_vendor_share(): void
    {
        $amounts = OrderTransactionService::buildAmounts(order: $this->order(), commission: 10);

        $this->assertSame(125.0, $amounts['order_amount']);
        $this->assertSame(95.0, $amounts['seller_amount']);
    }

    public function test_sellerwise_shipping_goes_to_the_vendor(): void
    {
        $amounts = OrderTransactionService::buildAmounts(order: $this->order(['shipping_responsibility' => 'sellerwise_shipping']), commission: 10);

        $this->assertSame(110.0, $amounts['seller_amount']);
    }

    public function test_free_delivery_paid_by_admin_on_sellerwise_shipping_is_reimbursed(): void
    {
        $order = $this->order(['shipping_responsibility' => 'sellerwise_shipping', 'is_shipping_free' => 1, 'free_delivery_bearer' => 'admin', 'extra_discount' => 15, 'order_amount' => 110]);

        $this->assertSame(110.0, OrderTransactionService::buildAmounts(order: $order, commission: 10)['seller_amount']);
    }

    public function test_free_delivery_paid_by_the_vendor_on_inhouse_shipping_is_charged(): void
    {
        $order = $this->order(['is_shipping_free' => 1, 'free_delivery_bearer' => 'seller', 'extra_discount' => 15, 'order_amount' => 110]);

        $this->assertSame(80.0, OrderTransactionService::buildAmounts(order: $order, commission: 10)['seller_amount']);
    }

    public function test_an_admin_funded_coupon_is_reimbursed_to_the_vendor(): void
    {
        $order = $this->order(['coupon_code' => 'SAVE', 'discount_type' => 'coupon_discount', 'coupon_discount_bearer' => 'inhouse', 'discount_amount' => 20, 'order_amount' => 105]);

        $this->assertSame(95.0, OrderTransactionService::buildAmounts(order: $order, commission: 10)['seller_amount']);
    }

    public function test_an_edited_order_counts_its_pending_due_and_return(): void
    {
        $this->assertSame(165.0, OrderTransactionService::buildAmounts(order: $this->order(['edit_due_amount' => 40]), commission: 10)['order_amount']);
        $this->assertSame(100.0, OrderTransactionService::buildAmounts(order: $this->order(['edit_return_amount' => 25]), commission: 10)['order_amount']);
    }

    private function order(array $attributes = []): Order
    {
        $order = (new Order)->forceFill([
            'id' => 1,
            'seller_is' => 'seller',
            'seller_id' => 7,
            'order_amount' => 125,
            'discount_amount' => 0,
            'total_tax_amount' => 5,
            'shipping_cost' => 15,
            'extra_discount' => 0,
            'is_shipping_free' => 0,
            'shipping_responsibility' => 'inhouse_shipping',
            'free_delivery_bearer' => null,
            'coupon_code' => null,
            'discount_type' => null,
            'coupon_discount_bearer' => null,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            ...$attributes,
        ]);
        $order->setRelation('details', collect([(new OrderDetail)->forceFill(['price' => 55, 'qty' => 2, 'discount' => 10])]));

        return $order;
    }
}
