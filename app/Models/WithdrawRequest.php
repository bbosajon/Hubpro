<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $seller_id
 * @property int|null $delivery_man_id
 * @property int|null $admin_id
 * @property float $amount
 * @property int|null $withdrawal_method_id
 * @property array $withdrawal_method_fields
 * @property string|null $transaction_note
 * @property int $approved
 * @property string|null $request_method_type
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class WithdrawRequest extends Model
{
    protected $fillable = [
        'seller_id',
        'delivery_man_id',
        'admin_id',
        'amount',
        'withdrawal_method_id',
        'withdrawal_method_fields',
        'transaction_note',
        'approved',
        'request_method_type',
        'updated_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'withdrawal_method_fields' => 'array',
        'approved' => 'integer',
        'request_method_type' => 'string',
    ];

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'seller_id');
    }

    public function deliveryMan(): BelongsTo
    {
        return $this->belongsTo(DeliveryMan::class, 'delivery_man_id');
    }

    public function withdrawMethod(): BelongsTo
    {
        return $this->belongsTo(WithdrawalMethod::class, 'withdrawal_method_id');
    }
}
