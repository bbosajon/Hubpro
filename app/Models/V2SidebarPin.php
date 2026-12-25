<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class V2SidebarPin extends Model
{
    use HasFactory;

    protected $table = 'v2_sidebar_pins';

    protected $fillable = [
        'user_type',
        'user_id',
        'pin_id',
    ];

    public const TYPE_ADMIN = 'admin';

    public const TYPE_SELLER = 'seller';
}
