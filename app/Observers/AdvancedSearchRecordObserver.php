<?php

namespace App\Observers;

use App\Contracts\AdvancedSearchValueResolver;
use App\Jobs\ReindexAdvancedSearchChildrenJob;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\AdvancedSearch\RecordIndexer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

class AdvancedSearchRecordObserver
{
    private const INDEXED_PATH_KEYS = ['title', 'search', 'reference', 'business_module', 'watch', AdvancedSearchValueResolver::CODES, AdvancedSearchValueResolver::PHONES];

    private const PATH_SEPARATOR = '.';

    public function __construct(
        private readonly AdvancedSearchService $advancedSearchService,
        private readonly AdvancedSearchRecordService $advancedSearchRecordService,
        private readonly RecordIndexer $recordIndexer,
    ) {}

    public function saved(Model $model): void
    {
        $definition = $this->advancedSearchService->findRecordDefinition(model: $model);

        if ($definition === null) {
            return;
        }

        $changedColumns = array_keys($model->getChanges());

        if ($this->hasIndexedChange(definition: $definition, model: $model, changedColumns: $changedColumns)) {
            $copy = clone $model;

            DB::afterCommit(fn () => $this->writeSafely(write: fn () => $this->saveRecord(definition: $definition, model: $copy)));
        }

        $childModelClasses = [];

        if ($changedColumns !== []) {
            $this->writeSafely(write: function () use (&$childModelClasses, $model, $changedColumns): void {
                $childModelClasses = $this->getChangedChildModelClasses(parentModelClass: $model::class, changedColumns: $changedColumns);
            });
        }

        if ($childModelClasses !== []) {
            $parentModelClass = $model::class;
            $parentId = $model->getKey();

            DB::afterCommit(fn () => $this->writeSafely(write: fn () => $this->dispatchChildReindexing(
                childModelClasses: $childModelClasses,
                parentModelClass: $parentModelClass,
                parentId: $parentId,
            )));
        }
    }

    public function deleted(Model $model): void
    {
        $definition = $this->advancedSearchService->findRecordDefinition(model: $model);

        if ($definition === null) {
            return;
        }

        $recordId = $model->getKey();

        DB::afterCommit(fn () => $this->writeSafely(write: fn () => $this->advancedSearchRecordService->deleteBy(params: [
            'record_type' => $definition['type'],
            'record_id' => $recordId,
        ])));
    }

    private function hasIndexedChange(array $definition, Model $model, array $changedColumns): bool
    {
        $hasValuesOutsideTheRow = ! empty($definition['translations']) || isset($definition['value_resolver']);

        if ($model->wasRecentlyCreated || ($changedColumns === [] && $hasValuesOutsideTheRow)) {
            return true;
        }

        $indexedColumns = [];

        foreach (self::INDEXED_PATH_KEYS as $key) {
            foreach ((array) ($definition[$key] ?? []) as $path) {
                $indexedColumns[] = explode(self::PATH_SEPARATOR, (string) $path)[0];
            }
        }

        return array_intersect($changedColumns, $indexedColumns) !== [];
    }

    private function getChangedChildModelClasses(string $parentModelClass, array $changedColumns): array
    {
        $childModelClasses = [];

        foreach ($this->advancedSearchService->getChildRecordLinks(parentModelClass: $parentModelClass) as $childModelClass => $link) {
            if (array_intersect($changedColumns, $link['columns']) !== []) {
                $childModelClasses[] = $childModelClass;
            }
        }

        return $childModelClasses;
    }

    private function saveRecord(array $definition, Model $model): void
    {
        $model->setRelations([]);
        $model->loadMissing((array) ($definition['relations'] ?? []));

        $this->recordIndexer->indexModels(models: new Collection([$model]), definition: $definition);
    }

    private function dispatchChildReindexing(array $childModelClasses, string $parentModelClass, int|string $parentId): void
    {
        foreach ($childModelClasses as $childModelClass) {
            ReindexAdvancedSearchChildrenJob::dispatch(childModelClass: $childModelClass, parentModelClass: $parentModelClass, parentId: $parentId);
        }
    }

    private function writeSafely(callable $write): void
    {
        try {
            $write();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
