<?php

namespace App\Models;

use App\Enums\BusinessModule;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\StorageTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Modules\TaxModule\app\Models\Taxable;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $icon
 * @property int $parent_id
 * @property int $position
 * @property string $business_module
 * @property int $home_status
 * @property int $auction_home_status
 * @property int $priority
 */
class Category extends Model
{
    use AdvancedSearchRecordTrait;
    use StorageTrait;

    protected $fillable = [
        'name',
        'slug',
        'icon',
        'icon_storage_type',
        'parent_id',
        'position',
        'business_module',
        'home_status',
        'auction_home_status',
        'priority',
    ];

    protected $casts = [
        'name' => 'string',
        'slug' => 'string',
        'icon' => 'string',
        'icon_storage_type' => 'string',
        'parent_id' => 'integer',
        'position' => 'integer',
        'business_module' => 'string',
        'home_status' => 'integer',
        'auction_home_status' => 'integer',
        'priority' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function translations(): MorphMany
    {
        return $this->morphMany('App\Models\Translation', 'translationable');
    }

    public function seo(): MorphOne
    {
        return $this->morphOne('App\Models\SeoMetaInfo', 'seoable');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id')->orderBy('priority', 'desc');
    }

    public function childes(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('priority', 'asc')->orderBy('id');
    }

    public function product(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id', 'id');
    }

    public function subCategoryProduct(): HasMany
    {
        return $this->hasMany(Product::class, 'sub_category_id', 'id');
    }

    public function subSubCategoryProduct(): HasMany
    {
        return $this->hasMany(Product::class, 'sub_sub_category_id', 'id');
    }

    public function getNameAttribute($name): ?string
    {
        return $this->relationLoaded('translations') ? (getCurrentLocaleTranslation(translations: $this->translations, field: 'name') ?? $name) : $name;
    }

    public function scopePriority($query): mixed
    {
        return $query->orderBy('priority', 'asc');
    }

    public function scopeBusinessModule($query, string $module = BusinessModule::RETAIL)
    {
        return $query->where('business_module', $module);
    }

    public function taxVats(): MorphMany
    {
        return $this->morphMany(Taxable::class, 'taxable')
            ->where('tax_for', 'tax_for_orders');
    }

    public function getIconFullUrlAttribute(): array
    {
        $value = $this->icon;

        return $this->storageLink('category', $value, $this->icon_storage_type ?? 'public');
    }

    protected $appends = ['icon_full_url'];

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
            'type' => 'categories',
            'title' => ['name'],
            'translations' => ['name'],
            'business_module' => 'business_module',
        ];
    }
}
