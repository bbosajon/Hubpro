<?php

namespace App\Http\Controllers\RestAPI\v6;

use App\Http\Controllers\Controller;
use App\Library\CappedTotalPaginator;
use App\Traits\ApiResponseTrait;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as ListPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

abstract class BaseApiController extends Controller
{
    use ApiResponseTrait;

    protected const LIST_DEFAULT_LIMIT = 10;

    protected const LIST_DEFAULT_OFFSET = 1;

    protected const LIST_LIMIT_ALL = 'all';

    public const LIST_MAX_LIMIT = 100;

    /** @return array{limit: int, offset: int} */
    protected function listArgs(Request $request, int $defaultLimit = self::LIST_DEFAULT_LIMIT, int $maxLimit = self::LIST_MAX_LIMIT): array
    {
        $limit = $this->positiveInt(value: $request->query('limit'), fallback: $defaultLimit);

        return [
            'limit' => min($limit, $maxLimit),
            'offset' => $this->positiveInt(value: $request->query('offset'), fallback: self::LIST_DEFAULT_OFFSET),
        ];
    }

    /** @return array{limit: int|string, offset: int} */
    protected function listArgsAllowingAll(Request $request, int $defaultLimit = self::LIST_DEFAULT_LIMIT): array
    {
        $args = $this->listArgs(request: $request, defaultLimit: $defaultLimit);

        if ($request->query('limit') === self::LIST_LIMIT_ALL) {
            $args['limit'] = self::LIST_LIMIT_ALL;
        }

        return $args;
    }

    private function positiveInt(mixed $value, int $fallback): int
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: $fallback;
    }

    protected function paramsFormatter(array $params): array
    {
        return array_filter($params, static fn ($value) => $value !== null && $value !== '');
    }

    protected function paginateCachedList(Collection $items, int|string $limit, int $page): Collection|LengthAwarePaginator
    {
        if ($limit === self::LIST_LIMIT_ALL) {
            return $items;
        }

        return new ListPaginator(
            items: $items->forPage($page, (int) $limit)->values(),
            total: $items->count(),
            perPage: (int) $limit,
            currentPage: $page,
            options: ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
    }

    protected function isTotalCapped(mixed $collection): bool
    {
        return $collection instanceof CappedTotalPaginator && $collection->isTotalCapped();
    }

    protected function paginateFormatter(mixed $collection): ?array
    {
        if (! $collection instanceof LengthAwarePaginator) {
            return null;
        }

        return [
            'current_page' => $collection->currentPage(),
            'last_page' => $collection->lastPage(),
            'per_page' => (int) $collection->perPage(),
            'total' => $collection->total(),
            'from' => $collection->firstItem(),
            'to' => $collection->lastItem(),
        ];
    }
}
