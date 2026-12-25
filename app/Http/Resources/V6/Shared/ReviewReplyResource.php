<?php

namespace App\Http\Resources\V6\Shared;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewReplyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'reply_text' => $this->reply_text,
            'replied_by' => $this->replied_by,
            'created_at' => $this->created_at,
        ];
    }

    public static function legacyReply(?Model $reply): ?array
    {
        return $reply === null ? null : [
            'id' => $reply->id,
            'review_id' => $reply->review_id,
            'added_by' => $reply->added_by,
            'added_by_id' => $reply->added_by_id,
            'reply_text' => $reply->reply_text,
            'created_at' => $reply->created_at,
            'updated_at' => $reply->updated_at,
        ];
    }
}
