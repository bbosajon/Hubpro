<?php

namespace Modules\TaxModule\app\Models;

use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tax extends Model
{
    use AdvancedSearchRecordTrait;
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'is_default' => 'integer',
        'is_active' => 'integer',
        'tax_rate' => 'float',
    ];

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'taxes',
            'title' => ['name'],
            'search' => ['tax_rate'],
            'business_module' => 'business_module',
        ];
    }
}
