<?php

use App\Models\Product;
use App\Models\Review;
use App\Services\New\Deal\FeaturedDealService;
use App\Services\New\Deal\FlashDealProductService;
use App\Services\New\ProductRetailService;
use App\Services\ProductRecommendationService;
use App\Utils\ProductManager;
use Illuminate\Database\Eloquent\Model;

if (! function_exists('getOverallRating')) {
    function getOverallRating(object|array|null $reviews): array
    {
        if (empty($reviews)) {
            return [0, 0];
        }

        $totalRating = count($reviews);
        $rating = 0;
        foreach ($reviews as $review) {
            $rating += $review->rating;
        }
        if ($totalRating == 0) {
            $overallRating = 0;
        } else {
            $overallRating = number_format($rating / $totalRating, 2);
        }

        return [$overallRating, $totalRating];
    }
}

if (! function_exists('getRating')) {
    function getRating(object|array $reviews): array
    {
        $rating5 = 0;
        $rating4 = 0;
        $rating3 = 0;
        $rating2 = 0;
        $rating1 = 0;
        foreach ($reviews as $review) {
            if ($review->rating == 5) {
                $rating5 += 1;
            }
            if ($review->rating == 4) {
                $rating4 += 1;
            }
            if ($review->rating == 3) {
                $rating3 += 1;
            }
            if ($review->rating == 2) {
                $rating2 += 1;
            }
            if ($review->rating == 1) {
                $rating1 += 1;
            }
        }

        return [$rating5, $rating4, $rating3, $rating2, $rating1];
    }
}

if (! function_exists('getProductDiscount')) {
    function getProductDiscount(object|array $product, string|float|int $price): float
    {
        $discount = 0;
        if (isset($product['discount_type']) && $product['discount_type'] == 'percent') {
            $discount = ($price * $product['discount']) / 100;
        } elseif (isset($product['discount_type']) && $product['discount_type'] == 'flat') {
            $discount = $product['discount'];
        }

        return floatval($discount);
    }
}

if (! function_exists('getProductDisplayUnitPrice')) {
    function getProductDisplayUnitPrice(array|object $product, bool $loadDigitalVariations = false): float
    {
        $storedVariations = $product['variation'] ?? [];
        $variations = is_string($storedVariations) ? (json_decode($storedVariations, true) ?: []) : (array) $storedVariations;
        $firstVariationPrice = data_get(reset($variations) ?: [], 'price');

        if (is_numeric($firstVariationPrice)) {
            return (float) $firstVariationPrice;
        }

        $canReadDigitalVariations = $product instanceof Model
            && ($loadDigitalVariations
                || $product->relationLoaded('digitalVariation')
                || ($product['product_type'] === 'digital' && ! Model::preventsLazyLoading()));
        $firstDigitalPrice = $canReadDigitalVariations ? $product->digitalVariation?->first()?->price : null;

        return is_numeric($firstDigitalPrice) ? (float) $firstDigitalPrice : (float) ($product['unit_price'] ?? 0);
    }
}

if (! function_exists('getPriceRangeWithDiscount')) {
    function getPriceRangeWithDiscount(array|object $product, ?string $type = 'web'): float|string
    {
        $productUnitPrice = getProductDisplayUnitPrice(product: $product, loadDigitalVariations: true);

        if ($type == 'panel') {
            if (isset($product['clearanceSale']) && $product['clearanceSale']) {
                $discountAmount = getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: $productUnitPrice, from: 'panel');
                $productDiscountedPrice = setCurrencySymbol(amount: usdToDefaultCurrency(amount: $productUnitPrice - $discountAmount), currencyCode: getCurrencyCode());

                return '<span class="discounted-unit-price text-primary fs-30 fw-bold lh-1">'.$productDiscountedPrice.'</span>'.'<del class="product-total-unit-price align-middle text-muted opacity-75 fs-20 fw-semibold lh-1">'.setCurrencySymbol(amount: usdToDefaultCurrency(amount: $productUnitPrice), currencyCode: getCurrencyCode()).'</del>';
            } elseif ($product->discount > 0) {
                $amount = $productUnitPrice - getProductDiscount(product: $product, price: $productUnitPrice);
                $productDiscountedPrice = setCurrencySymbol(amount: usdToDefaultCurrency(amount: $amount), currencyCode: getCurrencyCode());

                return '<span class="discounted-unit-price text-primary fs-30 fw-bold lh-1">'.$productDiscountedPrice.'</span>'.'<del class="product-total-unit-price align-middle text-muted opacity-75 fs-20 fw-semibold lh-1">'.setCurrencySymbol(amount: usdToDefaultCurrency(amount: $productUnitPrice), currencyCode: getCurrencyCode()).'</del>';
            } else {
                return '<span class="discounted-unit-price text-primary fs-30 fw-bold lh-1">'.setCurrencySymbol(amount: usdToDefaultCurrency(amount: $productUnitPrice), currencyCode: getCurrencyCode()).'</span>';
            }
        } else {
            if (isset($product['clearanceSale']) && $product['clearanceSale']) {
                $discountAmount = getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: $productUnitPrice);
                $productDiscountedPrice = webCurrencyConverter(amount: $productUnitPrice - $discountAmount);

                return '<del class="product-total-unit-price align-middle text-muted opacity-75 fs-20 fw-semibold lh-1">'.webCurrencyConverter(amount: $productUnitPrice).'</del>'.'<span class="discounted-unit-price text-primary fs-30 fw-bold lh-1">'.$productDiscountedPrice.'</span>';

            } elseif ($product->discount > 0) {
                $productDiscountedPrice = webCurrencyConverter(amount: $productUnitPrice - getProductDiscount(product: $product, price: $productUnitPrice));

                return '<del class="product-total-unit-price align-middle text-muted opacity-75 fs-20 fw-semibold lh-1">'.webCurrencyConverter(amount: $productUnitPrice).'</del>'.'<span class="discounted-unit-price text-primary fs-30 fw-bold lh-1">'.$productDiscountedPrice.'</span>';
            } else {
                return '<span class="discounted-unit-price text-primary fs-30 fw-bold lh-1">'.webCurrencyConverter(amount: $productUnitPrice).'</span>';
            }

        }
    }
}

