<?php

namespace App\Console\Commands;

use App\Observers\Ledger\LedgerObserver;
use App\Services\New\Ledger\LedgerOutboxService;
use Illuminate\Console\Command;
use Throwable;

class PostLedgerOutbox extends Command
{
    protected $signature = 'ledger:post-outbox {--limit=200 : Most entries posted in one run}';

    protected $description = 'Post ledger journals whose live post failed, retrying with backoff';

    public function handle(LedgerOutboxService $ledgerOutboxService): int
    {
        $posted = 0;
        $failed = 0;

        foreach ($ledgerOutboxService->getDueEntries(limit: max(1, (int) $this->option('limit'))) as $entry) {
            $this->postEntry(ledgerOutboxService: $ledgerOutboxService, entry: $entry) ? $posted++ : $failed++;
        }

        $this->info("Posted {$posted} ledger outbox entries, {$failed} left for a later retry.");

        return self::SUCCESS;
    }

    private function postEntry(LedgerOutboxService $ledgerOutboxService, array $entry): bool
    {
        try {
            if (! is_subclass_of($entry['observer'], LedgerObserver::class)) {
                $ledgerOutboxService->markFailed(id: $entry['id'], revision: $entry['revision'], error: 'Unknown ledger observer '.$entry['observer']);

                return false;
            }

            return app($entry['observer'])->postOutboxEntry(entryId: $entry['id']);
        } catch (Throwable $exception) {
            report($exception);
            $ledgerOutboxService->markFailed(id: $entry['id'], revision: $entry['revision'], error: $exception->getMessage());

            return false;
        }
    }
}
