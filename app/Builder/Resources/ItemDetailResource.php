<?php

namespace App\Builder\Resources;

use App\Builder\Support\CardContext;
use App\Builder\Support\ItemPricing;
use App\Models\Product;
use App\Models\Review;
use App\Models\ReviewReply;
use App\Services\New\ReviewService;
use App\Utils\Helpers;
use Illuminate\Support\Str;
use Modules\Builder\app\Contracts\WishlistProvider;
use Modules\Builder\app\ValueObjects\Storefront\ItemDetailDTO;

class ItemDetailResource
{
    public static function fromOne(Product $product): array
    {
        $product = Helpers::product_data_formatting($product) ?: $product;

        $images = collect($product->images_full_url ?? [])
            ->map(fn ($image) => getStorageImages(path: $image, type: 'product'))
            ->filter()
            ->values();

        if ($images->isEmpty()) {
            $images = collect([getStorageImages(path: $product->thumbnail_full_url, type: 'product')]);
        }

        $pricing = ItemPricing::compute($product);
        $stock = (int) ($product->current_stock ?? 0);

        $data = [
            'id' => $product->id,
            'name' => $product->name,
            'unit' => $product->unit,
            'currency' => CardContext::default()['currency'] ?? '$',
            'price' => $pricing['price'],
            'oldPrice' => $pricing['oldPrice'],
            'discountAmount' => $pricing['discountAmount'],
            'discountPercent' => $pricing['discountPercent'],
            'discountType' => $pricing['discountType'],
            'discountSource' => $pricing['discountSource'],
            'rating' => round((float) ($product->reviews_avg_rating ?? self::averageRating($product)), 1),
            'ratingCount' => (int) ($product->reviews_count ?? $product->reviews()->where('status', 1)->count()),
            'reviewCount' => (int) $product->reviews()->where('status', 1)->count(),
            'ratingDistribution' => self::ratingDistribution($product),
            'inStock' => $stock > 0,
            'stock' => $stock,
            'lowStockThreshold' => 10,
            'maxCartQuantity' => (int) ($product->maximum_order_quantity ?? 0),
            'moduleType' => null,
            'genericName' => null,
            'images' => $images->all(),
            'variations' => self::detailVariations($product),
            'variationCombinations' => self::detailVariationCombinations($product),
            'tags' => $product->tags->pluck('tag')->filter()->values()->all(),
            'description' => (string) ($product->details ?? ''),
            'videoUrl' => \filled($product->video_url) ? trim((string) $product->video_url) : null,
            'reviews' => self::detailReviews($product),
            'isWishlist' => app(WishlistProvider::class)->has((int) $product->id),
            'nutritionsName' => [],
            'allergiesName' => [],
            'seoTitle' => $product->meta_title ?: null,
            'seoDescription' => $product->meta_description ?: null,
            'seoImage' => $product->meta_image
                ? getStorageImages(path: $product->meta_image_full_url, type: 'product')
                : ($images->first() ?: null),
        ];

        return ItemDetailDTO::fromArray($data)->toArray();
    }

