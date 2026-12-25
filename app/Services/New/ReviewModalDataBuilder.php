<?php

namespace App\Services\New;

use App\Models\ReviewReply;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ReviewModalDataBuilder
{
    private const PRODUCT_NAME_LIMIT = 25;

    public function build(iterable $reviews): array
    {
        $modalData = [];

        foreach ($reviews as $review) {
            $modalData[$review['id']] = $this->buildForReview(review: $review);
        }

        return $modalData;
    }

    private function buildForReview(Model $review): array
    {
        $orderLines = $this->orderLines(review: $review);

        return [
            'id' => $review['id'],
            'rating' => $review->rating,
            'comment' => $review->comment,
            'date' => date('d M, Y', strtotime($review->created_at)),
            'time' => date('h:i A', strtotime($review->created_at)),
            'customerName' => $this->customerName(review: $review),
            'customerImage' => getStorageImages(path: $review?->customer?->image_full_url, type: 'backend-profile'),
            'productName' => $this->productName(review: $review, orderLines: $orderLines),
            'productDeleted' => $review->product === null ? 1 : 0,
            'productImage' => getStorageImages(path: $review?->product?->thumbnail_full_url, type: 'backend-product'),
            'attachments' => collect($review->attachment_full_url)->map(fn ($image) => getStorageImages(path: $image, type: 'backend-basic'))->values()->toJson(),
            'orderLines' => $orderLines->map(fn ($line) => ['variant' => $line->variant, 'qty' => (int) $line->qty, 'price' => setCurrencySymbol(amount: usdToDefaultCurrency(amount: $line->price), currencyCode: getCurrencyCode())])->toJson(),
            'replies' => $review->replies->map(fn (ReviewReply $reply): array => $this->replyData(review: $review, reply: $reply))->values()->toJson(),
        ];
    }

    private function orderLines(Model $review): Collection
    {
        return $review->order?->details?->where('product_id', $review->product_id)->sortBy('id')->values() ?? collect();
    }

    private function productName(Model $review, Collection $orderLines): string
    {
        if ($review->product !== null) {
            return $review->product->name ?? translate('Not found');
        }

        $deletedProductName = json_decode($orderLines->first()?->product_details ?? '', true)['name'] ?? null;

        return $deletedProductName ? Str::limit($deletedProductName, self::PRODUCT_NAME_LIMIT) : translate('Product has been deleted');
    }

    private function customerName(Model $review): string
    {
        $customer = $review->customer;

        return ($customer?->f_name || $customer?->l_name) ? ($customer->f_name.' '.$customer->l_name) : translate('Customer');
    }

    private function isSellerProduct(Model $review): bool
    {
        return $review->product?->added_by == ProductService::ADDED_BY_SELLER;
    }

    private function replyData(Model $review, ReviewReply $reply): array
    {
        $isSellerReply = ! $reply->isFromAdmin() && $this->isSellerProduct(review: $review);
        $replyShop = $isSellerReply ? $review->product?->seller?->shop : null;

        return [
            'label' => $reply->isFromAdmin() ? translate('Reply from admin') : translate('Reply from seller'),
            'text' => $reply->reply_text,
            'date' => date('d M, Y', strtotime($reply->created_at)),
            'time' => date('h:i A', strtotime($reply->created_at)),
            'name' => $isSellerReply ? ($replyShop?->name ?? translate('Not found')) : getInHouseShopConfig(key: 'name'),
            'image' => $isSellerReply ? getStorageImages(path: $replyShop?->image_full_url, type: 'shop') : getStorageImages(path: getInHouseShopConfig(key: 'image_full_url'), type: 'logo'),
            'verified' => $replyShop !== null && $review->product->seller->hasVerifiedBadge() ? 1 : 0,
        ];
    }
}
