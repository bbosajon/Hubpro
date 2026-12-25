<?php

namespace App\Models;

use App\Enums\BusinessModule;
use App\Enums\UserType;
use App\Services\New\ProductService;
use App\Services\New\ShopService;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\StorageTrait;
use App\Utils\DigitalFileStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Modules\TaxModule\app\Models\Taxable;

/**
 * @property string $business_module
 * @property int $user_id
 * @property int $shop_id
 * @property string $added_by
 * @property string $name
 * @property string $code
 * @property string $slug
 * @property int $category_id
 * @property int $sub_category_id
 * @property int $sub_sub_category_id
 * @property int $brand_id
 * @property string $unit
 * @property string $digital_product_type
 * @property string $product_type
 * @property string $details
 * @property float $tax
 * @property string $tax_type
 * @property string $tax_model
 * @property float $unit_price
 * @property int $status
 * @property string $business_module
 * @property float $discount
 * @property int $current_stock
 * @property int $minimum_order_qty
 * @property int $request_status
 * @property int $featured_status
 * @property int $featured
 * @property int $flash_deal
 * @property int $seller_id
 * @property float $purchase_price
 * @property string $denied_note
 * @property float $shipping_cost
 * @property int $multiply_qty
 * @property float $temp_shipping_cost
 * @property string $thumbnail
 * @property string $thumbnail_storage_type
 * @property string $preview_file
 * @property string $preview_file_storage_type
 * @property string $digital_file_ready
 * @property string $meta_title
 * @property string $meta_description
 * @property string $meta_image
 * @property int $is_shipping_cost_updated
 */
class Product extends Model
{
    use AdvancedSearchRecordTrait;
    use StorageTrait;

    protected $fillable = [
        'business_module',
        'user_id',
        'shop_id',
        'added_by',
        'name',
        'code',
        'slug',
        'category_ids',
        'category_id',
        'sub_category_id',
        'sub_sub_category_id',
        'brand_id',
        'unit',
        'product_type',
        'details',
        'colors',
        'choice_options',
        'unit_price',
        'tax',
        'tax_type',
        'tax_model',
        'discount',
        'discount_type',
        'attributes',
        'current_stock',
        'minimum_order_qty',
        'video_provider',
        'video_url',
        'video_file',
        'video_file_storage_type',
        'status',
        'featured_status',
        'request_status',
        'denied_note',
        'shipping_cost',
        'multiply_qty',
        'images',
        'thumbnail',
        'thumbnail_storage_type',
        'meta_title',
        'meta_description',
        'meta_image',
        'is_shipping_cost_updated',
        'temp_shipping_cost',
        'business_module',
    ];

    /** @var string[] */
    protected $casts = [
        'business_module' => 'string',
        'user_id' => 'integer',
        'shop_id' => 'integer',
        'added_by' => 'string',
        'name' => 'string',
        'code' => 'string',
        'slug' => 'string',
        'category_id' => 'integer',
        'sub_category_id' => 'integer',
        'sub_sub_category_id' => 'integer',
        'brand_id' => 'integer',
        'unit' => 'string',
        'product_type' => 'string',
        'details' => 'string',
        'tax' => 'float',
        'tax_type' => 'string',
        'tax_model' => 'string',
        'unit_price' => 'float',
        'discounted_unit_price' => 'float',
        'rating_avg' => 'float',
        'rating_count' => 'integer',
        'order_count' => 'integer',
        'sold_qty' => 'integer',
        'wishlist_count' => 'integer',
        'status' => 'integer',
        'discount' => 'float',
        'current_stock' => 'integer',
        'minimum_order_qty' => 'integer',
        'request_status' => 'integer',
        'featured_status' => 'integer',
        'seller_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'denied_note' => 'string',
        'shipping_cost' => 'float',
        'multiply_qty' => 'integer',
        'temp_shipping_cost' => 'float',
        'thumbnail' => 'string',
        'meta_title' => 'string',
        'meta_description' => 'string',
        'meta_image' => 'string',
        'is_shipping_cost_updated' => 'integer',
        'thumbnail_storage_type' => 'string',
    ];

