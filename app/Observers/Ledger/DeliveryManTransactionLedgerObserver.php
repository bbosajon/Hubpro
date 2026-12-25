<?php

namespace App\Observers\Ledger;

use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Database\Eloquent\Model;

class DeliveryManTransactionLedgerObserver extends LedgerObserver
{
    private const ADMIN_USER_TYPE = 'admin';

    public function __construct(private readonly LedgerPostingService $ledgerPostingService) {}

    public function recordCashCollection(Model $row, string $origin): array
    {
        return $this->attempt(domain: 'cash.collected', subject: 'delivery_man_transaction #'.$row->id, post: fn (): string => $this->ledgerPostingService->postCashCollected(collection: [
            'id' => $row->id,
            'transaction_id' => $row->transaction_id,
            'delivery_man_id' => $row->delivery_man_id,
            'amount' => (string) $row->credit,
            'collected_by' => $row->user_type === self::ADMIN_USER_TYPE ? LedgerPostingService::OWNER_ADMIN : LedgerPostingService::OWNER_VENDOR,
            'collector_id' => $row->user_id,
            'collected_at' => (string) $row->created_at,
        ], origin: $origin));
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        return [];
    }
}
