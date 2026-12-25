<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VendorTaxReport extends Model
{
    protected $fillable = [
        'seller_id',
        'from_date',
        'to_date',
        'business_module',
        'group_by',
    ];

    protected function casts(): array
    {
        return [
            'seller_id' => 'integer',
            'from_date' => 'date',
            'to_date' => 'date',
        ];
    }
}
