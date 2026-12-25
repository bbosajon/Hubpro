<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class LedgerOutbox extends Model
{
    use MassPrunable;

    public const RETENTION_DAYS = 30;

    protected $table = 'ledger_outbox';

    protected $fillable = [
        'observer',
        'event',
        'source_id',
        'idempotency_key',
        'payload',
        'revision',
        'attempts',
        'last_error',
        'next_attempt_at',
        'posted_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'revision' => 'integer',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'posted_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        return static::whereNotNull('posted_at')->where('posted_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
