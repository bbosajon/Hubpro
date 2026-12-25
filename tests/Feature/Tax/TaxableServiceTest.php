<?php

namespace Tests\Feature\Tax;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\TaxModule\app\Services\New\TaxableService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class TaxableServiceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FIRST_PRODUCT_ID = 990000001;

    private const SECOND_PRODUCT_ID = 990000002;

    private const SYSTEM_TAX_SETUP_ID = 990000101;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_replacing_order_taxes_swaps_the_product_rows_for_the_given_tax_ids(): void
    {
        $this->insertTaxable(taxableType: Product::class, taxableId: self::FIRST_PRODUCT_ID, taxId: 1, taxFor: 'tax_for_orders');

        app(TaxableService::class)->replaceOrderTaxes(
            taxableType: Product::class,
            taxIdsByTaxableId: [self::FIRST_PRODUCT_ID => ['2', '3'], self::SECOND_PRODUCT_ID => ['4']],
            systemTaxSetupId: self::SYSTEM_TAX_SETUP_ID,
        );

        $this->assertSame([2, 3], $this->orderTaxIds(taxableType: Product::class, taxableId: self::FIRST_PRODUCT_ID));
        $this->assertSame([4], $this->orderTaxIds(taxableType: Product::class, taxableId: self::SECOND_PRODUCT_ID));
        $this->assertSame(3, DB::table('taxables')->where('system_tax_setup_id', self::SYSTEM_TAX_SETUP_ID)->count());
    }

    public function test_replacing_order_taxes_with_no_tax_ids_clears_the_product_rows(): void
    {
        $this->insertTaxable(taxableType: Product::class, taxableId: self::FIRST_PRODUCT_ID, taxId: 1, taxFor: 'tax_for_orders');

        app(TaxableService::class)->replaceOrderTaxes(
            taxableType: Product::class,
            taxIdsByTaxableId: [self::FIRST_PRODUCT_ID => []],
            systemTaxSetupId: self::SYSTEM_TAX_SETUP_ID,
        );

        $this->assertSame([], $this->orderTaxIds(taxableType: Product::class, taxableId: self::FIRST_PRODUCT_ID));
    }

    public function test_replacing_order_taxes_keeps_other_purposes_and_other_taxable_types(): void
    {
        $this->insertTaxable(taxableType: Product::class, taxableId: self::FIRST_PRODUCT_ID, taxId: 1, taxFor: 'tax_on_shipping');
        $this->insertTaxable(taxableType: Category::class, taxableId: self::FIRST_PRODUCT_ID, taxId: 1, taxFor: 'tax_for_orders');

        app(TaxableService::class)->replaceOrderTaxes(
            taxableType: Product::class,
            taxIdsByTaxableId: [self::FIRST_PRODUCT_ID => ['2']],
            systemTaxSetupId: self::SYSTEM_TAX_SETUP_ID,
        );

        $this->assertTrue(DB::table('taxables')->where('taxable_type', Product::class)->where('taxable_id', self::FIRST_PRODUCT_ID)->where('tax_for', 'tax_on_shipping')->exists());
        $this->assertSame([1], $this->orderTaxIds(taxableType: Category::class, taxableId: self::FIRST_PRODUCT_ID));
    }

    private function insertTaxable(string $taxableType, int $taxableId, int $taxId, string $taxFor): void
    {
        DB::table('taxables')->insert([
            'taxable_type' => $taxableType,
            'taxable_id' => $taxableId,
            'tax_id' => $taxId,
            'system_tax_setup_id' => self::SYSTEM_TAX_SETUP_ID,
            'tax_for' => $taxFor,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<int, int> */
    private function orderTaxIds(string $taxableType, int $taxableId): array
    {
        return DB::table('taxables')
            ->where('taxable_type', $taxableType)
            ->where('taxable_id', $taxableId)
            ->where('tax_for', 'tax_for_orders')
            ->orderBy('tax_id')
            ->pluck('tax_id')
            ->map(static fn ($taxId): int => (int) $taxId)
            ->all();
    }
}
