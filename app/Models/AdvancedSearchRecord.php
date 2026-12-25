<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdvancedSearchRecord extends Model
{
    public const CREATED_AT = null;

    protected $fillable = [
        'record_type',
        'record_id',
        'business_module',
        'seller_id',
        'title',
        'search_text',
        'reference',
    ];

    protected $casts = [
        'record_id' => 'integer',
        'seller_id' => 'integer',
    ];
}
