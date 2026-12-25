<?php

namespace Modules\Blog\app\Models;

use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Modules\Blog\app\Services\AdvancedSearch\BlogCategoryValueResolver;

class BlogCategory extends Model
{
    use AdvancedSearchRecordTrait;
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'status',
        'click_count',
        'created_at',
        'updated_at',
    ];

    public function blogs(): HasMany
    {
        return $this->hasMany(Blog::class, 'category_id', 'id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }

    public function translations(): MorphMany
    {
        return $this->morphMany('Modules\Blog\app\Models\BlogTranslation', 'translation');
    }

    public function getNameAttribute($name): ?string
    {
        $translations = $this->relationLoaded('translations')
            ? $this->translations
            : $this->translations()->whereIn('locale', getDisplayTranslationLocales())->get();

        return getCurrentLocaleTranslation(translations: $translations, field: 'name') ?? $name;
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
            'type' => 'blog_categories',
            'title' => ['name'],
            'value_resolver' => BlogCategoryValueResolver::class,
            'relations' => ['translations'],
        ];
    }
}
