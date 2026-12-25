<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $seller_id
 * @property string|null $shipping_type
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ShippingType extends Model
{
    use HasFactory;

    protected $fillable = [
        'seller_id',
        'shipping_type',
        'context',
    ];

    protected $casts = [
        'seller_id' => 'integer',
        'shipping_type' => 'string',
    ];
}
