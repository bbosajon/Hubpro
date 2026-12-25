<?php

namespace App\Listeners;

use App\Events\DeliveryManCashCollectedEvent;
use App\Services\New\Ledger\LedgerPostingService;

class DeliveryManCashCollectedLedgerListener
{
    public function __construct(private readonly LedgerPostingService $ledgerPostingService) {}

    public function handle(DeliveryManCashCollectedEvent $event): void
    {
        $this->ledgerPostingService->postCashCollected(collection: $event->collection);
    }
}
