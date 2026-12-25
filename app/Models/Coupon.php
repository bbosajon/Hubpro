<?php

namespace App\Models;

use App\Enums\BusinessModule;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\CouponService;
use App\Traits\AdvancedSearchRecordTrait;
use DateTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $added_by
 * @property string $business_module
 * @property string $coupon_type
 * @property string $coupon_bearer
 * @property int $seller_id
 * @property int $customer_id
 * @property string $title
 * @property string $code
 * @property DateTime $start_date
 * @property DateTime $expire_date
 * @property float $min_purchase
 * @property float $max_discount
 * @property float $discount
 * @property string $discount_type
 * @property int $limit
 */
class Coupon extends Model
{
    use AdvancedSearchRecordTrait;

    protected $fillable = [
        'added_by',
        'business_module',
        'status',
        'coupon_type',
        'coupon_bearer',
        'customer_id',
        'seller_id',
        'title',
        'code',
        'start_date',
        'expire_date',
        'min_purchase',
        'max_discount',
        'discount',
        'discount_type',
        'limit',
    ];

    protected $casts = [
        'id' => 'integer',
        'added_by' => 'string',
        'business_module' => 'string',
        'coupon_type' => 'string',
        'coupon_bearer' => 'string',
        'seller_id' => 'integer',
        'customer_id' => 'integer',
        'title' => 'string',
        'code' => 'string',
        'start_date' => 'datetime',
        'expire_date' => 'datetime',
        'min_purchase' => 'float',
        'max_discount' => 'float',
        'discount' => 'float',
        'discount_type' => 'string',
        'limit' => 'int',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function scopeActive($query)
    {
        $businessMode = getWebConfig(name: 'business_mode');

        return $query->when($businessMode == 'single', function ($query) {
            $query->where(['added_by' => 'admin'])
                ->where(fn ($shopScope) => $shopScope->whereNull('seller_id')->orWhere('seller_id', 0));
        })->where(['status' => 1]);
    }

    public function scopeBusinessModule($query, string $module = BusinessModule::RETAIL)
    {
        return $query->where('business_module', $module);
    }

    public function order(): HasMany
    {
        return $this->hasMany(Order::class, 'coupon_code', 'code');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function hasVerifiedShopBadge(): bool
    {
        if ($this->seller_id === null) {
            return isInHouseShopVerified();
        }

        return (bool) $this->seller?->hasVerifiedBadge();
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'coupons',
            'watch' => ['added_by', 'seller_id'],
            'title' => ['title'],
            'search' => ['code'],
            'reference' => 'code',
            'business_module' => 'business_module',
            'has_shared_rows' => true,
            'seller' => fn (Coupon $coupon): ?int => $coupon->getAdvancedSearchSellerId(),
        ];
    }

    public function getAdvancedSearchSellerId(): ?int
    {
        $sellerId = $this->seller_id === null ? null : (int) $this->seller_id;

        if ($this->added_by === CouponService::ADDED_BY_SELLER) {
            return $sellerId > 0 ? $sellerId : null;
        }

        if ($this->added_by !== CouponService::ADDED_BY_ADMIN || $sellerId === null) {
            return null;
        }

        return $sellerId === CouponService::VENDOR_ALL ? AdvancedSearchRecordService::SHARED_SELLER_ID : $sellerId;
    }
}
