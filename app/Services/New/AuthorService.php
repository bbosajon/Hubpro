<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Models\Author;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Fluent;

class AuthorService extends BaseService
{
    public const UNKNOWN_ID = 0;

    public const UNKNOWN_NAME = 'Unknown';

    private const PRODUCT_COUNT_ALIAS = 'digital_product_author_count';

    private const RANKED_LIST_CACHE_KEY = 'authors.ranked';

    private const OFFER_FACET_LIST_CACHE_KEY = 'authors.offer-facets';

    private const RANKED_ROWS_CACHE_KEY = 'authors.ranked-rows';

    public function __construct(Author $author)
    {
        parent::__construct($author);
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
            ->when($searchValue, fn (Builder $builder) => $builder->where('name', 'like', "%{$searchValue}%"));

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function getListRankedByProducts(
        int $unattachedProductCount = 0,
        array|Builder $productIds = [],
        ?int $sellerId = null,
        ?array $clearanceProductIds = null,
        bool $flashDealOnly = false,
        bool $includeWithoutProducts = false,
    ): Collection {
        $owned = fn (Builder $product): Builder => $product
            ->active()
            ->where('product_type', ProductService::PRODUCT_TYPE_DIGITAL)
            ->when($productIds !== [], fn (Builder $inner) => $inner->whereIn('id', $productIds))
            ->when($sellerId, fn (Builder $inner) => $inner
                ->where('user_id', $sellerId)
                ->where('added_by', ProductService::ADDED_BY_SELLER));

        $list = $this->query()
            ->withCount(['digitalProductAuthor' => fn (Builder $builder) => $builder
                ->whereHas('product', fn (Builder $product) => $owned($product)
                    ->when($clearanceProductIds !== null, fn (Builder $inner) => $inner->whereIn('id', $clearanceProductIds))
                    ->when($flashDealOnly, fn (Builder $inner) => $inner->whereHas('flashDealProducts.flashDeal')))])
            ->when(! $includeWithoutProducts, fn (Builder $builder) => $builder
                ->whereHas('digitalProductAuthor.product', fn (Builder $product) => $owned($product)))
            ->orderBy('name')
            ->get()
            ->sortByDesc(self::PRODUCT_COUNT_ALIAS);

        if ($unattachedProductCount > 0) {
            $list->push($this->unknownAuthor($unattachedProductCount));
        }

        return $list;
    }

    public function getFacetRowsRankedByProducts(
        int $unattachedProductCount = 0,
        array|Builder $productIds = [],
        ?int $sellerId = null,
        ?array $clearanceProductIds = null,
    ): SupportCollection {
        return $this->getListRankedByProducts(
            unattachedProductCount: $unattachedProductCount,
            productIds: $productIds,
            sellerId: $sellerId,
            clearanceProductIds: $clearanceProductIds,
        )->toBase()->map(fn (Model $row): Fluent => new Fluent([
            'id' => $row->id,
            'name' => $row->name,
            self::PRODUCT_COUNT_ALIAS => $row->{self::PRODUCT_COUNT_ALIAS},
        ]));
    }

    /** @return array<int, int> */
    public function getMatchingProductIds(string $keyword): array
    {
        return $this->model->digitalProductAuthor()->getRelated()->newQuery()
            ->whereIn('author_id', $this->query()->where('name', 'like', "%{$keyword}%")->select('id'))
            ->pluck('product_id')
            ->all();
    }

    public function getAttachedProductIds(array $ownerIds = []): array
    {
        return $this->getAttachedProductIdQuery(ownerIds: $ownerIds)
            ->distinct()
            ->pluck('product_id')
            ->map(intval(...))
            ->all();
    }

    public function getAttachedProductIdQuery(array $ownerIds = []): Builder
    {
        return $this->model->digitalProductAuthor()->getRelated()->newQuery()
            ->whereIn('author_id', $this->query()
                ->when($ownerIds !== [], fn (Builder $query) => $query->whereIn('id', $ownerIds))
                ->select('id'))
            ->whereNotNull('product_id')
            ->select('product_id');
    }

    private function unknownAuthor(int $productCount): Model
    {
        $unknown = new Author([
            'name' => translate(self::UNKNOWN_NAME),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $unknown->id = self::UNKNOWN_ID;
        $unknown->{self::PRODUCT_COUNT_ALIAS} = $productCount;

        return $unknown;
    }

    public function resolveIds(array $names): array
    {
        $ids = [];

        foreach (array_filter($names) as $name) {
            $ids[] = $this->query()->updateOrCreate(['name' => $name], ['name' => $name])->id;
        }

        return $ids;
    }

    public function getCachedListRankedByProducts(int $unattachedProductCount = 0, bool $includeWithoutProducts = false): Collection
    {
        $list = clone AppCache::rememberStale(
            group: [CacheGroup::TAXONOMY, CacheGroup::PRODUCTS],
            key: self::RANKED_LIST_CACHE_KEY,
            params: ['include_without_products' => $includeWithoutProducts],
            build: fn (): Collection => $this->getListRankedByProducts(includeWithoutProducts: $includeWithoutProducts),
        );

        if ($unattachedProductCount > 0) {
            $list->push($this->unknownAuthor($unattachedProductCount));
        }

        return $list;
    }

    public function getCachedFacetRowsRankedByProducts(int $unattachedProductCount = 0): SupportCollection
    {
        $rows = AppCache::rememberStale(
            group: [CacheGroup::TAXONOMY, CacheGroup::PRODUCTS],
            key: self::RANKED_ROWS_CACHE_KEY,
            build: fn (): SupportCollection => $this->getListRankedByProducts()->toBase()->map(fn (Model $row): Fluent => $this->getFacetRow(row: $row))->values(),
        );

        return $unattachedProductCount > 0
            ? $rows->concat([$this->getFacetRow(row: $this->unknownAuthor($unattachedProductCount))])->values()
            : $rows;
    }

    private function getFacetRow(Model $row): Fluent
    {
        return new Fluent([
            'id' => $row->id,
            'name' => $row->name,
            self::PRODUCT_COUNT_ALIAS => $row->{self::PRODUCT_COUNT_ALIAS},
        ]);
    }

    public function getCachedOfferFacetList(
        ?string $offerType,
        ?int $dealId,
        array|Builder $productIds,
        int $unattachedProductCount = 0,
    ): Collection {

        $list = clone AppCache::rememberStale(
            group: [CacheGroup::TAXONOMY, CacheGroup::PRODUCTS, CacheGroup::PROMOTIONS],
            key: self::OFFER_FACET_LIST_CACHE_KEY,
            params: [
                'offer' => in_array($offerType, ProductRetailService::STOREFRONT_OFFER_TYPES, true) ? $offerType : null,
                'deal_id' => $dealId,
                'product_ids' => $this->productIdsCacheParam($productIds),
            ],
            build: fn (): Collection => $this->getListRankedByProducts(productIds: $productIds),
        );

        if ($unattachedProductCount > 0) {
            $list->push($this->unknownAuthor($unattachedProductCount));
        }

        return $list;
    }

    private function productIdsCacheParam(array|Builder $productIds): array|string
    {
        if ($productIds instanceof Builder) {
            return md5($productIds->toRawSql());
        }

        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        sort($productIds);

        return $productIds;
    }
}
