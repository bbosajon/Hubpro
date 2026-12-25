<?php

namespace App\Observers\Ledger;

use App\Models\LoyaltyPointTransaction;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\LoyaltyPointTransactionService;
use Illuminate\Database\Eloquent\Model;

class LoyaltyPointTransactionLedgerObserver extends LedgerObserver
{
    public function __construct(
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly LoyaltyPointTransactionService $loyaltyPointTransactionService,
    ) {}

    public const OUTBOX_EVENT_LOYALTY = 'loyalty';

    public function created(LoyaltyPointTransaction $transaction): void
    {
        $this->postLive(event: self::OUTBOX_EVENT_LOYALTY, sourceId: $transaction->id);
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        $fresh = $this->loyaltyPointTransactionService->find(id: $sourceId);

        return $fresh === null ? [] : $this->recordLoyaltyPointTransaction(row: $fresh, origin: LedgerPostingService::ORIGIN_LIVE);
    }

    public function recordLoyaltyPointTransaction(Model $row, string $origin): array
    {
        $exchangeRate = (string) (getWebConfig(name: 'loyalty_point_exchange_rate') ?? 0);
        $subject = 'loyalty_point_transaction #'.$row->id;

        if ((float) $exchangeRate <= 0) {
            return [['domain' => 'loyalty', 'subject' => $subject, 'result' => self::RESULT_FAILED, 'issue' => ['reason' => 'loyalty_exchange_rate_missing']]];
        }

        return $this->attempt(domain: 'loyalty:'.$row->transaction_type, subject: $subject, post: fn (): string => $this->ledgerPostingService->postLoyaltyPointTransaction(pointRow: [
            ...$row->toArray(),
            'created_at' => $row->getRawOriginal('created_at'),
            'exchange_rate' => $exchangeRate,
        ], origin: $origin));
    }
}
