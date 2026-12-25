<?php

namespace App\Models;

use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OfflinePaymentMethod extends Model
{
    use AdvancedSearchRecordTrait;
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'method_fields' => 'array',
        'method_informations' => 'array',
    ];

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'offline_payment_methods',
            'title' => ['method_name'],
        ];
    }
}
