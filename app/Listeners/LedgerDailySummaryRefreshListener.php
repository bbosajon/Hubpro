<?php

namespace App\Listeners;

use Alimrun\Ledger\Events\JournalPosted;
use App\Events\LedgerJournalsBackfilledEvent;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\Ledger\LedgerPostingService;

class LedgerDailySummaryRefreshListener
{
    public function __construct(
        private readonly LedgerDailySummaryService $ledgerDailySummaryService,
        private readonly LedgerPostingService $ledgerPostingService,
    ) {}

    public function handle(JournalPosted $event): void
    {
        if ($this->ledgerPostingService->isReplayingBackfill()) {
            return;
        }

        $this->ledgerDailySummaryService->forgetDays(days: [(string) $event->journal->occurred_at]);
    }

    public function handleJournalsBackfilled(LedgerJournalsBackfilledEvent $event): void
    {
        $this->ledgerDailySummaryService->forgetDays(days: $this->ledgerPostingService->getJournalDays(journalIds: $event->journalIds));
    }
}
