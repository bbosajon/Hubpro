<?php

namespace App\Services\New;

use App\Models\Translation;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class TranslationService extends BaseService
{
    public function __construct(Translation $translation)
    {
        parent::__construct($translation);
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
            ->when($searchValue, fn (Builder $builder) => $builder->where('value', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%'))
            ->orderBy('id');

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function getValuesByRecord(string $translationableType, array $translationableIds, array $keys): array
    {
        if ($translationableIds === [] || $keys === []) {
            return [];
        }

        $values = [];

        $this->query()
            ->where('translationable_type', $translationableType)
            ->whereIn('translationable_id', $translationableIds)
            ->whereIn('key', $keys)
            ->get(['translationable_id', 'value'])
            ->each(function (Translation $translation) use (&$values): void {
                $values[$translation->translationable_id][] = (string) $translation->value;
            });

        return $values;
    }
}
