<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $customer_id
 * @property bool $is_guest
 * @property string $keyword
 * @property array|null $tag_ids
 * @property int $search_count
 * @property Carbon $searched_at
 */
class CustomerSearch extends Model
{
    use MassPrunable;

    public const RETENTION_DAYS = 90;

    protected $fillable = [
        'customer_id',
        'is_guest',
        'keyword',
        'tag_ids',
        'search_count',
        'searched_at',
    ];

    protected $casts = [
        'customer_id' => 'integer',
        'is_guest' => 'boolean',
        'tag_ids' => 'array',
        'search_count' => 'integer',
        'searched_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        return static::query()->where(function (Builder $query) use ($cutoff): void {
            $query->where('searched_at', '<', $cutoff)
                ->orWhere(fn (Builder $unsearched) => $unsearched->whereNull('searched_at')->where('updated_at', '<', $cutoff));
        });
    }
}
