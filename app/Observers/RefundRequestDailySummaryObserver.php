<?php

namespace App\Observers;

use App\Events\OrderFiguresChangedEvent;
use App\Models\RefundRequest;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\RefundRequestService;

class RefundRequestDailySummaryObserver
{
    public function created(RefundRequest $refundRequest): void
    {
        if (in_array($refundRequest->status, [RefundRequestService::STATUS_APPROVED, RefundRequestService::STATUS_REFUNDED], true)) {
            $this->dispatchForOrders(orderIds: [$refundRequest->order_id]);
        }
    }

    public function updated(RefundRequest $refundRequest): void
    {
        if ($refundRequest->wasChanged(OrderDailySummaryService::SOURCE_REFUND_COLUMNS)) {
            $this->dispatchForOrders(orderIds: [$refundRequest->getOriginal('order_id'), $refundRequest->order_id]);
        }
    }

    public function deleted(RefundRequest $refundRequest): void
    {
        $this->dispatchForOrders(orderIds: [$refundRequest->order_id]);
    }

    private function dispatchForOrders(array $orderIds): void
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));

        if ($orderIds !== []) {
            event(new OrderFiguresChangedEvent(orderIds: $orderIds));
        }
    }
}
