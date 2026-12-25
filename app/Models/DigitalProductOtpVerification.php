<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $order_details_id
 * @property string $identity
 * @property string $token
 * @property int $otp_hit_count
 * @property bool $is_temp_blocked
 * @property Carbon $temp_block_time
 * @property Carbon $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class DigitalProductOtpVerification extends Model
{
    use HasFactory;
    use MassPrunable;

    public const LONGEST_TOKEN_LIFETIME_SECONDS = 86400;

    protected $casts = [
        'id' => 'integer',
        'otp_hit_count' => 'integer',
        'is_temp_blocked' => 'boolean',
        'temp_block_time' => 'datetime',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $fillable = [
        'order_details_id',
        'identity',
        'token',
        'otp_hit_count',
        'is_temp_blocked',
        'temp_block_time',
        'expires_at',
    ];

    public function prunable(): Builder
    {
        $cutoff = now()->subSeconds(self::LONGEST_TOKEN_LIFETIME_SECONDS);

        return static::query()
            ->where(fn (Builder $expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '<', now()))
            ->where(fn (Builder $block) => $block->whereNull('temp_block_time')->orWhere('temp_block_time', '<', $cutoff))
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where('updated_at', '<', $cutoff)
                    ->orWhere(fn (Builder $untouched) => $untouched->whereNull('updated_at')->where('created_at', '<', $cutoff));
            });
    }
}
