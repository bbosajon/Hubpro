<?php

namespace App\Traits;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

trait AnalyticsFigureCacheTrait
{
    private const FIGURE_CACHE_KEY_PREFIX = 'analytics.figures.';

    private const FIGURE_CACHE_DATE_FORMAT = 'Y-m-d H:i:s.u';

    private const FIGURE_CACHE_REQUEST_PAGE = 'request_page';

    protected function rememberLatestFigures(string $figure, array $arguments, Closure $build, ?int $sellerId = null, array $alsoReading = [], string $adminGroup = CacheGroup::REPORTS): mixed
    {
        return AppCache::rememberLatest(
            group: array_values(array_unique([CacheGroup::reportsFor(vendorId: $sellerId, adminGroup: $adminGroup), ...$alsoReading])),
            key: self::FIGURE_CACHE_KEY_PREFIX.class_basename(static::class).'.'.$figure,
            params: $this->figureCacheParams(arguments: $arguments),
            build: $build,
        );
    }

    protected function rememberFigures(string $figure, array $arguments, Closure $build, ?int $sellerId = null, array $alsoReading = [], string $adminGroup = CacheGroup::REPORTS): mixed
    {
        return AppCache::rememberStale(
            group: array_values(array_unique([CacheGroup::reportsFor(vendorId: $sellerId, adminGroup: $adminGroup), ...$alsoReading])),
            key: self::FIGURE_CACHE_KEY_PREFIX.class_basename(static::class).'.'.$figure,
            params: $this->figureCacheParams(arguments: $arguments),
            build: $build,
        );
    }

    protected function rememberFigurePage(string $figure, array $arguments, Closure $build, ?int $sellerId = null, array $alsoReading = [], string $adminGroup = CacheGroup::REPORTS): LengthAwarePaginatorContract
    {
        $page = $this->rememberFigures(
            figure: $figure,
            arguments: [...$arguments, self::FIGURE_CACHE_REQUEST_PAGE => Paginator::resolveCurrentPage()],
            build: function () use ($build): array {
                $paginator = $build();

                return ['items' => $paginator->items(), 'total' => $paginator->total(), 'per_page' => $paginator->perPage(), 'current_page' => $paginator->currentPage(), 'page_name' => $paginator->getPageName()];
            },
            sellerId: $sellerId,
            alsoReading: $alsoReading,
            adminGroup: $adminGroup,
        );

        return new LengthAwarePaginator(
            items: $page['items'],
            total: $page['total'],
            perPage: $page['per_page'],
            currentPage: $page['current_page'],
            options: ['path' => Paginator::resolveCurrentPath(), 'pageName' => $page['page_name']],
        );
    }

    private function figureCacheParams(array $arguments): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            $value instanceof CarbonInterface => $value->format(self::FIGURE_CACHE_DATE_FORMAT),
            is_array($value) => $this->figureCacheParams(arguments: $value),
            default => $value,
        }, $arguments);
    }
}
