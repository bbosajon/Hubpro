<?php

namespace Tests\Unit\Order;

use App\Models\Order;
use App\Models\OrderEditHistory;
use App\Services\New\OrderService;
use Tests\TestCase;

class OrderPaymentRulesTest extends TestCase
{
    public function test_an_unpaid_order_sends_its_whole_amount_to_the_courier(): void
    {
        $this->assertSame(120.0, app(OrderService::class)->getCourierCodAmount(order: $this->order(['payment_status' => 'unpaid'])));
    }

    public function test_a_paid_order_sends_only_its_unpaid_cash_on_delivery_due(): void
    {
        $orderService = app(OrderService::class);

        $this->assertSame(0.0, $orderService->getCourierCodAmount(order: $this->order()));
        $this->assertSame(30.0, $orderService->getCourierCodAmount(order: $this->order(['edit_due_amount' => 30], ['order_due_payment_method' => 'cash_on_delivery'])));
        $this->assertSame(0.0, $orderService->getCourierCodAmount(order: $this->order(['edit_due_amount' => 30], ['order_due_payment_method' => 'wallet'])));
    }

    public function test_a_due_can_be_paid_only_while_it_is_open(): void
    {
        $orderService = app(OrderService::class);

        $this->assertNull($orderService->getCustomerDuePaymentBlocker(order: $this->order(['edit_due_amount' => 30])));
        $this->assertSame(OrderService::REASON_EDIT_DUE_NOT_PAYABLE, $orderService->getCustomerDuePaymentBlocker(order: $this->order()));
        $this->assertSame(OrderService::REASON_EDIT_DUE_NOT_PAYABLE, $orderService->getCustomerDuePaymentBlocker(order: $this->order(['edit_due_amount' => 30], ['order_due_payment_status' => 'paid'])));
        $this->assertSame(OrderService::REASON_EDIT_DUE_NOT_PAYABLE, $orderService->getCustomerDuePaymentBlocker(order: $this->order(['edit_due_amount' => 30, 'order_status' => 'delivered'])));
        $this->assertSame(OrderService::REASON_EDIT_DUE_NOT_PAYABLE, $orderService->getCustomerDuePaymentBlocker(order: $this->order(['edit_due_amount' => 30, 'order_status' => 'canceled'])));
    }

    public function test_cash_on_delivery_cannot_be_marked_paid_before_delivery(): void
    {
        $orderService = app(OrderService::class);
        $order = $this->order(['payment_method' => 'cash_on_delivery', 'payment_status' => 'unpaid', 'customer_id' => 0, 'is_guest' => 1]);

        $this->assertSame(OrderService::REASON_CASH_ON_DELIVERY_NOT_DELIVERED, $orderService->getPaymentStatusUpdateBlocker(order: $order, paymentStatus: 'paid'));
        $this->assertNull($orderService->getPaymentStatusUpdateBlocker(order: $this->order(['payment_method' => 'cash_on_delivery', 'order_status' => 'delivered', 'customer_id' => 0, 'is_guest' => 1]), paymentStatus: 'paid'));
    }

    private function order(array $attributes = [], array $historyAttributes = []): Order
    {
        $order = (new Order)->forceFill([
            'id' => 1,
            'customer_id' => 0,
            'is_guest' => 1,
            'order_amount' => 120,
            'edit_due_amount' => 0,
            'payment_status' => 'paid',
            'payment_method' => 'digital_payment',
            'order_status' => 'pending',
            'shipping_responsibility' => 'inhouse_shipping',
            ...$attributes,
        ]);
        $order->setRelation('latestEditHistory', (new OrderEditHistory)->forceFill([
            'order_due_amount' => 30,
            'order_due_payment_status' => 'unpaid',
            'order_due_payment_method' => 'cash_on_delivery',
            ...$historyAttributes,
        ]));

        return $order;
    }
}
