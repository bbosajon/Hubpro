<?php

namespace Tests\Feature\Tax;

use App\Enums\BusinessModule;
use App\Services\New\OrderTaxService as RetailOrderTaxService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\OrderTaxService as WholesaleOrderTaxService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PlacedOrderTaxRowsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 987654322;

    private const SELLER_ID = 7;

    private const TAX_RATES = [['id' => 1, 'name' => 'VAT', 'tax_rate' => 10], ['id' => 2, 'name' => 'Levy', 'tax_rate' => 5]];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function businessModules(): array
    {
        return [
            'retail' => [RetailOrderTaxService::class, BusinessModule::RETAIL],
            'wholesale' => [WholesaleOrderTaxService::class, BusinessModule::WHOLESALE],
        ];
    }

    #[DataProvider('businessModules')]
    public function test_every_product_of_a_multi_product_order_saves_its_full_tax(string $serviceClass, string $businessModule): void
    {
        $service = app($serviceClass);

        if ($service::getTaxSystemType(businessModule: $businessModule)['SystemTaxVat'] === null) {
            $this->markTestSkipped('Test database has no active '.$businessModule.' tax setup.');
        }

        $vendorCart = [
            'applied_tax_cart_list' => [
                $this->cartLine(cartId: 1, taxAmount: 30),
                $this->cartLine(cartId: 2, taxAmount: 15),
                $this->cartLine(cartId: 3, taxAmount: 60),
            ],
        ];

        foreach ($vendorCart['applied_tax_cart_list'] as $line) {
            $appliedTax = $service->getAppliedProductTax(vendorCart: $vendorCart, cartId: $line['cart_id'], sellerId: self::SELLER_ID, sellerIs: 'seller');

            $this->assertEquals(['amount' => $line['applied_tax_amount'], 'rate' => 15], $appliedTax);

            $service->createProductTaxes(
                orderId: self::ORDER_ID,
                vendorCart: $vendorCart,
                cartId: $line['cart_id'],
                appliedTax: $appliedTax,
                beforeTaxAmount: 100,
                quantity: 1,
                sellerId: self::SELLER_ID,
                sellerIs: 'seller',
            );
        }

        $this->assertEqualsWithDelta(105.0, (float) DB::table('order_taxes')->where('order_id', self::ORDER_ID)->where('tax_on', 'basic')->sum('tax_amount'), 0.0001);
    }

    private function cartLine(int $cartId, float $taxAmount): array
    {
        return [
            'cart_id' => $cartId,
            'seller_id' => self::SELLER_ID,
            'seller_is' => 'seller',
            'applied_tax_amount' => $taxAmount,
            'applied_tax_ids' => self::TAX_RATES,
        ];
    }
}
