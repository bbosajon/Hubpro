<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorCashCollection extends Model
{
    protected $fillable = [
        'seller_id',
        'amount',
        'collected_by',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'seller_id' => 'integer',
            'amount' => 'float',
            'collected_by' => 'integer',
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'seller_id');
    }
}
