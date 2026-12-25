<?php

namespace App\Services\New;

use App\Models\ReviewReply;

class ReviewReplyMapBuilder
{
    /** @return array<int, ?ReviewReply> */
    public function build(iterable $reviews, string $repliedBy, ?int $repliedById = null): array
    {
        $replies = [];

        foreach ($reviews as $review) {
            $replies[(int) $review->id] = $review->findReplyBy(repliedBy: $repliedBy, repliedById: $repliedById);
        }

        return $replies;
    }
}
