<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Models\RestockProduct;
use App\Services\BaseService;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

class RestockProductService extends BaseService
{
    public const FILTER_SELLER_ID = 'seller_id';

    public const FILTER_ADDED_BY = 'added_by';

    public const FILTER_BRAND_ID = 'brand_id';

    public const FILTER_CATEGORY_ID = 'category_id';

    public const FILTER_SUB_CATEGORY_ID = 'sub_category_id';

    public const FILTER_DATE_RANGE = 'date_range';

    public const SORT_RECENTLY_UPDATED = 'recently-updated';

    public const ADDED_BY_IN_HOUSE = 'in_house';

    public const FILTER_PRODUCT_IDS = 'product_ids';

    public const FILTER_CUSTOMER_ID = 'customer_id';

    public const FILTER_BRAND_IDS = 'brand_ids';

    private const PRODUCT_OWNER_INDEX = 'idx_products_added_by_user_id';

    private const DELETE_CHUNK_SIZE = 500;

    private const SCOPED_FILTER_KEYS = [
        self::FILTER_SELLER_ID,
        self::FILTER_ADDED_BY,
        self::FILTER_DATE_RANGE,
        self::FILTER_BRAND_ID,
        self::FILTER_CATEGORY_ID,
        self::FILTER_SUB_CATEGORY_ID,
        self::FILTER_PRODUCT_IDS,
        self::FILTER_CUSTOMER_ID,
        self::FILTER_BRAND_IDS,
    ];

