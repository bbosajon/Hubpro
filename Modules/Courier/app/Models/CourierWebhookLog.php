<?php

namespace Modules\Courier\app\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class CourierWebhookLog extends Model
{
    use MassPrunable;

    public const RETENTION_DAYS = 30;

    protected $fillable = [
        'provider',
        'consignment_id',
        'verified',
        'headers',
        'payload',
    ];

    protected $casts = [
        'verified' => 'boolean',
        'headers' => 'array',
        'payload' => 'array',
    ];

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
