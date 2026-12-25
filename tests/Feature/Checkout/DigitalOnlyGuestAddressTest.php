<?php

namespace Tests\Feature\Checkout;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\New\CartService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class DigitalOnlyGuestAddressTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinBusinessSettings(settings: [
            'guest_checkout' => 1,
            'billing_input_by_customer' => 1,
            'delivery_country_restriction' => 0,
            'delivery_zip_code_area_restriction' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_guest_buying_only_digital_products_is_not_asked_for_a_shipping_email(): void
    {
        $this->addToGuestCart(product: $this->digitalProduct());

        $response = $this->chooseAddresses(billing: $this->billingForm(email: 'digital.guest@example.com'));

        $response->assertOk();
        $this->assertNotEmpty(session('billing_address_id'));
    }

    public function test_a_guest_buying_only_digital_products_still_needs_a_billing_email(): void
    {
        $this->addToGuestCart(product: $this->digitalProduct());

        $this->chooseAddresses(billing: $this->billingForm(email: ''))
            ->assertStatus(403)
            ->assertJson(['errors' => translate('Billing email is required.')]);
    }

    private function addToGuestCart(Model $product): void
    {
        $this->withSession(['local' => 'en'])->get(route('home'));
        $this->assertNotEmpty(session('guest_id'));

        $this->postJson(route('cart.add'), ['id' => $product->id, 'quantity' => 1])->assertOk();
    }

    private function chooseAddresses(array $billing): TestResponse
    {
        return $this->postJson(route('customer.choose-shipping-address-other'), [
            'shipping' => null,
            'billing' => http_build_query($billing),
            'billing_addresss_same_shipping' => 'false',
            'is_check_create_account' => 0,
        ]);
    }

    private function billingForm(string $email): array
    {
        return [
            'billing_method_id' => 0,
            'billing_contact_person_name' => 'Digital Guest',
            'billing_phone' => '+8801700000000',
            'billing_contact_email' => $email,
            'billing_address_type' => 'home',
            'billing_city' => 'Dhaka',
            'billing_zip' => '1200',
            'billing_country' => 'Bangladesh',
            'billing_address' => 'House 1, Road 1',
        ];
    }

    private function digitalProduct(): Model
    {
        return $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->active()
                ->where('product_type', CartService::PRODUCT_TYPE_DIGITAL)
                ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->where('unit_price', '>', 0)
                ->first(),
            'active retail digital product without variations',
        );
    }
}
