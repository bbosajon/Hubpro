<?php

namespace Tests\Feature\Order;

use App\Services\New\OrderEditService;
use App\Services\New\OrderTaxService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EditedOrderTaxRowsTest extends TestCase
{
    use DatabaseTransactions;

    private const ORDER_ID = 987654321;

    public function test_each_edited_line_carries_its_own_before_and_after_tax_amounts(): void
    {
        app(OrderTaxService::class)->createEditedOrderTaxes(
            order: ['id' => self::ORDER_ID, 'seller_id' => 7, 'seller_is' => 'seller'],
            taxConfig: [
                'SystemTaxVat' => (object) ['id' => 1, 'tax_type' => 'order_wise'],
                'taxVats' => [['id' => 30, 'name' => 'Shipping tax', 'tax_rate' => 10]],
            ],
            taxSummary: [
                'order_amount_with_tax' => 9999,
                'total_tax_amount' => 999,
                'applied_tax_cart_list' => [
                    $this->line(lineAmount: 200, taxAmount: 20, rates: [10], shippingShare: 40, shippingTax: 4),
                    $this->line(lineAmount: 100, taxAmount: 15, rates: [10, 5], shippingShare: 20, shippingTax: 2),
                ],
            ],
        );

        $rows = DB::table('order_taxes')->where('order_id', self::ORDER_ID)->orderBy('id')->get();
        $productRows = $rows->where('quantity', '>', 0)->values();
        $shippingRows = $rows->where('quantity', 0)->values();

        $this->assertCount(3, $productRows);
        $this->assertEquals([200, 100, 100], $productRows->pluck('before_tax_amount')->map(fn ($amount) => (float) $amount)->all());
        $this->assertEquals([220, 115, 115], $productRows->pluck('after_tax_amount')->map(fn ($amount) => (float) $amount)->all());
        $this->assertEquals([20, 10, 5], $productRows->pluck('tax_amount')->map(fn ($amount) => (float) $amount)->all());

        $this->assertCount(2, $shippingRows);
        $this->assertEquals([40, 20], $shippingRows->pluck('before_tax_amount')->map(fn ($amount) => (float) $amount)->all());
        $this->assertEquals([44, 22], $shippingRows->pluck('after_tax_amount')->map(fn ($amount) => (float) $amount)->all());
    }

    public function test_the_line_shipping_share_follows_its_part_of_the_physical_goods(): void
    {
        $orderEditService = app(OrderEditService::class);

        $this->assertSame(40.0, $orderEditService->getLineShippingCostShare(taxLineBase: ['total_discounted_price' => 200, 'total_shipping_cost' => 60, 'applicable_shipping_amount' => 300]));
        $this->assertSame(0.0, $orderEditService->getLineShippingCostShare(taxLineBase: ['total_discounted_price' => 200, 'total_shipping_cost' => 60, 'applicable_shipping_amount' => 0]));
    }

    private function line(float $lineAmount, float $taxAmount, array $rates, float $shippingShare, float $shippingTax): array
    {
        return [
            'quantity' => 2,
            'price' => $lineAmount / 2,
            'discount' => 0,
            'total_discounted_price' => $lineAmount,
            'applied_tax_amount' => $taxAmount,
            'applied_tax_ids' => array_map(fn (int $rate): array => ['id' => $rate, 'name' => 'Tax '.$rate, 'tax_rate' => $rate], $rates),
            'applied_shipping_cost_tax' => $shippingTax,
            'shipping_cost_share' => $shippingShare,
            'applied_shipping_cost_tax_ids' => [['name' => 'shipping_charge', 'tax_ids' => [30]]],
        ];
    }
}