if (! function_exists('getRatingCount')) {
    function getRatingCount($product_id, $rating)
    {
        return Review::where(['product_id' => $product_id, 'rating' => $rating])->whereNull('delivery_man_id')->count();
    }
}

if (! function_exists('units')) {
    function units(): array
    {
        return ['kg', 'pc', 'gms', 'ltrs', 'pair', 'oz', 'lb'];
    }
}

if (! function_exists('getRestockProductFCMTopic')) {
    function getRestockProductFCMTopic(array|object $restockRequest): string
    {
        return 'restock_'.$restockRequest['id'].'_product_restock_'.$restockRequest->product_id.'_topic';
    }
}

if (! function_exists('isProductInWishList')) {
    function isProductInWishList(string|int $productId): bool
    {
        if (session('wish_list') && in_array($productId, session('wish_list'))) {
            return true;
        }

        return false;
    }
}

if (! function_exists('isProductInCompareList')) {
    function isProductInCompareList(string|int $productId): bool
    {
        if (session('compare_list') && in_array($productId, session('compare_list'))) {
            return true;
        }

        return false;
    }
}

if (! function_exists('getProductMaxUnitPriceRange')) {
    function getProductMaxUnitPriceRange($type = null): int
    {
        $maxUnitPrice = app(ProductRetailService::class)->getCachedPriceBounds()['max'];

        if ($type == 'web') {
            $maxUnitPrice = webCurrencyConverterOnlyDigit(amount: $maxUnitPrice);
        }

        $ranges = [
            1000 => 500,
            10000 => 1000,
            100000 => 5000,
            1000000 => 10000,
            PHP_INT_MAX => 50000,
        ];

        foreach ($ranges as $max => $increment) {
            if ($maxUnitPrice <= $max) {
                return ceil($maxUnitPrice / $increment) * $increment;
            }
        }

        return 0;
    }
}

if (! function_exists('getProductMinUnitPriceRange')) {
    function getProductMinUnitPriceRange($type = null): int
    {
        $minUnitPrice = app(ProductRetailService::class)->getCachedPriceBounds()['min'];

        if ($type == 'web') {
            $minUnitPrice = webCurrencyConverterOnlyDigit(amount: $minUnitPrice);
        }

        if ($minUnitPrice < 10) {
            return 0;
        }

        $ranges = [
            100 => 10,
            1000 => 50,
            10000 => 100,
            100000 => 1000,
            PHP_INT_MAX => 5000,
        ];

        foreach ($ranges as $max => $increment) {
            if ($minUnitPrice <= $max) {
                return floor($minUnitPrice / $increment) * $increment;
            }
        }

        return 0;
    }
}

if (! function_exists('getFeaturedDealsProductList')) {
    function getFeaturedDealsProductList()
    {
        $featuredDeal = app(FeaturedDealService::class)->getCachedRunningDeals()->first();
        $featuredDealProductIDs = $featuredDeal === null ? [] : app(FlashDealProductService::class)->getCachedProductIds(dealId: $featuredDeal->id);

        return ProductManager::getPriorityWiseFeatureDealQuery(
            query: Product::active()->with(['category', 'clearanceSale' => function ($query) {
                return $query->active();
            }])->whereIn('id', $featuredDealProductIDs),
            dataLimit: 'all'
        );
    }
}

if (! function_exists('personalizeProducts')) {
    function personalizeProducts($products)
    {
        if (empty($products)) {
            return $products;
        }
        $copy = is_object($products) && method_exists($products, 'values') ? $products->values() : $products;

        return app(ProductRecommendationService::class)->reorder($copy);
    }
}
