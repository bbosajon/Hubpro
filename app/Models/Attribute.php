<?php

namespace App\Models;

use App\Enums\BusinessModule;
use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @property int $id
 * @property string $name
 * @property string $business_module
 */
class Attribute extends Model
{
    use AdvancedSearchRecordTrait;

    protected $fillable = [
        'name',
        'business_module',
    ];

    protected $casts = [
        'id' => 'integer',
        'name' => 'string',
        'business_module' => 'string',
    ];

    protected $hidden = [
        'business_module',
    ];

    public function scopeBusinessModule($query, string $module = BusinessModule::RETAIL)
    {
        return $query->where('business_module', $module);
    }

    public function translations(): MorphMany
    {
        return $this->morphMany('App\Models\Translation', 'translationable');
    }

    public function getNameAttribute($name): ?string
    {
        return $this->relationLoaded('translations') ? (getCurrentLocaleTranslation(translations: $this->translations, field: 'name') ?? $name) : $name;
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
            'type' => 'attributes',
            'title' => ['name'],
            'translations' => ['name'],
            'business_module' => 'business_module',
        ];
    }
}
