<?php

namespace App\Models;

use App\Services\New\OrderService;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\StorageTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RefundRequest extends Model
{
    use AdvancedSearchRecordTrait;
    use HasFactory,StorageTrait;

    protected $fillable = [
        'order_details_id',
        'customer_id',
        'status',
        'approved_count',
        'denied_count',
        'amount',
        'admin_commission_share',
        'platform_coupon_share',
        'product_id',
        'order_id',
        'refund_reason',
        'images',
        'approved_note',
        'rejected_note',
        'payment_info',
        'payment_method',
        'payment_status',
        'change_by',
    ];

    protected $casts = [
        'order_details_id' => 'integer',
        'customer_id' => 'integer',
        'status' => 'string',
        'amount' => 'float',
        'admin_commission_share' => 'float',
        'platform_coupon_share' => 'float',
        'product_id' => 'integer',
        'order_id' => 'integer',
        'refund_reason' => 'string',
        'approved_note' => 'string',
        'rejected_note' => 'string',
        'payment_info' => 'string',
        'change_by' => 'string',
        'images' => 'array',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function orderDetails(): BelongsTo
    {
        return $this->belongsTo(OrderDetail::class, 'order_details_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function refundStatus(): HasMany
    {
        return $this->hasMany(RefundStatus::class, 'refund_request_id');
    }

    public function getImagesFullUrlAttribute(): ?array
    {
        $images = [];
        $value = $this->images;
        if ($value) {
            foreach ($value as $item) {
                $item = isset($item['image_name']) ? (array) $item : ['image_name' => $item, 'storage' => 'public'];
                $images[] = $this->storageLink('refund', $item['image_name'], $item['storage'] ?? 'public');
            }
        }

        return $images;
    }

    protected $appends = ['images_full_url'];

    public function getRegisteredCustomerAttribute(): ?User
    {
        return $this->order?->is_guest ? null : $this->customer;
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'refund_requests',
            'watch' => ['order_id', 'customer_id', 'product_id'],
            'title' => ['id'],
            'search' => ['order_id', 'registered_customer.f_name', 'registered_customer.l_name', 'product.name'],
            'relations' => ['order', 'customer', 'product'],
            'parents' => [
                Order::class => ['foreign_key' => 'order_id', 'columns' => ['seller_is', 'seller_id', 'business_module', 'is_guest']],
                User::class => ['foreign_key' => 'customer_id', 'columns' => ['f_name', 'l_name']],
                Product::class => ['foreign_key' => 'product_id', 'columns' => ['name']],
            ],
            'reference' => 'id',
            'business_module' => 'order.business_module',
            'seller' => fn (RefundRequest $refund): ?int => $refund->order?->seller_is === OrderService::SELLER_IS_SELLER ? (int) $refund->order->seller_id : null,
        ];
    }
}
