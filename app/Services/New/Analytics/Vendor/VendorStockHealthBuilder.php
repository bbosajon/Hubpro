<?php

namespace App\Services\New\Analytics\Vendor;

use App\Enums\BusinessModule;
use App\Services\New\Analytics\LowStockConditionResolver;
use App\Services\New\Analytics\OrderProductDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\ProductStockAnalyticsService;
use App\Services\New\Analytics\RestockProductAnalyticsService;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductRetailService;
use App\Services\New\VendorService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection;

class VendorStockHealthBuilder
{
    public const LIST_BANDS = [ProductAnalyticsService::STOCK_BAND_LOW, ProductAnalyticsService::STOCK_BAND_OUT];

    public const LIST_MODULES = [BusinessModule::RETAIL, BusinessModule::WHOLESALE];

    public const REASON_PRODUCT_NOT_FOUND = 'product_not_found';

    public const REASON_QUANTITY_REQUIRED = 'stock_quantity_required';

    public const REASON_VARIATIONS_REQUIRED = 'stock_variations_required';

    public const REASON_HAS_NO_VARIATIONS = 'stock_has_no_variations';

    public const REASON_UNKNOWN_VARIATION = 'stock_variation_unknown';

    public const RESTOCK_FIRST_SALES_DAYS = 30;

    private const STOCK_LIMIT_SETTING = 'stock_limit';

    public function __construct(
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly ProductRetailService $productRetailService,
        private readonly ProductStockAnalyticsService $productStockAnalyticsService,
        private readonly RestockProductAnalyticsService $restockProductAnalyticsService,
        private readonly VendorService $vendorService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly OrderProductDailySummaryAnalyticsService $orderProductDailySummaryAnalyticsService,
        private readonly LowStockConditionResolver $lowStockConditionResolver,
    ) {}

    public function stockLimit(int $sellerId, ?string $module = null): int
    {
        $vendor = $this->vendorService->find(id: $sellerId, relations: []);
        $wholesaleStockLimit = $module === BusinessModule::WHOLESALE ? $this->lowStockConditionResolver->getModuleStockLimit(businessModule: BusinessModule::WHOLESALE) : null;

        if ($wholesaleStockLimit !== null) {
            return (int) $vendor?->wholesale_stock_limit > 0 ? (int) $vendor->wholesale_stock_limit : $wholesaleStockLimit;
        }

        return (int) $vendor?->stock_limit > 0 ? (int) $vendor->stock_limit : $this->businessSettingService->getStockLimit();
    }

    public function stockHealthSummary(int $sellerId, ?string $module): array
    {
        return $this->productAnalyticsService->getStockHealthSummary(
            stockLimit: $this->stockLimit(sellerId: $sellerId),
            businessModule: $module,
            sellerId: $sellerId,
            moduleLowStockConditions: $this->lowStockConditionResolver->getModuleConditions(businessModule: $module),
        );
    }

    public function attentionProducts(int $sellerId, ?string $module, int $limit): Collection
    {
        return $this->productAnalyticsService->getStockAttentionProducts(
            stockLimit: $this->stockLimit(sellerId: $sellerId),
            limit: $limit,
            businessModule: $module,
            moduleLowStockConditions: $this->lowStockConditionResolver->getModuleConditions(businessModule: $module),
            sellerId: $sellerId,
        );
    }

    public function stockBand(Model $product): string
    {
        return $this->productAnalyticsService->stockBand(product: $product);
    }

    public function bandLabels(): array
    {
        return [
            ProductAnalyticsService::STOCK_BAND_HEALTHY => translate('Healthy'),
            ProductAnalyticsService::STOCK_BAND_LOW => translate('Low stock'),
            ProductAnalyticsService::STOCK_BAND_OUT => translate('Out of stock'),
        ];
    }

    public function lowStockNote(int $stockLimit): string
    {
        return translate('Products at or under your low stock limit (:limit)', ['limit' => $stockLimit]);
    }

