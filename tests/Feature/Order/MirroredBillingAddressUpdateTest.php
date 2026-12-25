<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class MirroredBillingAddressUpdateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SHARED_ADDRESS_ID = 987654;

    private const SHIPPING_ADDRESS = [
        'contact_person_name' => 'Shipping Person',
        'phone' => '+10000000001',
        'country' => 'Bangladesh',
        'city' => 'Ship City',
        'zip' => '1000',
        'address' => 'Ship Street 1',
        'latitude' => '23.8',
        'longitude' => '90.4',
        'email' => 'ship@example.com',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_submitting_a_mirrored_billing_address_unchanged_keeps_it_same_as_shipping(): void
    {
        $order = $this->orderWithMirroredBilling();

        app(OrderService::class)->updateAddressData(order: $order, addressType: OrderService::ADDRESS_TYPE_BILLING, address: $this->panelAddress());

        $order->refresh();
        $this->assertSame(self::SHARED_ADDRESS_ID, (int) $order->billing_address);
        $this->assertTrue(app(OrderService::class)->isBillingSameAsShipping(order: $order));
        $this->assertSame('Ship Street 1', app(OrderService::class)->getBillingAddressData(order: $order)->address);
    }

    public function test_changing_a_mirrored_billing_address_detaches_it_from_shipping(): void
    {
        $order = $this->orderWithMirroredBilling();

        app(OrderService::class)->updateAddressData(order: $order, addressType: OrderService::ADDRESS_TYPE_BILLING, address: [...$this->panelAddress(), 'address' => 'Bill Street 2']);

        $order->refresh();
        $this->assertNull($order->billing_address);
        $this->assertFalse(app(OrderService::class)->isBillingSameAsShipping(order: $order));
        $this->assertSame('Bill Street 2', $order->billing_address_data->address);
        $this->assertSame('Ship Street 1', $order->shipping_address_data->address);
    }

    private function orderWithMirroredBilling(): Order
    {
        $order = Order::query()->where('business_module', BusinessModule::RETAIL)->orderBy('id')->first();

        if ($order === null) {
            $this->markTestSkipped('The test database has no retail order.');
        }

        $order->forceFill([
            'shipping_address' => self::SHARED_ADDRESS_ID,
            'shipping_address_data' => (object) self::SHIPPING_ADDRESS,
            'billing_address' => self::SHARED_ADDRESS_ID,
            'billing_address_data' => null,
        ])->save();

        return $order->refresh();
    }

    private function panelAddress(): array
    {
        return [
            'contact_person_name' => 'Shipping Person',
            'phone' => '+10000000001',
            'country' => 'Bangladesh',
            'city' => 'Ship City',
            'zip' => '1000',
            'address' => 'Ship Street 1',
            'latitude' => '23.80',
            'longitude' => '90.4',
        ];
    }
}
