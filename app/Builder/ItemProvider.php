<?php

namespace App\Builder;

use App\Builder\Resources\ItemCardResource;
use App\Builder\Resources\ItemDetailResource;
use App\Builder\Support\CardContext;
use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductViewService;
use App\Services\New\ReviewService;
use App\Services\New\WishlistService;
use App\Utils\Helpers;
use Modules\Builder\app\Contracts\ItemProvider as ItemProviderContract;
use Modules\Builder\app\Services\StorefrontContext;
use Modules\Builder\app\ValueObjects\StorefrontScope;

class ItemProvider implements ItemProviderContract
{
    private ?int $currentViewedItemId = null;

    public function __construct(
        private readonly CategoryService $categoryService,
        private readonly ProductRetailService $productService,
        private readonly ProductViewService $productViewService,
        private readonly ReviewService $reviewService,
        private readonly WishlistService $wishlistService,
    ) {}

    public function search(?StorefrontScope $scope, ?string $query, int $limit = 20): array
    {
        return $this->listing(
            $scope,
            ['search' => \trim((string) $query), 'sort' => ProductRetailService::BUILDER_SORT_RATING],
            \max(1, \min($limit, 50)),
            1,
        )['products'];
    }

    public function discounted(?StorefrontScope $scope, int $limit = 12): array
    {
        return $this->listing(
            $scope,
            ['discounted' => true, 'sort' => ProductRetailService::BUILDER_SORT_PRICE_HIGH_LOW],
            $limit,
            1,
        )['products'];
    }

    public function recent(?StorefrontScope $scope, int $limit = 10): array
    {
        $limit = \max(1, \min($limit, 100));
        $customerId = $this->resolveUserId();

        $excludeId = $this->currentViewedItemId;

        $owner = $this->scopeOwner($scope);
        if ($scope === null && $excludeId) {
            $viewed = $this->productService->find(id: $excludeId);
            if ($viewed) {
                $owner = [
                    'addedBy' => $viewed->added_by,
                    'sellerId' => $viewed->added_by === ProductRetailService::ADDED_BY_SELLER ? (int) $viewed->user_id : null,
                ];
            }
        }

        if ($customerId) {
            $viewedIds = $this->productViewService->getRecentlyViewedProductIds(
                customerId: $customerId,
                excludeProductId: $excludeId,
                dataLimit: $limit * 3,
            );

            if ($viewedIds !== []) {
                $products = $this->productService->getBuilderStorefrontListByIds(...$owner, ids: $viewedIds)
                    ->sortBy(fn (Product $product) => \array_search((int) $product->id, $viewedIds, true))
                    ->values()
                    ->take($limit);

                if ($products->isNotEmpty()) {
                    return ItemCardResource::fromCollection($products->all(), $this->cardContext());
                }
            }
        }

        $products = $this->productService->getBuilderStorefrontLatestList(...$owner, dataLimit: $limit, excludeId: $excludeId);

        return ItemCardResource::fromCollection($products->all(), $this->cardContext());
    }

    public function topSelling(?StorefrontScope $scope, int $limit = 8): array
    {
        $limit = \max(1, \min($limit, 50));

        $products = $this->productService->getBuilderStorefrontTopSellingList(...$this->scopeOwner($scope), dataLimit: $limit);

        return ItemCardResource::fromCollection($products->all(), $this->cardContext());
    }

