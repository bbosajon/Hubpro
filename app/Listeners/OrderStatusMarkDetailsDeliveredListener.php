<?php

namespace App\Listeners;

use App\Events\OrderStatusChangedEvent;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;

class OrderStatusMarkDetailsDeliveredListener
{
    public function __construct(
        private readonly OrderDetailService $orderDetailService,
        private readonly ProductRetailService $productService,
    ) {}

    public function handle(OrderStatusChangedEvent $event): void
    {
        if ($event->orderStatus !== OrderService::STATUS_DELIVERED) {
            return;
        }

        $this->orderDetailService->markDeliveredForOrder(orderId: $event->order['id']);
        $this->orderDetailService->startRefundWindowForOrder(orderId: $event->order['id']);
        $this->productService->refreshAggregates(productIds: $this->orderDetailService->getProductIdsOfOrder(orderId: $event->order['id']));
    }
}
