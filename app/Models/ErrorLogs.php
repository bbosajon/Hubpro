<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $status_code
 * @property int $hit_counts
 * @property string $url
 * @property string $redirect_url
 * @property string $redirect_status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ErrorLogs extends Model
{
    use HasFactory;
    use MassPrunable;

    public const RETENTION_DAYS = 30;

    protected $fillable = [
        'status_code',
        'url',
        'hit_counts',
        'redirect_url',
        'redirect_status',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'status_code' => 'integer',
        'url' => 'string',
        'hit_counts' => 'integer',
        'redirect_url' => 'string',
        'redirect_status' => 'string',
    ];

    public function prunable(): Builder
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        return static::query()
            ->where(fn (Builder $withoutRedirect) => $withoutRedirect->whereNull('redirect_url')->orWhere('redirect_url', ''))
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where('updated_at', '<', $cutoff)
                    ->orWhere(fn (Builder $untouched) => $untouched->whereNull('updated_at')->where('created_at', '<', $cutoff));
            });
    }
}
