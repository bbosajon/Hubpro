<?php

namespace Modules\Blog\app\Services\AdvancedSearch;

use App\Contracts\AdvancedSearchValueResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Modules\Blog\app\Services\New\BlogCategoryService;

class BlogCategoryValueResolver implements AdvancedSearchValueResolver
{
    public function __construct(private readonly BlogCategoryService $blogCategoryService) {}

    public function resolveValues(Collection $models): array
    {
        $translations = $this->blogCategoryService->getPublishedTranslationValues(
            ids: $models->map(fn (Model $category): mixed => $category->getKey())->all(),
        );

        return array_map(fn (array $values): array => [self::SEARCH => $values], $translations);
    }
}
