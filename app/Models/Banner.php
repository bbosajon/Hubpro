<?php

namespace App\Models;

use App\Enums\BusinessModule;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\StorageTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $photo
 * @property string $banner_type
 * @property string $theme
 * @property string $business_module
 * @property int $published
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property string $url
 * @property string $resource_type
 * @property int $resource_id
 * @property string $title
 * @property string $sub_title
 * @property string $button_text
 * @property string $background_color
 */
class Banner extends Model
{
    use AdvancedSearchRecordTrait;
    use StorageTrait;

    protected $casts = [
        'id' => 'integer',
        'published' => 'integer',
        'resource_id' => 'integer',
        'business_module' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $fillable = [
        'photo',
        'banner_type',
        'theme',
        'business_module',
        'published',
        'url',
        'resource_type',
        'resource_id',
        'title',
        'sub_title',
        'button_text',
        'background_color',
    ];

    protected $appends = ['photo_full_url'];

    protected $with = ['storage'];

    public function scopeBusinessModule($query, string $module = BusinessModule::RETAIL)
    {
        return $query->where('business_module', $module);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'resource_id');
    }

    public function getAdvancedSearchTitleAttribute(): string
    {
        return (string) ($this->title ?: $this->banner_type);
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'banners',
            'title' => ['advanced_search_title'],
            'search' => ['banner_type', 'sub_title'],
            'watch' => ['title', 'banner_type'],
            'business_module' => 'business_module',
        ];
    }

    public function getPhotoFullUrlAttribute(): string|null|array
    {
        $value = $this->photo;
        if (count($this->storage) > 0) {
            $storage = $this->storage->where('key', 'photo')->first();
        }

        return $this->storageLink('banner', $value, $storage['value'] ?? 'public');
    }

    protected static function boot(): void
    {
        parent::boot();
        static::saved(function ($model) {
            $file = 'photo';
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
}
