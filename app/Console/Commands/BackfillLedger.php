<?php

namespace App\Console\Commands;

use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Observers\Ledger\LedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class BackfillLedger extends Command
{
    protected $signature = 'ledger:backfill
        {--domain=* : orders, refunds, payouts, cash, wallet, loyalty and any module domain (default: all)}
        {--chunk=200 : Rows per batch}
        {--limit= : Stop each domain after this many source rows (default: all)}
        {--after-id= : Start every domain after this source row id (with --resume, after whichever is later)}
        {--resume : Start each domain after the last source row id an earlier run finished with the same --after-id}';

    protected $description = 'Replay existing orders, refunds, payouts, cash collections, wallet and loyalty point rows into the ledger as backfill journals';

    private const ISSUES_FILE = 'app/ledger-backfill-issues.json';

    private const CHECKPOINT_FILE = 'app/ledger-backfill-checkpoint.json';

    private const CHECKPOINT_LAST_ID = 'last_id';

    private const CHECKPOINT_AFTER_ID = 'after_id';

    private const RETRIED_RESULTS = [LedgerObserver::RESULT_FAILED, LedgerObserver::RESULT_REFUSED];

    private const PROGRESS_EVERY_BATCHES = 100;

    private array $results = [];

    private array $issues = [];

    private array $checkpoints = [];

    private LedgerPostingService $ledgerPostingService;

    public static function forgetCheckpointsOf(string $databaseName): void
    {
        $saved = self::readCheckpointFile();

        if (! isset($saved[$databaseName])) {
            return;
        }

        unset($saved[$databaseName]);
        self::writeCheckpointFile(saved: $saved);
    }

    public function handle(LedgerPostingService $ledgerPostingService): int
    {
        $this->ledgerPostingService = $ledgerPostingService;
        $domains = $this->option('domain') ?: LedgerBackfillBatchRequestedEvent::domains();
        $this->results = [];
        $this->issues = [];
        $this->checkpoints = self::readCheckpointFile()[$this->databaseName()] ?? [];

        foreach (array_intersect(LedgerBackfillBatchRequestedEvent::domains(), $domains) as $domain) {
            $this->replayDomain(domain: $domain, afterId: $this->getStartId(domain: $domain));
        }

        $this->printSummary();
        File::put(storage_path(self::ISSUES_FILE), json_encode($this->issues, JSON_PRETTY_PRINT));

        $failedByDomain = $this->getFailedCountsByDomain();

        if ($failedByDomain === []) {
            return self::SUCCESS;
        }

        Log::warning('ledger:backfill could not post some rows', ['failed_by_domain' => $failedByDomain, 'issues_file' => storage_path(self::ISSUES_FILE)]);
        $this->error(array_sum($failedByDomain).' row(s) failed: '.collect($failedByDomain)->map(fn (int $count, string $domain): string => $domain.' '.$count)->implode(', '));

        return self::FAILURE;
    }

    private function replayDomain(string $domain, int $afterId): void
    {
        $chunkSize = max((int) $this->option('chunk'), 1);
        $rowLimit = $this->option('limit') === null ? PHP_INT_MAX : max((int) $this->option('limit'), 1);
        $processedRows = 0;
        $batchCount = 0;
        $isCheckpointHeld = false;
        $startedAt = microtime(true);

        do {
            $batch = new LedgerBackfillBatchRequestedEvent(domain: $domain, afterId: $afterId, limit: min($chunkSize, $rowLimit - $processedRows), origin: LedgerPostingService::ORIGIN_BACKFILL);
            $this->ledgerPostingService->replayBackfillBatch(replay: fn () => event($batch));
            $this->collect(entries: $batch->entries);
            $afterId = $batch->lastId;
            $processedRows += $batch->processed;

            if (! $isCheckpointHeld) {
                $checkpointId = $this->getFinishedId(batch: $batch);
                $isCheckpointHeld = $checkpointId < $batch->lastId;
                $this->saveCheckpoint(domain: $domain, lastId: $checkpointId);
            }

            if (++$batchCount % self::PROGRESS_EVERY_BATCHES === 0) {
                $this->printProgress(domain: $domain, processedRows: $processedRows, lastId: $afterId, startedAt: $startedAt);
            }
        } while (! $batch->isDomainComplete() && $processedRows < $rowLimit);

        $this->printProgress(domain: $domain, processedRows: $processedRows, lastId: $afterId, startedAt: $startedAt);
    }

    private function getFinishedId(LedgerBackfillBatchRequestedEvent $batch): int
    {
        $finishedId = $batch->lastId;

        foreach ($batch->entries as $entry) {
            if (in_array($entry['result'], self::RETRIED_RESULTS, true)) {
                $finishedId = min($finishedId, isset($entry['source_id']) ? (int) $entry['source_id'] - 1 : $batch->afterId);
            }
        }

        return max($finishedId, $batch->afterId);
    }

    private function getStartId(string $domain): int
    {
        $afterId = $this->getAfterIdOption();
        $checkpoint = $this->checkpoints[$domain] ?? null;

        if (! $this->option('resume') || $checkpoint === null || ! $this->isCheckpointFromSameStart(checkpoint: $checkpoint)) {
            return $afterId;
        }

        return max($afterId, $this->getCheckpointLastId(checkpoint: $checkpoint));
    }

    private function getAfterIdOption(): int
    {
        return max((int) $this->option('after-id'), 0);
    }

    private function isCheckpointFromSameStart(int|array $checkpoint): bool
    {
        return ! is_array($checkpoint) || ! isset($checkpoint[self::CHECKPOINT_AFTER_ID]) || (int) $checkpoint[self::CHECKPOINT_AFTER_ID] === $this->getAfterIdOption();
    }

    private function getCheckpointLastId(int|array $checkpoint): int
    {
        return is_array($checkpoint) ? (int) ($checkpoint[self::CHECKPOINT_LAST_ID] ?? 0) : $checkpoint;
    }

    private function saveCheckpoint(string $domain, int $lastId): void
    {
        $saved = self::readCheckpointFile();
        $this->checkpoints[$domain] = [self::CHECKPOINT_LAST_ID => $lastId, self::CHECKPOINT_AFTER_ID => $this->getAfterIdOption()];
        $saved[$this->databaseName()] = $this->checkpoints;

        self::writeCheckpointFile(saved: $saved);
    }

    private static function readCheckpointFile(): array
    {
        $path = storage_path(self::CHECKPOINT_FILE);
        $saved = File::exists($path) ? json_decode(File::get($path), true) : [];

        return is_array($saved) ? $saved : [];
    }

    private static function writeCheckpointFile(array $saved): void
    {
        $path = storage_path(self::CHECKPOINT_FILE);
        $temporaryPath = $path.'.'.getmypid().'.tmp';

        File::put($temporaryPath, json_encode($saved, JSON_PRETTY_PRINT));
        File::move($temporaryPath, $path);
    }

    private function databaseName(): string
    {
        return (string) config('database.connections.'.config('database.default').'.database');
    }

    private function printProgress(string $domain, int $processedRows, int $lastId, float $startedAt): void
    {
        $seconds = max(microtime(true) - $startedAt, 0.001);

        $this->line($domain.': '.number_format($processedRows).' rows, last id '.$lastId.', '.number_format($processedRows / $seconds, 1).' rows/s');
    }

    private function getFailedCountsByDomain(): array
    {
        return collect($this->results)
            ->map(fn (array $counts): int => $counts[LedgerObserver::RESULT_FAILED] ?? 0)
            ->filter()
            ->all();
    }

    private function collect(array $entries): void
    {
        foreach ($entries as $entry) {
            $this->results[$entry['domain']][$entry['result']] = ($this->results[$entry['domain']][$entry['result']] ?? 0) + 1;

            if (isset($entry['issue'])) {
                $this->issues[] = ['domain' => $entry['domain'], 'subject' => $entry['subject']] + $entry['issue'];
            }
        }
    }

    private function printSummary(): void
    {
        $statuses = [LedgerPostingService::RESULT_POSTED, LedgerPostingService::RESULT_ALREADY_POSTED, LedgerPostingService::RESULT_NOTHING_TO_POST, LedgerPostingService::RESULT_AMOUNT_MISMATCH, LedgerPostingService::RESULT_NOT_POSTED, LedgerObserver::RESULT_REFUSED, LedgerObserver::RESULT_FAILED];
        ksort($this->results);

        $this->table(
            array_merge(['Domain'], $statuses),
            collect($this->results)->map(fn (array $counts, string $domain): array => array_merge([$domain], array_map(fn (string $status): int => $counts[$status] ?? 0, $statuses)))->values()->all(),
        );

        $this->info(count($this->issues).' issue(s) written to '.storage_path(self::ISSUES_FILE));
    }
}
