<?php

namespace App\Listeners;

use App\Events\OrderStatusChangedEvent;
use App\Services\New\OrderStatusHistoryService;

class OrderStatusRecordHistoryListener
{
    public function __construct(private readonly OrderStatusHistoryService $orderStatusHistoryService) {}

    public function handle(OrderStatusChangedEvent $event): void
    {
        $this->orderStatusHistoryService->create(data: [
            'order_id' => $event->order['id'],
            'user_id' => $event->actorId,
            'user_type' => $event->historyUserType,
            'status' => $event->orderStatus,
            'cause' => $event->cause,
        ]);

        $this->orderStatusHistoryService->deleteOutdatedHistory(orderId: $event->order['id'], orderStatus: $event->orderStatus);
    }
}
