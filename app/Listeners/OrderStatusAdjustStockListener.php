<?php

namespace App\Listeners;

use App\Events\OrderStatusChangingEvent;
use App\Services\New\OrderDetailService;
use App\Services\New\ProductRetailService;

class OrderStatusAdjustStockListener
{
    public function __construct(
        private readonly OrderDetailService $orderDetailService,
        private readonly ProductRetailService $productRetailService,
    ) {}

    public function handle(OrderStatusChangingEvent $event): void
    {
        foreach ($this->orderDetailService->getList(dataLimit: 'all', filters: ['order_id' => $event->order['id']]) as $orderDetail) {
            $stockChange = $this->productRetailService->updateStockForOrderDetail(orderDetail: $orderDetail, status: $event->orderStatus, allowStockShortage: $event->allowStockShortage);

            if ($stockChange !== null) {
                $this->orderDetailService->update(id: $orderDetail['id'], data: $stockChange);
            }
        }
    }
}
