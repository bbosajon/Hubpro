<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderDiscountDailySummary extends Model
{
    protected $fillable = [
        'summary_date',
        'business_module',
        'seller_is',
        'order_status',
        'discount_kind',
        'order_count',
        'discount',
        'sales',
    ];

    protected $casts = [
        'summary_date' => 'date',
        'order_count' => 'integer',
        'discount' => 'float',
        'sales' => 'float',
    ];
}
