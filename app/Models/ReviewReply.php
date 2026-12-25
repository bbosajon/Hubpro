<?php

namespace App\Models;

use App\Services\New\ReviewReplyService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $review_id
 * @property int|null $added_by_id
 * @property string $added_by
 * @property string|null $reply_text
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ReviewReply extends Model
{
    use HasFactory;

    public const REPLIED_BY_ADMIN = ReviewReplyService::ADDED_BY_ADMIN;

    public const REPLIED_BY_SELLER = ReviewReplyService::ADDED_BY_SELLER;

    protected $fillable = [
        'review_id',
        'added_by_id',
        'added_by',
        'reply_text',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'review_id' => 'integer',
        'added_by_id' => 'integer',
        'added_by' => 'string',
        'reply_text' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function isFromAdmin(): bool
    {
        return $this->added_by === self::REPLIED_BY_ADMIN;
    }

    public function getRepliedByAttribute(): string
    {
        return $this->isFromAdmin() ? self::REPLIED_BY_ADMIN : self::REPLIED_BY_SELLER;
    }
}
