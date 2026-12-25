<?php

namespace Tests\Unit\Order;

use App\Services\New\OrderTaxService;
use Tests\TestCase;

class OrderTaxLineRateTest extends TestCase
{
    public function test_a_line_tax_is_split_by_its_own_rates_only(): void
    {
        $orderTaxService = app(OrderTaxService::class);
        $vendorCart = ['applied_tax_cart_list' => [
            $this->line(cartId: 1, taxAmount: 10, rates: [5, 5]),
            $this->line(cartId: 2, taxAmount: 30, rates: [10, 5]),
            $this->line(cartId: 3, taxAmount: 7, rates: [7]),
        ]];

        $appliedTax = $orderTaxService->getAppliedProductTax(vendorCart: $vendorCart, cartId: 2, sellerId: 7, sellerIs: 'seller');

        $this->assertSame(30, $appliedTax['amount']);
        $this->assertSame(15.0, (float) $appliedTax['rate']);
        $this->assertSame(20.0, $orderTaxService->rateShare(amount: (float) $appliedTax['amount'], rate: 10, totalRate: (float) $appliedTax['rate']));
        $this->assertSame(10.0, $orderTaxService->rateShare(amount: (float) $appliedTax['amount'], rate: 5, totalRate: (float) $appliedTax['rate']));
    }

    public function test_a_line_without_tax_shares_nothing(): void
    {
        $orderTaxService = app(OrderTaxService::class);

        $this->assertSame(0.0, $orderTaxService->lineProductTaxRate(line: ['applied_tax_ids' => [null]]));
        $this->assertSame(0.0, $orderTaxService->rateShare(amount: 12, rate: 5, totalRate: 0));
    }

    private function line(int $cartId, float|int $taxAmount, array $rates): array
    {
        return [
            'cart_id' => $cartId,
            'seller_id' => 7,
            'seller_is' => 'seller',
            'applied_tax_amount' => $taxAmount,
            'applied_tax_ids' => array_map(fn (int $rate): array => ['id' => $rate, 'name' => 'Tax '.$rate, 'tax_rate' => $rate], $rates),
            'applied_shipping_cost_tax' => 0,
            'applied_shipping_cost_tax_ids' => [],
        ];
    }
}