    public function listing(?StorefrontScope $scope, array $filters = [], int $limit = 12, int $offset = 1): array
    {
        $limit = \max(1, \min($limit, 100));
        $offset = \max(1, $offset);

        $categoryIds = collect($filters['categoryIds'] ?? [])
            ->filter(fn ($id) => \is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $search = \trim((string) ($filters['search'] ?? ''));
        $searchWords = $search === '' ? [] : (\preg_split('/\s+/', $search) ?: []);
        $priceMin = $filters['priceMin'] ?? null;
        $priceMax = $filters['priceMax'] ?? null;
        $rating = $filters['rating'] ?? null;
        $excludeItemId = $filters['excludeItemId'] ?? null;

        $paginator = $this->productService->getBuilderStorefrontList(
            ...$this->scopeOwner($scope),
            dataLimit: $limit,
            page: $offset,
            sortBy: (string) ($filters['sort'] ?? ProductRetailService::BUILDER_SORT_PRICE_HIGH_LOW),
            categoryIds: $categoryIds,
            searchWords: $searchWords,
            searchCategoryIds: $searchWords === [] ? [] : $this->categoryIdsMatchingSearch($searchWords),
            minPrice: \is_numeric($priceMin) ? (float) Helpers::convert_currency_to_usd((float) $priceMin) : null,
            maxPrice: \is_numeric($priceMax) && (float) $priceMax >= 0 ? (float) Helpers::convert_currency_to_usd((float) $priceMax) : null,
            minRating: \is_numeric($rating) ? (float) $rating : null,
            excludeId: \is_numeric($excludeItemId) ? (int) $excludeItemId : null,
            isDiscountedOnly: ($filters['discounted'] ?? false) === true,
        );

        return [
            'total_size' => $paginator->total(),
            'limit' => $limit,
            'offset' => $offset,
            'products' => ItemCardResource::fromCollection($paginator->items(), $this->cardContext()),
            'categories' => $this->resultCategories($scope, $paginator->items()),
        ];
    }

    public function wishlist(?StorefrontScope $scope, int $limit = 12, int $offset = 1): array
    {
        $limit = \max(1, \min($limit, 100));
        $offset = \max(1, $offset);
        $customerId = $this->resolveUserId();

        if (! $customerId) {
            return ['total_size' => 0, 'limit' => $limit, 'offset' => $offset, 'products' => [], 'categories' => []];
        }

        $paginator = $this->productService->getBuilderStorefrontWishlist(
            ...$this->scopeOwner($scope),
            customerId: $customerId,
            dataLimit: $limit,
            page: $offset,
        );

        return [
            'total_size' => $paginator->total(),
            'limit' => $limit,
            'offset' => $offset,
            'products' => ItemCardResource::fromCollection($paginator->items(), $this->cardContext()),
            'categories' => $this->resultCategories($scope, $paginator->items()),
        ];
    }

    public function wishlistCount(?StorefrontScope $scope, int $customerId): int
    {
        return $this->productService->countBuilderStorefrontWishlist(...$this->scopeOwner($scope), customerId: $customerId);
    }

    public function priceRange(?StorefrontScope $scope): array
    {
        $bounds = $this->productService->getBuilderStorefrontPriceBounds(...$this->scopeOwner($scope));

        return [
            'min' => (int) floor((float) webCurrencyConverterOnlyDigit(amount: $bounds['min'])),
            'max' => (int) ceil((float) webCurrencyConverterOnlyDigit(amount: $bounds['max'])),
        ];
    }

    public function findIdBySlug(?StorefrontScope $scope, string $slug): ?int
    {
        $slug = \trim($slug);
        if ($slug === '') {
            return null;
        }

        return $this->productService->getBuilderStorefrontIdBySlug(...$this->scopeOwner($scope), slug: $slug);
    }

    public function details(?StorefrontScope $scope, int $itemId): ?array
    {
        $product = $this->productService->findBuilderStorefrontProduct(
            ...$this->scopeOwner($scope),
            id: $itemId,
            relations: ['tags', 'seoInfo', 'digitalVariation'],
        );

        return $product ? ItemDetailResource::fromOne($product) : null;
    }

    public function view(?StorefrontScope $scope, int $itemId): ?array
    {
        if ($itemId <= 0) {
            return null;
        }

        $product = $this->productService->findBuilderStorefrontProduct(
            ...$this->scopeOwner($scope),
            id: $itemId,
            relations: ['tags', 'digitalVariation'],
        );

        if (! $product) {
            return null;
        }

        $this->logView($scope, (int) $product->id, (int) ($this->resolveUserId() ?? 0));

        return ItemDetailResource::fromOne($product);
    }

    public function logView(?StorefrontScope $scope, int $itemId, int $customerId): void
    {
        if ($itemId <= 0) {
            return;
        }

        $this->currentViewedItemId = $itemId;

        if ($customerId <= 0) {
            return;
        }

        $this->productViewService->recordCustomerView(customerId: $customerId, productId: $itemId);
    }

    public function foodDetails(?StorefrontScope $scope, int $itemId): ?array
    {
        return null;
    }

    public function similar(?StorefrontScope $scope, int $itemId, int $limit = 6): array
    {
        $owner = $this->scopeOwner($scope);
        $product = $this->productService->findBuilderStorefrontProduct(...$owner, id: $itemId);

        if (! $product) {
            return [];
        }

        $products = $this->productService->getBuilderStorefrontSimilarList(
            ...$owner,
            categoryId: $product->category_id,
            excludeId: $itemId,
            dataLimit: \max(1, \min($limit, 20)),
        );

        return ItemCardResource::fromCollection($products->all(), $this->cardContext());
    }

    public function listReviews(?StorefrontScope $scope, int $itemId, int $page = 1, int $perPage = 10): array
    {
        if ($this->productService->findBuilderStorefrontProduct(...$this->scopeOwner($scope), id: $itemId) === null) {
            return ['reviews' => [], 'page' => $page, 'perPage' => $perPage, 'total' => 0, 'hasMore' => false];
        }

        $page = \max(1, $page);
        $perPage = \max(1, \min($perPage, 50));

        $paginator = $this->reviewService->getList(
            dataLimit: $perPage,
            page: $page,
            relations: ['customer', 'replies'],
            filters: ['product_id' => $itemId, 'status' => 1],
            sortBy: ReviewService::SORT_LATEST,
        );
        $reviews = collect($paginator->items());
        $total = $paginator->total();
        $loaded = ($page - 1) * $perPage + $reviews->count();

        return [
            'reviews' => $reviews->map(fn (Review $review) => ItemDetailResource::reviewRow($review))->all(),
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'hasMore' => $loaded < $total,
        ];
    }

    public function byCategories(?StorefrontScope $scope, array $categoryIds, int $limit = 12): array
    {
        $result = [];

        foreach (array_unique(array_map('intval', $categoryIds)) as $categoryId) {
            if ($categoryId <= 0) {
                continue;
            }

            $result[$categoryId] = $this->listing(
                $scope,
                ['categoryIds' => [$categoryId], 'sort' => ProductRetailService::BUILDER_SORT_RATING],
                $limit,
                1,
            )['products'];
        }

        return $result;
    }

    /** @return array{addedBy: ?string, sellerId: ?int} */
    private function scopeOwner(?StorefrontScope $scope): array
    {
        if ($scope === null) {
            return ['addedBy' => null, 'sellerId' => null];
        }

        return $scope->tenantId
            ? ['addedBy' => ProductRetailService::ADDED_BY_SELLER, 'sellerId' => $scope->tenantId]
            : ['addedBy' => ProductRetailService::ADDED_BY_ADMIN, 'sellerId' => null];
    }

    private function categoryIdsMatchingSearch(array $words): array
    {
        $words = \array_values(\array_filter($words, fn ($word) => \trim((string) $word) !== ''));
        if ($words === []) {
            return [];
        }

        return $this->categoryService->getIdsMatchingEveryWord(words: $words);
    }

    private function cardContext(): array
    {
        $customerId = $this->resolveUserId();
        if (! $customerId) {
            return CardContext::default();
        }

        $wishlistIds = \array_map('intval', $this->wishlistService->getProductIds(customerId: $customerId, activeProductRelation: null));
        $lookup = \array_fill_keys($wishlistIds, true);

        return [
            ...CardContext::default(),
            'wishlist_lookup' => static fn (int $itemId): bool => isset($lookup[$itemId]),
        ];
    }

    private function resultCategories(?StorefrontScope $scope, array $products): array
    {
        $categoryIds = collect($products)
            ->map(fn (Product $product) => (int) $product->category_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($categoryIds === []) {
            return [];
        }

        return $this->categoryService->getPriorityOrderedListByIds(ids: $categoryIds)
            ->map(fn (Category $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'image' => getStorageImages(path: $category->icon_full_url ?? null, type: 'category'),
            ])
            ->values()
            ->all();
    }

    private function resolveUserId(): ?int
    {
        return app(StorefrontContext::class)->getUserId();
    }
}
