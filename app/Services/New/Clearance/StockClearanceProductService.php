<?php

namespace App\Services\New\Clearance;

use App\Enums\CacheGroup;
use App\Enums\ClearanceDiscountType;
use App\Events\StockClearanceOfferChangedEvent;
use App\Models\StockClearanceProduct;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class StockClearanceProductService extends BaseService
{
    public const PRIORITY_TYPE = 'stock_clearance_product_list_priority';

    public const VENDOR_PRIORITY_TYPE = 'stock_clearance_vendor_priority';

    public const SORT_CLEARANCE_EXPIRATION = 'clearance_expiration_date';

    public const FILTER_RUNNING = 'running';

    public const FILTER_ACTIVE = 'active';

    private const VENDOR_OFFER_IN_HOMEPAGE = 'stock_clearance_vendor_offer_in_homepage';

    private const SETUP_BY_ADMIN = 'admin';

    private const SETUP_BY_VENDOR = 'vendor';

    public const REASON_DISCOUNT_MISSING = 'discount_missing';

    public const REASON_DISCOUNT_NOT_POSITIVE = 'discount_not_positive';

    public const REASON_PERCENTAGE_OUT_OF_RANGE = 'percentage_out_of_range';

    public const REASON_ABOVE_UNIT_PRICE = 'above_unit_price';

    public const REASON_ABOVE_VARIATION_PRICE = 'above_variation_price';

    public const REASON_FLAT_SETUP_MANAGED = 'flat_setup_managed';

    public function __construct(StockClearanceProduct $stockClearanceProduct)
    {
        parent::__construct($stockClearanceProduct);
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
            ->when($searchValue, fn (Builder $builder) => $builder->whereHas(
                'product',
                fn (Builder $product) => $product->where('name', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')
            ))
            ->latest('id');

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $query = $this->query()->with($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        $record = $this->query()->create($data);
        $this->announceOfferChange(productIds: [$record->product_id]);

        return $record;
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $previousProductId = $record->product_id;
        $record->update($data);
        $this->announceOfferChange(productIds: [$previousProductId, $record->product_id]);

        return $record->refresh();
    }

    public function updateWhere(array $params, array $data): int
    {
        $productIds = $this->query()->where($params)->pluck('product_id')->all();
        $affected = $this->query()->where($params)->update($data);
        AppCache::forgetGroup(CacheGroup::PROMOTIONS);
        $this->announceOfferChange(productIds: [...$productIds, ...(isset($data['product_id']) ? [$data['product_id']] : [])]);

        return $affected;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $isUpserted = (bool) $this->query()->updateOrInsert($params, $data);
        AppCache::forgetGroup(CacheGroup::PROMOTIONS);
        $this->announceOfferChange(productIds: isset($params['product_id']) || isset($data['product_id']) ? [$params['product_id'] ?? null, $data['product_id'] ?? null] : null);

        return $isUpserted;
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        $isDeleted = (bool) $record->delete();
        $this->announceOfferChange(productIds: [$record->product_id]);

        return $isDeleted;
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        if (! empty($filters[self::FILTER_RUNNING])) {
            $query->active()->whereHas('product', fn (Builder $product) => $product->active());
        }

        if (! empty($filters[self::FILTER_ACTIVE])) {
            $query->active();
        }

        unset($filters[self::FILTER_RUNNING], $filters[self::FILTER_ACTIVE]);

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    /** @return array<int, int> */
    public function getProductIds(?string $addedBy = null, ?int $vendorId = null, bool $shownInHomepage = false, bool $running = false): array
    {
        return $this->query()
            ->when($running, fn (Builder $query) => $query->active())
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->when($vendorId !== null, fn (Builder $query) => $query->where('user_id', $vendorId))
            ->when($shownInHomepage, fn (Builder $query) => $query
                ->active()
                ->whereHas('setup', fn (Builder $setup) => $setup
                    ->where('show_in_homepage', 1)
                    ->whereIn('setup_by', getWebConfig(name: self::VENDOR_OFFER_IN_HOMEPAGE) ? [self::SETUP_BY_ADMIN, self::SETUP_BY_VENDOR] : [self::SETUP_BY_ADMIN]))
                ->whereHas('product', fn (Builder $product) => $product->active()))
            ->pluck('product_id')
            ->all();
    }

    public function getRunningDiscountQuery(): QueryBuilder
    {
        return $this->query()
            ->active()
            ->toBase()
            ->select([
                $this->model->qualifyColumn('product_id'),
                $this->model->qualifyColumn('discount_type'),
                $this->model->qualifyColumn('discount_amount'),
            ]);
    }

    public function getRunningProducts(
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
    ): Collection|LengthAwarePaginator {
        $query = $this->query()->active()->with($relations);

        $this->applyPriority($query);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page);
    }

    private function applyPriority(Builder $query): void
    {
        $priority = getWebConfig(name: self::PRIORITY_TYPE);
        $vendorPriority = getWebConfig(name: self::VENDOR_PRIORITY_TYPE);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            $query->latest('id');

            return;
        }

        if (($priority['temporary_close_sorting'] ?? null) === 'hide') {
            $query->whereHas('product', fn (Builder $product) => $product
                ->where('added_by', 'seller')->whereHas('seller.shop', fn (Builder $shop) => $shop->where('temporary_close', 0))
                ->orWhere(fn (Builder $inner) => isInHouseShopTemporarilyClosed() ? $inner : $inner->where('added_by', 'admin')));
        }

        if (($priority['out_of_stock_product'] ?? null) === 'hide') {
            $query->whereHas('product', fn (Builder $product) => $product
                ->where('product_type', 'digital')
                ->orWhere(fn (Builder $inner) => $inner->where('product_type', 'physical')->where('current_stock', '>', 0)));
        }

        if (($priority['sort_by'] ?? null) === self::SORT_CLEARANCE_EXPIRATION) {
            $query->whereHas('setup', fn (Builder $setup) => $setup->where('duration_end_date', '>=', now()));
        }

        $query->join('products', 'products.id', '=', 'stock_clearance_products.product_id')
            ->select('stock_clearance_products.*');

        if (($priority['temporary_close_sorting'] ?? null) === 'desc') {
            $inHouseClosed = (int) isInHouseShopTemporarilyClosed();

            $query->orderByRaw("CASE WHEN products.added_by = 'admin' THEN {$inHouseClosed}
                ELSE COALESCE((SELECT shops.temporary_close FROM shops WHERE shops.seller_id = products.user_id LIMIT 1), 0) END");
        }

        if (($priority['out_of_stock_product'] ?? null) === 'desc') {
            $query->orderByRaw("CASE WHEN products.product_type = 'digital' OR products.current_stock > 0 THEN 0 ELSE 1 END");
        }

        if (! empty($vendorPriority)) {
            $shopIds = implode(',', array_map('intval', $vendorPriority));
            $query->orderByRaw("FIELD(stock_clearance_products.shop_id, {$shopIds})");
        }

        match ($priority['sort_by'] ?? null) {
            'latest_created' => $query->orderByDesc('product_id'),
            'most_order' => $query->orderByRaw('(select count(*) from order_details where order_details.product_id = stock_clearance_products.product_id) desc'),
            'reviews_count' => $query->orderByRaw('(select count(*) from reviews where reviews.product_id = stock_clearance_products.product_id and reviews.status = 1) desc'),
            'rating' => $query->orderByRaw('(select avg(reviews.rating) from reviews where reviews.product_id = stock_clearance_products.product_id and reviews.status = 1) desc'),
            'a_to_z' => $query->orderBy('products.name'),
            'z_to_a' => $query->orderByDesc('products.name'),
            self::SORT_CLEARANCE_EXPIRATION => $query->orderByRaw('(select duration_end_date from stock_clearance_setups where stock_clearance_setups.id = stock_clearance_products.setup_id) asc'),
            default => $query->latest('id'),
        };

        $query->orderBy('product_id');
    }

    public function attach(Model $product, Model $config, string $addedBy, ?int $vendorId, ?int $shopId, string $discountType, mixed $discountAmount): ?Model
    {
        if ($this->findBy(params: ['product_id' => $product->id]) !== null) {
            return null;
        }

        $isFlatSetup = $config->discount_type === ClearanceDiscountType::FLAT;

        return DB::transaction(fn (): Model => $this->create([
            'added_by' => $addedBy,
            'user_id' => $vendorId,
            'shop_id' => $shopId,
            'is_active' => 1,
            'setup_id' => $config->id,
            'product_id' => $product->id,
            'discount_type' => $isFlatSetup ? ClearanceDiscountType::PERCENTAGE : $discountType,
            'discount_amount' => match (true) {
                $isFlatSetup => $config->discount_amount,
                $discountType === ClearanceDiscountType::PERCENTAGE => $discountAmount,
                default => currencyConverter(amount: $discountAmount),
            },
        ]));
    }

    /**
     * @param  array<int, array{product: Model, discount_type: ?string, discount_amount: mixed}>  $candidates
     * @return array{attached: int, reason: ?string}
     */
    public function attachMany(array $candidates, Model $config, string $addedBy, ?int $vendorId = null, ?int $shopId = null): array
    {
        foreach ($candidates as $candidate) {
            if ($this->findBy(params: ['product_id' => $candidate['product']->id]) !== null) {
                continue;
            }

            $reason = $this->validateDiscount(
                $candidate['product'],
                $config,
                $candidate['discount_type'] ?? null,
                $candidate['discount_amount'] ?? null,
            );

            if ($reason !== null) {
                return ['attached' => 0, 'reason' => $reason];
            }
        }

        $attached = 0;

        foreach ($candidates as $candidate) {
            $row = $this->attach(
                product: $candidate['product'],
                config: $config,
                addedBy: $addedBy,
                vendorId: $vendorId,
                shopId: $shopId,
                discountType: $candidate['discount_type'] ?? ClearanceDiscountType::PERCENTAGE,
                discountAmount: $candidate['discount_amount'] ?? null,
            );

            $attached += $row === null ? 0 : 1;
        }

        return ['attached' => $attached, 'reason' => null];
    }

    public function updateDiscount(mixed $productId, string $discountType, mixed $discountAmount, ?int $vendorId = null, ?string $addedBy = null): bool
    {
        $isUpdated = (bool) $this->query()
            ->where('product_id', $productId)
            ->when($vendorId !== null, fn (Builder $query) => $query->where('user_id', $vendorId))
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->update([
                'discount_type' => $discountType,
                'discount_amount' => $discountType === ClearanceDiscountType::PERCENTAGE ? $discountAmount : currencyConverter(amount: $discountAmount),
            ]);

        if ($isUpdated) {
            AppCache::forgetGroup(CacheGroup::PROMOTIONS);
            $this->announceOfferChange(productIds: [$productId]);
        }

        return $isUpdated;
    }

    public function updateStatus(mixed $productId, bool $status, ?int $vendorId = null, ?string $addedBy = null): bool
    {
        $isUpdated = (bool) $this->query()
            ->where('product_id', $productId)
            ->when($vendorId !== null, fn (Builder $query) => $query->where('user_id', $vendorId))
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->update(['is_active' => (int) $status]);

        if ($isUpdated) {
            AppCache::forgetGroup(CacheGroup::PROMOTIONS);
            $this->announceOfferChange(productIds: [$productId]);
        }

        return $isUpdated;
    }

    public function applyFlatDiscountToProducts(mixed $setupId, mixed $discountAmount): bool
    {
        $isUpdated = (bool) $this->query()->where('setup_id', $setupId)->update([
            'discount_type' => ClearanceDiscountType::PERCENTAGE,
            'discount_amount' => $discountAmount,
        ]);
        AppCache::forgetGroup(CacheGroup::PROMOTIONS);
        $this->announceOfferChange(productIds: $this->query()->where('setup_id', $setupId)->pluck('product_id')->all());

        return $isUpdated;
    }

    public function detach(mixed $productId, ?int $vendorId = null, ?string $addedBy = null): bool
    {
        $isDeleted = (bool) $this->query()
            ->where('product_id', $productId)
            ->when($vendorId !== null, fn (Builder $query) => $query->where('user_id', $vendorId))
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->delete();

        if ($isDeleted) {
            AppCache::forgetGroup(CacheGroup::PROMOTIONS);
            $this->announceOfferChange(productIds: [$productId]);
        }

        return $isDeleted;
    }

    public function detachAll(string $addedBy, ?int $vendorId = null): bool
    {
        $detachedQuery = fn (): Builder => $this->query()
            ->where('added_by', $addedBy)
            ->when($vendorId !== null, fn (Builder $query) => $query->where('user_id', $vendorId));
        $productIds = $detachedQuery()->pluck('product_id')->all();
        $isDeleted = (bool) $detachedQuery()->delete();

        if ($isDeleted) {
            AppCache::forgetGroup(CacheGroup::PROMOTIONS);
            $this->announceOfferChange(productIds: $productIds);
        }

        return $isDeleted;
    }

    public function validateDiscountUpdate(Model $product, Model $config, ?string $discountType, mixed $discountAmount): ?string
    {
        if ($config->discount_type === ClearanceDiscountType::FLAT) {
            return self::REASON_FLAT_SETUP_MANAGED;
        }

        return $this->validateDiscount(
            product: $product,
            config: $config,
            discountType: $discountType,
            discountAmount: $discountAmount,
        );
    }

    public function validateDiscount(Model $product, Model $config, ?string $discountType, mixed $discountAmount): ?string
    {
        if ($config->discount_type === ClearanceDiscountType::FLAT) {
            return null;
        }

        if ($discountAmount === null || $discountAmount === '') {
            return self::REASON_DISCOUNT_MISSING;
        }

        if ($discountAmount <= 0) {
            return self::REASON_DISCOUNT_NOT_POSITIVE;
        }

        if ($discountType === ClearanceDiscountType::PERCENTAGE) {
            return $discountAmount < 1 || $discountAmount > 100 ? self::REASON_PERCENTAGE_OUT_OF_RANGE : null;
        }

        $flatDiscountAmount = currencyConverter(amount: $discountAmount);
        $variationPrices = $this->variationPrices($product);

        if ($variationPrices === []) {
            return $flatDiscountAmount > $product->unit_price ? self::REASON_ABOVE_UNIT_PRICE : null;
        }

        return $flatDiscountAmount > min($variationPrices) ? self::REASON_ABOVE_VARIATION_PRICE : null;
    }

    public function isDiscountBelowProductPrice(?Model $stockClearanceProduct): bool
    {
        $isFlatUnderProductWiseSetup = $stockClearanceProduct !== null
            && $stockClearanceProduct->discount_type === ClearanceDiscountType::FLAT
            && $stockClearanceProduct->setup?->discount_type === ClearanceDiscountType::PRODUCT_WISE;

        if (! $isFlatUnderProductWiseSetup) {
            return true;
        }

        $product = $stockClearanceProduct->product;
        $prices = array_merge([$product?->unit_price], $this->variationPrices($product));

        return min(array_filter($prices, static fn ($price) => $price !== null)) >= $stockClearanceProduct->discount_amount;
    }

    /**
     * @return array<int, float>
     */
    private function variationPrices(?Model $product): array
    {
        if (empty($product->variation) || $product->variation === '[]') {
            return [];
        }

        $variation = is_array($product->variation) ? $product->variation : json_decode($product->variation, true);

        return is_array($variation) ? array_column($variation, 'price') : [];
    }

    private function announceOfferChange(?array $productIds): void
    {
        event(new StockClearanceOfferChangedEvent(
            productIds: $productIds === null ? null : array_values(array_filter($productIds, fn (mixed $productId): bool => $productId !== null)),
        ));
    }
}
