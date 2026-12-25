<?php

namespace App\Http\Resources\V6\Vendor;

use App\Http\Resources\V6\Shared\ReviewReplyResource;
use App\Models\ReviewReply;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'customer_id' => $this->customer_id,
            'delivery_man_id' => $this->delivery_man_id,
            'order_id' => $this->order_id,
            'comment' => $this->comment,
            'attachment' => $this->attachment,
            'attachment_full_url' => $this->attachment_full_url,
            'rating' => (int) $this->rating,
            'status' => (int) $this->status,
            'is_saved' => (bool) $this->is_saved,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'customer' => $this->whenLoaded('customer', fn (): ?array => $this->customer === null ? null : [
                'id' => $this->customer->id,
                'f_name' => $this->customer->f_name,
                'l_name' => $this->customer->l_name,
                'image_full_url' => $this->customer->image_full_url,
            ]),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->product === null ? null : [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'slug' => $this->product->slug,
                'thumbnail_full_url' => $this->product->thumbnail_full_url,
                'unit_price' => (float) $this->product->unit_price,
                'product_type' => $this->product->product_type,
            ]),
            'reply' => $this->when(
                $this->resource->relationLoaded('replies') || $this->resource->relationLoaded('reply'),
                fn (): ?array => ReviewReplyResource::legacyReply(reply: $this->resource->relationLoaded('replies')
                    ? $this->replies->first(fn (ReviewReply $reply): bool => ! $reply->isFromAdmin())
                    : $this->reply),
            ),
            'replies' => ReviewReplyResource::collection($this->whenLoaded('replies')),
        ];
    }
}