    public function summary(int $sellerId, int $stockLimit, ?string $module): array
    {
        $summary = $this->stockHealthSummary(sellerId: $sellerId, module: $module);

        return [
            'low_stock' => $summary[ProductAnalyticsService::STOCK_BAND_LOW],
            'out_of_stock' => $summary[ProductAnalyticsService::STOCK_BAND_OUT],
            'low_stock_limit' => $stockLimit,
            'low_stock_note' => $this->lowStockNote(stockLimit: $stockLimit),
        ];
    }

    public function attentionCount(int $sellerId): int
    {
        $summary = $this->summary(sellerId: $sellerId, stockLimit: $this->stockLimit(sellerId: $sellerId), module: null);

        return $summary['low_stock'] + $summary['out_of_stock'];
    }

    public function productList(int $sellerId, ?string $module, ?string $searchValue, ?string $band, int $dataLimit, int $page): LengthAwarePaginator
    {
        if ($band === ProductAnalyticsService::STOCK_BAND_OUT) {
            $rankedIds = $this->outOfStockRanking(sellerId: $sellerId, module: $module, searchValue: $searchValue)['ids'];
            $pageIds = array_slice($rankedIds, ($page - 1) * $dataLimit, $dataLimit);

            return new Paginator(
                items: $this->productAnalyticsService->getStockHealthRows(productIds: $pageIds, sellerId: $sellerId),
                total: count($rankedIds),
                perPage: $dataLimit,
                currentPage: $page,
                options: ['path' => Paginator::resolveCurrentPath()],
            );
        }

        return $this->productAnalyticsService->getStockHealthList(businessModule: $module, searchValue: $searchValue, stockLimit: $this->stockLimit(sellerId: $sellerId), band: $band, dataLimit: $dataLimit, page: $page, sellerId: $sellerId, moduleLowStockConditions: $this->lowStockConditionResolver->getModuleConditions(businessModule: $module));
    }

    public function getStockList(int $sellerId, ?string $module, ?string $searchValue, int $dataLimit, ?int $page = null): LengthAwarePaginator
    {
        return $this->productAnalyticsService->getStockList(
            businessModule: $module,
            searchValue: $searchValue,
            dataLimit: $dataLimit,
            page: $page,
            sellerId: $sellerId,
            stockLimit: $this->stockLimit(sellerId: $sellerId),
            moduleLowStockConditions: $this->lowStockConditionResolver->getModuleConditions(businessModule: $module),
        );
    }

    public function productFigures(array $products, array $restockRequests): array
    {
        $labels = $this->bandLabels();
        $wholesaleProductIds = array_map(
            fn (Model $product): int => $product->id,
            array_filter($products, fn (Model $product): bool => $product->business_module === BusinessModule::WHOLESALE),
        );
        $variantStocks = $this->productAnalyticsService->getRetailVariantStockCounts(products: $products)
            + $this->productStockAnalyticsService->getVariantStockCounts(productIds: array_values($wholesaleProductIds));

        return array_map(function (Model $product) use ($labels, $restockRequests, $variantStocks): array {
            $band = $this->productAnalyticsService->stockBand(product: $product);
            $variants = $variantStocks[$product->id] ?? null;

            return [
                'id' => $product->id,
                'business_module' => $product->business_module,
                'name' => $product->name,
                'category' => $product->category?->name,
                'variants_out' => $variants === null ? null : translate(':out of :total', ['out' => number_format($variants['out_of_stock']), 'total' => number_format($variants['variants'])]),
                'units' => (int) $product->current_stock,
                'restock_requests' => (int) ($restockRequests[$product->id] ?? 0),
                'band' => $band,
                'band_label' => $labels[$band],
            ];
        }, $products);
    }

