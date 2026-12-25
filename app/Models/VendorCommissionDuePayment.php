<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorCommissionDuePayment extends Model
{
    protected $fillable = [
        'seller_id',
        'amount',
        'order_commission_amount',
        'auction_commission_amount',
        'credited_amount',
        'payment_method',
        'payment_info',
        'payment_status',
        'reference',
        'transaction_ref',
        'reviewed_by',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'seller_id' => 'integer',
            'amount' => 'float',
            'order_commission_amount' => 'float',
            'auction_commission_amount' => 'float',
            'credited_amount' => 'float',
            'payment_info' => 'array',
            'reviewed_by' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'seller_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }
}
