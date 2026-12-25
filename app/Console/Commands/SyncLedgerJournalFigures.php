<?php

namespace App\Console\Commands;

use App\Services\New\Ledger\LedgerJournalFigureService;
use Illuminate\Console\Command;

class SyncLedgerJournalFigures extends Command
{
    protected $signature = 'ledger:sync-journal-figures
        {--missing : Also fill journals skipped below the last synced one}';

    protected $description = 'Fill the per-journal figures the admin earnings and transaction reports read from newly posted ledger journals';

    public function handle(LedgerJournalFigureService $ledgerJournalFigureService): int
    {
        $synced = $ledgerJournalFigureService->syncNewJournals();
        $this->info("Synced {$synced} new journals.");

        if ($this->option('missing')) {
            $filled = $ledgerJournalFigureService->syncMissingJournals();
            $this->info("Filled {$filled} missing journals.");
        }

        return self::SUCCESS;
    }
}
