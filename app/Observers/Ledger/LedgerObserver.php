<?php

namespace App\Observers\Ledger;

use Alimrun\Ledger\Exceptions\LedgerException;
use App\Services\New\Ledger\LedgerOutboxService;
use App\Services\New\Ledger\LedgerPostingService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class LedgerObserver
{
    public const RESULT_REFUSED = LedgerPostingService::RESULT_REFUSED;

    public const RESULT_FAILED = 'failed';

    private const UNPOSTED_RESULTS = [self::RESULT_REFUSED, self::RESULT_FAILED, LedgerPostingService::RESULT_AMOUNT_MISMATCH, LedgerPostingService::RESULT_NOT_POSTED, LedgerPostingService::RESULT_LEDGER_DISABLED];

    abstract public function recordOutboxEvent(string $event, string $sourceId, array $payload): array;

    protected function attempt(string $domain, string $subject, Closure $post): array
    {
        try {
            $outcome = $post();
        } catch (LedgerException $exception) {
            return [['domain' => $domain, 'subject' => $subject, 'result' => self::RESULT_REFUSED, 'issue' => ['reason' => 'posting_refused', 'message' => $exception->getMessage()]]];
        }

        return array_map(fn (string $result): array => ['domain' => $domain, 'subject' => $subject, 'result' => $result], (array) $outcome);
    }

    protected function postLive(string $event, int|string $sourceId, array $payload = []): void
    {
        if (! config('ledger.live_posting', true) || ! config('ledger.enabled', true)) {
            return;
        }

        $entry = app(LedgerOutboxService::class)->enqueue(observer: static::class, event: $event, sourceId: (string) $sourceId, payload: $payload);

        if ($entry === null) {
            DB::afterCommit(fn () => $this->postWithoutOutbox(event: $event, sourceId: (string) $sourceId, payload: $payload));

            return;
        }

        DB::afterCommit(function () use ($entry): void {
            try {
                $this->postOutboxEntry(entryId: $entry['id']);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function postOutboxEntry(int $entryId): bool
    {
        $outboxService = app(LedgerOutboxService::class);
        $entry = $outboxService->find(id: $entryId);

        if ($entry === null || $entry->posted_at !== null) {
            return true;
        }

        try {
            $results = $this->recordOutboxEvent(event: $entry->event, sourceId: $entry->source_id, payload: (array) $entry->payload);
        } catch (Throwable $exception) {
            report($exception);
            $outboxService->markFailed(id: $entryId, revision: $entry->revision, error: $exception->getMessage());

            return false;
        }

        $unposted = $this->unpostedResults(results: $results);

        if ($unposted !== []) {
            Log::warning('Ledger posting did not post; the outbox retries it.', ['outbox_id' => $entryId, 'results' => $unposted]);
            $outboxService->markFailed(id: $entryId, revision: $entry->revision, error: (string) json_encode($unposted));

            return false;
        }

        $outboxService->markPosted(id: $entryId, revision: $entry->revision);

        return true;
    }

    private function postWithoutOutbox(string $event, string $sourceId, array $payload): void
    {
        try {
            $unposted = $this->unpostedResults(results: $this->recordOutboxEvent(event: $event, sourceId: $sourceId, payload: $payload));
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        if ($unposted !== []) {
            Log::warning('Ledger live posting did not post and the outbox table is missing; run php artisan migrate, then php artisan ledger:backfill.', ['event' => $event, 'source_id' => $sourceId, 'results' => $unposted]);
        }
    }

    private function unpostedResults(array $results): array
    {
        return array_values(array_filter($results, fn (array $result): bool => in_array($result['result'], self::UNPOSTED_RESULTS, true)));
    }
}
