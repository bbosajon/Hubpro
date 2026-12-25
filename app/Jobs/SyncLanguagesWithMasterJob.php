<?php

namespace App\Jobs;

use App\Services\New\Language\LanguageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SyncLanguagesWithMasterJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'low';

    public int $tries = 1;

    public int $timeout = 200;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $offset = 0)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return 'sync-languages-with-master';
    }

    public function handle(LanguageService $languageService): void
    {
        $next = $languageService->runSyncChunk(offset: $this->offset);

        if ($next !== null) {
            static::dispatch(offset: $next);
        }
    }

    public function failed(Throwable $exception): void
    {
        app(LanguageService::class)->markBulkTaskFailed(task: LanguageService::TASK_SYNC, scope: LanguageService::TASK_SCOPE_ALL);
    }
}
