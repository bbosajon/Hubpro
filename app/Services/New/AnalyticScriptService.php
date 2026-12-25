<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Models\AnalyticScript;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class AnalyticScriptService extends BaseService
{
    public const SORT_LATEST = 'latest';

    public const SORT_NAME_ASC = 'a-z';

    public const STATUS_ACTIVE = 1;

    private const ACTIVE_LIST_CACHE_KEY = 'analytic-scripts.active';

    public function __construct(AnalyticScript $analyticScript)
    {
        parent::__construct($analyticScript);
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
                $inner->where('name', 'like', "%{$searchValue}%")
                    ->orWhere('type', 'like', "%{$searchValue}%");
            }))
            ->when($sortBy === self::SORT_LATEST, fn (Builder $builder) => $builder->latest())
            ->when($sortBy === self::SORT_NAME_ASC, fn (Builder $builder) => $builder->orderBy('name'));

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)->appends(['searchValue' => $searchValue]);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data);
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update($data);

        return $record->refresh();
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        $updated = (bool) $this->query()->where('id', $id)->update(['is_active' => $status]);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $updated;
    }

    public function updateWhere(array $params, array $data): int
    {
        $updated = $this->query()->where($params)->update($data);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $updated;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $updated = (bool) $this->query()->updateOrInsert($params, $data + ['updated_at' => now()]);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $updated;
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

    public function findByType(string $type, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where('type', $type)->first();
    }

    public function getCachedActiveList(): Collection
    {
        return AppCache::remember(
            group: CacheGroup::SETTINGS,
            key: self::ACTIVE_LIST_CACHE_KEY,
            build: fn () => $this->query()->where('is_active', self::STATUS_ACTIVE)->get(),
        );
    }
}
