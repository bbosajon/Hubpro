<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class VendorInvoiceAddressColumnsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const SHIPPING_ADDRESS = [
        'contact_person_name' => 'Shipping Person',
        'phone' => '+10000000001',
        'city' => 'Ship City',
        'zip' => '1000',
        'address' => 'Ship Street 1',
        'address_type' => 'home',
    ];

    private const BILLING_ADDRESS = [
        'contact_person_name' => 'Billing Person',
        'phone' => '+10000000002',
        'city' => 'Bill City',
        'zip' => '2000',
        'address' => 'Bill Street 2',
        'address_type' => 'office',
    ];

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->rememberLanguageFiles();
        $this->pinBusinessSetting(type: 'billing_input_by_customer', value: 0);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_vendor_invoice_with_only_a_shipping_address_has_no_empty_billing_column(): void
    {
        $html = $this->renderInvoice(order: $this->retailOrder(billingAddress: null));

        $this->assertStringContainsString('Ship Street 1', $html);
        $this->assertStringNotContainsString('Billing address', $html);
        $this->assertSame(1, substr_count($html, 'vertical-align-top border-'));
    }

    public function test_a_vendor_invoice_with_both_addresses_shows_both_columns(): void
    {
        $html = $this->renderInvoice(order: $this->retailOrder(billingAddress: self::BILLING_ADDRESS));

        $this->assertStringContainsString('Ship Street 1', $html);
        $this->assertStringContainsString('Bill Street 2', $html);
        $this->assertSame(2, substr_count($html, 'vertical-align-top border-'));
    }

    private function retailOrder(?array $billingAddress): Order
    {
        $order = Order::query()->where('business_module', BusinessModule::RETAIL)->where('seller_is', 'seller')->whereHas('details')->orderBy('id')->first();

        if ($order === null) {
            $this->markTestSkipped('The test database has no retail vendor order with items.');
        }

        $order->forceFill([
            'shipping_address' => null,
            'shipping_address_data' => (object) self::SHIPPING_ADDRESS,
            'billing_address' => null,
            'billing_address_data' => $billingAddress === null ? null : (object) $billingAddress,
        ])->save();

        return $order;
    }

    private function renderInvoice(Order $order): string
    {
        $order = Order::query()->with(['details.product', 'customer', 'shipping', 'seller', 'latestEditHistory'])->findOrFail($order->id);

        return view('vendor-views.order.invoice', [
            ...app(OrderService::class)->getSellerInvoiceViewData(order: $order),
            'direction' => 'ltr',
            'lang' => 'en',
        ])->render();
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
