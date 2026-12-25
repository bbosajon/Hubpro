<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Models\Tag;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class TagService extends BaseService
{
    public const SORT_LATEST = 'latest';

    public const SORT_POPULAR = 'popular';

    private const POPULAR_LIST_CACHE_KEY = 'tags.popular';

    public function __construct(Tag $tag)
    {
        parent::__construct($tag);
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
            ->when($searchValue, fn (Builder $builder) => $builder->where('tag', 'like', "%{$searchValue}%"));

        match ($sortBy) {
            self::SORT_POPULAR => $query->orderByDesc('visit_count'),
            default => $query->latest(),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function getCachedPopularList(int $limit): Collection
    {
        $limit = max(1, $limit);

        return AppCache::remember(
            group: [CacheGroup::TAXONOMY, CacheGroup::PRODUCTS],
            key: self::POPULAR_LIST_CACHE_KEY,
            params: ['scope' => static::class, 'limit' => $limit],
            build: fn (): Collection => $this->getList(dataLimit: $limit, page: 1, sortBy: self::SORT_POPULAR)->getCollection(),
        );
    }
}
