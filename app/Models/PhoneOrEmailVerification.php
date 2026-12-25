<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string|null $phone_or_email
 * @property string|null $token
 * @property int $otp_hit_count
 * @property bool $is_temp_blocked
 * @property Carbon|null $temp_block_time
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PhoneOrEmailVerification extends Model
{
    use MassPrunable;

    public const LONGEST_TOKEN_LIFETIME_SECONDS = 86400;

    protected $fillable = [
        'phone_or_email',
        'token',
        'otp_hit_count',
        'is_temp_blocked',
        'temp_block_time',
        'expires_at',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'phone_or_email' => 'string',
        'token' => 'string',
        'otp_hit_count' => 'integer',
        'is_temp_blocked' => 'integer',
        'temp_block_time' => 'datetime',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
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