    protected $appends = ['is_shop_temporary_close', 'thumbnail_full_url', 'preview_file_full_url', 'color_images_full_url', 'meta_image_full_url', 'images_full_url'];

    protected $hidden = ['rating_avg', 'rating_count', 'order_count', 'sold_qty', 'wishlist_count', 'discounted_unit_price', 'retailDetail'];

    private const RETAIL_ATTRIBUTES = [
        'digital_product_type',
        'digital_file_ready',
        'digital_file_ready_storage_type',
        'digital_product_file_types',
        'digital_product_extensions',
        'preview_file',
        'preview_file_storage_type',
        'featured',
        'flash_deal',
        'color_image',
        'variation',
        'purchase_price',
    ];

    private const RETAIL_ATTRIBUTES_AFTER = 'code';

    private const REVIEW_SUMMARY_COUNT = 'review_summary_count';

    private const REVIEW_SUMMARY_RATING_SUM = 'review_summary_rating_sum';

    private const PANEL_SEGMENTS_SEEING_INACTIVE_REVIEWS = ['admin', 'vendor', 'seller'];

    private const RETAIL_BRAND_VISIBILITY_SETTING = 'product_brand';

    private const WHOLESALE_BRAND_VISIBILITY_SETTING = 'wholesale_show_brand';

    public function translations(): MorphMany
    {
        return $this->morphMany('App\Models\Translation', 'translationable');
    }

    public function scopeBusinessModule($query, string $module = BusinessModule::RETAIL)
    {
        return $query->where('business_module', $module);
    }

    public static function isRetailBrandVisible(): bool
    {
        return (bool) getWebConfig(name: self::RETAIL_BRAND_VISIBILITY_SETTING);
    }

    public static function isWholesaleBrandVisible(): bool
    {
        return (bool) (getWebConfig(name: self::WHOLESALE_BRAND_VISIBILITY_SETTING) ?? self::isRetailBrandVisible());
    }

    public static function isBrandVisibleInModule(string $module): bool
    {
        return $module === BusinessModule::WHOLESALE ? self::isWholesaleBrandVisible() : self::isRetailBrandVisible();
    }

    public function scopeActive($query)
    {
        $digitalProductSetting = getWebConfig(name: 'digital_product');
        $businessMode = getWebConfig(name: 'business_mode');
        $productType = $digitalProductSetting ? ['digital', 'physical'] : ['physical'];
        $scopedModule = $this->getScopedBusinessModule(query: $query);

        return $query->when($businessMode == 'single', function ($query) {
            $query->where(['added_by' => 'admin']);
        })
            ->where(fn (Builder $brandScope) => $this->applyBrandVisibility(query: $brandScope, scopedModule: $scopedModule))
            ->where(['status' => 1])
            ->where(['request_status' => 1])
            ->SellerApproved()
            ->whereIn('product_type', $productType);
    }

    private function applyBrandVisibility(Builder $query, ?string $scopedModule): Builder
    {
        if ($scopedModule !== null) {
            return $this->applyBrandRule(query: $query, isBrandVisible: self::isBrandVisibleInModule(module: $scopedModule));
        }

        $isWholesaleBrandVisible = self::isWholesaleBrandVisible();
        $isRetailBrandVisible = self::isRetailBrandVisible();

        if ($isWholesaleBrandVisible === $isRetailBrandVisible) {
            return $this->applyBrandRule(query: $query, isBrandVisible: $isRetailBrandVisible);
        }

        $businessModuleColumn = $query->qualifyColumn('business_module');

        return $query
            ->where(fn (Builder $wholesale) => $this->applyBrandRule(
                query: $wholesale->where($businessModuleColumn, BusinessModule::WHOLESALE),
                isBrandVisible: $isWholesaleBrandVisible,
            ))
            ->orWhere(fn (Builder $otherModules) => $this->applyBrandRule(
                query: $otherModules->where($businessModuleColumn, '<>', BusinessModule::WHOLESALE),
                isBrandVisible: $isRetailBrandVisible,
            ));
    }

