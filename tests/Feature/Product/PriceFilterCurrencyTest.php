<?php

namespace Tests\Feature\Product;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\Feature\Product\PriorityOrdering\PriorityOrderingTestCase;

#[RunTestsInSeparateProcesses]
class PriceFilterCurrencyTest extends PriorityOrderingTestCase
{
    use PinsCurrencies;

    private const PRICED_100_AND_200 = ['banana', 'item2lower', 'item2upper'];

    public static function priceBoundCases(): array
    {
        return [
            'rates against a stronger default, default currency' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 'LRC', 30, 62],
            'rates against a stronger default, other currency' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 'ALT', 60, 124],
            'rates against usd, default currency at the exact bounds' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 'BDT', 8400, 16800],
            'rates against usd, no currency reads the default' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', null, 8400, 16800],
        ];
    }

    #[DataProvider('priceBoundCases')]
    public function test_the_storefront_list_reads_price_bounds_in_the_shopper_currency(array $rates, string $defaultCode, ?string $currencyCode, float $minPrice, float $maxPrice): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);

        $labels = $this->labels($this->service()->getStorefrontList(
            filters: ['brand_ids' => [$this->brandId], 'min_price' => $minPrice, 'max_price' => $maxPrice],
            currencyCode: $currencyCode,
        ));

        sort($labels);
        $this->assertSame(self::PRICED_100_AND_200, $labels);
    }

    #[DataProvider('priceBoundCases')]
    public function test_the_vendor_catalogue_reads_price_bounds_in_the_sent_currency(array $rates, string $defaultCode, ?string $currencyCode, float $minPrice, float $maxPrice): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);

        $labels = $this->labels($this->service()->getSellerCatalogueList(
            sellerId: $this->sellerIds['open'],
            filters: ['brand_ids' => [$this->brandId], 'min_price' => $minPrice, 'max_price' => $maxPrice, 'currency_code' => $currencyCode],
        ));

        sort($labels);
        $this->assertSame(['banana', 'item2lower'], $labels);
    }

    public function test_the_wholesale_storefront_reads_price_bounds_in_the_session_currency(): void
    {
        if (! Route::has('wholesale.products.list')) {
            $this->markTestSkipped('Wholesale storefront is not available.');
        }

        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
        $this->useSessionCurrency(code: 'ALT');
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->get(route('wholesale.products.list', ['min_price' => 60, 'max_price' => 124]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();

        $bounds = $this->discountedPriceBounds();
        $this->assertNotEmpty($bounds);
        foreach ($bounds as [$min, $max]) {
            $this->assertEqualsWithDelta(97.5, $min, 0.000001);
            $this->assertEqualsWithDelta(201.5, $max, 0.000001);
        }
    }

    private function discountedPriceBounds(): array
    {
        $bounds = [];

        foreach (DB::getQueryLog() as $entry) {
            if (! str_contains($entry['query'], '`discounted_unit_price` >= ?') || ! str_contains($entry['query'], '`discounted_unit_price` <= ?')) {
                continue;
            }

            $placeholders = preg_split('/\?/', $entry['query']);
            $minPosition = $this->placeholderPosition(parts: $placeholders, marker: '`discounted_unit_price` >= ');
            $maxPosition = $this->placeholderPosition(parts: $placeholders, marker: '`discounted_unit_price` <= ');
            $bounds[] = [(float) $entry['bindings'][$minPosition], (float) $entry['bindings'][$maxPosition]];
        }

        return $bounds;
    }

    private function placeholderPosition(array $parts, string $marker): int
    {
        foreach ($parts as $position => $part) {
            if (str_ends_with($part, $marker)) {
                return $position;
            }
        }

        return -1;
    }
}
