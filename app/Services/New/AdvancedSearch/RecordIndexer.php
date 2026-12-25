<?php

namespace App\Services\New\AdvancedSearch;

use App\Contracts\AdvancedSearchValueResolver;
use App\Services\New\TranslationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class RecordIndexer
{
    public function __construct(
        private readonly AdvancedSearchRecordService $advancedSearchRecordService,
        private readonly TranslationService $translationService,
    ) {}

    public function indexModels(Collection $models, array $definition): int
    {
        if ($models->isEmpty()) {
            return 0;
        }

        $models = $models->values();
        $translatedValues = $this->getTranslatedValues(models: $models, definition: $definition);
        $resolvedValues = $this->getResolvedValues(models: $models, definition: $definition);
        $records = $models
            ->map(fn (Model $model): array => $this->advancedSearchRecordService->makeRecord(
                definition: $definition,
                model: $model,
                translatedValues: $translatedValues[$model->getKey()] ?? [],
                resolvedValues: $resolvedValues[$model->getKey()] ?? [],
            ))
            ->all();

        $this->advancedSearchRecordService->upsertRecords(records: $records);

        return count($records);
    }

    private function getTranslatedValues(Collection $models, array $definition): array
    {
        $keys = (array) ($definition['translations'] ?? []);

        if ($keys === []) {
            return [];
        }

        return $this->translationService->getValuesByRecord(
            translationableType: $models->first()->getMorphClass(),
            translationableIds: $models->map(fn (Model $model): mixed => $model->getKey())->all(),
            keys: $keys,
        );
    }

    private function getResolvedValues(Collection $models, array $definition): array
    {
        if (! isset($definition['value_resolver'])) {
            return [];
        }

        $resolver = app((string) $definition['value_resolver']);

        if (! $resolver instanceof AdvancedSearchValueResolver) {
            throw new InvalidArgumentException($definition['value_resolver'].' must implement '.AdvancedSearchValueResolver::class);
        }

        return $resolver->resolveValues(models: $models);
    }
}