    private function applyBrandRule(Builder $query, bool $isBrandVisible): Builder
    {
        $brandIdColumn = $query->qualifyColumn('brand_id');

        return $query->where(fn (Builder $brand) => $brand
            ->whereNull($brandIdColumn)
            ->when($isBrandVisible, fn (Builder $visibleBrand) => $visibleBrand->orWhereIn($brandIdColumn, self::activeBrandIdQuery())));
    }

    private function getScopedBusinessModule(Builder $query): ?string
    {
        $wheres = $query->getQuery()->wheres;
        $businessModuleColumns = ['business_module', $query->qualifyColumn('business_module')];

        if (in_array('or', array_column($wheres, 'boolean'), true)) {
            return null;
        }

        foreach ($wheres as $where) {
            $isModuleEquality = ($where['type'] ?? null) === 'Basic'
                && ($where['operator'] ?? null) === '='
                && in_array($where['column'] ?? null, $businessModuleColumns, true)
                && in_array($where['value'] ?? null, BusinessModule::values(), true);

            if ($isModuleEquality) {
                return $where['value'];
            }
        }

        return null;
    }

    public function scopeOwnedBySeller(Builder $query, int $sellerId): Builder
    {
        return $query->where($query->qualifyColumn('added_by'), 'seller')->where($query->qualifyColumn('user_id'), $sellerId);
    }

    public function scopeSellerApproved($query): void
    {
        $query->whereIn($query->qualifyColumn('user_id'), self::approvedSellerIdQuery())->orWhere(function ($query) {
            $query->where(['added_by' => 'admin', 'status' => 1]);
        });
    }

    private static function activeBrandIdQuery(): QueryBuilder
    {
        $brand = new Brand;

        return $brand->newQueryWithoutScopes()->toBase()->select($brand->qualifyColumn('id'))->where($brand->qualifyColumn('status'), 1);
    }

    private static function approvedSellerIdQuery(): QueryBuilder
    {
        $seller = new Seller;

        return $seller->newQueryWithoutScopes()->toBase()->select($seller->qualifyColumn('id'))->where($seller->qualifyColumn('status'), 'approved');
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(ProductStock::class);
    }

    public function restockCustomers(): HasManyThrough
    {
        return $this->hasManyThrough(RestockProductCustomer::class, RestockProduct::class, 'product_id', 'restock_product_id');
    }

    public function clearanceSale(): HasOne
    {
        return $this->hasOne(StockClearanceProduct::class, 'product_id');
    }

    public function retailDetail(): HasOne
    {
        return $this->hasOne(ProductRetail::class, 'product_id');
    }

    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();

        $retail = [];
        foreach (self::RETAIL_ATTRIBUTES as $attribute) {
            $retail[$attribute] = $this->retailAttribute($attribute);
        }

        $position = array_search(self::RETAIL_ATTRIBUTES_AFTER, array_keys($attributes), true);

        if ($position === false) {
            return $attributes + $retail;
        }

