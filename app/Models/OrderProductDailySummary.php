<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderProductDailySummary extends Model
{
    protected $fillable = [
        'summary_date',
        'business_module',
        'seller_is',
        'seller_id',
        'order_status',
        'product_id',
        'product_name',
        'line_seller_id',
        'order_count',
        'quantity',
        'sales',
        'revenue',
        'cost',
    ];

    protected $casts = [
        'summary_date' => 'date',
        'seller_id' => 'integer',
        'product_id' => 'integer',
        'line_seller_id' => 'integer',
        'order_count' => 'integer',
        'quantity' => 'integer',
        'sales' => 'float',
        'revenue' => 'float',
        'cost' => 'float',
    ];
}
