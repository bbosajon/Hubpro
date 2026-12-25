<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductCategoryFacetCount extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'category_column',
        'category_id',
        'business_module',
        'status',
        'request_status',
        'brand_id',
        'added_by',
        'user_id',
        'product_type',
        'product_count',
        'discounted_count',
        'non_zero_discount_count',
        'review_count',
        'rating_sum',
        'positive_review_count',
    ];

    protected $casts = [
        'category_id' => 'integer',
        'status' => 'integer',
        'request_status' => 'integer',
        'brand_id' => 'integer',
        'user_id' => 'integer',
        'product_count' => 'integer',
        'discounted_count' => 'integer',
        'non_zero_discount_count' => 'integer',
        'review_count' => 'integer',
        'rating_sum' => 'integer',
        'positive_review_count' => 'integer',
    ];
}
