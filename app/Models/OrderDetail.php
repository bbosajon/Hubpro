<?php

namespace App\Models;

use App\Traits\StorageTrait;
use App\Utils\DigitalFileStorage;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int|null $order_id
 * @property int|null $product_id
 * @property int|null $seller_id
 * @property string|null $digital_file_after_sell
 * @property string|null $product_details
 * @property int $qty
 * @property float $price
 * @property float $tax
 * @property float $discount
 * @property string $tax_model
 * @property string $delivery_status
 * @property string $payment_status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property int|null $shipping_method_id
 * @property string|null $variant
 * @property array<string, mixed>|null $variation
 * @property string|null $discount_type
 * @property bool $is_stock_decreased
 * @property int|null $refund_request
 * @property Carbon|null $refund_started_at
 */
class OrderDetail extends Model
{
    use StorageTrait;

    protected $fillable = [
        'product_id',
        'order_id',
        'product_details',
        'price',
        'discount',
        'qty',
        'tax',
        'tax_model',
        'digital_file_after_sell',
        'discount',
        'discount_type',
        'is_stock_decreased',
        'delivery_status',
        'payment_status',
        'shipping_method_id',
        'seller_id',
        'campaign_id',
        'promotion_type',
        'promotion_id',
        'promotion_title',
        'promotion_discount_type',
        'deal_type',
        'deal_id',
        'deal_title',
        'refund_request',
        'refund_started_at',
        'variant',
        'variation',
        'updated_at',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'order_id' => 'integer',
        'price' => 'float',
        'discount' => 'float',
        'qty' => 'integer',
        'tax' => 'float',
        'shipping_method_id' => 'integer',
        'digital_file_after_sell' => 'string',
        'seller_id' => 'integer',
        'campaign_id' => 'integer',
        'promotion_id' => 'integer',
        'deal_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'refund_request' => 'integer',
        'refund_started_at' => 'datetime',
    ];

    protected function variation(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): mixed => self::decodeVariation(value: $value),
            set: fn (mixed $value): ?string => $value === null ? null : json_encode(self::decodeVariation(value: $value)),
        );
    }

    private static function decodeVariation(mixed $value): mixed
    {
        $decoded = is_string($value) ? json_decode($value, true) ?? $value : $value;

        if (is_string($decoded)) {
            $nestedDecoded = json_decode($decoded, true);

            return is_array($nestedDecoded) ? $nestedDecoded : $decoded;
        }

        return $decoded;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->where('status', 1);
    }

    public function activeProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class)->where('status', 1);
    }

    public function productAllStatus(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id')->with(['clearanceSale' => function ($query) {
            return $query->active();
        }]);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function refundStatus(): BelongsTo
    {
        return $this->belongsTo(RefundStatus::class, 'refund_request');
    }

    public function refundRequest(): HasMany
    {
        return $this->hasMany(RefundRequest::class, 'order_details_id', 'id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'seller_id');
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(ShippingAddress::class, 'shipping_address');
    }

    public function verificationImages(): HasMany
    {
        return $this->hasMany(OrderDeliveryVerification::class, 'order_id', 'order_id');
    }

    public function orderStatusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class, 'order_id', 'order_id');
    }

    public function orderEditHistory()
    {
        return $this->hasMany(OrderEditHistory::class, 'order_id', 'order_id');
    }

    public function latestEditHistory()
    {
        return $this->hasOne(OrderEditHistory::class, 'order_id', 'order_id')->latestOfMany();
    }

    public function getDigitalFileAfterSellFullUrlAttribute(): string|null|array
    {
        return DigitalFileStorage::describe(fileName: $this->digital_file_after_sell, type: DigitalFileStorage::afterSellType(orderDetail: $this));
    }

    protected $with = ['storage'];

    protected $appends = ['digital_file_after_sell_full_url'];

    protected static function boot(): void
    {
        parent::boot();
        static::saved(function ($model) {
            if ($model->isDirty('digital_file_after_sell')) {
                $storage = DigitalFileStorage::uploadType();
                DB::table('storages')->updateOrInsert([
                    'data_type' => get_class($model),
                    'data_id' => $model->id,
                    'key' => 'digital_file_after_sell',
                ], [
                    'value' => $storage,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
}
