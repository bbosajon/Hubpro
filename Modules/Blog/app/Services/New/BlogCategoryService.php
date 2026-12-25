<?php

namespace Modules\Blog\app\Services\New;

use App\Enums\CacheGroup;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\GeneratesUniqueSlug;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Models\BlogTranslation;

class BlogCategoryService extends BaseService
{
    use GeneratesUniqueSlug;

    public const SORT_LATEST = 'latest';

    public const SORT_RECENTLY_UPDATED = 'recently-updated';

    private const SLUG_SUFFIX_LENGTH = 6;

    private const TRANSLATED_FIELD = 'name';

    private const PUBLISHED_TRANSLATION = 0;

    private const SIDEBAR_LIST_CACHE_KEY = 'blog-categories.sidebar';

    public function __construct(BlogCategory $blogCategory)
    {
        parent::__construct($blogCategory);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('name', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')
                    ->orWhereIn('id', $this->translatedIds(searchValue: $searchValue));
            }));

        match ($sortBy) {
            self::SORT_LATEST => $query->latest('id'),
            default => $query->latest('updated_at'),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function find(mixed $id, array $relations = ['translations']): ?Model
    {
        return $this->query()->withoutGlobalScopes()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = ['translations']): ?Model
    {
        return $this->query()->withoutGlobalScopes()->with($relations)->where($params)->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        return DB::transaction(function () use ($data): Model {
            $record = $this->query()->create([
                'name' => $this->defaultName($data),
                'slug' => $this->slug($data),
                'status' => 1,
                'click_count' => 0,
            ]);

            $this->syncBlogTranslations($record->id, $data);

            return $record;
        });
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->withoutGlobalScopes()->find($id);

        if ($record === null) {
            return null;
        }

        return DB::transaction(function () use ($record, $data): Model {
            $name = $this->defaultName($data);

            $record->update([
                'name' => $name,
                'slug' => $name === $record->getRawOriginal('name') && ! empty($record->slug) ? $record->slug : $this->slug(data: $data, ignoreId: $record->id),
            ]);

            $this->syncBlogTranslations($record->id, $data);

            AppCache::forgetGroup(CacheGroup::CONTENT);

            return $record->refresh();
        });
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        $isUpdated = (bool) $this->query()->where('id', $id)->update(['status' => $status]);

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $isUpdated;
    }

    public function updateWhere(array $params, array $data): int
    {
        $updatedCount = $this->query()->where($params)->update($data);

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $updatedCount;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $isWritten = (bool) $this->query()->updateOrInsert($params, $data);

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $isWritten;
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->withoutGlobalScopes()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) DB::transaction(function () use ($record): bool {
            $this->blogTranslationQuery()
                ->where('translation_id', $record->id)
                ->delete();

            return (bool) $record->delete();
        });
    }

    public function exists(array $params): bool
    {
        return $this->query()->withoutGlobalScopes()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    /** @return array<int, array{locale: string, value: string}> */
    public function getLanguageValues(Model $category): array
    {
        $values = [];
        foreach (getContentLanguages() as $locale) {
            $values[] = [
                'locale' => $locale,
                'value' => getLocaleFieldValue(
                    translations: $category->translations,
                    locale: $locale,
                    field: self::TRANSLATED_FIELD,
                    baseValue: $category->getRawOriginal(self::TRANSLATED_FIELD),
                ),
            ];
        }

        return $values;
    }

    public function repairSlugs(): int
    {
        $repairedCount = $this->repairEmptyAndDuplicateSlugs(query: $this->model->newQuery()->withoutGlobalScopes(), textColumn: 'name', fallback: 'blog-category');

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $repairedCount;
    }

    public function getOptions(): array
    {
        $locale = getDefaultLanguage();
        $categories = $this->query()->withoutGlobalScopes()->with('translations')->get();

        $options = [];
        foreach ($categories as $category) {
            $translated = $category->translations
                ->firstWhere(fn ($translation) => $translation->key === self::TRANSLATED_FIELD && $translation->locale === $locale);

            $options[$category->id] = $translated?->value ?: $category->name;
        }

        return $options;
    }

    public function nameExists(string $name, mixed $exceptId = null, ?string $locale = null): bool
    {
        $locale ??= getSystemDefaultLanguage();

        $isTranslationTaken = $this->blogTranslationQuery()
            ->where('locale', $locale)
            ->where('key', self::TRANSLATED_FIELD)
            ->where('value', $name)
            ->when($exceptId, fn (Builder $builder) => $builder->where('translation_id', '!=', $exceptId))
            ->exists();

        if ($isTranslationTaken || $locale !== getSystemDefaultLanguage()) {
            return $isTranslationTaken;
        }

        return $this->query()->withoutGlobalScopes()
            ->where('name', $name)
            ->when($exceptId, fn (Builder $builder) => $builder->whereKeyNot($exceptId))
            ->exists();
    }

    public function getCachedSidebarList(): Collection
    {
        return AppCache::remember(
            group: [CacheGroup::CONTENT, CacheGroup::SETTINGS],
            key: self::SIDEBAR_LIST_CACHE_KEY,
            params: ['locale' => getDefaultLanguage()],
            build: function (): Collection {
                $query = $this->query()->active()->orderBy('click_count', 'desc');

                $categoryPriority = getWebConfig(name: 'blog_category_list_priority');

                if ($categoryPriority && ($categoryPriority['custom_sorting_status'] == 1)) {
                    $query = $this->applySidebarPrioritySort(query: $query, sortBy: $categoryPriority['sort_by']);
                } else {
                    $query = $query->orderBy('id', 'desc');
                }

                return $query->get();
            },
        );
    }

    protected function applySidebarPrioritySort(Builder $query, ?string $sortBy): Builder
    {
        return match ($sortBy) {
            'most_clicked' => $query->reorder()->orderByDesc('click_count')->orderBy('id'),
            'a_to_z' => $query->reorder()->orderByRaw($this->translatedNameSortSql().' asc', $this->translatedNameSortBindings())->orderBy('id'),
            'z_to_a' => $query->reorder()->orderByRaw($this->translatedNameSortSql().' desc', $this->translatedNameSortBindings())->orderBy('id'),
            default => $query,
        };
    }

    private function translatedNameSortSql(): string
    {
        return 'COALESCE((SELECT bt.value FROM blog_translations bt WHERE bt.translation_type = ? AND bt.translation_id = blog_categories.id AND bt.`key` = ? AND bt.locale = ? ORDER BY bt.id LIMIT 1), blog_categories.name)';
    }

    /** @return array<int, string> */
    private function translatedNameSortBindings(): array
    {
        return [$this->model->getMorphClass(), self::TRANSLATED_FIELD, getDefaultLanguage()];
    }

    private function defaultName(array $data): string
    {
        return $data[self::TRANSLATED_FIELD][getSystemDefaultLanguage()] ?? reset($data[self::TRANSLATED_FIELD]);
    }

    private function slug(array $data, ?int $ignoreId = null): string
    {
        return $this->uniqueRandomSuffixSlug(text: $this->defaultName($data), fallback: 'blog-category', query: $this->model->newQuery()->withoutGlobalScopes(), ignoreId: $ignoreId, suffixLength: self::SLUG_SUFFIX_LENGTH);
    }

    private function syncBlogTranslations(mixed $id, array $data): void
    {
        foreach ($data[self::TRANSLATED_FIELD] ?? [] as $locale => $value) {
            if ($value === null) {
                continue;
            }

            $this->blogTranslationQuery()->updateOrInsert(
                [
                    'translation_type' => $this->model::class,
                    'translation_id' => $id,
                    'locale' => $locale,
                    'key' => self::TRANSLATED_FIELD,
                ],
                ['value' => $value]
            );
        }
    }

    public function getPublishedTranslationValues(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $values = [];

        foreach ($this->blogTranslationQuery()
            ->whereIn('translation_id', $ids)
            ->where('key', self::TRANSLATED_FIELD)
            ->where('is_draft', self::PUBLISHED_TRANSLATION)
            ->get(['translation_id', 'value']) as $translation) {
            $values[(int) $translation->translation_id][] = (string) $translation->value;
        }

        return $values;
    }

    private function blogTranslationQuery(): Builder
    {
        return (new BlogTranslation)->newQuery()->where('translation_type', $this->model::class);
    }

    protected function translatedIds(string $searchValue, string $key = self::TRANSLATED_FIELD): array
    {
        return $this->blogTranslationQuery()
            ->where('key', $key)
            ->where('value', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')
            ->pluck('translation_id')
            ->toArray();
    }
}
