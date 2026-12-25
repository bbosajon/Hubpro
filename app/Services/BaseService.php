<?php

namespace App\Services;

use App\Models\SeoMetaInfo;
use App\Models\Translation;
use App\Observers\Cache\CacheGroupObserver;
use App\Traits\FileManagerTrait;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

abstract class BaseService
{
    use FileManagerTrait {
        upload as private;
        update as private;
        update as protected replaceImage;
        delete as private;
        delete as protected removeFile;
        fileUpload as private;
        setStorageConnectionEnvironment as private;
    }

    private const SEO_IMAGE_DIRECTORY = 'seo-meta-info/';

    private ?Translation $translation = null;

    private ?SeoMetaInfo $seoMetaInfo = null;

    public function __construct(protected readonly Model $model) {}

    protected function storageDisk(): string
    {
        return config('filesystems.storage_default') ?? 'public';
    }

    protected function query(): Builder
    {
        return $this->model->newQuery();
    }

    protected function relationQuery(array $relations): Builder
    {
        $wantsEveryTranslation = in_array('translations', $relations, true) || array_key_exists('translations', $relations);

        return $this->query()
            ->when($wantsEveryTranslation, fn (Builder $builder) => $builder->withoutGlobalScope('translate'))
            ->with($relations);
    }

    protected function whereProductOwnedBySeller(Builder $query, ?int $sellerId, ?string $businessModule = null): Builder
    {
        return $query->when($sellerId !== null, fn (Builder $owned) => $owned->whereHasIn('product', fn (Builder $product) => $product
            ->ownedBySeller($sellerId)
            ->when($businessModule !== null, fn (Builder $module) => $module->businessModule($businessModule))));
    }

    protected function applyFilters(Builder $query, array $filters): Builder
    {
        foreach ($filters as $column => $value) {
            match (true) {
                $value === null => $query->whereNull($column),
                is_array($value), $value instanceof Builder => $query->whereIn($column, $value),
                default => $query->where($column, $value),
            };
        }

        return $query;
    }

    protected function listQueryString(?string $searchValue = null, ?string $sortBy = null, array $filters = []): array
    {
        unset($filters['id']);

        return array_filter(
            array_map(
                static fn ($value) => is_array($value) ? array_filter($value, 'is_scalar') : $value,
                ['searchValue' => $searchValue, 'sortBy' => $sortBy, ...$filters],
            ),
            static fn ($value) => is_array($value) ? $value !== [] : is_scalar($value),
        );
    }

