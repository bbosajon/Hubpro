<?php

namespace App\Listeners;

use App\Events\WalletTransactionRecordedEvent;
use App\Services\New\Ledger\LedgerPostingService;

class WalletTransactionLedgerListener
{
    public function __construct(private readonly LedgerPostingService $ledgerPostingService) {}

    public function handle(WalletTransactionRecordedEvent $event): void
    {
        $event->postingResult = $this->ledgerPostingService->postWalletTransaction(walletRow: $event->entry);
    }
}
