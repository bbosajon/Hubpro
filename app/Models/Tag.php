<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tag
 * @property int $visit_count
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Tag extends Model
{
    use HasFactory;

    protected $fillable = [
        'tag',
        'visit_count',
    ];

    protected $casts = [
        'visit_count' => 'integer',
    ];

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Product::class)->using(ProductTag::class);
    }
}
