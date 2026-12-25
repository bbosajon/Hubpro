<?php

namespace App\Models;

use App\Services\New\DeliveryManService;
use App\Services\New\OrderService;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\DemoMaskingTrait;
use App\Traits\StorageTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $seller_id
 * @property string $f_name
 * @property string $l_name
 * @property string $address
 * @property string $email
 * @property string $country_code
 * @property string $phone
 * @property string $identity_type
 * @property string $identity_number
 * @property array|null $identity_image
 * @property int $is_active
 * @property int $is_online
 * @property string $password
 * @property string $auth_token
 * @property string $fcm_token
 * @property string $app_language
 */
class DeliveryMan extends Model
{
    use AdvancedSearchRecordTrait;
    use DemoMaskingTrait, StorageTrait;

    protected $hidden = [
        'password',
        'auth_token',
        'auth_token_expires_at',
        'fcm_token',
        'bank_name',
        'branch',
        'account_no',
        'holder_name',
    ];

    protected $fillable = [
        'seller_id',
        'f_name',
        'l_name',
        'address',
        'email',
        'country_code',
        'phone',
        'full_phone',
        'image',
        'identity_number',
        'identity_type',
        'identity_image',
        'password',
        'bank_name',
        'branch',
        'account_no',
        'holder_name',
        'is_active',
        'is_online',
        'auth_token',
        'fcm_token',
        'app_language',
    ];

    protected $casts = [
        'id' => 'integer',
        'seller_id' => 'integer',
        'f_name' => 'string',
        'l_name' => 'string',
        'address' => 'string',
        'email' => 'string',
        'country_code' => 'string',
        'phone' => 'string',
        'full_phone' => 'string',
        'image' => 'string',
        'identity_number' => 'string',
        'identity_type' => 'string',
        'identity_image' => 'array',
        'is_active' => 'integer',
        'is_online' => 'integer',
        'password' => 'string',
        'auth_token' => 'string',
        'fcm_token' => 'string',
        'app_language' => 'string',
    ];

    /** @return array<int, string> */
    public static function storedCountryCodes(?string $countryCode): array
    {
        $dialCode = preg_replace('/\D/', '', (string) $countryCode);

        return $dialCode === '' ? [] : [$dialCode, '+'.$dialCode];
    }

    public function scopeOwnedBy(Builder $query, ?string $ownerIs): Builder
    {
        return match ($ownerIs) {
            OrderService::SELLER_IS_ADMIN => $query->where(fn (Builder $inHouse) => $inHouse->where('seller_id', DeliveryManService::SELLER_ADMIN)->orWhereNull('seller_id')),
            OrderService::SELLER_IS_SELLER => $query->where('seller_id', '>', DeliveryManService::SELLER_ADMIN),
            default => $query,
        };
    }

    public function scopeWherePhoneUnderCountryCode(Builder $query, string $phone, ?string $countryCode): Builder
    {
        $storedCodes = self::storedCountryCodes(countryCode: $countryCode);

        return $query->where('phone', $phone)
            ->when($storedCodes !== [], fn (Builder $builder) => $builder->where(fn (Builder $matched) => $matched
                ->whereIn('country_code', $storedCodes)
                ->orWhereNull('country_code')
                ->orWhere('country_code', '')));
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'delivery_man_id');
    }

    public function deliveredOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'delivery_man_id')->where('order_status', 'delivered');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'seller_id');
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(DeliverymanWallet::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(DeliveryManTransaction::class);
    }

    public function chats(): HasMany
    {
        return $this->hasMany(Chatting::class);
    }

    public function review(): HasMany
    {
        return $this->hasMany(Review::class, 'delivery_man_id');
    }

    public function rating(): HasMany
    {
        return $this->hasMany(Review::class)
            ->select(DB::raw('round(avg(rating), 2) average, delivery_man_id'))
            ->groupBy('delivery_man_id');
    }

    public function getImageFullUrlAttribute(): string|null|array
    {
        $value = $this->image;
        if (count($this->storage) > 0) {
            $storage = $this->storage->where('key', 'image')->first();
        }

        return $this->storageLink('delivery-man', $value, $storage['value'] ?? 'public');
    }

    public function getIdentityImagesFullUrlAttribute(): ?array
    {
        $images = [];
        $value = $this->identity_image;
        if ($value) {
            foreach ($value as $item) {
                $item = isset($item['image_name']) ? (array) $item : ['image_name' => $item, 'storage' => 'public'];
                $images[] = $this->storageLink('delivery-man', $item['image_name'], $item['storage'] ?? 'public');
            }
        }

        return $images;
    }

    protected $appends = ['image_full_url', 'identity_images_full_url'];

    protected $with = ['storage'];

    protected static function boot(): void
    {
        parent::boot();
        static::saved(function ($model) {
            $file = 'image';
            $storage = config('filesystems.storage_default') ?? 'public';
            if ($model->isDirty($file)) {
                $value = $storage;
                DB::table('storages')->updateOrInsert([
                    'data_type' => get_class($model),
                    'data_id' => $model->id,
                    'key' => $file,
                ], [
                    'value' => $value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'delivery_men',
            'watch' => ['seller_id'],
            'title' => ['f_name', 'l_name'],
            'search' => ['email', 'phone', 'full_phone'],
            'reference' => 'phone',
            'seller' => fn (DeliveryMan $deliveryMan): ?int => (int) $deliveryMan->seller_id > 0 ? (int) $deliveryMan->seller_id : null,
        ];
    }
}
