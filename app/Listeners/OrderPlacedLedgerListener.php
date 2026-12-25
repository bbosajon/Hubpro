<?php

namespace App\Listeners;

use App\Events\VendorOrderTransactionEvent;
use App\Observers\Ledger\OrderLedgerObserver;

class OrderPlacedLedgerListener
{
    public function __construct(private readonly OrderLedgerObserver $orderLedgerObserver) {}

    public function handle(VendorOrderTransactionEvent $event): void
    {
        $this->orderLedgerObserver->postPlacedOrder(orderId: (int) $event->order['id']);
    }
}
