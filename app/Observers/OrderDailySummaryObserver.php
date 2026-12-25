<?php

namespace App\Observers;

use App\Events\OrderFiguresChangedEvent;
use App\Models\Order;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderService;

class OrderDailySummaryObserver
{
    public function created(Order $order): void
    {
        $this->dispatchForPastDays(days: [$order->created_at], vendorIds: OrderService::getVendorIdsOwning(record: $order));
    }

    public function updated(Order $order): void
    {
        if ($order->wasChanged(OrderDailySummaryService::SOURCE_COLUMNS)) {
            $this->dispatchForPastDays(
                days: [$order->getOriginal('created_at'), $order->created_at],
                isTransactionModuleChanged: $order->wasChanged('business_module'),
                orderId: $order->id,
                vendorIds: OrderService::getVendorIdsOwning(record: $order),
            );
        }
    }

    public function deleted(Order $order): void
    {
        $this->dispatchForPastDays(days: [$order->created_at], isTransactionModuleChanged: true, orderId: $order->id, vendorIds: OrderService::getVendorIdsOwning(record: $order));
    }

    private function dispatchForPastDays(array $days, bool $isTransactionModuleChanged = false, ?int $orderId = null, array $vendorIds = []): void
    {
        $pastDays = OrderDailySummaryService::getPastDays(days: $days);
        $transactionOrderIds = $isTransactionModuleChanged && $orderId !== null ? [$orderId] : [];

        if ($pastDays !== [] || $transactionOrderIds !== []) {
            event(new OrderFiguresChangedEvent(orderDays: $pastDays, transactionOrderIds: $transactionOrderIds, vendorIds: $vendorIds));
        }
    }
}
