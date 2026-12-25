<?php

namespace App\Models;

use App\Traits\AdvancedSearchRecordTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $symbol
 * @property string $code
 * @property float $exchange_rate
 * @property bool $status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Currency extends Model
{
    use AdvancedSearchRecordTrait;

    protected $casts = [
        'id' => 'integer',
        'exchange_rate' => 'float',
        'status' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $fillable = [
        'name',
        'symbol',
        'code',
        'exchange_rate',
        'status',
    ];

    protected $table = 'currencies';

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'currencies',
            'title' => ['name'],
            'search' => ['code', 'symbol'],
        ];
    }
}
