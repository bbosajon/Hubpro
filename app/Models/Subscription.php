<?php

namespace App\Models;

use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\DemoMaskingTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Class Subscription
 *
 * @property int $id
 * @property string|null $email
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Subscription extends Model
{
    use AdvancedSearchRecordTrait;
    use DemoMaskingTrait, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'email',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'email' => 'string',
    ];

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'subscribers',
            'title' => ['email'],
        ];
    }
}
