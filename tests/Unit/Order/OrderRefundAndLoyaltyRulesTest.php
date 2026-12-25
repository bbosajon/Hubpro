<?php

namespace Tests\Unit\Order;

use App\Events\LoyaltyPointConversionRequestedEvent;
use App\Models\OrderDetail;
use App\Services\New\OrderDetailService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OrderRefundAndLoyaltyRulesTest extends TestCase
{
    public function test_a_refund_can_be_requested_once_for_a_delivered_item_inside_the_window(): void
    {
        $orderDetailService = app(OrderDetailService::class);

        $this->assertNull($orderDetailService->getRefundRequestBlocker(orderDetail: $this->orderDetail(), refundDayLimit: 7, orderStatus: 'delivered'));
        $this->assertSame(OrderDetailService::REASON_REFUND_ALREADY_REQUESTED, $orderDetailService->getRefundRequestBlocker(orderDetail: $this->orderDetail(['refund_request' => 1]), refundDayLimit: 7, orderStatus: 'delivered'));
        $this->assertSame(OrderDetailService::REASON_REFUND_NOT_DELIVERED, $orderDetailService->getRefundRequestBlocker(orderDetail: $this->orderDetail(['delivery_status' => 'pending']), refundDayLimit: 7, orderStatus: 'delivered'));
        $this->assertSame(OrderDetailService::REASON_REFUND_NOT_DELIVERED, $orderDetailService->getRefundRequestBlocker(orderDetail: $this->orderDetail(), refundDayLimit: 7, orderStatus: 'returned'));
        $this->assertSame(OrderDetailService::REASON_REFUND_WINDOW_EXPIRED, $orderDetailService->getRefundRequestBlocker(orderDetail: $this->orderDetail(['refund_started_at' => Carbon::now()->subDays(10)]), refundDayLimit: 7, orderStatus: 'delivered'));
    }

    public function test_points_are_not_converted_without_an_exchange_rate(): void
    {
        $conversion = new LoyaltyPointConversionRequestedEvent(customerId: 1, point: 100, exchangeRate: 0);
        event($conversion);

        $this->assertNull($conversion->walletTransaction);
    }

    private function orderDetail(array $attributes = []): OrderDetail
    {
        return (new OrderDetail)->forceFill([
            'refund_request' => 0,
            'delivery_status' => 'delivered',
            'refund_started_at' => Carbon::now()->subDay(),
            ...$attributes,
        ]);
    }
}
