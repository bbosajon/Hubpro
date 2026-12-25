<?php

namespace App\Observers;

use App\Events\OrderFiguresChangedEvent;
use App\Models\OrderTransaction;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionDailySummaryService;

class OrderTransactionDailySummaryObserver
{
    public function created(OrderTransaction $orderTransaction): void
    {
        $this->dispatchForPastDays(days: [$orderTransaction->created_at], vendorIds: OrderService::getVendorIdsOwning(record: $orderTransaction));
    }

    public function updated(OrderTransaction $orderTransaction): void
    {
        if ($orderTransaction->wasChanged(OrderTransactionDailySummaryService::SOURCE_COLUMNS)) {
            $this->dispatchForPastDays(days: [$orderTransaction->getOriginal('created_at'), $orderTransaction->created_at], vendorIds: OrderService::getVendorIdsOwning(record: $orderTransaction));
        }
    }

    public function deleted(OrderTransaction $orderTransaction): void
    {
        $this->dispatchForPastDays(days: [$orderTransaction->created_at], vendorIds: OrderService::getVendorIdsOwning(record: $orderTransaction));
    }

    private function dispatchForPastDays(array $days, array $vendorIds): void
    {
        $pastDays = OrderTransactionDailySummaryService::getPastDays(days: $days);

        if ($pastDays !== []) {
            event(new OrderFiguresChangedEvent(transactionDays: $pastDays, vendorIds: $vendorIds));
        }
    }
}
