<?php

namespace App\Observers\Ledger;

use App\Models\VendorCashCollection;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\VendorCashCollectionService;
use Illuminate\Database\Eloquent\Model;

class VendorCashCollectionLedgerObserver extends LedgerObserver
{
    public const OUTBOX_EVENT_VENDOR_CASH = 'cash.vendor';

    public function __construct(
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly VendorCashCollectionService $vendorCashCollectionService,
    ) {}

    public function created(VendorCashCollection $collection): void
    {
        $this->postLive(event: self::OUTBOX_EVENT_VENDOR_CASH, sourceId: $collection->id);
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        $collection = $this->vendorCashCollectionService->find(id: $sourceId);

        return $collection === null ? [] : $this->recordVendorCashCollection(collection: $collection, origin: LedgerPostingService::ORIGIN_LIVE);
    }

    public function recordVendorCashCollection(Model $collection, string $origin): array
    {
        return $this->attempt(domain: 'cash.vendor', subject: 'vendor_cash_collection #'.$collection->id, post: fn (): string => $this->ledgerPostingService->postVendorCashCollected(collection: [
            'id' => $collection->id,
            'seller_id' => $collection->seller_id,
            'amount' => (string) $collection->amount,
            'collected_at' => (string) $collection->getRawOriginal('created_at'),
        ], origin: $origin));
    }
}
