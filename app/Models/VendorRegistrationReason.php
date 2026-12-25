<?php

namespace App\Models;

use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $title
 * @property string $description
 * @property int $priority
 * @property int $status
 */
class VendorRegistrationReason extends Model
{
    use AdvancedSearchRecordTrait;
    use HasFactory;

    protected $fillable = [
        'id',
        'title',
        'description',
        'priority',
        'status',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'id' => 'integer',
        'title' => 'string',
        'description' => 'string',
        'priority' => 'integer',
        'status' => 'integer',
    ];

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'vendor_registration_reasons',
            'title' => ['title'],
            'search' => ['description'],
        ];
    }
}
