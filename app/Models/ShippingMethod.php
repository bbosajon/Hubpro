<?php

namespace App\Models;

use App\Services\New\ShippingMethodService;
use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShippingMethod extends Model
{
    use AdvancedSearchRecordTrait;

    protected $fillable = [
        'creator_id',
        'creator_type',
        'title',
        'cost',
        'duration',
        'status',
        'context',
    ];

    protected $casts = [
        'status' => 'boolean',
        'cost' => 'float',
    ];

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'creator_id');
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'shipping_methods',
            'watch' => ['creator_type', 'creator_id'],
            'title' => ['title'],
            'search' => ['duration'],
            'business_module' => 'context',
            'seller' => fn (ShippingMethod $method): ?int => $method->creator_type === ShippingMethodService::CREATOR_SELLER ? (int) $method->creator_id : null,
        ];
    }
}
