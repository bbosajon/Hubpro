<?php

namespace Tests\Feature\Wholesale;

use App\Models\Category;
use App\Models\Product;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductRetailService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Wholesale\app\Models\ProductWholesale;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class PriceSortAndFilterTest extends TestCase
{
    use DatabaseTransactions;
    use RequiresWholesaleAddon;

    private ProductWholesaleService $productService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productService = app(ProductWholesaleService::class);
    }

    public function test_a_variation_discount_is_stored_as_the_lowest_discounted_price(): void
    {
        $productId = $this->createVariationPricedProduct(prices: [1.50, 2.16], discountPercent: 18);

        $this->assertEqualsWithDelta(1.23, $this->storedDiscountedPrice($productId), 0.0001);
    }

    public function test_the_price_sort_follows_the_lowest_price_shown_to_the_buyer(): void
    {
        $variationDiscounted = $this->createVariationPricedProduct(prices: [1.50, 2.16], discountPercent: 18);
        $plain = $this->createQuantityPricedProduct(tierPrices: [1.59, 1.30]);
        $flatDiscounted = $this->createQuantityPricedProduct(tierPrices: [2.20, 1.77], discount: 0.30, discountType: ProductWholesaleService::DISCOUNT_TYPE_FLAT);
        $ids = [$flatDiscounted, $plain, $variationDiscounted];

        $this->assertSame(
            [$variationDiscounted, $plain, $flatDiscounted],
            $this->listedIds(filters: ['id' => $ids], sortBy: ProductWholesaleService::SORT_PRICE_ASC),
        );
        $this->assertSame(
            [$flatDiscounted, $plain, $variationDiscounted],
            $this->listedIds(filters: ['id' => $ids], sortBy: ProductWholesaleService::SORT_PRICE_DESC),
        );
    }

    public function test_the_price_filter_lists_every_product_whose_shown_range_overlaps_the_bounds(): void
    {
        $spansTheBounds = $this->createVariationPricedProduct(prices: [2.40, 3.98], discountPercent: 25);
        $startsBelowEndsInside = $this->createQuantityPricedProduct(tierPrices: [2.10, 1.40]);
        $fullyInside = $this->createQuantityPricedProduct(tierPrices: [2.15, 2.05]);
        $startsInsideEndsAbove = $this->createQuantityPricedProduct(tierPrices: [2.60, 2.10]);
        $entirelyBelowAfterDiscount = $this->createQuantityPricedProduct(tierPrices: [2.20, 1.77], discount: 0.30, discountType: ProductWholesaleService::DISCOUNT_TYPE_FLAT);
        $entirelyBelow = $this->createQuantityPricedProduct(tierPrices: [1.59, 1.30]);
        $entirelyAbove = $this->createQuantityPricedProduct(tierPrices: [9.36, 6.50]);

        $ids = $this->listedIds(filters: [
            'id' => [$spansTheBounds, $startsBelowEndsInside, $fullyInside, $startsInsideEndsAbove, $entirelyBelowAfterDiscount, $entirelyBelow, $entirelyAbove],
            ProductWholesaleService::FILTER_MIN_PRICE => 2.00,
            ProductWholesaleService::FILTER_MAX_PRICE => 2.20,
        ]);

        $this->assertEqualsCanonicalizing([$spansTheBounds, $startsBelowEndsInside, $fullyInside, $startsInsideEndsAbove], $ids);
    }

    public function test_the_highest_shown_price_is_stored_beside_the_lowest(): void
    {
        $productId = $this->createVariationPricedProduct(prices: [2.40, 3.98], discountPercent: 25);

        $this->assertEqualsWithDelta(1.80, $this->storedDiscountedPrice($productId), 0.0001);
        $this->assertEqualsWithDelta(2.985, (float) ProductWholesale::query()->where('product_id', $productId)->value(ProductWholesaleService::DISCOUNTED_MAX_PRICE_COLUMN), 0.0001);
    }

    public function test_a_price_shown_rounded_onto_a_bound_is_inside_the_filter(): void
    {
        $shownAtMinimum = $this->createQuantityPricedProduct(tierPrices: [1.78, 1.76], discount: 0.30, discountType: ProductWholesaleService::DISCOUNT_TYPE_FLAT);
        $shownAtMaximum = $this->createQuantityPricedProduct(tierPrices: [1.70, 1.64]);
        $shownJustBelowMinimum = $this->createQuantityPricedProduct(tierPrices: [1.44, 1.40]);
        $shownJustAboveMaximum = $this->createQuantityPricedProduct(tierPrices: [1.70, 1.65]);

        $filters = $this->productService->widenPriceBoundsToShownPrices(
            filters: [ProductWholesaleService::FILTER_MIN_PRICE => 1.5, ProductWholesaleService::FILTER_MAX_PRICE => 1.6],
            decimalPlaces: 1,
        );

        $ids = $this->listedIds(filters: [
            'id' => [$shownAtMinimum, $shownAtMaximum, $shownJustBelowMinimum, $shownJustAboveMaximum],
            ...$filters,
        ]);

        $this->assertEqualsCanonicalizing([$shownAtMinimum, $shownAtMaximum], $ids);
    }

    public function test_the_shown_price_bounds_keep_the_typed_bounds_at_full_precision(): void
    {
        $filters = $this->productService->widenPriceBoundsToShownPrices(
            filters: [ProductWholesaleService::FILTER_MIN_PRICE => 1.5, ProductWholesaleService::FILTER_MAX_PRICE => 1.6],
            decimalPlaces: 2,
        );

        $this->assertEqualsWithDelta(1.495, $filters[ProductWholesaleService::FILTER_MIN_PRICE], 0.000001);
        $this->assertEqualsWithDelta(1.605, $filters[ProductWholesaleService::FILTER_MAX_PRICE], 0.000001);
        $this->assertLessThan(1.605, $filters[ProductWholesaleService::FILTER_MAX_PRICE]);
        $this->assertSame([], $this->productService->widenPriceBoundsToShownPrices(filters: [], decimalPlaces: 2));
    }

    public function test_the_refresh_corrects_a_price_reset_to_the_list_price(): void
    {
        $productId = $this->createVariationPricedProduct(prices: [1.50, 2.16], discountPercent: 18);

        Product::query()->whereKey($productId)->update(['discounted_unit_price' => 1.50]);

        $this->assertSame(1, $this->productService->refreshDiscountedPriceRanges(productIds: [$productId]));
        $this->assertEqualsWithDelta(1.23, $this->storedDiscountedPrice($productId), 0.0001);
        $this->assertSame(0, $this->productService->refreshDiscountedPriceRanges(productIds: [$productId]));
    }

    public function test_the_retail_price_reconcile_leaves_a_wholesale_price_alone(): void
    {
        $productId = $this->createVariationPricedProduct(prices: [1.50, 2.16], discountPercent: 18);
        $retailService = app(ProductRetailService::class);
        $runningClearanceDiscounts = app(StockClearanceProductService::class)->getRunningDiscountQuery();

        $this->assertSame([], $retailService->getDiscountedUnitPriceDriftIds(productIds: [$productId], runningClearanceDiscounts: $runningClearanceDiscounts));
        $this->assertSame(0, $retailService->refreshDiscountedUnitPrices(productIds: [$productId], runningClearanceDiscounts: $runningClearanceDiscounts));
        $this->assertEqualsWithDelta(1.23, $this->storedDiscountedPrice($productId), 0.0001);
    }

    public function test_the_price_sort_holds_after_the_retail_price_reconcile(): void
    {
        $variationDiscounted = $this->createVariationPricedProduct(prices: [4.60, 5.34], discountPercent: 25);
        $plain = $this->createQuantityPricedProduct(tierPrices: [3.90, 3.80]);
        $ids = [$plain, $variationDiscounted];

        app(ProductRetailService::class)->refreshDiscountedUnitPrices(
            productIds: $ids,
            runningClearanceDiscounts: app(StockClearanceProductService::class)->getRunningDiscountQuery(),
        );

        $this->assertSame(
            [$variationDiscounted, $plain],
            $this->listedIds(filters: ['id' => $ids], sortBy: ProductWholesaleService::SORT_PRICE_ASC),
        );
    }

    public function test_the_lowest_discounted_prices_are_recomputed_every_day(): void
    {
        $recompute = collect(app(Schedule::class)->events())
            ->first(static fn (Event $event): bool => str_contains((string) $event->command, 'wholesale:recompute-discounted-prices'));

        $this->assertNotNull($recompute);
        $this->assertSame('40 3 * * *', $recompute->expression);
    }

    /** @param array<int, float> $prices */
    private function createVariationPricedProduct(array $prices, float $discountPercent): int
    {
        $productId = $this->createProduct();
        $rows = array_map(static fn (float $price, int $index): array => [
            'variation_value' => ($index + 1).'m',
            'unit_price' => $price,
            'discount' => $discountPercent,
            'tiers' => [],
        ], $prices, array_keys($prices));

        return $this->applyPricing(
            productId: $productId,
            detail: ['variation_based_price' => true, 'quantity_based_price' => false, 'price_setup' => ['rows' => $rows]],
            product: ['unit_price' => min($prices), 'discount' => 0, 'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT],
        );
    }

    /** @param array<int, float> $tierPrices */
    private function createQuantityPricedProduct(array $tierPrices, float $discount = 0, string $discountType = ProductWholesaleService::DISCOUNT_TYPE_FLAT): int
    {
        $productId = $this->createProduct();
        $tiers = array_map(static fn (float $price, int $index): array => [
            'min_qty' => 10 + ($index * 100),
            'max_qty' => $index === count($tierPrices) - 1 ? null : 9 + (($index + 1) * 100),
            'unit_price' => $price,
            'discount' => null,
        ], $tierPrices, array_keys($tierPrices));

        return $this->applyPricing(
            productId: $productId,
            detail: ['variation_based_price' => false, 'quantity_based_price' => true, 'price_setup' => ['rows' => [[
                'variation_value' => null,
                'unit_price' => null,
                'discount' => null,
                'tiers' => $tiers,
            ]]]],
            product: ['unit_price' => min($tierPrices), 'discount' => $discount, 'discount_type' => $discountType],
        );
    }

    private function applyPricing(int $productId, array $detail, array $product): int
    {
        ProductWholesale::query()->where('product_id', $productId)->update([
            ...$detail,
            'price_setup' => json_encode($detail['price_setup']),
        ]);
        Product::query()->findOrFail($productId)->update($product);

        $this->productService->refreshDiscountedPriceRanges(productIds: [$productId]);

        return $productId;
    }

    private function createProduct(): int
    {
        return (int) $this->productService->create(
            data: [
                'name' => ['Price sort product'],
                'lang' => ['en'],
                'description' => ['Price sort description'],
                'code' => 'PSRT'.random_int(100000, 999999),
                'category_id' => Category::query()->where('position', 0)->value('id'),
                'unit' => 'pc',
                'minimum_order_qty' => 10,
                'current_stock' => 5000,
                'discount' => 0,
                'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
                'quantity_based_price' => 1,
                'tier_min_qty' => [10],
                'tier_max_qty' => [null],
                'tier_unit_price' => [5],
            ],
            addedBy: ProductWholesaleService::ADDED_BY_ADMIN,
        )->id;
    }

    private function storedDiscountedPrice(int $productId): float
    {
        return (float) Product::query()->whereKey($productId)->value('discounted_unit_price');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, int>
     */
    private function listedIds(array $filters, ?string $sortBy = null): array
    {
        return $this->productService
            ->getList(dataLimit: 'all', relations: ['wholesaleDetail'], filters: $filters, sortBy: $sortBy)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
