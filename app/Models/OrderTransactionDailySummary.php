<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderTransactionDailySummary extends Model
{
    protected $fillable = [
        'summary_date',
        'business_module',
        'seller_is',
        'seller_id',
        'status',
        'transaction_count',
        'seller_amount',
        'admin_commission',
    ];

    protected $casts = [
        'summary_date' => 'date',
        'seller_id' => 'integer',
        'transaction_count' => 'integer',
        'seller_amount' => 'float',
        'admin_commission' => 'float',
    ];
}
