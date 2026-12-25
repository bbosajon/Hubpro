<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Category;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\FileManagerTrait;
use App\Traits\GeneratesUniqueSlug;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Illuminate\Support\LazyCollection;
use Modules\TaxModule\app\Models\Taxable;
use Modules\TaxModule\app\Traits\VatTaxManagement;

class CategoryService extends BaseService
{
    use FileManagerTrait {
        update as updateFile;
        delete as deleteFile;
    }
    use GeneratesUniqueSlug;
    use VatTaxManagement;

    public const POSITION_CATEGORY = 0;

    public const POSITION_SUB_CATEGORY = 1;

    public const POSITION_SUB_SUB_CATEGORY = 2;

    public const NAME_MAX_LENGTH = 50;

    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public const SORT_NAME_ASC = 'a-z';

    public const SORT_NAME_DESC = 'z-a';

    public const SORT_NEWEST_ID = 'newest-id';

    public const SORT_OLDEST_ID = 'oldest-id';

    public const SORT_PRIORITY = 'priority';

    public const SORT_LIST_PRIORITY = 'list-priority';

    public const STATUS_TYPE_HOME = 'home_status';

    public const STATUS_TYPE_AUCTION_HOME = 'auction_home_status';

    public const STATUS_COLUMNS = [self::STATUS_TYPE_HOME, self::STATUS_TYPE_AUCTION_HOME];

    public const HOME_PRODUCT_LIMIT = 10;

    public const FIND_WHAT_YOU_NEED_CHILD_LIMIT = 4;

    public const FIND_WHAT_YOU_NEED_SLIDE_SIZE = 4;

    public const FIND_WHAT_YOU_NEED_PAGE_SIZE = 12;

    public const CHILD_COUNT_ATTRIBUTE = 'child_count';

    public const COUNT_FILTER_CLEARANCE_ONLY = 'clearance_only';

    public const COUNT_FILTER_DISCOUNTED_ONLY = 'discounted_only';

    public const COUNT_FILTER_DIGITAL_ONLY = 'digital_only';

    public const COUNT_FILTER_PRODUCT_IDS = 'product_ids';

    public const COUNT_FILTER_FLASH_DEAL_ONLY = 'flash_deal_only';

    public const COUNT_FILTER_FLASH_DEAL_ID = 'flash_deal_id';

    public const COUNT_FILTER_SHOP_ID = 'shop_id';

    public const FILTER_HAS_ACTIVE_PRODUCTS = 'has_active_products';

    public const FILTER_PRODUCT_IDS = 'product_ids';

    public const FILTER_HAS_FLASH_DEAL_PRODUCTS = 'has_flash_deal_products';

    public const FILTER_FLASH_DEAL_ID = 'flash_deal_id';

    public const FILTER_NAME_LIKE = 'name_like';

    public const PRODUCT_RELATION = 'product';

    private const PRODUCT_COUNT_ATTRIBUTE = 'product_count';

    private const SUB_CATEGORY_PRODUCT_COUNT_ATTRIBUTE = 'sub_category_product_count';

    private const SUB_SUB_CATEGORY_PRODUCT_COUNT_ATTRIBUTE = 'sub_sub_category_product_count';

    private const PRODUCT_COUNT_COLUMNS = [
        self::POSITION_CATEGORY => 'category_id',
        self::POSITION_SUB_CATEGORY => 'sub_category_id',
        self::POSITION_SUB_SUB_CATEGORY => 'sub_sub_category_id',
    ];

    public const SUB_CATEGORY_PRODUCT_RELATION = 'subCategoryProduct';

    public const SUB_SUB_CATEGORY_PRODUCT_RELATION = 'subSubCategoryProduct';

    private const LIST_PRIORITY_SETTING = 'category_list_priority';

    private const PRODUCT_PRIORITY_SETTING = 'category_wise_product_list_priority';

    private const ORDER_COUNT_ALIAS = 'order_count';

    private const PRODUCT_ORDER_COUNT_SQL = '(select count(*) from order_details where order_details.product_id = products.id)';

    private const ORDERED_PRODUCT_IDS_SQL = '(select ordered_products.product_id from (select distinct product_id from order_details) as ordered_products)';

    private const PRODUCT_REVIEW_COUNT_SQL = '(select count(*) from reviews where reviews.product_id = products.id and reviews.status = 1)';

    private const PRODUCT_AVERAGE_RATING_SQL = '(select avg(reviews.rating) from reviews where reviews.product_id = products.id and reviews.status = 1)';

    public const IMAGE_DIRECTORY = 'category/';

    private const INDEXABLE_CHUNK_SIZE = 1000;

    private const TREE_CACHE_KEY = 'categories.tree';

    private const HOME_LIST_CACHE_KEY = 'categories.home';

    private const HOME_SECTION_IDS_CACHE_KEY = 'categories.home-section-ids';

    private const MENU_ROOTS_CACHE_KEY = 'categories.menu-roots';

    private const HEADER_LIST_CACHE_KEY = 'categories.header';

    private const POSITION_LIST_CACHE_KEY = 'categories.position-list';

    private const FIND_WHAT_YOU_NEED_CACHE_KEY = 'categories.find-what-you-need';

    private const FACET_TREE_CACHE_KEY = 'categories.facet-tree';

    private const FACET_ROOTS_CACHE_KEY = 'categories.facet-roots';

    private const FACET_BRANCH_CACHE_KEY = 'categories.facet-branch';

    private const FACET_CACHE_GROUPS = [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS, CacheGroup::PROMOTIONS];

    public const POSITION_LIST_SORTS = [
        self::SORT_PRIORITY,
        self::SORT_LATEST,
        self::SORT_OLDEST,
        self::SORT_NAME_ASC,
        self::SORT_NAME_DESC,
        self::SORT_NEWEST_ID,
    ];

    private const FACET_FILTER_KEYS = [
        self::FILTER_FLASH_DEAL_ID,
        self::FILTER_HAS_FLASH_DEAL_PRODUCTS,
    ];

    private const FACET_COUNT_FILTER_KEYS = [
        self::COUNT_FILTER_CLEARANCE_ONLY,
        self::COUNT_FILTER_DISCOUNTED_ONLY,
        self::COUNT_FILTER_DIGITAL_ONLY,
        self::COUNT_FILTER_PRODUCT_IDS,
        self::COUNT_FILTER_FLASH_DEAL_ONLY,
        self::COUNT_FILTER_FLASH_DEAL_ID,
    ];

