<?php

namespace App\Jobs;

use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\AdvancedSearch\RecordIndexer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;

class ReindexAdvancedSearchChildrenJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'low';

    private const CHUNK_SIZE = 500;

    private const UNIQUE_ID_SEPARATOR = ':';

    private const UNIQUE_ID_PREFIX = 'advanced-search-children';

    public int $tries = 1;

    public int $timeout = 240;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $childModelClass,
        public readonly string $parentModelClass,
        public readonly int|string $parentId,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return implode(self::UNIQUE_ID_SEPARATOR, [self::UNIQUE_ID_PREFIX, $this->childModelClass, $this->parentModelClass, $this->parentId]);
    }

    public function handle(AdvancedSearchService $advancedSearchService, RecordIndexer $recordIndexer): void
    {
        $link = $advancedSearchService->getChildRecordLinks(parentModelClass: $this->parentModelClass)[$this->childModelClass] ?? null;
        $definition = $advancedSearchService->getRecordDefinition(modelClass: $this->childModelClass);

        if ($link === null || $definition === null) {
            return;
        }

        foreach ($advancedSearchService->getRecordServicesOfEveryPanel()[$this->childModelClass] ?? [] as $serviceClass) {
            app($serviceClass)->eachChunkById(
                chunkSize: self::CHUNK_SIZE,
                callback: function (Collection $models) use ($recordIndexer, $definition): void {
                    $recordIndexer->indexModels(models: $models, definition: $definition);
                },
                relations: (array) ($definition['relations'] ?? []),
                filters: [...$link['filters'], $link['foreign_key'] => $this->parentId],
            );
        }
    }
}
