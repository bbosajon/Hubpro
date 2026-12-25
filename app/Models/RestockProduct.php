<?php

namespace App\Models;

use App\Enums\BusinessModule;
use App\Services\New\ProductService;
use App\Traits\AdvancedSearchRecordTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $product_id
 * @property string $business_module
 * @property string|null $variant
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class RestockProduct extends Model
{
    use AdvancedSearchRecordTrait;
    use HasFactory;

    protected $table = 'restock_products';

    protected $fillable = [
        'product_id',
        'business_module',
        'variant',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'id' => 'integer',
        'product_id' => 'integer',
        'business_module' => 'string',
        'variant' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function scopeBusinessModule(Builder $query, string $module = BusinessModule::RETAIL): Builder
    {
        return $query->where($this->qualifyColumn('business_module'), $module);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function restockProductCustomers(): HasMany
    {
        return $this->hasMany(RestockProductCustomer::class, 'restock_product_id');
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'restock_requests',
            'watch' => ['product_id'],
            'title' => ['product.name', 'variant'],
            'relations' => ['product'],
            'parents' => [Product::class => ['foreign_key' => 'product_id', 'columns' => ['name', 'added_by', 'user_id']]],
            'business_module' => 'business_module',
            'seller' => fn (RestockProduct $restockProduct): ?int => $restockProduct->product?->added_by === ProductService::ADDED_BY_SELLER ? (int) $restockProduct->product->user_id : null,
        ];
    }
}
