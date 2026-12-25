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

class TranslateLanguageJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'low';

    public int $tries = 1;

    public int $timeout = 200;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $locale)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return 'translate-language-'.$this->locale;
    }

    public function handle(LanguageService $languageService): void
    {
        $status = $languageService->runTranslateChunk(language: $this->locale);

        if ($status === LanguageService::PROGRESS_RUNNING) {
            static::dispatch(locale: $this->locale);
        }
    }

    public function failed(Throwable $exception): void
    {
        app(LanguageService::class)->markBulkTaskFailed(task: LanguageService::TASK_TRANSLATE, scope: $this->locale);
    }
}