        return array_slice($attributes, 0, $position + 1, true)
            + $retail
            + array_slice($attributes, $position + 1, null, true);
    }

    public function getAttribute($key): mixed
    {
        if (in_array($key, self::RETAIL_ATTRIBUTES, true)) {
            return $this->retailAttribute($key);
        }

        return parent::getAttribute($key);
    }

    private function retailAttribute(string $key): mixed
    {
        $value = array_key_exists($key, $this->attributes)
            ? $this->attributes[$key]
            : $this->retailDetail?->{$key};

        return match ($key) {
            'featured', 'flash_deal' => $value === null ? null : (int) $value,
            'color_image' => $value ?? '',
            'purchase_price' => is_array($value) ? $value : (float) ($value ?? 0),
            default => $value,
        };
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class, 'product_id');
    }

    public function reviewsByCustomer(): HasMany
    {
        return $this->hasMany(Review::class, 'product_id')->where('customer_id', auth('customer')->id())->whereNotNull('product_id')->whereNull('delivery_man_id');
    }

    public function digitalProductAuthors(): HasMany
    {
        return $this->hasMany(DigitalProductAuthor::class, 'product_id');
    }

    public function digitalProductPublishingHouse(): HasMany
    {
        return $this->hasMany(DigitalProductPublishingHouse::class, 'product_id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function refundRequest(): HasMany
    {
        return $this->hasMany(RefundRequest::class, 'product_id', 'id');
    }

    public function scopeStatus($query): Builder
    {
        return $query->where('featured_status', 1);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'seller_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'user_id');
    }

    public function hasVerifiedShopBadge(): bool
    {
        if ($this->added_by === UserType::ADMIN) {
            return isInHouseShopVerified();
        }

        return $this->added_by === UserType::SELLER && (bool) $this->seller?->hasVerifiedBadge();
    }

    public function getIsShopTemporaryCloseAttribute($value): int
    {
        if ($this->added_by == 'admin') {
            return (int) isInHouseShopTemporarilyClosed();
        } elseif ($this->added_by == 'seller') {
            return (int) $this->isSellerShopTemporarilyClosed();
        }

        return 0;
    }

    private function isSellerShopTemporarilyClosed(): bool
    {
        $loadedShop = $this->getLoadedSellerShop();

        if ($loadedShop !== null && array_key_exists('temporary_close', $loadedShop->getAttributes())) {
            return (bool) $loadedShop->temporary_close;
        }

        return app(ShopService::class)->getCachedTemporaryClose(sellerId: (int) $this->user_id);
    }

    private function getLoadedSellerShop(): ?Model
    {
        $seller = $this->relationLoaded('seller') ? $this->getRelation('seller') : null;

        return $seller?->relationLoaded('shop') ? $seller->getRelation('shop') : null;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'sub_category_id');
    }

    public function subSubCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'sub_sub_category_id');
    }

    public function rating(): HasMany
    {
        return $this->hasMany(Review::class)
            ->select(DB::raw('round(avg(rating), 2) average, product_id'))
            ->whereNull('delivery_man_id')
            ->groupBy('product_id');
    }

    protected array $shapedCardCache = [];

    public function getOverallRatingAttribute(): array
    {
        if (isset($this->shapedCardCache['overall_rating'])) {
            return $this->shapedCardCache['overall_rating'];
        }

        if ($this->relationLoaded('reviews')) {
            return $this->shapedCardCache['overall_rating'] = getOverallRating($this->reviews);
        }

        if ($this->hasReviewSummary()) {
            $count = $this->total_reviews;

            return $this->shapedCardCache['overall_rating'] = $count === 0
                ? [0, 0]
                : [number_format((int) $this->attributes[self::REVIEW_SUMMARY_RATING_SUM] / $count, 2), $count];
        }

        $count = $this->total_reviews;
        $average = $this->reviews_avg_rating ?? ($count ? $this->reviews()->avg('rating') : 0);

        return $this->shapedCardCache['overall_rating'] = [$count ? number_format((float) $average, 2) : 0, $count];
    }

    public function getTotalReviewsAttribute(): int
    {
        return $this->shapedCardCache['total_reviews'] ??= (int) match (true) {
            $this->relationLoaded('reviews') => $this->reviews->count(),
            $this->hasReviewSummary() => $this->attributes[self::REVIEW_SUMMARY_COUNT],
            default => $this->reviews_count ?? $this->reviews()->count(),
        };
    }

    private function hasReviewSummary(): bool
    {
        return array_key_exists(self::REVIEW_SUMMARY_COUNT, $this->attributes);
    }

    public function scopeWithReviewSummary(Builder $query): Builder
    {
        return $query->withoutGlobalScope('translate')
            ->with(['translations' => fn ($translations) => self::constrainDisplayTranslations($translations)])
            ->withCount(['reviews as '.self::REVIEW_SUMMARY_COUNT => fn ($reviews) => self::constrainDisplayedReviews($reviews)])
            ->withSum(['reviews as '.self::REVIEW_SUMMARY_RATING_SUM => fn ($reviews) => self::constrainDisplayedReviews($reviews)], 'rating');
    }

    private static function constrainDisplayTranslations($query)
    {
        return $query->whereIn('locale', getDisplayTranslationLocales());
    }

    private static function constrainDisplayedReviews($query)
    {
        return $query->withoutGlobalScope(Review::ACTIVE_SCOPE)->whereNull('delivery_man_id')->when(
            ! in_array(request()->segment(1), self::PANEL_SEGMENTS_SEEING_INACTIVE_REVIEWS, true),
            fn ($reviews) => $reviews->active(),
        );
    }

    public function getDiscountValueAttribute()
    {
        return $this->shapedCardCache['discount_value'] ??= getProductPriceByType(product: $this, type: 'discount', result: 'value');
    }

    public function getDiscountLabelAttribute()
    {
        return $this->shapedCardCache['discount_label'] ??= getProductPriceByType(product: $this, type: 'discount', result: 'string');
    }

    public function getDisplayUnitPriceAttribute(): float
    {
        return $this->shapedCardCache['display_unit_price'] ??= getProductDisplayUnitPrice(product: $this);
    }

    public function getDiscountedUnitPriceLabelAttribute()
    {
        return $this->shapedCardCache['discounted_unit_price_label'] ??= getProductPriceByType(product: $this, type: 'discounted_unit_price', result: 'string', price: $this->display_unit_price);
    }

    public function orderDetails(): HasMany
    {
        return $this->hasMany(OrderDetail::class, 'product_id');
    }

    public function seoInfo(): BelongsTo
    {
        return $this->belongsTo(ProductSeo::class, 'id', 'product_id');
    }

    public function seoMeta(): HasOne
    {
        return $this->hasOne(ProductSeo::class, 'product_id');
    }

    public function orderDelivered(): HasMany
    {
        return $this->hasMany(OrderDetail::class, 'product_id')
            ->where('delivery_status', 'delivered');

    }

    public function wishList(): HasMany
    {
        return $this->hasMany(Wishlist::class, 'product_id');
    }

    public function digitalVariation(): HasMany
    {
        return $this->hasMany(DigitalProductVariation::class, 'product_id');
    }

    public function tags(): BelongsToMany
    {
        if (strpos(url()->current(), '/api')) {
            return $this->belongsToMany(Tag::class)->limit(5);
        }

        return $this->belongsToMany(Tag::class);
    }

    public function taxVats(): MorphMany
    {
        return $this->morphMany(Taxable::class, 'taxable')
            ->where('tax_for', 'tax_for_orders');
    }

    public function flashDealProducts(): HasMany
    {
        return $this->hasMany(FlashDealProduct::class);
    }

    public function scopeFlashDeal($query, $flashDealID)
    {
        return $query->whereIn($this->qualifyColumn('id'), $this->getDealProductIdQuery(dealRelation: 'flashDeal', dealId: $flashDealID));
    }

    public function scopeFeaturedDeal($query, $featuredDealID)
    {
        return $query->whereIn($this->qualifyColumn('id'), $this->getDealProductIdQuery(dealRelation: 'featureDeal', dealId: $featuredDealID));
    }

    private function getDealProductIdQuery(string $dealRelation, mixed $dealId): Builder
    {
        return $this->flashDealProducts()->getRelated()->newQuery()
            ->select('product_id')
            ->where('flash_deal_id', $dealId)
            ->whereHas($dealRelation, fn (Builder $deal): Builder => $deal->where('id', $dealId));
    }

    public function compareList(): HasMany
    {
        return $this->hasMany(ProductCompare::class);
    }

    public function getNameAttribute($name): ?string
    {
        if (! $this->relationLoaded('translations')) {
            return $name;
        }

        return getCurrentLocaleTranslation(translations: $this->translations, field: 'name') ?? $name;
    }

    public function getDetailsAttribute($detail): ?string
    {
        if (! $this->relationLoaded('translations')) {
            return $detail;
        }

        return getCurrentLocaleTranslation(translations: $this->translations, field: 'description')
            ?? getCurrentLocaleTranslation(translations: $this->translations, field: 'details')
            ?? $detail;
    }

    public function getThumbnailFullUrlAttribute(): string|null|array
    {
        $value = $this->thumbnail;

        return $this->storageLink('product/thumbnail', $value, $this->thumbnail_storage_type ?? 'public');
    }

    public function getPreviewFileFullUrlAttribute(): string|null|array
    {
        $value = $this->retailAttribute('preview_file');

        return $this->storageLink('product/preview', $value, $this->retailAttribute('preview_file_storage_type') ?? 'public');
    }

    public function getMetaImageFullUrlAttribute(): array
    {
        $value = $this->meta_image;

        return $this->storageLink('product/meta', $value, 'public');
    }

    public function getDigitalFileReadyFullUrlAttribute(): array
    {
        return DigitalFileStorage::describe(fileName: $this->retailAttribute('digital_file_ready'), type: $this->retailAttribute('digital_file_ready_storage_type'));
    }

    public function getColorImagesFullUrlAttribute(): array
    {
        $images = [];
        $colorImage = $this->retailAttribute('color_image');
        $value = is_array($colorImage) ? $colorImage : json_decode($colorImage);
        if ($value) {
            foreach ($value as $item) {
                $item = (array) $item;
                $images[] = [
                    'color' => $item['color'],
                    'image_name' => $this->storageLink('product', $item['image_name'], $item['storage'] ?? 'public'),
                ];
            }
        }

        return $images;
    }

    public function getImagesFullUrlAttribute(): array
    {
        $images = [];
        $value = is_array($this->images) ? $this->images : json_decode($this->images);
        if ($value) {
            foreach ($value as $item) {
                $item = isset($item->image_name) ? (array) $item : ['image_name' => $item, 'storage' => 'public'];
                $images[] = $this->storageLink('product', $item['image_name'], $item['storage'] ?? 'public');
            }
        }

        return $images;
    }

    public function getVideoThumbnailUrlAttribute(): ?string
    {
        $youtubeVideoIdPattern = '/(?:youtube(?:-nocookie)?\.com\/(?:embed\/|shorts\/|live\/|v\/|watch\?(?:.*&)?v=)|youtu\.be\/)([\w-]{11})/';

        if (! is_string($this->video_url) || ! preg_match($youtubeVideoIdPattern, $this->video_url, $matches)) {
            return null;
        }

        return "https://img.youtube.com/vi/{$matches[1]}/hqdefault.jpg";
    }

    protected static function boot(): void
    {
        parent::boot();

        static::addGlobalScope('translate', function (Builder $builder) {
            $builder->with([
                'translations' => fn ($query) => self::constrainDisplayTranslations($query),
                'reviews' => fn ($query) => self::constrainDisplayedReviews($query),
            ]);
        });
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'products',
            'watch' => ['added_by', 'user_id'],
            'title' => ['name'],
            'search' => ['code'],
            'translations' => ['name'],
            'reference' => 'code',
            'business_module' => 'business_module',
            'seller' => fn (Product $product): ?int => $product->added_by === ProductService::ADDED_BY_SELLER ? (int) $product->user_id : null,
        ];
    }
}