    public function __construct(Category $category)
    {
        parent::__construct($category);
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    protected function maxPosition(): int
    {
        return self::POSITION_SUB_SUB_CATEGORY;
    }

    protected function homeStatusColumn(): string
    {
        return self::STATUS_TYPE_HOME;
    }

    protected function query(): Builder
    {
        return parent::query()->businessModule($this->businessModule());
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
        ?int $position = self::POSITION_CATEGORY,
        array $parentIds = [],
        int $productLimit = 0,
        bool $withProductCounts = false,
        array $productCountFilters = [],
        bool $withChildCounts = false,
        ?Closure $productCounts = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->listQuery($position, $searchValue, $parentIds, $relations)
            ->withCount($withCount);

        if ($withChildCounts) {
            $this->applyChildCounts($query);
        }

        if (! empty($filters[self::FILTER_HAS_ACTIVE_PRODUCTS])) {
            $query->whereHas(self::PRODUCT_RELATION, fn (Builder $builder) => $builder->active());
        }

        if (! empty($filters[self::FILTER_PRODUCT_IDS])) {
            $query->whereHas(
                $this->getProductRelationForPosition($position),
                fn (Builder $builder) => $builder->active()->whereIn('id', $filters[self::FILTER_PRODUCT_IDS]),
            );
        }

        if (! empty($filters[self::FILTER_FLASH_DEAL_ID])) {
            $query->whereHas('product.flashDealProducts.flashDeal', fn (Builder $deal) => $deal
                ->where('id', $filters[self::FILTER_FLASH_DEAL_ID]));
        } elseif (! empty($filters[self::FILTER_HAS_FLASH_DEAL_PRODUCTS])) {
            $query->whereHas('product.flashDealProducts.flashDeal');
        }

        if (! empty($filters[self::FILTER_NAME_LIKE])) {
            $this->applyNameOrTranslatedNameMatch(query: $query, searchValue: (string) $filters[self::FILTER_NAME_LIKE]);
        }

        unset(
            $filters[self::FILTER_HAS_ACTIVE_PRODUCTS],
            $filters[self::FILTER_PRODUCT_IDS],
            $filters[self::FILTER_HAS_FLASH_DEAL_PRODUCTS],
            $filters[self::FILTER_FLASH_DEAL_ID],
            $filters[self::FILTER_NAME_LIKE],
        );

        if ($productLimit > 0) {
            $query->with(['product' => fn ($relation) => $this->applyProductPriority(
                $relation->active()->with([
                    'flashDealProducts' => fn ($builder) => $builder->with('flashDeal'),
                    'clearanceSale' => fn ($builder) => $builder->active(),
                ]),
            )->limit($productLimit)]);
        }

        if ($withProductCounts) {
            $productCounts === null
                ? $this->applyProductCounts($query, $productCountFilters)
                : $this->applyKnownProductCounts($query, $productCounts);
        }

        match ($sortBy) {
            self::SORT_LATEST => $query->latest(),
            self::SORT_OLDEST => $query->oldest(),
            self::SORT_NAME_ASC => $query->orderBy('name'),
            self::SORT_NAME_DESC => $query->orderByDesc('name'),
            self::SORT_NEWEST_ID => $query->orderByDesc('id'),
            self::SORT_OLDEST_ID => $query->orderBy('id'),
            self::SORT_PRIORITY => $query->priority(),
            self::SORT_LIST_PRIORITY => $this->applyListPriority($query),
            default => $query->latest('updated_at'),
        };

        $this->applyFilters($query, $filters);

        $categories = $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));

        if ($productLimit > 0) {
            $categories->each(function (Model $category): void {
                $category->product?->each(function (Model $product): void {
                    $product->flash_deal_status = $product->flashDealProducts->first()?->flashDeal?->isCurrentlyActive() ? 1 : 0;
                });

                $category->products = $category->product ?? Collection::make();
            });
        }

