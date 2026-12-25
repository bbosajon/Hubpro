<?php

namespace App\Observers;

use App\Events\OrderFiguresChangedEvent;
use App\Models\OrderDetail;
use App\Services\New\OrderDailySummaryService;

class OrderDetailDailySummaryObserver
{
    public function updated(OrderDetail $orderDetail): void
    {
        if ($orderDetail->wasChanged(OrderDailySummaryService::SOURCE_LINE_COLUMNS)) {
            $this->dispatchForOrders(orderIds: [$orderDetail->getOriginal('order_id'), $orderDetail->order_id]);
        }
    }

    public function deleted(OrderDetail $orderDetail): void
    {
        $this->dispatchForOrders(orderIds: [$orderDetail->order_id]);
    }

    private function dispatchForOrders(array $orderIds): void
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));

        if ($orderIds !== []) {
            event(new OrderFiguresChangedEvent(orderIds: $orderIds));
        }
    }
}
