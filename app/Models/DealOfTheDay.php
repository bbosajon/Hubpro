<?php

namespace App\Models;

use App\Traits\AdvancedSearchRecordTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @property int $id
 * @property string $title
 * @property int $product_id
 * @property float $discount
 * @property string $discount_type
 * @property bool $status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class DealOfTheDay extends Model
{
    use AdvancedSearchRecordTrait;

    protected $casts = [
        'id' => 'integer',
        'product_id' => 'integer',
        'discount' => 'float',
        'status' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $fillable = [
        'title',
        'product_id',
        'discount',
        'discount_type',
        'status',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function translations(): MorphMany
    {
        return $this->morphMany(Translation::class, 'translationable');
    }

    public function getTitleAttribute($title): ?string
    {
        return $this->relationLoaded('translations') ? (getCurrentLocaleTranslation(translations: $this->translations, field: 'title') ?? $title) : $title;
    }

    protected static function boot(): void
    {
        parent::boot();
        static::addGlobalScope('translate', function (Builder $builder) {
            $builder->with(['translations' => fn ($query) => $query->whereIn('locale', getDisplayTranslationLocales())]);
        });
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'deals_of_the_day',
            'title' => ['title'],
            'translations' => ['title'],
        ];
    }
}
