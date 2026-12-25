<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $id
 * @property string|null $ip_address
 * @property string|null $fcm_token
 * @property string|null $token_hash
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class GuestUser extends Model
{
    use HasFactory;
    use MassPrunable;

    public const RETENTION_DAYS = 30;

    public const DEFAULT_GUEST_ID = 1;

    public const GUEST_FLAGGED_REFERENCE_TABLES = ['product_views', 'customer_searches'];

    public const ASSISTANT_SESSION_TABLE = 'ai_chat_sessions';

    protected $fillable = [
        'ip_address',
        'fcm_token',
        'token_hash',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'id' => 'integer',
        'ip_address' => 'string',
        'fcm_token' => 'string',
        'token_hash' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id')->where('is_guest', 1);
    }

    public function carts(): HasMany
    {
        return $this->hasMany(Cart::class, 'customer_id')->where('is_guest', 1);
    }

    public function shippingAddresses(): HasMany
    {
        return $this->hasMany(ShippingAddress::class, 'customer_id')->where('is_guest', 1);
    }

    public function prunable(): Builder
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        return static::query()
            ->whereKeyNot(self::DEFAULT_GUEST_ID)
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where('updated_at', '<', $cutoff)
                    ->orWhere(fn (Builder $untouched) => $untouched->whereNull('updated_at')->where('created_at', '<', $cutoff));
            })
            ->whereDoesntHave('orders')
            ->whereDoesntHave('carts')
            ->whereDoesntHave('shippingAddresses')
            ->where(function (Builder $query): void {
                foreach (self::GUEST_FLAGGED_REFERENCE_TABLES as $table) {
                    $query->whereNotExists(fn (QueryBuilder $reference) => $reference->from($table)
                        ->whereColumn($table.'.customer_id', 'guest_users.id')
                        ->where($table.'.is_guest', true));
                }
            })
            ->when(Schema::hasTable(self::ASSISTANT_SESSION_TABLE), fn (Builder $query) => $query->whereNotExists(
                fn (QueryBuilder $reference) => $reference->from(self::ASSISTANT_SESSION_TABLE)
                    ->whereRaw(self::ASSISTANT_SESSION_TABLE.'.guest_id = CAST(guest_users.id AS CHAR)')
            ));
    }
}
