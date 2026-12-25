<?php

namespace Tests\Feature\Checkout;

use App\Services\New\CartService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery\MockInterface;
use Tests\TestCase;

class OtherShippingAddressContactTest extends TestCase
{
    use DatabaseTransactions;

    private const GUEST_ID = 987654;

    private const BILLING_EMAIL = 'digital.buyer@example.com';

    public function test_a_guest_buying_only_digital_products_needs_no_shipping_email(): void
    {
        $this->requireBillingInputAndOpenDelivery();
        $this->fakeCheckedCartProductTypes(productTypes: [CartService::PRODUCT_TYPE_DIGITAL]);

        $this->withSession(['guest_id' => self::GUEST_ID])
            ->postJson(route('customer.choose-shipping-address-other'), $this->digitalCheckoutPayload(billing: $this->billingForm()))
            ->assertOk();

        $this->assertDatabaseHas('shipping_addresses', [
            'customer_id' => self::GUEST_ID,
            'is_guest' => 1,
            'is_billing' => 1,
            'email' => self::BILLING_EMAIL,
        ]);
    }

    public function test_a_guest_buying_only_digital_products_still_needs_a_billing_email(): void
    {
        $this->requireBillingInputAndOpenDelivery();
        $this->fakeCheckedCartProductTypes(productTypes: [CartService::PRODUCT_TYPE_DIGITAL]);

        $this->withSession(['guest_id' => self::GUEST_ID])
            ->postJson(route('customer.choose-shipping-address-other'), $this->digitalCheckoutPayload(billing: ['billing_contact_email' => ''] + $this->billingForm()))
            ->assertForbidden()
            ->assertExactJson(['errors' => translate('Billing email is required.')]);
    }

    public function test_a_guest_with_a_physical_product_still_needs_a_shipping_email(): void
    {
        $this->requireBillingInputAndOpenDelivery();
        $this->fakeCheckedCartProductTypes(productTypes: [CartService::PRODUCT_TYPE_PHYSICAL, CartService::PRODUCT_TYPE_DIGITAL]);

        $this->withSession(['guest_id' => self::GUEST_ID])
            ->postJson(route('customer.choose-shipping-address-other'), [
                'physical_product' => 'yes',
                'shipping' => http_build_query(['shipping_method_id' => 0, 'contact_person_name' => 'Guest buyer']),
                'billing' => '',
                'billing_addresss_same_shipping' => 'true',
            ])
            ->assertForbidden()
            ->assertExactJson(['errors' => translate('Shipping email is required.')]);
    }

    private function fakeCheckedCartProductTypes(array $productTypes): void
    {
        $this->partialMock(CartService::class, function (MockInterface $cartService) use ($productTypes): void {
            $cartService->shouldReceive('refreshPrices')->andReturnNull();
            $cartService->shouldReceive('refreshShippingCosts')->andReturnNull();
            $cartService->shouldReceive('getCartItemList')->andReturn(
                new Collection(array_map(fn (string $productType): array => ['product_type' => $productType], $productTypes)),
            );
        });
    }

    private function digitalCheckoutPayload(array $billing): array
    {
        return [
            'physical_product' => 'no',
            'shipping' => null,
            'billing' => http_build_query($billing),
            'billing_addresss_same_shipping' => 'false',
        ];
    }

    private function billingForm(): array
    {
        return [
            'billing_method_id' => 0,
            'billing_contact_person_name' => 'Digital buyer',
            'billing_contact_email' => self::BILLING_EMAIL,
            'billing_phone' => '01700000000',
            'billing_address_type' => 'home',
            'billing_address' => 'Digital road 1',
            'billing_city' => 'Dhaka',
            'billing_zip' => '1200',
            'billing_country' => 'Bangladesh',
        ];
    }

    private function requireBillingInputAndOpenDelivery(): void
    {
        if (! getWebConfig(name: 'billing_input_by_customer')) {
            $this->markTestSkipped('Test database has billing input by customer turned off.');
        }

        if (getWebConfig(name: 'delivery_country_restriction') || getWebConfig(name: 'delivery_zip_code_area_restriction')) {
            $this->markTestSkipped('Test database restricts delivery areas.');
        }
    }
}
