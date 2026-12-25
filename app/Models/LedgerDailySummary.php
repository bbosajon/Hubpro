<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerDailySummary extends Model
{
    protected $fillable = [
        'summary_date',
        'business_module',
        'account_code',
        'account_type',
        'tag',
        'origin',
        'entry_count',
        'debit',
        'credit',
    ];

    protected $casts = [
        'summary_date' => 'date',
        'entry_count' => 'integer',
        'debit' => 'float',
        'credit' => 'float',
    ];
}