    public function __construct(RestockProduct $restockProduct)
    {
        parent::__construct($restockProduct);
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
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
    ): Collection|LengthAwarePaginator {
        $query = $this->filteredQuery(filters: $filters)
            ->with($relations)
            ->withCount($withCount);

        match ($sortBy) {
            self::SORT_RECENTLY_UPDATED => $query->orderByDesc('updated_at')->orderByDesc('id'),
            default => $query->latest('id'),
        };

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, array_diff_key($filters, array_flip(self::SCOPED_FILTER_KEYS))));
    }

    public function countWaitingCustomers(array $filters = []): int
    {
        return (int) DB::query()
            ->fromSub($this->filteredQuery(filters: $filters)->withCount('restockProductCustomers')->toBase(), 'restock_requests')
            ->sum('restock_product_customers_count');
    }

    private function filteredQuery(array $filters): Builder
    {
        $sellerId = $filters[self::FILTER_SELLER_ID] ?? null;
        $addedBy = $filters[self::FILTER_ADDED_BY] ?? null;
        $dateRange = $filters[self::FILTER_DATE_RANGE] ?? [];
        $productIds = $filters[self::FILTER_PRODUCT_IDS] ?? null;
        $customerId = $filters[self::FILTER_CUSTOMER_ID] ?? null;
        $brandIds = $filters[self::FILTER_BRAND_IDS] ?? [];
        $productColumns = array_filter([
            'brand_id' => $filters[self::FILTER_BRAND_ID] ?? null,
            'category_id' => $filters[self::FILTER_CATEGORY_ID] ?? null,
            'sub_category_id' => $filters[self::FILTER_SUB_CATEGORY_ID] ?? null,
        ], static fn ($value) => $value !== null && $value !== '' && $value !== 'all');

        $query = $this->query()
            ->when(! empty($brandIds), fn (Builder $builder) => $builder->whereHas(
                'product',
                fn (Builder $product) => $product->whereIn('brand_id', $brandIds),
            ))
            ->when($productIds !== null, fn (Builder $builder) => $builder->whereIn('product_id', $productIds))
            ->when($customerId !== null, fn (Builder $builder) => $builder
                ->whereHas('restockProductCustomers', fn (Builder $customer) => $customer->where('customer_id', $customerId))
                ->whereHas('product', fn (Builder $product) => $product->active()))
            ->when($addedBy !== null, fn (Builder $builder) => $this->whereProductOwner(
                query: $builder,
                isIdBounded: is_array($filters['id'] ?? null),
                ownerCondition: fn (Builder $product) => $addedBy === self::ADDED_BY_IN_HOUSE
                    ? $product->where('added_by', 'admin')
                    : $product->where('added_by', 'seller')
                        ->when($sellerId !== null && $sellerId !== 'all', fn (Builder $scoped) => $scoped->where('user_id', $sellerId)),
            ))
            ->when($addedBy === null && $sellerId, fn (Builder $builder) => $this->whereProductOwner(
                query: $builder,
                isIdBounded: is_array($filters['id'] ?? null),
                ownerCondition: fn (Builder $product) => $product->where('added_by', 'seller')->where('user_id', $sellerId),
            ))
            ->when($productColumns !== [], fn (Builder $builder) => $builder->whereHas(
                'product',
                fn (Builder $product) => $product->where($productColumns),
            ))
            ->when(count($dateRange) === 2, fn (Builder $builder) => $builder->whereBetween('created_at', $dateRange));

        return $this->applyFilters($query, array_diff_key($filters, array_flip(self::SCOPED_FILTER_KEYS)));
    }

    private function whereProductOwner(Builder $query, bool $isIdBounded, Closure $ownerCondition): Builder
    {
        return $isIdBounded
            ? $query->whereHas('product', $ownerCondition)
            : $query->whereHasIn('product', fn (Builder $product) => $ownerCondition($product->forceIndex(self::PRODUCT_OWNER_INDEX)));
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $sellerId = $params[self::FILTER_SELLER_ID] ?? null;
        unset($params[self::FILTER_SELLER_ID]);

        $query = $this->query()
            ->with($relations)
            ->when($sellerId !== null, fn (Builder $builder) => $builder->whereHas(
                'product',
                fn (Builder $product) => $product->where('added_by', 'seller')->where('user_id', $sellerId),
            ));

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function buildVariantCode(?string $colorName, iterable $choiceOptions, array $choiceValues): string
    {
        $variantCode = $colorName ?? '';

        foreach ($choiceOptions as $choice) {
            $choiceValue = str_replace(' ', '', (string) ($choiceValues[data_get($choice, 'name')] ?? ''));
            $variantCode .= $variantCode != null ? '-'.$choiceValue : $choiceValue;
        }

        return $variantCode;
    }

    /** @return array{product_count: int, customer_count: int, latest: ?Model} */
    public function getAuthorRestockSummary(string $addedBy, int|string|null $sellerId): array
    {
        $filters = [self::FILTER_ADDED_BY => $addedBy, self::FILTER_SELLER_ID => $sellerId];

        return [
            'product_count' => $this->filteredQuery(filters: $filters)->distinct()->count('product_id'),
            'customer_count' => $this->model->restockProductCustomers()->getRelated()->newQuery()
                ->whereIn('restock_product_id', $this->filteredQuery(filters: $filters)->select('id'))
                ->count(),
            'latest' => $this->filteredQuery(filters: $filters)
                ->with(['product' => fn (BelongsTo $product) => $product
                    ->withoutGlobalScope('translate')
                    ->with(['translations' => fn (Relation $translations) => $translations->whereIn('locale', getDisplayTranslationLocales())])])
                ->withCount('restockProductCustomers')
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->first(),
        ];
    }

    /** @return array<int, array<int, ?string>> */
    public function getVariantsByProductIds(array $productIds): array
    {
        return $this->query()
            ->whereIn('product_id', $productIds)
            ->orderBy('id')
            ->get(['product_id', 'variant'])
            ->groupBy('product_id')
            ->map(static fn ($rows): array => $rows->pluck('variant')->all())
            ->all();
    }

    public function deleteBy(array $params): int
    {
        return $this->deleteEachRequest(query: $this->query()->where($params));
    }

    public function firstOrCreateForVariant(mixed $productId, ?string $variant): Model
    {
        return $this->model->newQuery()->firstOrCreate(
            ['product_id' => $productId, 'variant' => $variant],
            ['product_id' => $productId, 'variant' => $variant, 'business_module' => $this->businessModule()],
        );
    }

    public function moveDeletedProductRequestsToRetail(int $productId): int
    {
        return $this->model->newQuery()
            ->where('product_id', $productId)
            ->where('business_module', '!=', BusinessModule::RETAIL)
            ->update(['business_module' => BusinessModule::RETAIL]);
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->model->newQuery()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update($data);

        return $record->refresh();
    }

    public function deleteWithoutCustomers(): int
    {
        return $this->deleteEachRequest(query: $this->model->newQuery()->whereDoesntHave('restockProductCustomers'));
    }

    private function deleteEachRequest(Builder $query): int
    {
        $deleted = 0;

        $query->chunkById(self::DELETE_CHUNK_SIZE, function (Collection $requests) use (&$deleted): void {
            foreach ($requests as $request) {
                $deleted += (int) $request->delete();
            }
        });

        return $deleted;
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function hasCustomerRequest(mixed $productId, ?string $variant, mixed $customerId): bool
    {
        return $this->query()
            ->where(['product_id' => $productId, 'variant' => $variant])
            ->whereHas('restockProductCustomers', fn (Builder $customer) => $customer->where('customer_id', $customerId))
            ->whereHas('product', fn (Builder $product) => $product->active())
            ->exists();
    }

    /** @return array<int, int> */
    public function getCustomerRequestIds(int $customerId, ?int $restockProductId = null): array
    {
        return $this->query()
            ->when($restockProductId !== null, fn (Builder $builder) => $builder->where('id', $restockProductId))
            ->whereHas('restockProductCustomers', fn (Builder $customer) => $customer->where('customer_id', $customerId))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function getCustomerFcmTopics(int $customerId): array
    {
        return $this->query()
            ->whereHas('restockProductCustomers', fn (Builder $customer) => $customer->where('customer_id', $customerId))
            ->get()
            ->map(fn ($restockProduct) => getRestockProductFCMTopic(restockRequest: $restockProduct))
            ->all();
    }
}
