<?php

namespace App\Listeners;

use App\Enums\OrderActor;
use App\Events\OrderStatusChangingEvent;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderService;

class OrderStatusSettleEditDueListener
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderEditHistoryService $orderEditHistoryService,
    ) {}

    public function handle(OrderStatusChangingEvent $event): void
    {
        $order = $event->order;

        if ($event->actorType !== OrderActor::DELIVERY_MAN
            || $event->orderStatus !== OrderService::STATUS_DELIVERED
            || ! $this->orderService->hasCollectableCashOnDeliveryEditDue(order: $order)) {
            return;
        }

        $this->orderService->settleEditDueAmount(order: $order);
        $this->orderEditHistoryService->markDuePaidOnDelivery(id: $order->latestEditHistory->id);
    }
}
