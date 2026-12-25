<?php

namespace App\Listeners;

use App\Events\DeliveryManEarningSettledEvent;
use App\Services\New\Ledger\LedgerPostingService;

class DeliveryManEarningSettledLedgerListener
{
    public function __construct(private readonly LedgerPostingService $ledgerPostingService) {}

    public function handle(DeliveryManEarningSettledEvent $event): void
    {
        $this->ledgerPostingService->postDeliverymanEarningSettlement(settlement: $event->settlement);
    }
}
