<?php

namespace App\Listeners;

use Alimrun\Ledger\Events\JournalPosted;
use Alimrun\Ledger\Events\JournalReversed;
use Alimrun\Ledger\Models\Journal;
use App\Enums\LedgerAccount;
use App\Events\LedgerJournalsBackfilledEvent;
use App\Models\WalletTransaction;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\AdvancedSearch\RecordIndexer;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

class WalletTransactionSearchIndexListener
{
    private const CHUNK_SIZE = 500;

    public function __construct(
        private readonly WalletTransactionService $walletTransactionService,
        private readonly AdvancedSearchService $advancedSearchService,
        private readonly AdvancedSearchRecordService $advancedSearchRecordService,
        private readonly RecordIndexer $recordIndexer,
        private readonly LedgerPostingService $ledgerPostingService,
    ) {}

    public function handleJournalPosted(JournalPosted $event): void
    {
        if ($this->ledgerPostingService->isReplayingBackfill()) {
            return;
        }

        $this->syncEntries(entryIds: $this->getCustomerWalletEntryIds(journal: $event->journal));
    }

    public function handleJournalReversed(JournalReversed $event): void
    {
        $this->syncEntries(entryIds: [
            ...$this->getCustomerWalletEntryIds(journal: $event->original),
            ...$this->getCustomerWalletEntryIds(journal: $event->reversal),
        ]);
    }

    public function handleJournalsBackfilled(LedgerJournalsBackfilledEvent $event): void
    {
        foreach (array_chunk($this->ledgerPostingService->getCustomerWalletEntryIds(journalIds: $event->journalIds), self::CHUNK_SIZE) as $entryIds) {
            $this->syncEntries(entryIds: $entryIds);
        }
    }

    private function getCustomerWalletEntryIds(Journal $journal): array
    {
        return $journal->entries()
            ->where('party_type', LedgerAccount::PARTY_CUSTOMER)
            ->whereHas('account', fn (Builder $account): Builder => $account->where('code', LedgerAccount::CUSTOMER_WALLET))
            ->pluck('id')
            ->all();
    }

    private function syncEntries(array $entryIds): void
    {
        $definition = $this->advancedSearchService->getRecordDefinition(modelClass: WalletTransaction::class);

        if ($definition === null || $entryIds === []) {
            return;
        }

        try {
            $indexedIds = [];

            $this->walletTransactionService->eachChunkById(
                chunkSize: self::CHUNK_SIZE,
                callback: function (Collection $transactions) use ($definition, &$indexedIds): void {
                    $this->recordIndexer->indexModels(models: $transactions, definition: $definition);
                    array_push($indexedIds, ...$transactions->modelKeys());
                },
                relations: (array) ($definition['relations'] ?? []),
                filters: ['id' => $entryIds],
            );

            $removedIds = array_values(array_diff($entryIds, $indexedIds));

            if ($removedIds !== []) {
                $this->advancedSearchRecordService->deleteBy(params: ['record_type' => $definition['type'], 'record_id' => $removedIds]);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
