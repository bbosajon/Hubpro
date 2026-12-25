<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPortfolioCount extends Model
{
    protected $fillable = [
        'business_module',
        'added_by',
        'user_id',
        'request_status',
        'status',
        'product_type',
        'is_out_of_stock',
        'product_count',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'request_status' => 'integer',
        'status' => 'integer',
        'is_out_of_stock' => 'integer',
        'product_count' => 'integer',
    ];
}
