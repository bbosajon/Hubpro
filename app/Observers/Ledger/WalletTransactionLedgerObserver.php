<?php

namespace App\Observers\Ledger;

use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Database\Eloquent\Model;

class WalletTransactionLedgerObserver extends LedgerObserver
{
    public function __construct(private readonly LedgerPostingService $ledgerPostingService) {}

    public function recordWalletTransaction(Model $row, string $origin): array
    {
        return $this->attempt(domain: 'wallet:'.$row->transaction_type, subject: 'wallet_transaction #'.$row->id, post: fn (): string => $this->ledgerPostingService->postWalletTransaction(walletRow: [...$row->toArray(), 'created_at' => $row->getRawOriginal('created_at')], origin: $origin));
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        return [];
    }
}
