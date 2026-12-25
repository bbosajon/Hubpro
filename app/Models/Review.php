<?php

namespace App\Models;

use App\Services\New\ProductService;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\StorageTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property int $customer_id
 * @property int|null $delivery_man_id
 * @property int|null $order_id
 * @property string|null $comment
 * @property array|null $attachment
 * @property int $rating
 * @property int $status
 * @property bool $is_saved
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Review extends Model
{
    use AdvancedSearchRecordTrait;
    use StorageTrait;

    public const ACTIVE_SCOPE = 'active';

    private const PANEL_PATHS_SEEING_INACTIVE_REVIEWS = [
        'admin',
        'admin/*',
        'seller',
        'seller/*',
        'vendor',
        'vendor/*',
        'vendor-panel/*',
        'api/v2',
        'api/v2/*',
        'api/v3',
        'api/v3/*',
    ];

    protected $fillable = [
        'id',
        'product_id',
        'customer_id',
        'delivery_man_id',
        'order_id',
        'comment',
        'attachment',
        'rating',
        'status',
        'is_saved',
    ];

    protected $casts = [
        'rating' => 'integer',
        'status' => 'integer',
        'is_saved' => 'boolean',
        'attachment' => 'array',
    ];

    public function scopeActive($query): mixed
    {
        return $query->where('status', 1);
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'id', 'customer_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function deliveryMan(): BelongsTo
    {
        return $this->belongsTo(DeliveryMan::class, 'delivery_man_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function reply(): HasOne
    {
        return $this->hasOne(ReviewReply::class, 'review_id')->oldestOfMany();
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ReviewReply::class, 'review_id')->orderBy('id');
    }

    public function findReplyBy(string $repliedBy, ?int $repliedById = null): ?ReviewReply
    {
        return $this->replies->first(fn (ReviewReply $reply): bool => $reply->added_by === $repliedBy
            && ($repliedById === null || (int) $reply->added_by_id === $repliedById));
    }

    public function getAttachmentFullUrlAttribute(): ?array
    {
        $images = [];
        $value = $this->attachment;
        if ($value) {
            foreach ($value as $item) {
                $item = isset($item['file_name']) ? $item : ['file_name' => $item, 'storage' => 'public'];
                $images[] = $this->storageLink('review', $item['file_name'], $item['storage'] ?? 'public');
            }
        }

        return $images;
    }

    protected $appends = ['attachment_full_url'];

    protected static function boot()
    {
        parent::boot();
        static::addGlobalScope(self::ACTIVE_SCOPE, function (Builder $builder) {
            if (request()->is(self::PANEL_PATHS_SEEING_INACTIVE_REVIEWS)) {
                return $builder;
            }

            return $builder->where('status', 1);
        });
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'reviews',
            'watch' => ['product_id', 'delivery_man_id', 'comment'],
            'title' => ['product.name'],
            'search' => ['delivery_man_review_comment'],
            'relations' => ['product', 'deliveryMan'],
            'parents' => [
                Product::class => ['foreign_key' => 'product_id', 'columns' => ['name', 'added_by', 'user_id', 'business_module']],
                DeliveryMan::class => ['foreign_key' => 'delivery_man_id', 'columns' => ['seller_id']],
            ],
            'reference' => 'order_id',
            'business_module' => 'product.business_module',
            'seller' => fn (Review $review): ?int => $review->getAdvancedSearchSellerId(),
        ];
    }

    public function getDeliveryManReviewCommentAttribute(): ?string
    {
        return $this->delivery_man_id === null ? null : $this->comment;
    }

    public function getAdvancedSearchSellerId(): ?int
    {
        if ($this->product_id !== null) {
            return $this->product?->added_by === ProductService::ADDED_BY_SELLER ? (int) $this->product->user_id : null;
        }

        $deliveryManSellerId = (int) $this->deliveryMan?->seller_id;

        return $deliveryManSellerId > 0 ? $deliveryManSellerId : null;
    }
}
