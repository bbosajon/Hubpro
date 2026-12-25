<?php

namespace Modules\Blog\app\Services\AdvancedSearch;

use App\Contracts\AdvancedSearchValueResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Modules\Blog\app\Services\New\BlogService;

class BlogValueResolver implements AdvancedSearchValueResolver
{
    public function __construct(private readonly BlogService $blogService) {}

    public function resolveValues(Collection $models): array
    {
        $translations = $this->blogService->getPublishedTranslationValues(
            ids: $models->map(fn (Model $blog): mixed => $blog->getKey())->all(),
        );

        return array_map(fn (array $values): array => [self::SEARCH => $values], $translations);
    }
}
