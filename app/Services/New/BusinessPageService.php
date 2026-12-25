<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Models\BusinessPage;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\GeneratesUniqueSlug;
use App\Utils\ImageManager;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

class BusinessPageService extends BaseService
{
    use GeneratesUniqueSlug;

    public const SORT_DEFAULT_FIRST = 'default-first';

    public const TYPE_DEFAULT = 'default';

    public const TYPE_PAGES = 'pages';

    public const MAX_PAGES = 17;

    public const DEFAULT_PAGE_SLUGS = [
        'about-us',
        'terms-and-conditions',
        'privacy-policy',
        'refund-policy',
        'return-policy',
        'cancellation-policy',
        'shipping-policy',
    ];

    public const ALWAYS_ACTIVE_PAGE_SLUGS = ['terms-and-conditions', 'about-us', 'privacy-policy'];

    private const IMAGE_DIRECTORY = 'business-pages/';

    private const BANNER_FILE_TYPE = 'banner';

    private const INDEXABLE_CHUNK_SIZE = 1000;

    private const CACHED_RELATIONS = ['banner'];

    private const CACHED_COLUMNS = ['slug', 'status', 'default_status'];

    private const ALL_CACHE_KEY = 'business-pages.all';

    public function __construct(BusinessPage $businessPage)
    {
        parent::__construct($businessPage);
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
        if ($dataLimit === 'all' && empty($searchValue) && $withCount === [] && $sortBy === null && $this->isCachedPageLookup(params: $filters, relations: $relations)) {
            return $this->filterCachedPages(params: $filters);
        }

        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where('title', 'like', "%{$searchValue}%"));

        match ($sortBy) {
            self::SORT_DEFAULT_FIRST => $query->orderByDesc('default_status'),
            default => $query->latest(),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function getIndexableSlugs(): LazyCollection
    {
        return $this->query()
            ->select(['id', 'slug', 'updated_at'])
            ->where('status', 1)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->lazyById(self::INDEXABLE_CHUNK_SIZE);
    }

    public function find(mixed $id, array $relations = ['banner']): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        if (is_string($params['slug'] ?? null) && $this->isCachedPageLookup(params: $params, relations: $relations)) {
            return $this->filterCachedPages(params: $params)->sortBy('id')->first();
        }

        return $this->query()->with($relations)->where($params)->first();
    }

    public function getCachedList(): Collection
    {
        return AppCache::remember(
            group: CacheGroup::CONTENT,
            key: self::ALL_CACHE_KEY,
            params: ['locale' => getDefaultLanguage()],
            build: fn (): Collection => $this->query()
                ->with(self::CACHED_RELATIONS)
                ->latest()
                ->get(),
        );
    }

    private function filterCachedPages(array $params): Collection
    {
        return $this->getCachedList()
            ->filter(function (Model $page) use ($params): bool {
                foreach ($params as $column => $value) {
                    if (strcasecmp((string) $page->getAttribute($column), (string) (is_bool($value) ? (int) $value : $value)) !== 0) {
                        return false;
                    }
                }

                return true;
            })
            ->values();
    }

    private function isCachedPageLookup(array $params, array $relations): bool
    {
        if (array_diff($relations, self::CACHED_RELATIONS) !== [] || array_diff(array_keys($params), self::CACHED_COLUMNS) !== []) {
            return false;
        }

        foreach ($params as $value) {
            if (! is_scalar($value)) {
                return false;
            }
        }

        return true;
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data, ?UploadedFile $banner = null): ?Model
    {
        return DB::transaction(function () use ($data, $banner): Model {
            $record = $this->query()->create([
                'title' => $data['title'],
                'slug' => $this->uniqueSlug(base: slugFromText(text: $data['title'], fallback: 'page'), query: $this->model->newQuery()),
                'description' => $data['description'],
                'status' => (int) ($data['status'] ?? 0),
            ]);

            if ($banner !== null) {
                $this->syncBanner(page: $record, banner: $banner);
            }

            return $record;
        });
    }

    public function update(mixed $id, array $data, ?UploadedFile $banner = null): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        return DB::transaction(function () use ($record, $data, $banner): Model {
            $record->update([
                'title' => $data['title'],
                'slug' => $this->resolveSlug(page: $record, data: $data),
                'description' => $data['description'],
                'status' => in_array($data['slug'] ?? null, self::ALWAYS_ACTIVE_PAGE_SLUGS, true) ? 1 : (int) ($data['status'] ?? 0),
            ]);

            if ($banner !== null) {
                $this->syncBanner(page: $record, banner: $banner);
            }

            return $record->refresh();
        });
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        $record = $this->query()->find($id);

        return $record !== null && $record->update(['status' => (int) $status]);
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
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $record->delete();
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function deleteBanner(mixed $id): bool
    {
        $record = $this->find(id: $id);
        $fileName = $record?->banner?->file_name;

        if (empty($fileName)) {
            return false;
        }

        if (empty(ImageManager::delete(self::IMAGE_DIRECTORY.$fileName)['success'])) {
            return false;
        }

        $record->banner()->update(['file_name' => '']);
        $record->touch();

        return true;
    }

    public function repairSlugs(): int
    {
        return $this->repairEmptyAndDuplicateSlugs(query: $this->model->newQuery(), textColumn: 'title', fallback: 'page');
    }

    private function resolveSlug(Model $page, array $data): string
    {
        if (in_array($page->slug, self::ALWAYS_ACTIVE_PAGE_SLUGS, true)) {
            return $page->slug;
        }

        $postedSlug = $data['slug'] ?? null;

        if (in_array($postedSlug, self::DEFAULT_PAGE_SLUGS, true)) {
            return Str::slug($postedSlug);
        }

        if ($data['title'] === $page->getRawOriginal('title') && ! empty($page->slug)) {
            return $page->slug;
        }

        return $this->uniqueSlug(base: slugFromText(text: $data['title'], fallback: 'page'), query: $this->model->newQuery(), ignoreId: $page->id);
    }

    private function syncBanner(Model $page, UploadedFile $banner): void
    {
        $storedName = (string) ($page->banner?->file_name ?? '');

        $page->banner()->updateOrCreate(
            ['file_type' => self::BANNER_FILE_TYPE],
            [
                'file_name' => $storedName === ''
                    ? ImageManager::upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $banner)
                    : ImageManager::update(dir: self::IMAGE_DIRECTORY, old_image: $storedName, format: 'webp', image: $banner),
                'storage_disk' => $this->storageDisk(),
            ],
        );
    }
}
