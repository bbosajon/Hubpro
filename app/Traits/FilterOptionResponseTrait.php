<?php

namespace App\Traits;

use App\Enums\StorefrontFilterOption;
use App\Http\Requests\Customer\Product\FilterOptionRequest;
use App\View\Composers\Web\ProductFilterSidebarComposer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

trait FilterOptionResponseTrait
{
    /**
     * @param  array{depth: int, children: Collection}|null  $branch
     */
    protected function getCategoryChildrenResponse(FilterOptionRequest $request, ?array $branch): JsonResponse
    {
        abort_if($branch === null, 404);

        $depth = $branch['depth'];
        $countKey = StorefrontFilterOption::LEVEL_COUNT_KEYS[$depth] ?? StorefrontFilterOption::LEVEL_COUNT_KEYS[0];

        return $this->listFragmentResponse(payload: [
            'type' => StorefrontFilterOption::CATEGORIES,
            'depth' => $depth,
            'html' => view(themeViewName(key: StorefrontFilterOption::CATEGORY_CHILDREN_VIEW_KEY), [
                'categoryNodes' => $branch['children'],
                'categoryDepth' => $depth,
                ProductFilterSidebarComposer::DATA_LINK_CONTEXT => $request->linkContext(),
            ])->render(),
            'items' => $branch['children']->map(fn ($node): array => [
                'id' => (int) $node['id'],
                'name' => $node['name'],
                'count' => (int) ($node[$countKey] ?? 0),
                'has_children' => (int) ($node['child_count'] ?? 0) > 0,
            ])->values()->all(),
        ]);
    }

    protected function getFilterOptionResponse(FilterOptionRequest $request, Collection $rows): JsonResponse
    {
        $type = (string) $request[FilterOptionRequest::INPUT_TYPE];
        $countKey = StorefrontFilterOption::OPTION_COUNT_KEYS[$type];
        $matched = $this->getMatchingFilterOptions(rows: $rows, search: $request->searchValue(), countKey: $countKey);
        $offset = $request->offset();
        $page = $matched->slice($offset, StorefrontFilterOption::PAGE_SIZE)->values();
        $nextOffset = $offset + $page->count();

        return $this->listFragmentResponse(payload: [
            'type' => $type,
            'html' => view(themeViewName(key: StorefrontFilterOption::OPTION_VIEW_KEYS[$type]), [
                'optionType' => $type,
                'optionRows' => $page,
                ProductFilterSidebarComposer::DATA_LINK_CONTEXT => $request->linkContext(),
            ])->render(),
            'items' => $page->map(fn ($row): array => [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'count' => (int) ($row[$countKey] ?? 0),
            ])->all(),
            'total' => $matched->count(),
            'next_offset' => $nextOffset,
            'has_more' => $nextOffset < $matched->count(),
        ]);
    }

    private function getMatchingFilterOptions(Collection $rows, string $search, string $countKey): Collection
    {
        if ($search === '') {
            return $rows->values();
        }

        return $rows->filter(fn ($row): bool => str_contains(mb_strtolower((string) $row['name']), $search)
            || str_contains((string) ($row[$countKey] ?? ''), $search))->values();
    }
}
