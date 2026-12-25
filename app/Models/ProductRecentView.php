<?php

namespace App\Models;

use App\Enums\BusinessModule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $product_id
 * @property int|null $user_id
 * @property string $business_module
 */
class ProductRecentView extends Model
{
    use HasFactory;
    use MassPrunable;

    public const RETENTION_DAYS = 90;

    protected $table = 'product_recent_views';

    protected $fillable = [
        'product_id',
        'user_id',
        'business_module',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'user_id' => 'integer',
        'business_module' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function scopeBusinessModule($query, string $module = BusinessModule::RETAIL)
    {
        return $query->where('business_module', $module);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function prunable(): Builder
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        return static::query()->where(function (Builder $query) use ($cutoff): void {
            $query->where('updated_at', '<', $cutoff)
                ->orWhere(fn (Builder $untouched) => $untouched->whereNull('updated_at')->where('created_at', '<', $cutoff));
        });
    }
}