    private static function detailVariations(Product $product): array
    {
        if (($product->product_type ?? null) === 'digital') {
            return self::detailDigitalVariations($product);
        }

        $choiceAxes = collect(self::decode($product->getAttributes()['choice_options'] ?? null))
            ->map(function ($choice) {
                $title = (string) ($choice['title'] ?? $choice['name'] ?? 'Option');
                $isColor = \str_contains(\strtolower($title), 'color');

                return [
                    'title' => $title,
                    'type' => $isColor ? 'color' : 'text',
                    'required' => true,
                    'options' => collect($choice['options'] ?? [])
                        ->map(fn ($option) => [
                            'id' => Str::slug($title.'-'.(string) $option),
                            'label' => (string) $option,
                            'value' => $isColor ? (string) $option : null,
                            'variantKey' => \preg_replace('/\s+/', '', \trim((string) $option)) ?? '',
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->filter(fn (array $choice) => $choice['options'] !== [])
            ->values()
            ->all();

        $colorAxis = self::detailColorVariation($product);

        return $colorAxis ? \array_merge([$colorAxis], $choiceAxes) : $choiceAxes;
    }

    private static function detailColorVariation(Product $product): ?array
    {
        $colors = collect($product->colors_formatted ?? [])
            ->filter(fn ($color) => \filled($color['name'] ?? null) && \filled($color['code'] ?? null))
            ->map(fn ($color) => [
                'id' => Str::slug('color-'.(string) $color['name']),
                'label' => (string) $color['name'],
                'value' => (string) $color['code'],
                'variantKey' => \preg_replace('/\s+/', '', \trim((string) $color['name'])) ?? '',
            ])
            ->values()
            ->all();

        if ($colors === []) {
            return null;
        }

        return [
            'title' => 'Color',
            'type' => 'color',
            'required' => true,
            'options' => $colors,
        ];
    }

    private static function detailDigitalVariations(Product $product): array
    {
        $options = collect($product->digitalVariation ?? [])
            ->filter(fn ($variation) => \filled($variation->variant_key ?? null))
            ->map(fn ($variation) => [
                'id' => Str::slug((string) $variation->variant_key) ?: (string) $variation->variant_key,
                'label' => self::digitalVariantLabel((string) $variation->variant_key),
                'value' => null,
                'variantKey' => (string) $variation->variant_key,
            ])
            ->values()
            ->all();

        if ($options === []) {
            return [];
        }

        return [[
            'title' => translate('Variation') ?: 'Variation',
            'type' => 'text',
            'required' => true,
            'options' => $options,
        ]];
    }

    private static function digitalVariantLabel(string $variantKey): string
    {
        $parts = \explode('-', $variantKey, 2);
        $option = \str_replace('_', '.', $parts[1] ?? $variantKey);

        return isset($parts[1]) ? ($parts[0].': '.$option) : $option;
    }

    private static function detailVariationCombinations(Product $product): array
    {
        if (($product->product_type ?? null) === 'digital') {
            return collect($product->digitalVariation ?? [])
                ->filter(fn ($variation) => \filled($variation->variant_key ?? null))
                ->mapWithKeys(function ($variation) use ($product) {
                    $pricing = ItemPricing::compute($product, (float) ($variation->price ?? 0));

                    return [
                        (string) $variation->variant_key => [
                            'price' => $pricing['price'],
                            'oldPrice' => $pricing['oldPrice'],
                            'discountPercent' => $pricing['discountPercent'],
                            'stock' => 999999,
                            'inStock' => true,
                        ],
                    ];
                })
                ->all();
        }

        return collect(self::decode($product->retailDetail?->variation))
            ->filter(fn ($variation) => \filled($variation['type'] ?? null))
            ->mapWithKeys(function ($variation) use ($product) {
                $pricing = ItemPricing::compute($product, (float) ($variation['price'] ?? 0));
                $stock = (int) ($variation['qty'] ?? 0);

                return [
                    (string) $variation['type'] => [
                        'price' => $pricing['price'],
                        'oldPrice' => $pricing['oldPrice'],
                        'discountPercent' => $pricing['discountPercent'],
                        'stock' => $stock,
                        'inStock' => $stock > 0,
                    ],
                ];
            })
            ->all();
    }

    public static function reviewRow(Review $review): array
    {
        $images = collect($review->attachment_full_url ?? [])
            ->map(fn ($image) => getStorageImages(path: $image, type: 'backend-basic'))
            ->filter()
            ->values()
            ->all();

        $replies = $review->replies->map(fn (ReviewReply $reply): array => [
            'id' => $reply->id,
            'repliedBy' => $reply->replied_by,
            'label' => $reply->isFromAdmin() ? translate('Reply from admin') : translate('Reply from seller'),
            'text' => (string) $reply->reply_text,
            'date' => optional($reply->created_at)->format('F j, Y'),
        ])->values()->all();
        $firstReply = $replies[0] ?? null;

        return [
            'id' => $review->id,
            'authorName' => \trim(($review->customer?->f_name ?? '').' '.($review->customer?->l_name ?? '')) ?: 'Customer',
            'avatar' => $review->customer && ! empty($review->customer->image)
                ? getStorageImages(path: $review->customer->image_full_url, type: 'backend-profile')
                : null,
            'rating' => round((float) ($review->rating ?? 0), 1),
            'date' => optional($review->created_at)->format('F j, Y'),
            'text' => (string) ($review->comment ?? ''),
            'images' => $images,
            'hasReply' => $replies !== [],
            'reply' => (string) ($firstReply['text'] ?? ''),
            'replyAuthor' => null,
            'replyDate' => $firstReply['date'] ?? null,
            'replies' => $replies,
        ];
    }

    private static function detailReviews(Product $product): array
    {
        return $product->reviews()
            ->where('status', 1)
            ->latest()
            ->take(12)
            ->with(['customer', 'replies'])
            ->get()
            ->map(fn (Review $review) => self::reviewRow($review))
            ->values()
            ->all();
    }

    public static function ratingDistribution(Product $product): array
    {
        return app(ReviewService::class)->getActiveRatingDistribution(productId: $product->id);
    }

    private static function averageRating(Product $product): float
    {
        return (float) $product->reviews()->where('status', 1)->avg('rating');
    }

    private static function decode($value): array
    {
        if (is_string($value) && $value !== '') {
            $value = json_decode($value, true);
        }
        if (is_object($value) || is_array($value)) {
            return json_decode(json_encode($value), true) ?: [];
        }

        return [];
    }
}
