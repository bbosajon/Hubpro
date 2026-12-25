<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportExport extends Model
{
    protected $fillable = [
        'owner_type',
        'owner_id',
        'business_module',
        'report',
        'title',
        'file_name',
        'disk',
        'path',
        'status',
        'row_count',
        'file_size',
        'failure_reason',
        'parameters',
        'parameters_hash',
        'locale',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'row_count' => 'integer',
            'file_size' => 'integer',
            'parameters' => 'array',
            'completed_at' => 'datetime',
        ];
    }
}
