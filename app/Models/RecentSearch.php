<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string|null $user_type
 * @property string|null $business_module
 * @property string|null $title
 * @property string|null $route_uri
 * @property string|null $route_full_url
 * @property string|null $keyword
 * @property array|null $response
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RecentSearch extends Model
{
    use HasFactory;
    use MassPrunable;

    public const RETENTION_DAYS = 90;

    protected $fillable = [
        'user_id',
        'user_type',
        'business_module',
        'title',
        'route_uri',
        'route_full_url',
        'keyword',
        'response',
    ];

    protected $casts = [
        'business_module' => 'string',
        'response' => 'json',
    ];

    public function prunable(): Builder
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        return static::query()->where(function (Builder $query) use ($cutoff): void {
            $query->where('updated_at', '<', $cutoff)
                ->orWhere(fn (Builder $untouched) => $untouched->whereNull('updated_at')->where('created_at', '<', $cutoff));
        });
    }
}
