<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Enums\CacheGroup;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Resources\V6\Customer\AttributeResource;
use App\Http\Resources\V6\Vendor\BrandResource;
use App\Http\Resources\V6\Vendor\CategoryResource;
use App\Services\Cache\AppCache;
use App\Services\New\AttributeService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class CatalogueController extends BaseApiController
{
    private const CATEGORY_TREE_CACHE_KEY = 'vendor-api.category-tree';

    private const BRAND_LIST_CACHE_KEY = 'vendor-api.brand-list';

    private const LIST_QUERY_KEYS = ['search', 'limit', 'offset'];

    public function __construct(
        private readonly CategoryService $categoryService,
        private readonly BrandService $brandService,
        private readonly AttributeService $attributeService,
    ) {}

    #[ApiDoc(
        summary: 'Retail category tree with sub and sub-sub categories and their product counts, for the product form',
        description: 'Sends the whole tree when no search, limit or offset is given. Any of them pages the top-level categories and adds params and pagination.',
        tag: 'Catalogue (Seller)',
        query: ['search' => 'nullable|string', 'limit' => 'nullable|integer|min:1|max:100', 'offset' => 'nullable|integer|min:1'],
        hints: [
            'search' => 'Matches the top-level category name in any loaded language',
            'limit' => 'Top-level categories per page, at most 100 (default 25 once paging)',
            'offset' => 'Page number, from 1',
        ],
        status: [401],
        guard: 'seller',
    )]
    public function getCategories(Request $request): JsonResponse
    {
        $categories = AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS],
            key: self::CATEGORY_TREE_CACHE_KEY,
            params: ['locales' => getDisplayTranslationLocales()],
            build: fn (): array => $this->toPlainRows(rows: CategoryResource::collection($this->categoryService->getTree(withProductCounts: true))->resolve()),
        );

        return $this->catalogueResponse(request: $request, rows: $categories);
    }

    #[ApiDoc(
        summary: 'Every retail brand, active and inactive, for the product form',
        description: 'Sends every brand when no search, limit or offset is given. Any of them pages the list and adds params and pagination.',
        tag: 'Catalogue (Seller)',
        query: ['search' => 'nullable|string', 'limit' => 'nullable|integer|min:1|max:100', 'offset' => 'nullable|integer|min:1'],
        hints: [
            'search' => 'Matches the brand name in any loaded language',
            'limit' => 'Brands per page, at most 100 (default 25 once paging)',
            'offset' => 'Page number, from 1',
        ],
        status: [401],
        guard: 'seller',
    )]
    public function getBrands(Request $request): JsonResponse
    {
        $locale = app()->getLocale();
        $brands = AppCache::rememberStale(
            group: CacheGroup::BRANDS,
            key: self::BRAND_LIST_CACHE_KEY,
            params: ['locale' => $locale],
            build: fn (): array => $this->toPlainRows(rows: BrandResource::collection($this->brandService->getList(
                dataLimit: 'all',
                relations: ['translations' => fn ($query) => $query->where('locale', $locale)],
                sortBy: BrandService::SORT_OLDEST_ID,
            ))->resolve()),
        );

        return $this->catalogueResponse(request: $request, rows: $brands);
    }

    #[ApiDoc(
        summary: 'Every retail attribute, for the product form',
        tag: 'Catalogue (Seller)',
        status: [401],
        guard: 'seller',
    )]
    public function getAttributes(): JsonResponse
    {
        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => AttributeResource::collection($this->attributeService->getCachedList())->resolve()],
        );
    }

    private function catalogueResponse(Request $request, array $rows): JsonResponse
    {
        if (! $request->hasAny(self::LIST_QUERY_KEYS)) {
            return $this->responseFormatter(config: config('response.data_fetched'), content: ['data' => $rows]);
        }

        $search = $request->query('search');
        ['limit' => $limit, 'offset' => $page] = $this->listArgs(request: $request, defaultLimit: DEFAULT_DATA_LIMIT);
        $matchingRows = collect($rows)
            ->when(filled($search), fn (Collection $items) => $items->filter(fn (array $row): bool => $this->isNameMatching(row: $row, search: (string) $search)))
            ->values();
        $pageRows = $this->paginateCachedList(items: $matchingRows, limit: $limit, page: $page);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => $pageRows->getCollection()->values()->all(),
                'params' => $this->paramsFormatter(['search' => $search]),
                'pagination' => $this->paginateFormatter($pageRows),
            ],
        );
    }

    private function isNameMatching(array $row, string $search): bool
    {
        $names = [$row['name'] ?? '', ...collect($row['translations'] ?? [])->where('key', 'name')->pluck('value')->all()];

        return collect($names)->contains(fn (?string $name): bool => $name !== null && mb_stripos($name, $search) !== false);
    }

    private function toPlainRows(array $rows): array
    {
        return json_decode(json_encode($rows), true);
    }
}
