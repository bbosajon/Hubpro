<?php

namespace App\Builder;

use App\Models\Category;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use Modules\Builder\app\Contracts\CategoryProvider as CategoryProviderContract;
use Modules\Builder\app\Contracts\ItemProvider as ItemProviderContract;
use Modules\Builder\app\ValueObjects\Storefront\CategoryDTO;
use Modules\Builder\app\ValueObjects\StorefrontScope;

class CategoryProvider implements CategoryProviderContract
{
    public function __construct(
        private readonly ItemProviderContract $itemProvider,
        private readonly CategoryService $categoryService,
        private readonly ProductRetailService $productService,
    ) {}

    public function forScope(?StorefrontScope $scope): array
    {
        $categories = $this->categoryService->getTopLevelListWithChildren();

        $childIds = $this->categoryService->getIds(filters: ['parent_id' => $categories->pluck('id')->all()]);

        $countableIds = $categories->pluck('id')
            ->merge($childIds)
            ->unique()
            ->values()
            ->all();

        $directCounts = $this->categoryProductCounts($scope, $countableIds);

        return $categories->map(function (Category $category) use ($directCounts) {
            $children = $category->childes
                ->map(fn (Category $child) => new CategoryDTO(
                    id: (int) $child->id,
                    name: (string) $child->name,
                    slug: $child->slug,
                    image: null,
                    itemCount: (int) ($directCounts[$child->id] ?? 0),
                ))
                ->filter(fn (CategoryDTO $child) => $child->itemCount > 0)
                ->values()
                ->all();

            return new CategoryDTO(
                id: (int) $category->id,
                name: (string) $category->name,
                slug: $category->slug,
                image: getStorageImages(path: $category->icon_full_url ?? null, type: 'category'),
                itemCount: (int) ($directCounts[$category->id] ?? 0),
                children: $children,
            );
        })
            ->filter(fn (CategoryDTO $dto) => $dto->itemCount > 0)
            ->map(fn (CategoryDTO $dto) => $dto->toArray())
            ->values()
            ->all();
    }

    public function normalizeActiveCategoryIds(array $categoryIds = [], mixed $categoryId = null): array
    {
        return collect($categoryIds)
            ->when($categoryId !== null && $categoryId !== '', fn ($collection) => $collection->push($categoryId))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function resolveActiveCategory(array $categories, array $activeCategoryIds): ?array
    {
        return collect($categories)
            ->map(fn (array $category) => [...$category, 'children' => $category['children'] ?? []])
            ->flatMap(fn (array $category) => collect([$category])->merge($category['children']))
            ->first(fn (array $category) => \in_array((int) $category['id'], $activeCategoryIds, true));
    }

    public function categoryProducts(
        ?StorefrontScope $scope,
        array $categoryIds = [],
        int $limit = 12,
        int $offset = 1,
        string $type = 'all',
    ): array {
        $limit = \max(1, \min($limit, 100));
        $offset = \max(1, $offset);

        return $this->itemProvider->listing(
            $scope,
            ['categoryIds' => $categoryIds, 'type' => $type, 'sort' => ProductRetailService::BUILDER_SORT_RATING],
            $limit,
            $offset,
        );
    }

    public function search(?StorefrontScope $scope, ?string $query, int $limit = 30): array
    {
        $query = \trim((string) $query);
        $limit = \max(1, \min($limit, 100));

        return $this->categoryService->getTopLevelListBySearch(searchValue: $query, dataLimit: $limit)
            ->map(fn (Category $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug ?? null,
                'image' => getStorageImages(path: $category->icon_full_url ?? null, type: 'category'),
            ])
            ->values()
            ->all();
    }

    public function translatedNamesByIds(array $ids): array
    {
        $ids = collect($ids)->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->all();
        if ($ids === []) {
            return [];
        }

        return $this->categoryService->getList(
            dataLimit: 'all',
            filters: ['id' => array_values($ids)],
            sortBy: CategoryService::SORT_OLDEST_ID,
            position: null,
        )
            ->mapWithKeys(fn (Category $category) => [(int) $category->id => (string) $category->name])
            ->all();
    }

    public function findIdBySlug(?StorefrontScope $scope, string $slug): ?int
    {
        $slug = \trim($slug);
        if ($slug === '') {
            return null;
        }

        $id = $this->categoryService->getIds(filters: ['slug' => $slug])[0] ?? null;

        return $id ? (int) $id : null;
    }

    /** @return array<int, int> */
    private function categoryProductCounts(?StorefrontScope $scope, array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        if ($scope === null) {
            return $this->productService->getBuilderStorefrontCategoryCounts(categoryIds: $categoryIds);
        }

        return $this->productService->getBuilderStorefrontCategoryCounts(
            categoryIds: $categoryIds,
            addedBy: $scope->tenantId ? ProductRetailService::ADDED_BY_SELLER : ProductRetailService::ADDED_BY_ADMIN,
            sellerId: $scope->tenantId ?: null,
        );
    }
}
