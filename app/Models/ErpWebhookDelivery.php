<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErpWebhookDelivery extends Model
{
    use MassPrunable;

    public const RETENTION_DAYS = 90;

    protected $fillable = [
        'erp_api_token_id',
        'event',
        'model_type',
        'model_id',
        'idempotency_key',
        'status',
        'attempts',
        'http_status',
        'error',
        'delivered_at',
    ];

    protected $casts = [
        'erp_api_token_id' => 'integer',
        'model_id' => 'integer',
        'attempts' => 'integer',
        'http_status' => 'integer',
        'delivered_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(ErpApiToken::class, 'erp_api_token_id');
    }
}
