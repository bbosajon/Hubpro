<?php

namespace App\Listeners;

use Alimrun\Ledger\Events\JournalPosted;
use App\Events\LedgerJournalsBackfilledEvent;
use App\Services\New\Ledger\LedgerJournalFigureService;
use App\Services\New\Ledger\LedgerPostingService;

class LedgerJournalFigureRefreshListener
{
    public function __construct(
        private readonly LedgerJournalFigureService $ledgerJournalFigureService,
        private readonly LedgerPostingService $ledgerPostingService,
    ) {}

    public function handle(JournalPosted $event): void
    {
        if ($this->ledgerPostingService->isReplayingBackfill()) {
            return;
        }

        $this->ledgerJournalFigureService->syncJournals(journalIds: [(int) $event->journal->getKey()]);
    }

    public function handleJournalsBackfilled(LedgerJournalsBackfilledEvent $event): void
    {
        $this->ledgerJournalFigureService->syncJournals(journalIds: $event->journalIds);
    }
}
