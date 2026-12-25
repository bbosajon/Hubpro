<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Enums\VendorStatus;
use App\Models\Review;
use App\Models\Seller;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\FileManagerTrait;
use App\Utils\VendorVerificationCriteria;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator as PagePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VendorService extends BaseService
{
    use FileManagerTrait {
        upload as private;
        update as private;
        delete as private;
        fileUpload as private;
        setStorageConnectionEnvironment as private;
    }

    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public const SORT_NAME_ASC = 'a-z';

    public const SORT_WISHLIST_COUNT = 'most-favorite';

    public const SORT_TOTAL_EARNING = 'total-earning';

    public const FILTER_STATUS_EXCEPT = 'status_except';

    public const FILTER_HAS_EARNING = 'has_earning';

    public const FILTER_HAS_WISHLISTED_PRODUCTS = 'has_wishlisted_products';

    public const FILTER_JOINED_BETWEEN = 'joined_between';

    public const FILTER_HAS_APPROVED_PRODUCTS_IN_BUSINESS_MODULE = 'has_approved_products_in_business_module';

    public const FILTER_VERIFIED = 'is_verified';

    public const FILTER_HAS_SHOP = 'has_shop';

    private const WEBSITE_CONFIG_TABLE = 'tenant_domain_configs';

    private const WEBSITE_WWW_PREFIX = 'www.';

    private const WEBSITE_SUB_DOMAIN_TYPE = 'sub-domain';

    public const STATUS_APPROVED = VendorStatus::APPROVED;

    public const STATUS_PENDING = VendorStatus::PENDING;

    public const STATUS_REJECTED = VendorStatus::REJECTED;

    public const STATUS_SUSPENDED = VendorStatus::SUSPENDED;

    private const VERIFICATION_METRICS_CACHE_KEY = 'vendors.verification-metrics';

    private const VERIFICATION_CANDIDATE_COUNT_CACHE_KEY = 'vendors.verification-candidate-count';

    private const VENDOR_CARD_POOL_CACHE_KEY = 'vendors.card-pool';

    private const VENDOR_CARD_POOL_SIZE = 50;

    private const VENDOR_CARD_COLUMNS = ['id', 'status', 'is_verified'];

    private const VENDOR_CARD_SHOP_COLUMNS = [
        'id',
        'seller_id',
        'name',
        'slug',
        'image',
        'image_storage_type',
        'temporary_close',
        'vacation_status',
        'vacation_duration_type',
        'vacation_start_date',
        'vacation_end_date',
        'vacation_modules',
    ];

    public const IMAGE_DIRECTORY = 'seller/';

    public const DEFAULT_IMAGE = 'def.png';

    private const TERMINAL_ORDER_STATUSES = ['delivered', 'canceled', 'returned', 'failed'];

    private const DELIVERED_ORDER_STATUS = 'delivered';

    private const SELLER_IS_SELLER = 'seller';

    private const WHOLESALE_MINIMUM_ORDER_AMOUNT_STATUS_SETTING = 'wholesale_vendor_can_set_minimum_order_amount';

    private const WHOLESALE_MINIMUM_ORDER_AMOUNT_BY_SELLER_SETTING = 'wholesale_vendor_minimum_order_amount_status';

    private const POS_SETTING = 'seller_pos';

    private const POS_STATUS_OFF = 0;

    public function __construct(Seller $seller)
    {
        parent::__construct($seller);
    }

    public function canSetWholesaleMinimumOrderAmount(): bool
    {
        return function_exists('businessModuleManager')
            && businessModuleManager()->isAvailableInPanel(BusinessModule::WHOLESALE)
            && (bool) getWebConfig(name: self::WHOLESALE_MINIMUM_ORDER_AMOUNT_STATUS_SETTING)
            && (bool) getWebConfig(name: self::WHOLESALE_MINIMUM_ORDER_AMOUNT_BY_SELLER_SETTING);
    }

    public function isPosEnabled(int $vendorId): bool
    {
        $posStatus = $this->query()->whereKey($vendorId)->value('pos_status');

        return $posStatus !== null
            && (int) $posStatus !== self::POS_STATUS_OFF
            && (int) getWebConfig(name: self::POS_SETTING) !== self::POS_STATUS_OFF;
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
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('f_name', 'like', "%{$searchValue}%")
                    ->orWhere('l_name', 'like', "%{$searchValue}%")
                    ->orWhereRaw("CONCAT(f_name, ' ', l_name) like ?", ["%{$searchValue}%"])
                    ->orWhere('email', 'like', "%{$searchValue}%")
                    ->orWhere('phone', 'like', "%{$searchValue}%")
                    ->when(is_numeric($searchValue), fn (Builder $query) => $query->orWhere('id', $searchValue))
                    ->orWhereHas('shop', fn (Builder $shop) => $shop->where('name', 'like', "%{$searchValue}%"));
            }));

        match ($sortBy) {
            self::SORT_LATEST => $query->latest('id'),
            self::SORT_OLDEST => $query->oldest('id'),
            self::SORT_NAME_ASC => $query->orderBy('f_name'),
            self::SORT_WISHLIST_COUNT => $query->orderByDesc('wishlist_count'),
            self::SORT_TOTAL_EARNING => $query->withSum('wallet as total_earning_sum', 'total_earning')
                ->orderByDesc('total_earning_sum'),
            default => $query->latest('id'),
        };

        if (! empty($filters[self::FILTER_STATUS_EXCEPT])) {
            $query->whereNotIn('status', (array) $filters[self::FILTER_STATUS_EXCEPT]);
        }

        if (! empty($filters[self::FILTER_HAS_EARNING])) {
            $query->whereHas('wallet', fn (Builder $wallet) => $wallet->where('total_earning', '>', 0));
        }

        if (! empty($filters[self::FILTER_HAS_WISHLISTED_PRODUCTS])) {
            $query->whereHas('product', fn (Builder $product) => $product->whereHas('wishList'));
        }

        if (! empty($filters[self::FILTER_HAS_APPROVED_PRODUCTS_IN_BUSINESS_MODULE])) {
            $query->whereHas('product', fn (Builder $product) => $product
                ->businessModule($filters[self::FILTER_HAS_APPROVED_PRODUCTS_IN_BUSINESS_MODULE])
                ->where('request_status', ProductService::REQUEST_STATUS_APPROVED));
        }

        if (! empty($filters[self::FILTER_HAS_SHOP])) {
            $query->whereHas('shop');
        }

        unset(
            $filters[self::FILTER_HAS_SHOP],
            $filters[self::FILTER_STATUS_EXCEPT],
            $filters[self::FILTER_HAS_EARNING],
            $filters[self::FILTER_HAS_WISHLISTED_PRODUCTS],
            $filters[self::FILTER_HAS_APPROVED_PRODUCTS_IN_BUSINESS_MODULE],
        );

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function getRandomApprovedVendors(int $limit): Collection
    {
        return Collection::make($this->getCachedApprovedVendorPool())
            ->shuffle()
            ->take($limit)
            ->map(fn (array $card): Model => $this->getVendorCardModel(card: $card))
            ->values();
    }

    /** @return array<int, array{vendor: array<string, mixed>, shop: array<string, mixed>}> */
    private function getCachedApprovedVendorPool(): array
    {
        return AppCache::rememberStale(
            group: [CacheGroup::SHOPS, CacheGroup::PRODUCTS],
            key: self::VENDOR_CARD_POOL_CACHE_KEY,
            build: fn (): array => $this->getApprovedVendorPool(),
        );
    }

    /** @return array<int, array{vendor: array<string, mixed>, shop: array<string, mixed>}> */
    private function getApprovedVendorPool(): array
    {
        $poolIds = $this->query()
            ->approved()
            ->whereHas('shop')
            ->inRandomOrder()
            ->limit(self::VENDOR_CARD_POOL_SIZE)
            ->pluck('id');

        return $this->query()
            ->without('storage')
            ->select(self::VENDOR_CARD_COLUMNS)
            ->whereKey($poolIds)
            ->with(['shop' => fn (HasOne $shop) => $shop->select(self::VENDOR_CARD_SHOP_COLUMNS)])
            ->withCount([
                'product' => fn (Builder $builder) => $builder->active(),
                'reviews as review_count' => fn (Builder $builder) => $builder
                    ->withoutGlobalScope(Review::ACTIVE_SCOPE)
                    ->where('reviews.status', 1),
            ])
            ->withAvg(['reviews as average_rating' => fn (Builder $builder) => $builder
                ->withoutGlobalScope(Review::ACTIVE_SCOPE)
                ->where('reviews.status', 1)], 'rating')
            ->get()
            ->filter(fn (Model $vendor): bool => $vendor->shop !== null)
            ->map(fn (Model $vendor): array => [
                'vendor' => [
                    ...$vendor->getAttributes(),
                    'product_count' => (int) $vendor->product_count,
                    'review_count' => (int) $vendor->review_count,
                ],
                'shop' => $vendor->shop->getAttributes(),
            ])
            ->values()
            ->all();
    }

    private function getVendorCardModel(array $card): Model
    {
        $vendor = $this->model->newFromBuilder($card['vendor']);

        return $vendor->setRelation('shop', $vendor->shop()->getRelated()->newFromBuilder($card['shop']));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        if ($record === null) {
            return null;
        }

        $record->update($data);

        return $record->refresh();
    }

    public function updateWhere(array $params, array $data): int
    {
        return $this->query()->where($params)->update($data);
    }

    public function create(array $data, ?UploadedFile $image = null): ?Model
    {
        return $this->query()->create([
            ...$data,
            ...(isset($data['password']) ? ['password' => bcrypt($data['password'])] : []),
            'image' => $image instanceof UploadedFile
                ? $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $image)
                : ($data['image'] ?? self::DEFAULT_IMAGE),
        ]);
    }

    public function update(mixed $id, array $data, ?UploadedFile $image = null): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update(array_filter([
            'f_name' => $data['f_name'] ?? null,
            'l_name' => $data['l_name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'app_language' => $data['app_language'] ?? null,
            'cm_firebase_token' => $data['cm_firebase_token'] ?? null,
            'image' => $image instanceof UploadedFile
                ? $this->replaceImage(dir: self::IMAGE_DIRECTORY, oldImage: $record->image, format: 'webp', image: $image)
                : null,
        ], static fn ($value) => $value !== null));

        return $record->refresh();
    }

    public function updatePassword(mixed $id, string $password): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $this->query()->where('id', $id)->update([
            'password' => bcrypt($password),
            'auth_token' => null,
            'auth_token_expires_at' => null,
        ]);
    }

    public function updateBankInfo(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update(array_filter([
            'bank_name' => $data['bank_name'] ?? null,
            'branch' => $data['branch'] ?? null,
            'holder_name' => $data['holder_name'] ?? null,
            'account_no' => $data['account_no'] ?? null,
        ], static fn ($value) => $value !== null));

        return $record->refresh();
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        return (bool) $this->query()->updateOrInsert($params, $data);
    }

    public function updateAppLanguage(mixed $id, string $language): bool
    {
        return (bool) $this->query()->where('id', $id)->update(['app_language' => $language]);
    }

    public function findAppLanguageByEmail(?string $email): ?string
    {
        if ($email === null || $email === '') {
            return null;
        }

        $language = $this->query()->where('email', $email)->value('app_language');

        return is_string($language) && $language !== '' ? $language : null;
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $record->delete();
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $joinedBetween = $filters[self::FILTER_JOINED_BETWEEN] ?? [];
        unset($filters[self::FILTER_JOINED_BETWEEN]);

        $query = $this->query()
            ->when($joinedBetween, fn (Builder $builder) => $builder->whereBetween('created_at', $joinedBetween));

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function hasVisibleWebsite(int $vendorId): bool
    {
        if (! Schema::hasTable(self::WEBSITE_CONFIG_TABLE)) {
            return false;
        }

        return (bool) DB::table(self::WEBSITE_CONFIG_TABLE)->where('tenant_id', $vendorId)->value('website_visibility');
    }

    public function findWebsiteConfig(int|string $vendorId): ?object
    {
        if (! Schema::hasTable(self::WEBSITE_CONFIG_TABLE)) {
            return null;
        }

        return DB::table(self::WEBSITE_CONFIG_TABLE)->where('tenant_id', $vendorId)->first();
    }

    public function findServingWebsiteConfigByHost(string $host): ?object
    {
        if (! Schema::hasTable(self::WEBSITE_CONFIG_TABLE)) {
            return null;
        }

        $alternateHost = str_starts_with($host, self::WEBSITE_WWW_PREFIX)
            ? substr($host, strlen(self::WEBSITE_WWW_PREFIX))
            : self::WEBSITE_WWW_PREFIX.$host;

        return DB::table(self::WEBSITE_CONFIG_TABLE)
            ->select(['tenant_id', 'sub_tenant_id', 'website_visibility'])
            ->whereIn('domain', [$host, $alternateHost])
            ->where(fn ($query) => $query->where('is_connected', true)->orWhere('type', self::WEBSITE_SUB_DOMAIN_TYPE))
            ->first();
    }

    public function updateWebsiteVisibility(int|string $vendorId, int $isVisible): void
    {
        if (! Schema::hasTable(self::WEBSITE_CONFIG_TABLE)) {
            return;
        }

        $config = DB::table(self::WEBSITE_CONFIG_TABLE)->where('tenant_id', $vendorId);

        if ($config->exists()) {
            $config->update(['website_visibility' => $isVisible, 'updated_at' => now()]);

            return;
        }

        DB::table(self::WEBSITE_CONFIG_TABLE)->insert([
            'tenant_id' => $vendorId,
            'sub_tenant_id' => $this->find(id: $vendorId, relations: ['shop'])?->shop?->id,
            'website_visibility' => $isVisible,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function getNameOptions(?string $searchValue = null, int $dataLimit = DEFAULT_DATA_LIMIT, ?string $status = null, array $statusExcept = []): Collection
    {
        $pattern = '%'.addcslashes((string) $searchValue, '\\%_').'%';

        return $this->query()
            ->with('shop:id,seller_id,name')
            ->when($status !== null, fn (Builder $builder) => $builder->where('status', $status))
            ->when($statusExcept !== [], fn (Builder $builder) => $builder->whereNotIn('status', $statusExcept))
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($pattern): void {
                $inner->where('f_name', 'like', $pattern)
                    ->orWhere('l_name', 'like', $pattern)
                    ->orWhereRaw("CONCAT(f_name, ' ', l_name) like ?", [$pattern])
                    ->orWhereHas('shop', fn (Builder $shop) => $shop->where('name', 'like', $pattern));
            }))
            ->orderBy('f_name')
            ->orderBy('id')
            ->limit($dataLimit)
            ->get(['id', 'f_name', 'l_name']);
    }

    /** @return array<int, string> */
    public function getShopOptions(): array
    {
        return $this->query()
            ->approved()
            ->whereHas('shop')
            ->with('shop:id,seller_id,name')
            ->get(['id'])
            ->pluck('shop.name', 'id')
            ->all();
    }

    public function grantVerifiedBadge(array $ids, ?int $adminId = null): int
    {
        if ($ids === []) {
            return 0;
        }

        $grantedCount = $this->query()
            ->whereIn('id', $ids)
            ->where('status', self::STATUS_APPROVED)
            ->where('is_verified', 0)
            ->update([
                'is_verified' => 1,
                'verified_at' => now(),
                'verified_by' => $adminId,
                'verified_notice_seen_at' => null,
            ]);

        if ($grantedCount > 0) {
            AppCache::forgetGroup(CacheGroup::SHOPS);
        }

        return $grantedCount;
    }

    public function revokeVerifiedBadge(mixed $id): bool
    {
        $isRevoked = (bool) $this->query()
            ->where('id', $id)
            ->where('is_verified', 1)
            ->update([
                'is_verified' => 0,
                'verified_at' => null,
                'verified_by' => null,
                'verified_notice_seen_at' => null,
            ]);

        if ($isRevoked) {
            AppCache::forgetGroup(CacheGroup::SHOPS);
        }

        return $isRevoked;
    }

    public function markVerifiedNoticeSeen(mixed $id): bool
    {
        return (bool) $this->query()
            ->where('id', $id)
            ->where('is_verified', 1)
            ->whereNull('verified_notice_seen_at')
            ->update(['verified_notice_seen_at' => now()]);
    }

    public function getVerificationCandidates(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
    ): Collection|LengthAwarePaginator {
        $candidates = $this->verificationCandidateQuery(searchValue: $searchValue)->with($relations)->get();

        if ($dataLimit === 'all') {
            return $candidates;
        }

        $page ??= Paginator::resolveCurrentPage();

        return new PagePaginator(
            items: $candidates->forPage($page, (int) $dataLimit)->values(),
            total: $candidates->count(),
            perPage: (int) $dataLimit,
            currentPage: $page,
            options: ['path' => Paginator::resolveCurrentPath()],
        );
    }

    public function countVerificationCandidates(): int
    {
        return AppCache::rememberStale(
            group: [CacheGroup::REPORTS, CacheGroup::REVIEW_REPORTS, CacheGroup::SHOPS],
            key: self::VERIFICATION_CANDIDATE_COUNT_CACHE_KEY,
            build: fn (): int => $this->verificationCandidateQuery()->toBase()->get()->count(),
        );
    }

    /** @return array<string, float|int> */
    public function getVerificationMetrics(mixed $id): array
    {
        $vendor = $this->withVerificationMetrics($this->query())->find($id);

        return $vendor === null ? [] : $this->presentVerificationMetrics($vendor);
    }

    /** @return array<string, float|int> */
    public function getCachedVerificationMetrics(int $id): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::vendorReports(vendorId: $id),
            key: self::VERIFICATION_METRICS_CACHE_KEY,
            params: ['vendor_id' => $id],
            build: fn (): array => $this->getVerificationMetrics(id: $id),
        );
    }

    /** @return array<string, float|int> */
    public function presentVerificationMetrics(Model $vendor): array
    {
        return [
            'completed_orders' => (int) $vendor->completed_orders_count,
            'terminal_orders' => (int) $vendor->terminal_orders_count,
            'account_age_years' => $vendor->created_at === null ? 0.0 : round(abs($vendor->created_at->diffInYears(now())), 4),
            'recent_reviews' => (int) $vendor->recent_reviews_count,
            'recent_positive_reviews' => (int) $vendor->recent_positive_reviews_count,
            'previous_reviews' => (int) $vendor->previous_reviews_count,
            'previous_positive_reviews' => (int) $vendor->previous_positive_reviews_count,
            'average_rating' => round((float) $vendor->average_rating, 2),
        ];
    }

    private function verificationCandidateQuery(?string $searchValue = null): Builder
    {
        $thresholds = VendorVerificationCriteria::thresholds();

        return $this->withVerificationMetrics($this->query())
            ->approved()
            ->where('is_verified', 0)
            ->whereHas('shop')
            ->where('created_at', '<=', VendorVerificationCriteria::accountCreatedCutoff())
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('f_name', 'like', "%{$searchValue}%")
                    ->orWhere('l_name', 'like', "%{$searchValue}%")
                    ->orWhereHas('shop', fn (Builder $shop) => $shop->where('name', 'like', "%{$searchValue}%"));
            }))
            ->havingRaw('completed_orders_count >= ?', [$thresholds[VendorVerificationCriteria::COMPLETED_ORDERS]])
            ->havingRaw(
                '(completed_orders_count / NULLIF(terminal_orders_count, 0)) * 100 >= ?',
                [$thresholds[VendorVerificationCriteria::ORDER_COMPLETION_RATE]],
            )
            ->havingRaw('recent_reviews_count > 0')
            ->havingRaw(
                '(recent_positive_reviews_count / NULLIF(recent_reviews_count, 0)) * 100 >= ?',
                [$thresholds[VendorVerificationCriteria::POSITIVE_FEEDBACK_TREND]],
            )
            ->havingRaw(
                '(recent_positive_reviews_count / NULLIF(recent_reviews_count, 0)) >= COALESCE(previous_positive_reviews_count / NULLIF(previous_reviews_count, 0), 0)',
            )
            ->havingRaw('average_rating >= ?', [$thresholds[VendorVerificationCriteria::AVERAGE_RATING]])
            ->orderByDesc('completed_orders_count');
    }

    private function withVerificationMetrics(Builder $query): Builder
    {
        $windowDays = VendorVerificationCriteria::feedbackTrendWindowDays();
        $positiveRating = VendorVerificationCriteria::positiveReviewRating();
        $recentWindowStart = now()->subDays($windowDays);
        $previousWindowStart = now()->subDays($windowDays * 2);

        return $query
            ->withCount([
                'orders as completed_orders_count' => fn (Builder $builder) => $builder
                    ->whereIn('business_module', BusinessModule::values())
                    ->where('seller_is', self::SELLER_IS_SELLER)
                    ->where('order_status', self::DELIVERED_ORDER_STATUS),
                'orders as terminal_orders_count' => fn (Builder $builder) => $builder
                    ->whereIn('business_module', BusinessModule::values())
                    ->where('seller_is', self::SELLER_IS_SELLER)
                    ->whereIn('order_status', self::TERMINAL_ORDER_STATUSES),
                'reviews as recent_reviews_count' => fn (Builder $builder) => $builder
                    ->withoutGlobalScope('active')
                    ->where('reviews.status', 1)
                    ->where('reviews.created_at', '>=', $recentWindowStart),
                'reviews as recent_positive_reviews_count' => fn (Builder $builder) => $builder
                    ->withoutGlobalScope('active')
                    ->where('reviews.status', 1)
                    ->where('reviews.created_at', '>=', $recentWindowStart)
                    ->where('reviews.rating', '>=', $positiveRating),
                'reviews as previous_reviews_count' => fn (Builder $builder) => $builder
                    ->withoutGlobalScope('active')
                    ->where('reviews.status', 1)
                    ->whereBetween('reviews.created_at', [$previousWindowStart, $recentWindowStart]),
                'reviews as previous_positive_reviews_count' => fn (Builder $builder) => $builder
                    ->withoutGlobalScope('active')
                    ->where('reviews.status', 1)
                    ->whereBetween('reviews.created_at', [$previousWindowStart, $recentWindowStart])
                    ->where('reviews.rating', '>=', $positiveRating),
            ])
            ->withAvg(['reviews as average_rating' => fn (Builder $builder) => $builder
                ->withoutGlobalScope('active')
                ->where('reviews.status', 1)], 'rating');
    }

    /** @return array<int, int> */
    public function getIdsMatchingAnyNameWord(string $searchValue): array
    {
        return $this->getIdQueryMatchingAnyNameWord(searchValue: $searchValue)->pluck('id')->all();
    }

    public function getIdQueryMatchingAnyNameWord(string $searchValue): Builder
    {
        $words = array_values(array_filter(explode(' ', $searchValue), fn (string $word): bool => $word !== ''));

        return $this->query()
            ->select('id')
            ->when($words === [], fn (Builder $none) => $none->whereRaw('1 = 0'))
            ->where(function (Builder $matched) use ($words): void {
                foreach ($words as $word) {
                    $pattern = '%'.$this->escapeLikeWildcards($word).'%';
                    $matched->orWhere('f_name', 'like', $pattern)
                        ->orWhere('l_name', 'like', $pattern);
                }
            });
    }
}