    protected function escapeLikeWildcards(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    protected function defaultLocaleValue(array $data, string $field): ?string
    {
        $values = $data[$field] ?? null;

        if (empty($values)) {
            return null;
        }

        $index = array_search(getSystemDefaultLanguage(), $data['lang'] ?? [], true);

        if ($index === false) {
            $index = array_key_first($values);
        }

        return $values[$index] ?: null;
    }

    protected function syncTranslations(mixed $id, array $data, array $fields = ['name'], bool $skipBlankValues = false): void
    {
        foreach ($data['lang'] ?? [] as $index => $locale) {
            foreach ($fields as $field) {
                if (! isset($data[$field][$index]) || ($skipBlankValues && $data[$field][$index] === '')) {
                    continue;
                }

                $this->translation()->newQuery()->updateOrInsert(
                    [
                        'translationable_type' => $this->model::class,
                        'translationable_id' => $id,
                        'locale' => $locale,
                        'key' => $field,
                    ],
                    ['value' => $data[$field][$index]]
                );
            }
        }

        CacheGroupObserver::forgetGroupsOf(model: $this->model::class);
    }

    public function localeValues(Model $record, string $field, array $languages, ?string $baseValue = null): array
    {
        $translations = $this->translation()->newQuery()
            ->where('translationable_type', $record::class)
            ->where('translationable_id', $record->getKey())
            ->where('key', $field)
            ->get(['locale', 'key', 'value']);
        $baseValue ??= (string) ($record->getRawOriginal($field) ?? '');
        $values = [];

        foreach ($languages as $language) {
            $values[$language] = getLocaleFieldValue(translations: $translations, locale: $language, field: $field, baseValue: $baseValue);
        }

        return $values;
    }

    public function withCurrentDisplayFields(Collection|LengthAwarePaginator $records): Collection|LengthAwarePaginator
    {
        $listedRecords = $records instanceof LengthAwarePaginator ? collect($records->items()) : $records;
        $recordIds = $listedRecords->map(fn (Model $record): mixed => $record->getKey())->filter()->unique()->values()->all();

        if ($recordIds === []) {
            return $records;
        }

        $currentRecords = $this->model->newQuery()->whereKey($recordIds)->get()->keyBy(fn (Model $record): mixed => $record->getKey());

        foreach ($listedRecords as $record) {
            $currentRecord = $currentRecords->get($record->getKey());

            if ($currentRecord === null) {
                continue;
            }

            $record->setRawAttributes(attributes: [...$record->getAttributes(), ...$currentRecord->getAttributes()], sync: true);
            $record->setRelations(relations: [...$record->getRelations(), ...$currentRecord->getRelations()]);
        }

        return $records;
    }

    public function eachChunkById(int $chunkSize, Closure $callback, array $relations = [], array $filters = []): void
    {
        $this->chunkFilteredQueryById(query: $this->query()->with($relations), chunkSize: $chunkSize, callback: $callback, filters: $filters);
    }

    protected function chunkFilteredQueryById(Builder $query, int $chunkSize, Closure $callback, array $filters): void
    {
        $this->applyFilters(query: $query, filters: array_combine(array_map(fn (string $column): string => $query->qualifyColumn($column), array_keys($filters)), $filters));

        $query->chunkById($chunkSize, $callback, $this->model->getQualifiedKeyName(), $this->model->getKeyName());
    }

    protected function translatedIds(string $searchValue, string $key = 'name'): array
    {
        return $this->translatedIdQuery(searchValue: $searchValue, key: $key)->pluck('translationable_id')->toArray();
    }

    protected function translatedIdQuery(string $searchValue, string $key = 'name'): Builder
    {
        return $this->translation()->newQuery()
            ->where('translationable_type', $this->model::class)
            ->where('key', $key)
            ->where('value', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')
            ->select('translationable_id');
    }

    protected function applyNameOrTranslatedNameMatch(Builder $query, string $searchValue, string $key = 'name'): Builder
    {
        $likeValue = $this->escapeLikeWildcards($searchValue);

        return $query->where(fn (Builder $match) => $match
            ->where($query->qualifyColumn($key), 'like', "%{$likeValue}%")
            ->orWhereIn($query->qualifyColumn($this->model->getKeyName()), $this->translatedIdQuery(searchValue: $searchValue, key: $key)));
    }

    protected function isLocaleValueTaken(Builder $query, string $field, string $locale, string $value, mixed $excludeId = null): bool
    {
        $mainTable = $this->model->getTable();
        $translationTable = $this->translation()->getTable();
        $isDefaultLocale = $locale === getSystemDefaultLanguage();

        return $query
            ->when($excludeId !== null, fn (Builder $builder) => $builder->whereKeyNot($excludeId))
            ->where(function (Builder $match) use ($mainTable, $translationTable, $field, $locale, $value, $isDefaultLocale): void {
                $match->whereExists(fn ($translation) => $translation
                    ->selectRaw('1')
                    ->from($translationTable)
                    ->whereColumn($translationTable.'.translationable_id', $mainTable.'.'.$this->model->getKeyName())
                    ->where($translationTable.'.translationable_type', $this->model::class)
                    ->where($translationTable.'.locale', $locale)
                    ->where($translationTable.'.key', $field)
                    ->where($translationTable.'.value', $value));

                if ($isDefaultLocale) {
                    $match->orWhere($mainTable.'.'.$field, $value);
                }
            })
            ->exists();
    }

    protected function deleteTranslations(array|Builder $ids): void
    {
        $this->translation()->newQuery()
            ->where('translationable_type', $this->model::class)
            ->whereIn('translationable_id', $ids)
            ->delete();

        CacheGroupObserver::forgetGroupsOf(model: $this->model::class);
    }

    protected function deleteLocaleTranslations(mixed $id, array $locales, array $fields): void
    {
        $this->translation()->newQuery()
            ->where('translationable_type', $this->model::class)
            ->where('translationable_id', $id)
            ->whereIn('locale', $locales)
            ->whereIn('key', $fields)
            ->delete();

        CacheGroupObserver::forgetGroupsOf(model: $this->model::class);
    }

    protected function syncSeoMetaInfo(
        Model $model,
        array $data,
        ?UploadedFile $metaImage = null,
        ?UploadedFile $fallbackImage = null,
    ): void {
        $existing = $this->seoMetaInfo()->newQuery()
            ->where('seoable_type', $model::class)
            ->where('seoable_id', $model->getKey())
            ->first();

        $this->seoMetaInfo()->newQuery()->updateOrInsert(
            ['seoable_type' => $model::class, 'seoable_id' => $model->getKey()],
            [
                'title' => $data['meta_title'] ?? $existing?->title,
                'description' => $data['meta_description'] ?? $existing?->description,
                'index' => ($data['meta_index'] ?? 'index') === 'index' ? '' : 'noindex',
                'no_follow' => ! empty($data['meta_no_follow']) ? 'nofollow' : '',
                'no_image_index' => ! empty($data['meta_no_image_index']) ? 'noimageindex' : '',
                'no_archive' => ! empty($data['meta_no_archive']) ? 'noarchive' : '',
                'no_snippet' => $data['meta_no_snippet'] ?? 0,
                'max_snippet' => $data['meta_max_snippet'] ?? 0,
                'max_snippet_value' => $data['meta_max_snippet_value'] ?? 0,
                'max_video_preview' => $data['meta_max_video_preview'] ?? 0,
                'max_video_preview_value' => $data['meta_max_video_preview_value'] ?? 0,
                'max_image_preview' => $data['meta_max_image_preview'] ?? 0,
                'max_image_preview_value' => $data['meta_max_image_preview_value'] ?? 0,
                'image' => $this->resolveSeoImage($existing, $metaImage, $fallbackImage),
                'updated_at' => now(),
            ]
        );

        CacheGroupObserver::forgetGroupsOf(model: $model::class);
    }

    protected function deleteSeoMetaInfo(array|int|string $ids): void
    {
        $this->seoMetaInfo()->newQuery()
            ->where('seoable_type', $this->model::class)
            ->whereIn('seoable_id', (array) $ids)
            ->delete();

        CacheGroupObserver::forgetGroupsOf(model: $this->model::class);
    }

    private function resolveSeoImage(?Model $existing, ?UploadedFile $metaImage, ?UploadedFile $fallbackImage): ?string
    {
        if ($metaImage !== null) {
            return $existing
                ? $this->replaceImage(self::SEO_IMAGE_DIRECTORY, $existing->image, 'png', $metaImage)
                : $this->upload(dir: self::SEO_IMAGE_DIRECTORY, format: 'webp', image: $metaImage);
        }

        if ($fallbackImage !== null) {
            return $this->upload(dir: self::SEO_IMAGE_DIRECTORY, format: 'webp', image: $fallbackImage);
        }

        return $existing?->image;
    }

    private function translation(): Translation
    {
        return $this->translation ??= new Translation;
    }

    private function seoMetaInfo(): SeoMetaInfo
    {
        return $this->seoMetaInfo ??= new SeoMetaInfo;
    }
}
