<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerJournalFigure extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'journal_id';

    protected $fillable = [
        'journal_id',
        'number',
        'occurred_at',
        'segment',
        'event',
        'origin',
        'source_type',
        'source_id',
        'is_active',
        'repeats_money',
        'has_revenue_line',
        'has_vendor_line',
        'amount',
        'admin_amount',
        'vendor_line_amount',
    ];

    protected $casts = [
        'journal_id' => 'integer',
        'occurred_at' => 'datetime',
        'is_active' => 'boolean',
        'repeats_money' => 'boolean',
        'has_revenue_line' => 'boolean',
        'has_vendor_line' => 'boolean',
        'amount' => 'float',
        'admin_amount' => 'float',
        'vendor_line_amount' => 'float',
    ];
}