    public function listRows(array $products): array
    {
        $restockRequests = $this->restockProductAnalyticsService->getRequestCountsByProduct(productIds: array_map(fn (Model $product): int => $product->id, $products));
        $figures = $this->productFigures(products: $products, restockRequests: $restockRequests);

        return array_map(function (Model $product, array $row): array {
            $variations = $this->variations(product: $product);
            $variationCount = count($variations);

            return [
                'id' => $row['id'],
                'business_module' => $product->business_module,
                'name' => $row['name'],
                'category' => $row['category'],
                'thumbnail_url' => $product->thumbnail_full_url['path'] ?? null,
                'code' => $product->code,
                'units' => $row['units'],
                'units_label' => translate(':count left', ['count' => number_format($row['units'])]),
                'variants_out' => $row['variants_out'],
                'restock_requests' => $row['restock_requests'],
                'band' => $row['band'],
                'band_label' => $row['band_label'],
                'has_variations' => $variationCount > 0,
                'variations_count_label' => match (true) {
                    $variationCount === 0 => null,
                    isSingularCount($variationCount) => translate(':count variation', ['count' => $variationCount]),
                    default => translate(':count variations', ['count' => $variationCount]),
                },
                'variations' => $variations,
            ];
        }, $products, $figures);
    }

    public function stockUpdateReason(array $storedTypes, ?int $currentStock, array $variantQuantities): ?string
    {
        if ($storedTypes === []) {
            return match (true) {
                $variantQuantities !== [] => self::REASON_HAS_NO_VARIATIONS,
                $currentStock === null => self::REASON_QUANTITY_REQUIRED,
                default => null,
            };
        }

        if ($variantQuantities === []) {
            return self::REASON_VARIATIONS_REQUIRED;
        }

        return array_diff(array_map('strval', array_keys($variantQuantities)), $storedTypes) === [] ? null : self::REASON_UNKNOWN_VARIATION;
    }

    public function updateRetailStock(int $sellerId, int $productId, ?int $currentStock, array $variantQuantities): array
    {
        $product = $this->productRetailService->findSellerProductBy(sellerId: $sellerId, filters: ['id' => $productId], relations: ['retailDetail']);

        if ($product === null) {
            return ['reason' => self::REASON_PRODUCT_NOT_FOUND, 'stock' => null];
        }

        $stored = $this->storedRetailVariations(product: $product);
        $reason = $this->stockUpdateReason(storedTypes: array_map(fn (array $variation): string => (string) ($variation['type'] ?? ''), $stored), currentStock: $currentStock, variantQuantities: $variantQuantities);

        if ($reason !== null) {
            return ['reason' => $reason, 'stock' => null];
        }

        $variations = array_map(fn (array $variation): array => array_key_exists((string) ($variation['type'] ?? ''), $variantQuantities)
            ? [...$variation, 'qty' => $variantQuantities[(string) $variation['type']]]
            : $variation, $stored);
        $updatedProduct = $this->productRetailService->updateStockAndVariation(
            id: $product->id,
            currentStock: $stored === [] ? (int) $currentStock : (int) array_sum(array_map(fn (array $variation): int => (int) ($variation['qty'] ?? 0), $variations)),
            variation: $variations,
        );
        $this->productRetailService->updateRestockRequestListAndNotify(product: $product, updatedProduct: $updatedProduct);

        return ['reason' => null, 'stock' => $this->savedStock(product: $updatedProduct)];
    }

    public function savedStock(Model $product): array
    {
        return ['id' => $product->id, 'business_module' => $product->business_module, 'current_stock' => (int) $product->current_stock];
    }

    private function variations(Model $product): array
    {
        if ($product->business_module === BusinessModule::WHOLESALE) {
            return $product->stocks->map(fn (Model $stock): array => [
                'type' => (string) $stock->variant,
                'price' => (float) $stock->price,
                'sku' => $stock->sku,
                'qty' => (int) $stock->qty,
            ])->values()->all();
        }

        return array_map(fn (array $variation): array => [
            'type' => (string) ($variation['type'] ?? ''),
            'price' => (float) ($variation['price'] ?? 0),
            'sku' => $variation['sku'] ?? null,
            'qty' => (int) ($variation['qty'] ?? 0),
        ], $this->storedRetailVariations(product: $product));
    }

    private function storedRetailVariations(Model $product): array
    {
        $variations = json_decode((string) $product->retailDetail?->variation, true);

        return is_array($variations) ? array_values(array_filter($variations, 'is_array')) : [];
    }
}
