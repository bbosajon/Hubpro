<?php

namespace App\Models;

use App\Enums\VendorStatus;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\DemoMaskingTrait;
use App\Traits\StorageTrait;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $id
 * @property string $f_name
 * @property string $l_name
 * @property string $country_code
 * @property string $phone
 * @property string $image
 * @property string $email
 * @property string $password
 * @property string $status
 * @property string $bank_name
 * @property string $branch
 * @property string $account_no
 * @property string $holder_name
 * @property string $auth_token
 * @property float $sales_commission_percentage
 * @property float $gst
 * @property string $cm_firebase_token
 * @property string|null $cm_firebase_token_web
 * @property string $pos_status
 * @property float $minimum_order_amount
 * @property float $stock_limit
 * @property int $wholesale_stock_limit
 * @property string $free_delivery_status
 * @property float $free_delivery_over_amount
 * @property int $wholesale_free_delivery_status
 * @property float $wholesale_free_delivery_over_amount
 * @property string $app_language
 * @property bool $is_verified
 */
class Seller extends Authenticatable
{
    use AdvancedSearchRecordTrait;
    use DemoMaskingTrait, Notifiable, StorageTrait;

    protected $fillable = [
        'f_name',
        'l_name',
        'country_code',
        'phone',
        'email',
        'free_delivery_over_amount',
        'image',
        'password',
        'status',
        'bank_name',
        'branch',
        'account_no',
        'holder_name',
        'auth_token',
        'sales_commission_percentage',
        'wholesale_commission_percentage',
        'auction_commission_percentage',
        'gst',
        'cm_firebase_token',
        'cm_firebase_token_web',
        'pos_status',
        'minimum_order_amount',
        'stock_limit',
        'wholesale_stock_limit',
        'free_delivery_status',
        'wholesale_free_delivery_status',
        'wholesale_free_delivery_over_amount',
        'wholesale_minimum_order_amount',
        'app_language',
        'login_hit_count',
        'is_temp_blocked',
        'temp_block_time',
    ];

    protected $casts = [
        'id' => 'integer',
        'f_name' => 'string',
        'l_name' => 'string',
        'country_code' => 'string',
        'orders_count' => 'integer',
        'product_count' => 'integer',
        'pos_status' => 'integer',
        'cm_firebase_token' => 'string',
        'cm_firebase_token_web' => 'string',
        'is_verified' => 'boolean',
        'verified_at' => 'datetime',
        'verified_notice_seen_at' => 'datetime',
        'wholesale_free_delivery_over_amount' => 'float',
        'wholesale_stock_limit' => 'integer',
        'login_hit_count' => 'integer',
        'is_temp_blocked' => 'boolean',
        'temp_block_time' => 'datetime',
    ];

    protected $hidden = [
        'password',
        'auth_token',
        'auth_token_expires_at',
        'cm_firebase_token',
        'cm_firebase_token_web',
        'bank_name',
        'branch',
        'account_no',
        'holder_name',
        'login_hit_count',
        'is_temp_blocked',
        'temp_block_time',
    ];

    public function scopeApproved($query)
    {
        return $query->where(['status' => 'approved']);
    }

    public function scopeVerified($query)
    {
        return $query->where('is_verified', 1);
    }

    public function hasVerifiedBadge(): bool
    {
        return (bool) $this->is_verified && $this->status === VendorStatus::APPROVED;
    }

    public function shop(): HasOne
    {
        return $this->hasOne(Shop::class, 'seller_id');
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class, 'seller_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'seller_id');
    }

    public function product(): HasMany
    {
        return $this->hasMany(Product::class, 'user_id')->where(['added_by' => 'seller']);
    }

    public function reviews(): HasManyThrough
    {
        return $this->hasManyThrough(Review::class, Product::class, 'user_id', 'product_id', 'id', 'id')
            ->where('products.added_by', 'seller');
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(SellerWallet::class);
    }

    public function coupon(): HasMany
    {
        return $this->hasMany(Coupon::class, 'seller_id')
            ->where(['coupon_bearer' => 'seller', 'status' => 1])
            ->whereDate('start_date', '<=', date('Y-m-d'))
            ->whereDate('expire_date', '>=', date('Y-m-d'));
    }

    public function getImageFullUrlAttribute(): array
    {
        if ($this->id == 0) {
            return getWebConfig(name: 'company_fav_icon');
        }
        $value = $this->image;
        if (count($this->storage) > 0) {
            $storage = $this->storage->where('key', 'image')->first();
        }

        return $this->storageLink('seller', $value, $storage['value'] ?? 'public');
    }

    protected $appends = ['image_full_url'];

    protected $with = ['storage'];

    protected static function boot(): void
    {
        parent::boot();
        static::saved(function ($model) {
            if ($model->isDirty('image')) {
                $storage = config('filesystems.storage_default') ?? 'public';
                DB::table('storages')->updateOrInsert([
                    'data_type' => get_class($model),
                    'data_id' => $model->id,
                    'key' => 'image',
                ], [
                    'value' => $storage,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        static::deleted(function ($model) {
            if (Schema::hasTable('tenant_domain_configs')) {
                DB::table('tenant_domain_configs')->where('tenant_id', $model->id)->delete();
            }
        });
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'vendors',
            'title' => ['f_name', 'l_name'],
            'search' => ['email', 'phone', 'shop.name'],
            'relations' => ['shop'],
            'reference' => 'phone',
        ];
    }
}