        return $categories;
    }

    private function getProductRelationForPosition(?int $position): string
    {
        return match ($position) {
            self::POSITION_SUB_CATEGORY => self::SUB_CATEGORY_PRODUCT_RELATION,
            self::POSITION_SUB_SUB_CATEGORY => self::SUB_SUB_CATEGORY_PRODUCT_RELATION,
            default => self::PRODUCT_RELATION,
        };
    }

    private function applyChildCounts(Builder $query): void
    {
        $subCategoryIds = DB::table('categories as sub_categories')
            ->select('sub_categories.id')
            ->whereColumn('sub_categories.parent_id', 'categories.id');

        $query->withCount(['childes as sub_category_count'])
            ->addSelect(['sub_sub_category_count' => DB::table('categories as sub_sub_categories')
                ->selectRaw('count(*)')
                ->whereIn('sub_sub_categories.parent_id', $subCategoryIds),
            ]);
    }

    private function applyProductCounts(Builder $query, array $countFilters): void
    {
        $countable = fn (Builder $builder) => $this->applyProductCountFilters($builder->active(), $countFilters);

        $query->withCount(['product' => $countable])
            ->with(['childes' => fn ($relation) => $relation
                ->where('position', self::POSITION_SUB_CATEGORY)
                ->withCount(['subCategoryProduct' => $countable])
                ->with(['childes' => fn ($inner) => $inner
                    ->where('position', self::POSITION_SUB_SUB_CATEGORY)
                    ->withCount(['subSubCategoryProduct' => $countable]),
                ]),
            ]);
    }

    private function applyKnownProductCounts(Builder $query, Closure $productCounts): void
    {
        $query->afterQuery(fn (Collection $categories) => $this->stampProductCounts($categories, self::PRODUCT_COUNT_ATTRIBUTE, self::PRODUCT_COUNT_COLUMNS[self::POSITION_CATEGORY], $productCounts))
            ->with(['childes' => fn ($relation) => $relation
                ->where('position', self::POSITION_SUB_CATEGORY)
                ->afterQuery(fn (Collection $subCategories) => $this->stampProductCounts($subCategories, self::SUB_CATEGORY_PRODUCT_COUNT_ATTRIBUTE, self::PRODUCT_COUNT_COLUMNS[self::POSITION_SUB_CATEGORY], $productCounts))
                ->with(['childes' => fn ($inner) => $inner
                    ->where('position', self::POSITION_SUB_SUB_CATEGORY)
                    ->afterQuery(fn (Collection $subSubCategories) => $this->stampProductCounts($subSubCategories, self::SUB_SUB_CATEGORY_PRODUCT_COUNT_ATTRIBUTE, self::PRODUCT_COUNT_COLUMNS[self::POSITION_SUB_SUB_CATEGORY], $productCounts)),
                ]),
            ]);
    }

    private function stampProductCounts(Collection $categories, string $attribute, string $productColumn, Closure $productCounts): Collection
    {
        if ($categories->isEmpty()) {
            return $categories;
        }

        $counts = $productCounts($productColumn, $categories->modelKeys());

        foreach ($categories as $category) {
            $category->setAttribute($attribute, $counts[(int) $category->getKey()] ?? 0);
            $category->syncOriginalAttribute($attribute);
        }

        return $categories;
    }

    protected function applyProductCountFilters(Builder $builder, array $countFilters): Builder
    {
        if (array_key_exists(self::COUNT_FILTER_SHOP_ID, $countFilters)) {
            $builder->where('shop_id', $countFilters[self::COUNT_FILTER_SHOP_ID]);
        }

        if (! empty($countFilters[self::COUNT_FILTER_CLEARANCE_ONLY])) {
            $builder->whereHas('clearanceSale', fn (Builder $clearance) => $clearance->active());
        }

        if (! empty($countFilters[self::COUNT_FILTER_DISCOUNTED_ONLY])) {
            $builder->where('discount', '>', 0);
        }

        if (! empty($countFilters[self::COUNT_FILTER_DIGITAL_ONLY])) {
            $builder->where('product_type', ProductService::PRODUCT_TYPE_DIGITAL);
        }

        if (array_key_exists(self::COUNT_FILTER_PRODUCT_IDS, $countFilters)) {
            $builder->whereIn('id', $countFilters[self::COUNT_FILTER_PRODUCT_IDS] ?: [0]);
        }

        if (! empty($countFilters[self::COUNT_FILTER_FLASH_DEAL_ID])) {
            $builder->whereHas('flashDealProducts.flashDeal', fn (Builder $deal) => $deal
                ->where('id', $countFilters[self::COUNT_FILTER_FLASH_DEAL_ID]));
        } elseif (! empty($countFilters[self::COUNT_FILTER_FLASH_DEAL_ONLY])) {
            $builder->whereHas('flashDealProducts.flashDeal');
        }

        return $builder;
    }

    private function applyListPriority(Builder $query): void
    {
        $priority = getWebConfig(name: self::LIST_PRIORITY_SETTING);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            $query->orderByDesc('priority')->orderBy('id');

            return;
        }

        match ($priority['sort_by'] ?? null) {
            'most_order' => $query
                ->addSelect([self::ORDER_COUNT_ALIAS => OrderDetail::query()
                    ->selectRaw('count(*)')
                    ->whereIn('order_details.product_id', Product::query()->active()->whereColumn('products.category_id', 'categories.id')->select('products.id')),
                ])
                ->orderByDesc(self::ORDER_COUNT_ALIAS)
                ->orderBy('id'),
            'latest_created' => $query->orderByDesc('id'),
            'first_created' => $query->orderBy('id'),
            'a_to_z' => $query->orderBy('name')->orderBy('id'),
            'z_to_a' => $query->orderByDesc('name')->orderBy('id'),
            default => $query->orderByDesc('priority')->orderBy('id'),
        };
    }

    private function applyProductPriority($relation)
    {
        $priority = getWebConfig(name: self::PRODUCT_PRIORITY_SETTING);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            return $relation->orderByDesc(DB::raw(self::PRODUCT_ORDER_COUNT_SQL));
        }

        if (($priority['out_of_stock_product'] ?? null) === 'hide') {
            $relation->where('product_type', '!=', 'digital')->where('current_stock', '>', 0);
        }

        return match ($priority['sort_by'] ?? null) {
            'latest_created' => $relation->orderByDesc('id'),
            'first_created' => $relation->orderBy('id'),
            'most_order' => $relation->orderByDesc(DB::raw(self::PRODUCT_ORDER_COUNT_SQL)),
            'reviews_count' => $relation->orderByDesc(DB::raw(self::PRODUCT_REVIEW_COUNT_SQL)),
            'rating' => $relation->orderByDesc(DB::raw(self::PRODUCT_AVERAGE_RATING_SQL)),
            'a_to_z' => $relation->orderBy('name'),
            'z_to_a' => $relation->orderByDesc('name'),
            default => $relation,
        };
    }

    /** @return array{active: int, inactive: int} */
    public function getStatusCounts(
        ?string $searchValue = null,
        array $filters = [],
        ?string $column = null,
        int $position = self::POSITION_CATEGORY,
        array $parentIds = [],
    ): array {
        $column ??= self::STATUS_TYPE_HOME;
        $query = $this->listQuery($position, $searchValue, $parentIds);

        $this->applyFilters($query, $filters);

        $counts = $query->select($column)
            ->selectRaw('count(*) as total')
            ->groupBy($column)
            ->pluck('total', $column);

        return [
            'active' => (int) ($counts[1] ?? 0),
            'inactive' => (int) ($counts[0] ?? 0),
        ];
    }

    public function getIndexableSlugs(): LazyCollection
    {
        return $this->query()
            ->withoutGlobalScope('translate')
            ->select(['id', 'slug', 'updated_at'])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->lazyById(self::INDEXABLE_CHUNK_SIZE);
    }

    public function find(mixed $id, array $relations = ['translations', 'seo']): ?Model
    {
        return $this->relationQuery($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $query = $this->relationQuery($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function getWithDescendants(mixed $id, array $relations = ['childes.childes']): ?Model
    {
        return $this->model->newQuery()->with($relations)->find($id);
    }

    public function getCategoryPath(mixed $id): array
    {
        $category = $this->query()->with('parent.parent')->find($id);
        $path = [];

        while ($category !== null) {
            array_unshift($path, (int) $category->id);
            $category = $category->relationLoaded('parent') ? $category->parent : null;
        }

        return $path;
    }

    public function getIdByName(string $name): ?int
    {
        $id = $this->query()->where('name', 'like', "%{$name}%")->value('id');
        if ($id) {
            return (int) $id;
        }

        $translatedId = $this->translatedIds(searchValue: $name)[0] ?? null;

        return $translatedId ? (int) $translatedId : null;
    }

    public function findBySlug(string $slug, array $relations = ['seo']): ?Model
    {
        return $this->query()
            ->with($relations)
            ->where('slug', $slug)
            ->first();
    }

    public function getFilterPosition(Model $category): int
    {
        $declared = [self::POSITION_CATEGORY, self::POSITION_SUB_CATEGORY, self::POSITION_SUB_SUB_CATEGORY];

        if ($category->position !== null && in_array((int) $category->position, $declared, true)) {
            return (int) $category->position;
        }

        $parentId = (int) $category->parent_id;
        $depth = self::POSITION_CATEGORY;

        while ($parentId > 0 && $depth < self::POSITION_SUB_SUB_CATEGORY) {
            $parentId = (int) $this->query()->where('id', $parentId)->value('parent_id');
            $depth++;
        }

        return $depth;
    }

    /** @return array{category_ids: array<int, int>, sub_category_ids: array<int, int>, sub_sub_category_ids: array<int, int>} */
    public function getCategoryIdsForFilter(array $categoryIds, array $subCategoryIds, array $subSubCategoryIds): array
    {
        $categories = $this->getCategoriesByIds($categoryIds);
        $subCategories = $this->getCategoriesByIds($subCategoryIds);
        $subSubCategories = $this->getCategoriesByIds($subSubCategoryIds);

        $subSubParentIds = $subSubCategories->pluck('parent_id');
        $subParentIds = $subCategories->pluck('parent_id');

        return [
            'category_ids' => $categories
                ->reject(fn (Model $category): bool => $subParentIds->contains($category->id))
                ->pluck('id')
                ->toArray(),
            'sub_category_ids' => $subCategories
                ->reject(fn (Model $subCategory): bool => $subSubParentIds->contains($subCategory->id))
                ->pluck('id')
                ->toArray(),
            'sub_sub_category_ids' => $subSubCategories->pluck('id')->toArray(),
        ];
    }

    private function getCategoriesByIds(array $categoryIds): Collection
    {
        return $this->model->newQuery()
            ->withoutGlobalScopes()
            ->whereIn('id', $categoryIds === [] ? [0] : $categoryIds)
            ->get(['id', 'parent_id']);
    }

    public function getShopCategoryList(
        array $categoryIds,
        string $addedBy,
        ?int $sellerId = null,
        bool $clearanceOnly = false,
    ): SupportCollection {
        $scoped = fn ($builder) => $builder
            ->active()
            ->where('added_by', $addedBy)
            ->when($sellerId !== null, fn ($inner) => $inner->where('user_id', $sellerId));

        $countable = fn ($builder) => $scoped($builder)
            ->when($clearanceOnly, fn ($inner) => $inner
                ->whereHas('clearanceSale', fn (Builder $sale) => $sale->active()));

        $categories = $this->query()
            ->when($this->isShopListRankedByOrders(), fn (Builder $query) => $query->addSelect([
                self::ORDER_COUNT_ALIAS => OrderDetail::query()
                    ->selectRaw('count(*)')
                    ->whereIn('order_details.product_id', $scoped(Product::query()->withoutGlobalScope('translate'))
                        ->select('products.id')
                        ->whereColumn('products.category_id', 'categories.id')),
            ]))
            ->with(['childes.childes' => fn ($relation) => $relation->withCount(['product' => $countable])])
            ->where('position', self::POSITION_CATEGORY)
            ->whereIn('id', $categoryIds)
            ->withCount(['product' => $countable])
            ->get();

        return $this->getFacetNodes(categories: $this->applyShopListPriority($categories));
    }

    private function isShopListRankedByOrders(): bool
    {
        $priority = getWebConfig(name: self::LIST_PRIORITY_SETTING);

        return (bool) $priority && ($priority['custom_sorting_status'] ?? 0) == 1 && ($priority['sort_by'] ?? null) === 'most_order';
    }

    private function applyShopListPriority(Collection $categories): Collection
    {
        $priority = getWebConfig(name: self::LIST_PRIORITY_SETTING);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            return $categories->sortByDesc('priority');
        }

        return match ($priority['sort_by'] ?? null) {
            'most_order' => $categories->sortByDesc(fn (Model $category): int => (int) $category->{self::ORDER_COUNT_ALIAS}),
            'latest_created' => $categories->sortByDesc('id'),
            'first_created' => $categories->sortBy('id'),
            'a_to_z' => $categories->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE),
            'z_to_a' => $categories->sortByDesc('name', SORT_NATURAL | SORT_FLAG_CASE),
            default => $categories->sortByDesc('priority'),
        };
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function updateStatus(mixed $id, bool $status, ?string $column = null): bool
    {
        $category = $this->query()->find($id);

        if ($category === null) {
            return false;
        }

        $category->update([$column ?? self::STATUS_TYPE_HOME => $status]);

        return true;
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function getListForParentSelect(
        int $position = self::POSITION_CATEGORY,
        int|string $dataLimit = 'all',
        int $page = 1,
    ): Collection|LengthAwarePaginator {
        $query = $this->relationQuery(['translations'])
            ->where('position', $position)
            ->orderBy('name');

        return $dataLimit === 'all' ? $query->get() : $query->paginate(perPage: $dataLimit, page: $page);
    }

    public function getIds(array $filters = []): array
    {
        return $this->applyFilters($this->query(), $filters)->pluck('id')->toArray();
    }

    public function getChildList(mixed $parentId): Collection
    {
        return $this->relationQuery(['translations'])->where('parent_id', $parentId)->get();
    }

    public function getFilterTree(array $expandedIds = [], ?string $sortBy = null): Collection
    {
        $categories = $this->getList(dataLimit: 'all', sortBy: $sortBy, position: self::POSITION_CATEGORY, withChildCounts: true);
        $expandedIds = array_map('intval', array_values($expandedIds));
        $parents = $categories;

        while ($parents->isNotEmpty()) {
            $children = $this->getFilterChildren(parentIds: $parents->pluck('id')->intersect($expandedIds)->values()->all());
            $childrenByParent = $children->groupBy('parent_id');
            $parents->each(fn (Model $parent) => $parent->setRelation('childes', $childrenByParent->get($parent->id, new Collection)));
            $parents = $children;
        }

        return $categories;
    }

    public function getFilterChildren(array $parentIds): Collection
    {
        return $parentIds === []
            ? new Collection
            : $this->getList(dataLimit: 'all', sortBy: self::SORT_PRIORITY, position: null, parentIds: $parentIds, withChildCounts: true);
    }

    public function getTopLevelListWithChildren(): Collection
    {
        return $this->query()
            ->select(['id', 'name', 'slug', 'priority', 'icon', 'icon_storage_type'])
            ->where('parent_id', 0)
            ->where('position', self::POSITION_CATEGORY)
            ->with(['childes' => fn ($relation) => $relation
                ->select(['id', 'name', 'slug', 'parent_id', 'priority'])
                ->businessModule($this->businessModule())
                ->orderByDesc('priority')
                ->orderBy('name')])
            ->orderByDesc('priority')
            ->orderBy('name')
            ->get();
    }

    public function getTopLevelListBySearch(string $searchValue, int $dataLimit): Collection
    {
        return $this->query()
            ->with('translations')
            ->where('parent_id', 0)
            ->when($searchValue !== '', fn (Builder $builder) => $this->applyNameOrTranslatedNameMatch(query: $builder, searchValue: $searchValue))
            ->orderBy('name')
            ->limit($dataLimit)
            ->get(['id', 'name', 'slug', 'icon', 'icon_storage_type']);
    }

    public function getPriorityOrderedListByIds(array $ids): Collection
    {
        return $this->query()
            ->whereIn('id', $ids)
            ->orderByDesc('priority')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'icon', 'icon_storage_type']);
    }

    /** @return array<int, int> */
    public function getIdsMatchingEveryWord(array $words): array
    {
        return $this->query()
            ->where(function (Builder $builder) use ($words): void {
                foreach ($words as $word) {
                    $this->applyNameOrTranslatedNameMatch(query: $builder, searchValue: (string) $word);
                }
            })
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /** @return array{category_ids: array<int>, sub_category_ids: array<int>, sub_sub_category_ids: array<int>, direct_category_ids: array<int>, direct_sub_category_ids: array<int>} */
    public function getMatchingCategoryIds(array $categoryIds, array $subCategoryIds, array $subSubCategoryIds): array
    {
        $categoryIds = $this->selectedCategoryIds($categoryIds);
        $subCategoryIds = $this->selectedCategoryIds($subCategoryIds);
        $subSubCategoryIds = $this->selectedCategoryIds($subSubCategoryIds);

        $parentIdsOfSelectedSubSubCategories = $this->getParentIds($subSubCategoryIds);
        $parentIdsOfSelectedSubCategories = $this->getParentIds(array_merge($subCategoryIds, $parentIdsOfSelectedSubSubCategories));

        $directCategoryIds = array_values(array_intersect($categoryIds, $parentIdsOfSelectedSubCategories));
        $directSubCategoryIds = array_values(array_intersect($subCategoryIds, $parentIdsOfSelectedSubSubCategories));

        return [
            'category_ids' => array_values(array_diff($categoryIds, $directCategoryIds)),
            'sub_category_ids' => array_values(array_diff($subCategoryIds, $directSubCategoryIds)),
            'sub_sub_category_ids' => $subSubCategoryIds,
            'direct_category_ids' => $directCategoryIds,
            'direct_sub_category_ids' => $directSubCategoryIds,
        ];
    }

    private function getParentIds(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        return $this->query()
            ->whereIn('id', array_unique($categoryIds))
            ->pluck('parent_id')
            ->map(static fn ($parentId): int => (int) $parentId)
            ->unique()
            ->values()
            ->all();
    }

    private function selectedCategoryIds(array $categoryIds): array
    {
        return array_values(array_unique(array_map('intval', array_filter($categoryIds, 'is_numeric'))));
    }

    /** @return array{category_ids: array<int>, sub_category_ids: array<int>, sub_sub_category_ids: array<int>} */
    public function getIdsByPosition(array $categoryIds, bool $dropSubCategoriesWithSelectedChildren = false): array
    {
        $categories = $categoryIds === []
            ? new Collection
            : $this->query()->whereIn('id', $categoryIds)->get(['id', 'parent_id', 'position']);

        $subCategories = $categories->where('position', self::POSITION_SUB_CATEGORY);
        $subSubCategories = $categories->where('position', self::POSITION_SUB_SUB_CATEGORY);

        if ($dropSubCategoriesWithSelectedChildren) {
            $selectedParentIds = $subSubCategories->pluck('parent_id');
            $subCategories = $subCategories->reject(fn (Model $category): bool => $selectedParentIds->contains($category->id));
        }

        return [
            'category_ids' => $categories->where('position', self::POSITION_CATEGORY)->pluck('id')->values()->all(),
            'sub_category_ids' => $subCategories->pluck('id')->values()->all(),
            'sub_sub_category_ids' => $subSubCategories->pluck('id')->values()->all(),
        ];
    }

    public function getHomeListWithActiveProducts(): Collection
    {
        return $this->query()
            ->whereHas('product', fn (Builder $product) => $product->active())
            ->where(self::STATUS_TYPE_HOME, true)
            ->get();
    }

    public function getFindWhatYouNeedList(int $childLimit = self::FIND_WHAT_YOU_NEED_CHILD_LIMIT): Collection
    {
        return $this->query()
            ->where('parent_id', 0)
            ->with(['childes' => fn ($relation) => $relation->withCount(['subCategoryProduct' => fn (Builder $product) => $product->active()])])
            ->withCount(['product' => fn (Builder $product) => $product->active()])
            ->get()
            ->each(fn (Model $category) => $category->setRelation('childes', $category->childes->take($childLimit)->values()))
            ->filter(fn (Model $category): bool => $category->childes->isNotEmpty())
            ->values();
    }

    public function getTree(bool $withProductCounts = false): Collection
    {
        $query = $this->query()
            ->where('position', self::POSITION_CATEGORY)
            ->priority();

        if (! $withProductCounts) {
            return $query->with(['childes.childes'])->get();
        }

        return $query->with(['childes' => fn ($relation) => $relation
            ->where('position', self::POSITION_SUB_CATEGORY)
            ->withCount(['subCategoryProduct'])
            ->with(['childes' => fn ($inner) => $inner
                ->where('position', self::POSITION_SUB_SUB_CATEGORY)
                ->withCount(['subSubCategoryProduct']),
            ]),
        ])->get();
    }

    public function getCachedTree(bool $withProductCounts = false): Collection
    {
        return AppCache::remember(
            group: $withProductCounts ? [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS] : CacheGroup::CATEGORIES,
            key: self::TREE_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => getDefaultLanguage(), 'with_product_counts' => $withProductCounts],
            build: fn (): Collection => $this->getTree(withProductCounts: $withProductCounts),
        );
    }

    public function getCachedHomeList(): Collection
    {
        return AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS],
            key: self::HOME_LIST_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => getDefaultLanguage()],
            build: fn (): Collection => $this->getList(
                dataLimit: 'all',
                filters: [
                    self::FILTER_HAS_ACTIVE_PRODUCTS => true,
                    $this->homeStatusColumn() => true,
                ],
                sortBy: self::SORT_OLDEST_ID,
                position: null,
            ),
        );
    }

    /** @return array<int, array<int, int>> */
    public function getCachedHomeCategorySectionIds(int $productLimit = self::HOME_PRODUCT_LIMIT): array
    {
        $productLimit = max(1, $productLimit);

        return AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS],
            key: self::HOME_SECTION_IDS_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'limit' => $productLimit],
            build: fn (): array => $this->isProductPriorityByOrderCount()
                ? $this->getHomeSectionIdsRankedByOrders(productLimit: $productLimit)
                : $this->getHomeSectionIds(productLimit: $productLimit, products: fn ($relation) => $this->applyProductPriority($relation)),
        );
    }

    /** @return array{categories: Collection, product_ids: array<int, array<int, int>>, next_page: ?int, remaining_pages: array<int, int>} */
    public function getHomeSectionPage(int $page, int $perPage, int $productLimit = self::HOME_PRODUCT_LIMIT): array
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $productIdsByCategory = $this->getCachedHomeCategorySectionIds(productLimit: $productLimit);
        $sectionCategories = $this->getCachedHomeList()
            ->filter(fn (Model $category): bool => ($productIdsByCategory[$category->id] ?? []) !== [])
            ->values();
        $offset = ($page - 1) * $perPage;
        $categories = $sectionCategories->slice($offset, $perPage)->values();

        return [
            'categories' => $categories,
            'product_ids' => $categories->mapWithKeys(fn (Model $category): array => [(int) $category->id => $productIdsByCategory[$category->id]])->all(),
            'next_page' => $offset + $perPage < $sectionCategories->count() ? $page + 1 : null,
            'remaining_pages' => $this->getRemainingSectionPageSizes(sectionCount: $sectionCategories->count(), perPage: $perPage, page: $page),
        ];
    }

    /** @return array<int, int> */
    public function getRemainingSectionPageSizes(int $sectionCount, int $perPage, int $page): array
    {
        $perPage = max(1, $perPage);
        $pageSizes = [];

        for ($nextPage = max(1, $page) + 1; ($nextPage - 1) * $perPage < $sectionCount; $nextPage++) {
            $pageSizes[$nextPage] = min($perPage, $sectionCount - ($nextPage - 1) * $perPage);
        }

        return $pageSizes;
    }

    private function getHomeSectionIdsRankedByOrders(int $productLimit): array
    {
        $sectionIds = $this->getHomeSectionIds(
            productLimit: $productLimit,
            products: fn ($relation) => $relation
                ->whereRaw('products.id IN '.self::ORDERED_PRODUCT_IDS_SQL)
                ->orderByDesc(DB::raw(self::PRODUCT_ORDER_COUNT_SQL))
                ->orderByDesc('products.id'),
        );

        $shortCategoryIds = array_keys(array_filter($sectionIds, fn (array $productIds): bool => count($productIds) < $productLimit));

        if ($shortCategoryIds === []) {
            return $sectionIds;
        }

        $fillIds = $this->getHomeSectionIds(
            productLimit: $productLimit,
            products: fn ($relation) => $relation->whereRaw('products.id NOT IN '.self::ORDERED_PRODUCT_IDS_SQL)->orderByDesc('products.id'),
            categoryIds: $shortCategoryIds,
        );

        foreach ($fillIds as $categoryId => $productIds) {
            $sectionIds[$categoryId] = array_slice([...$sectionIds[$categoryId], ...$productIds], 0, $productLimit);
        }

        return $sectionIds;
    }

    private function getHomeSectionIds(int $productLimit, Closure $products, ?array $categoryIds = null): array
    {
        return $this->query()
            ->withoutGlobalScope('translate')
            ->select(['id'])
            ->whereHas(self::PRODUCT_RELATION, fn (Builder $builder) => $builder->active())
            ->where($this->homeStatusColumn(), true)
            ->when($categoryIds !== null, fn (Builder $builder) => $builder->whereIn('id', $categoryIds))
            ->with([self::PRODUCT_RELATION => fn ($relation) => $products(
                $relation->withoutGlobalScope('translate')->select(['products.id', 'products.category_id'])->active(),
            )->limit($productLimit)])
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Model $category): array => [
                (int) $category->id => $category->product->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ])
            ->all();
    }

    private function isProductPriorityByOrderCount(): bool
    {
        $priority = getWebConfig(name: self::PRODUCT_PRIORITY_SETTING);

        return ! $priority || ($priority['custom_sorting_status'] ?? 0) != 1 || ($priority['sort_by'] ?? null) === 'most_order';
    }

    public function getCachedMenuRoots(?Closure $productCounts = null): SupportCollection
    {
        return AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS],
            key: self::MENU_ROOTS_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => getDefaultLanguage()],
            build: fn (): SupportCollection => $this->getRootNodes(filters: [self::FILTER_HAS_ACTIVE_PRODUCTS => true], productCountFilters: [], productCounts: $productCounts),
        );
    }

    private function getRootNodes(array $filters, array $productCountFilters, ?Closure $productCounts): SupportCollection
    {
        $roots = $this->getList(
            dataLimit: 'all',
            withCount: [
                'childes as '.self::CHILD_COUNT_ATTRIBUTE => fn (Builder $builder) => $builder->where('position', self::POSITION_SUB_CATEGORY),
                ...($productCounts === null ? [self::PRODUCT_RELATION => fn (Builder $builder) => $this->applyProductCountFilters($builder->active(), $productCountFilters)] : []),
            ],
            filters: $filters,
            sortBy: self::SORT_LIST_PRIORITY,
        );

        if ($productCounts !== null) {
            $this->stampProductCounts(categories: $roots, attribute: self::PRODUCT_COUNT_ATTRIBUTE, productColumn: self::PRODUCT_COUNT_COLUMNS[self::POSITION_CATEGORY], productCounts: $productCounts);
        }

        return $this->getFacetNodes(categories: $roots)->map(fn (Fluent $root, int $index): Fluent => new Fluent([
            ...$root->getAttributes(),
            self::CHILD_COUNT_ATTRIBUTE => (int) $roots[$index]->{self::CHILD_COUNT_ATTRIBUTE},
        ]));
    }

    public function getCachedMenuBranch(int $rootId, ?Closure $productCounts = null): ?Fluent
    {
        $isMenuRoot = $this->getCachedMenuRoots(productCounts: $productCounts)->contains(fn (Fluent $root): bool => (int) $root->get('id') === $rootId);

        return $isMenuRoot ? $this->getCachedFacetBranch(rootId: $rootId, offerType: null, dealId: null, filters: [], productCountFilters: [], productCounts: $productCounts) : null;
    }

    /** @return array{categories: array<int, array<string, mixed>>, last_page: int} */
    public function getFindWhatYouNeedPage(int $page, ?Closure $productCounts = null): array
    {
        $rootIds = $this->getCachedMenuRoots(productCounts: $productCounts)
            ->filter(fn (Fluent $root): bool => (int) $root->get(self::CHILD_COUNT_ATTRIBUTE) > 0)
            ->map(fn (Fluent $root): int => (int) $root->get('id'))
            ->values()
            ->all();
        $offset = (max(1, $page) - 1) * self::FIND_WHAT_YOU_NEED_PAGE_SIZE;
        $categories = [];

        foreach (array_slice($rootIds, $offset, self::FIND_WHAT_YOU_NEED_PAGE_SIZE) as $index => $rootId) {
            $branch = $this->getCachedFacetBranch(rootId: $rootId, offerType: null, dealId: null, filters: [], productCountFilters: [], productCounts: $productCounts);

            if ($branch !== null) {
                $categories[$offset + $index] = $this->getFindWhatYouNeedCategory(branch: $branch);
            }
        }

        return [
            'categories' => $categories,
            'last_page' => max(1, (int) ceil(count($rootIds) / self::FIND_WHAT_YOU_NEED_PAGE_SIZE)),
        ];
    }

    /** @return array<string, mixed> */
    private function getFindWhatYouNeedCategory(Fluent $branch): array
    {
        return [
            ...$branch->toArray(),
            'childes' => $branch->get('childes', new SupportCollection)
                ->take(self::FIND_WHAT_YOU_NEED_CHILD_LIMIT)
                ->map(fn (Fluent $child): array => $child->toArray() + [
                    'subCategoryProduct_count' => $child->get(self::SUB_CATEGORY_PRODUCT_COUNT_ATTRIBUTE) ?? 0,
                ])
                ->values()
                ->all(),
        ];
    }

    public function getCachedHeaderList(int $limit, ?Closure $productCounts = null): SupportCollection
    {
        $limit = max(1, $limit);

        return AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS],
            key: self::HEADER_LIST_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => getDefaultLanguage(), 'limit' => $limit],
            build: fn (): SupportCollection => $this->getFacetNodes(categories: $this->getList(
                dataLimit: $limit,
                page: 1,
                relations: ['childes.childes'],
                sortBy: self::SORT_LIST_PRIORITY,
                position: self::POSITION_CATEGORY,
                withProductCounts: true,
                productCounts: $productCounts,
            )->getCollection()),
        );
    }

    public function getCachedPositionList(int $position, ?int $parentId = null, ?string $sortBy = null): Collection
    {
        $position = in_array($position, [self::POSITION_CATEGORY, self::POSITION_SUB_CATEGORY, self::POSITION_SUB_SUB_CATEGORY], true)
            ? $position
            : self::POSITION_CATEGORY;
        $sortBy = in_array($sortBy, self::POSITION_LIST_SORTS, true) ? $sortBy : self::SORT_PRIORITY;
        $locale = getDefaultLanguage();

        return AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS],
            key: self::POSITION_LIST_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => $locale, 'position' => $position, 'sort' => $sortBy, 'parent_id' => $parentId],
            build: fn (): Collection => $this->getList(
                dataLimit: 'all',
                relations: ['translations' => fn ($query) => $query->where('locale', $locale)],
                withCount: [$this->getProductRelationForPosition($position).' as product_count' => fn (Builder $query) => $query->active()],
                sortBy: $sortBy,
                position: $position,
                parentIds: $parentId === null ? [] : [$parentId],
            ),
        );
    }

    public function getCachedFindWhatYouNeedList(): Collection
    {
        return AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS],
            key: self::FIND_WHAT_YOU_NEED_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => getDefaultLanguage()],
            build: fn (): Collection => $this->getFindWhatYouNeedList(),
        );
    }

    public function getCachedFacetTree(
        ?string $offerType = null,
        ?int $dealId = null,
        array $filters = [],
        array $productCountFilters = [],
        ?Closure $productCounts = null,
    ): SupportCollection {
        $filters = array_intersect_key($filters, array_flip(self::FACET_FILTER_KEYS));
        $productCountFilters = array_intersect_key($productCountFilters, array_flip(self::FACET_COUNT_FILTER_KEYS));

        return AppCache::rememberStale(
            group: [CacheGroup::CATEGORIES, CacheGroup::PRODUCTS, CacheGroup::PROMOTIONS],
            key: self::FACET_TREE_CACHE_KEY,
            params: [
                'module' => $this->businessModule(),
                'locale' => getDefaultLanguage(),
                'offer' => in_array($offerType, ProductRetailService::STOREFRONT_OFFER_TYPES, true) ? $offerType : null,
                'deal_id' => $dealId,
                'filters' => $filters,
                'count_filters' => $productCountFilters,
            ],
            build: fn (): SupportCollection => $this->getFacetNodes(categories: $this->getList(
                dataLimit: 'all',
                filters: $filters,
                sortBy: self::SORT_LIST_PRIORITY,
                withProductCounts: true,
                productCountFilters: $productCountFilters,
                productCounts: $productCounts,
            )),
        );
    }

    protected function getFacetNodes(Collection $categories): SupportCollection
    {
        return $categories->toBase()->map(fn (Category $category): Fluent => new Fluent([
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'icon_full_url' => $category->icon_full_url,
            'product_count' => $category->product_count,
            'sub_category_product_count' => $category->sub_category_product_count,
            'sub_sub_category_product_count' => $category->sub_sub_category_product_count,
            'childes' => $this->getFacetNodes(categories: $category->relationLoaded('childes') ? $category->childes : new Collection),
        ]));
    }

    public function getCachedFacetBranches(
        array $selectedIds = [],
        ?string $offerType = null,
        ?int $dealId = null,
        array $filters = [],
        array $productCountFilters = [],
        ?Closure $productCounts = null,
    ): SupportCollection {
        $facetArguments = [
            'offerType' => $offerType,
            'dealId' => $dealId,
            'filters' => $filters,
            'productCountFilters' => $productCountFilters,
            'productCounts' => $productCounts,
        ];
        $roots = AppCache::rememberStale(
            group: self::FACET_CACHE_GROUPS,
            key: self::FACET_ROOTS_CACHE_KEY,
            params: $this->getFacetCacheParams(...$facetArguments),
            build: fn (): SupportCollection => $this->getRootNodes(
                filters: array_intersect_key($filters, array_flip(self::FACET_FILTER_KEYS)),
                productCountFilters: array_intersect_key($productCountFilters, array_flip(self::FACET_COUNT_FILTER_KEYS)),
                productCounts: $productCounts,
            ),
        );

        return $this->expandFacetRoots(
            roots: $roots,
            selectedIds: $selectedIds,
            getBranch: fn (int $rootId): ?Fluent => $this->getCachedFacetBranch(...$facetArguments, rootId: $rootId),
        );
    }

    public function expandFacetRoots(SupportCollection $roots, array $selectedIds, Closure $getBranch): SupportCollection
    {
        $selectedIds = $this->getPositiveIds(ids: $selectedIds);

        if ($selectedIds === []) {
            return $roots;
        }

        $expandedRoots = [];

        foreach ($this->getFacetRootIds(ids: $selectedIds) as $rootId) {
            $branch = $getBranch($rootId);

            if ($branch !== null) {
                $expandedRoots[$rootId] = $this->getFacetBranches(tree: new SupportCollection([$branch]), selectedIds: $selectedIds)->first();
            }
        }

        return $roots->map(fn (Fluent $root): Fluent => $expandedRoots[(int) $root->get('id')] ?? $root)->values();
    }

    /** @return array{depth: int, children: SupportCollection}|null */
    public function getCachedFacetChildren(
        int $parentId,
        ?string $offerType = null,
        ?int $dealId = null,
        array $filters = [],
        array $productCountFilters = [],
        ?Closure $productCounts = null,
    ): ?array {
        $rootId = $this->getFacetRootIds(ids: [$parentId])[0] ?? null;
        $branch = $rootId === null ? null : $this->getCachedFacetBranch(
            rootId: $rootId,
            offerType: $offerType,
            dealId: $dealId,
            filters: $filters,
            productCountFilters: $productCountFilters,
            productCounts: $productCounts,
        );

        return $branch === null ? null : $this->findFacetChildren(tree: new SupportCollection([$branch]), parentId: $parentId);
    }

    private function getCachedFacetBranch(
        int $rootId,
        ?string $offerType,
        ?int $dealId,
        array $filters,
        array $productCountFilters,
        ?Closure $productCounts,
    ): ?Fluent {
        $facetArguments = [
            'offerType' => $offerType,
            'dealId' => $dealId,
            'filters' => $filters,
            'productCountFilters' => $productCountFilters,
            'productCounts' => $productCounts,
        ];

        return AppCache::rememberStale(
            group: self::FACET_CACHE_GROUPS,
            key: self::FACET_BRANCH_CACHE_KEY,
            params: [...$this->getFacetCacheParams(...$facetArguments), 'root_id' => $rootId],
            build: fn (): ?Fluent => $this->getFacetBranch(rootId: $rootId, filters: $filters, productCountFilters: $productCountFilters, productCounts: $productCounts),
        );
    }

    private function getFacetBranch(int $rootId, array $filters, array $productCountFilters, ?Closure $productCounts): ?Fluent
    {
        return $this->getFacetNodes(categories: $this->getList(
            dataLimit: 'all',
            filters: [...array_intersect_key($filters, array_flip(self::FACET_FILTER_KEYS)), 'id' => $rootId],
            sortBy: self::SORT_OLDEST_ID,
            withProductCounts: true,
            productCountFilters: array_intersect_key($productCountFilters, array_flip(self::FACET_COUNT_FILTER_KEYS)),
            productCounts: $productCounts,
        ))->first();
    }

    /** @return array<string, mixed> */
    private function getFacetCacheParams(?string $offerType, ?int $dealId, array $filters, array $productCountFilters, ?Closure $productCounts): array
    {
        return [
            'module' => $this->businessModule(),
            'locale' => getDefaultLanguage(),
            'offer' => in_array($offerType, ProductRetailService::STOREFRONT_OFFER_TYPES, true) ? $offerType : null,
            'deal_id' => $dealId,
            'filters' => array_intersect_key($filters, array_flip(self::FACET_FILTER_KEYS)),
            'count_filters' => array_intersect_key($productCountFilters, array_flip(self::FACET_COUNT_FILTER_KEYS)),
        ];
    }

    /** @return array<int, int> */
    public function getFacetRootIds(array $ids): array
    {
        $ids = $this->getPositiveIds(ids: $ids);
        $rootIds = [];

        for ($depth = self::POSITION_CATEGORY; $ids !== [] && $depth <= self::POSITION_SUB_SUB_CATEGORY; $depth++) {
            $parents = $this->query()->whereIn('id', $ids)->pluck('parent_id', 'id');

            foreach ($parents as $id => $parentId) {
                if ((int) $parentId === 0) {
                    $rootIds[] = (int) $id;
                }
            }

            $ids = $this->getPositiveIds(ids: $parents->filter(fn ($parentId): bool => (int) $parentId > 0)->values()->all());
        }

        return array_values(array_unique($rootIds));
    }

    public function getFacetBranches(SupportCollection $tree, array $selectedIds): SupportCollection
    {
        $selectedIds = $this->getPositiveIds(ids: $selectedIds);

        return $tree->map(function (Fluent $node) use ($selectedIds): Fluent {
            $children = $node->get('childes', new SupportCollection);
            $isExpanded = in_array((int) $node->get('id'), $selectedIds, true)
                || $this->hasFacetDescendant(nodes: $children, ids: $selectedIds);

            return new Fluent([
                ...$node->getAttributes(),
                self::CHILD_COUNT_ATTRIBUTE => $children->count(),
                'childes' => $isExpanded ? $this->getFacetBranches(tree: $children, selectedIds: $selectedIds) : new SupportCollection,
            ]);
        })->values();
    }

    /** @return array{depth: int, children: SupportCollection}|null */
    public function findFacetChildren(SupportCollection $tree, int $parentId, int $depth = self::POSITION_SUB_CATEGORY): ?array
    {
        foreach ($tree as $node) {
            $children = $node->get('childes', new SupportCollection);

            if ((int) $node->get('id') === $parentId) {
                return ['depth' => $depth, 'children' => $this->getFacetBranches(tree: $children, selectedIds: [])];
            }

            $found = $this->findFacetChildren(tree: $children, parentId: $parentId, depth: $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function hasFacetDescendant(SupportCollection $nodes, array $ids): bool
    {
        return $nodes->contains(fn (Fluent $node): bool => in_array((int) $node->get('id'), $ids, true)
            || $this->hasFacetDescendant(nodes: $node->get('childes', new SupportCollection), ids: $ids));
    }

    /** @return array<int, int> */
    private function getPositiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn ($id): int => is_numeric($id) ? (int) $id : 0, $ids),
            static fn (int $id): bool => $id > 0,
        )));
    }

    public function create(
        array $data,
        int $position = self::POSITION_CATEGORY,
        ?UploadedFile $image = null,
        ?UploadedFile $metaImage = null,
    ): ?Model {
        if ($position > $this->maxPosition()) {
            return null;
        }

        $parentId = $position === self::POSITION_CATEGORY ? 0 : (int) ($data['parent_id'] ?? 0);
        $businessModule = $this->resolveBusinessModule($position, $parentId);

        if ($businessModule === null) {
            return null;
        }

        return DB::transaction(function () use ($data, $position, $parentId, $businessModule, $image, $metaImage): Model {
            $name = $this->defaultLocaleValue($data, 'name');

            $category = $this->query()->create([
                'name' => $name,
                'slug' => $this->uniqueSlug(base: slugFromText(text: $name, fallback: 'category'), query: $this->model->newQuery()),
                'icon' => $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $image),
                'icon_storage_type' => $image !== null ? $this->storageDisk() : null,
                'parent_id' => $parentId,
                'position' => $position,
                'priority' => $data['priority'] ?? 0,
                $this->homeStatusColumn() => 1,
                'business_module' => $businessModule,
            ]);

            $this->syncTranslations($category->id, $data);
            $this->syncSeoMetaInfo($category, $data, $metaImage, $image);

            if ($position === self::POSITION_CATEGORY) {
                $this->getAddTaxData(
                    taxableType: Category::class,
                    taxableId: $category->id,
                    taxIds: $data['tax_ids'] ?? [],
                    businessModule: $this->businessModule(),
                );
            }

            return $category;
        });
    }

    public function isSubCategoryMovingToNewParent(mixed $id, ?int $parentId): bool
    {
        if ($parentId === null) {
            return false;
        }

        $category = $this->query()->find($id);

        return $category !== null
            && $category->position === self::POSITION_SUB_CATEGORY
            && (int) $category->parent_id !== $parentId;
    }

    public function update(
        mixed $id,
        array $data,
        ?UploadedFile $image = null,
        ?UploadedFile $metaImage = null,
    ): ?Model {
        $category = $this->query()->with('taxVats')->find($id);

        if ($category === null) {
            return null;
        }

        $parentId = isset($data['parent_id']) && $data['parent_id'] ? (int) $data['parent_id'] : null;

        if ($parentId !== null && $this->resolveBusinessModule($category->position, $parentId) === null) {
            return null;
        }

        return DB::transaction(function () use ($category, $data, $parentId, $image, $metaImage): Model {
            $columns = ['priority' => $data['priority'] ?? 0];

            if ($name = $this->defaultLocaleValue($data, 'name')) {
                $columns['name'] = $name;
            }

            if ($name && ($name !== $category->getRawOriginal('name') || empty($category->slug))) {
                $columns['slug'] = $this->uniqueSlug(base: slugFromText(text: $name, fallback: 'category'), query: $this->model->newQuery(), ignoreId: $category->id);
            }

            if ($image !== null) {
                $columns['icon'] = $this->updateFile(self::IMAGE_DIRECTORY, $category->icon, 'webp', $image);
                $columns['icon_storage_type'] = $this->storageDisk();
            }

            if ($parentId !== null) {
                $columns['parent_id'] = $parentId;
            }

            if ($category->position === self::POSITION_CATEGORY) {
                $columns[$this->homeStatusColumn()] = $data[$this->homeStatusColumn()] ?? 0;
            }

            $category->fill($columns)->touch();

            $this->syncTranslations($category->id, $data);
            $this->syncSeoMetaInfo($category, $data, $metaImage);

            $this->getUpdateTaxData(
                taxableType: Category::class,
                taxableId: $category->id,
                taxIds: $data['tax_ids'] ?? [],
                oldTaxIds: $category->taxVats->pluck('tax_id')->toArray(),
                businessModule: $this->businessModule(),
            );

            return $category->refresh();
        });
    }

    public function delete(mixed $id): bool
    {
        return $this->deleteWithDescendants(id: $id) !== [];
    }

    public function deleteWithDescendants(mixed $id): array
    {
        $category = $this->query()->with('childes.childes')->find($id);

        if ($category === null) {
            return [];
        }

        return DB::transaction(function () use ($category): array {
            $descendants = $category->childes->flatMap(fn (Model $child): array => [...$child->childes, $child]);
            $descendantIds = $descendants->pluck('id')->all();
            $deletedIds = array_map('intval', [...$descendantIds, $category->id]);
            $iconPaths = collect([...$descendants, $category])
                ->filter(fn (Model $deletedCategory): bool => (bool) $deletedCategory->icon)
                ->map(fn (Model $deletedCategory): string => self::IMAGE_DIRECTORY.$deletedCategory->icon)
                ->all();

            DB::afterCommit(function () use ($iconPaths): void {
                foreach ($iconPaths as $iconPath) {
                    $this->deleteFile(filePath: $iconPath);
                }
            });

            $this->deleteTranslations($deletedIds);
            $this->deleteSeoMetaInfo($deletedIds);

            Taxable::query()
                ->where('taxable_type', Category::class)
                ->whereIn('taxable_id', $deletedIds)
                ->delete();

            AppCache::forgetGroup(CacheGroup::SETTINGS);

            $this->query()->whereIn('id', $descendantIds)->delete();

            return $category->delete() ? $deletedIds : [];
        });
    }

    public function getMoveTargetOptions(int $position, ?string $searchValue = null, ?int $dataLimit = null, ?int $excludeId = null): SupportCollection
    {
        $categories = $this->getList(
            searchValue: $searchValue,
            dataLimit: $dataLimit === null ? 'all' : $dataLimit + 1,
            page: 1,
            relations: ['translations', 'parent.translations'],
            sortBy: self::SORT_NAME_ASC,
            position: $position,
        );

        return collect($dataLimit === null ? $categories : $categories->items())
            ->reject(fn (Model $category): bool => $excludeId !== null && (int) $category['id'] === $excludeId)
            ->when($dataLimit !== null, fn (SupportCollection $options) => $options->take($dataLimit))
            ->map(fn (Model $category): array => [
                'id' => $category['id'],
                'name' => $category->parent?->name ? $category['name'].' ('.$category->parent->name.')' : $category['name'],
            ])->values();
    }

    public function isDuplicateName(string $name, int $position, ?int $parentId = null, mixed $excludeId = null, ?string $locale = null): bool
    {
        return $this->isLocaleValueTaken(
            query: $this->query()
                ->where('position', $position)
                ->when(! empty($parentId), fn (Builder $query) => $query->where('parent_id', $parentId)),
            field: 'name',
            locale: $locale ?? getSystemDefaultLanguage(),
            value: $name,
            excludeId: $excludeId,
        );
    }

    private function listQuery(?int $position, ?string $searchValue, array $parentIds, array $relations = []): Builder
    {
        return $this->relationQuery($relations)
            ->when($position !== null, fn (Builder $builder) => $builder->where('position', $position))
            ->when(! empty($parentIds), fn (Builder $builder) => $builder->whereIn('parent_id', $parentIds))
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $likeValue = $this->escapeLikeWildcards($searchValue);
                $inner->where('name', 'like', "%{$likeValue}%")
                    ->when(is_numeric($searchValue), fn (Builder $matched) => $matched->orWhere('id', 'like', "%{$searchValue}%"))
                    ->orWhereIn('id', $this->translatedIds(searchValue: $searchValue));
            }));
    }

    private function resolveBusinessModule(int $position, ?int $parentId): ?string
    {
        if ($position === self::POSITION_CATEGORY) {
            return $this->businessModule();
        }

        $parentModule = $this->query()->where('id', $parentId)->value('business_module');

        return $parentModule ?: null;
    }
}
