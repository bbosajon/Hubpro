<?php

namespace Tests\Feature\Checkout;

use App\Builder\CheckoutProvider;
use App\Enums\BusinessModule;
use App\Events\OrderPlacedEvent;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Modules\Builder\app\Services\StorefrontContext;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BuilderCheckoutInvoiceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_SUBTOTAL = 1000;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([OrderPlacedEvent::class]);
    }

    public function test_builder_checkout_hands_the_invoice_to_the_queued_listener(): void
    {
        $this->requireCashOnDelivery();
        $this->enableMail();
        $customer = $this->customerWithRetailCart();
        $address = $this->addressFor(customer: $customer);
        $invoicesBefore = $this->invoiceFiles();

        $this->actingAs($customer, 'customer');
        $this->app->make(StorefrontContext::class)->setShopper(userId: (int) $customer->id, guestId: null);

        $result = $this->app->make(CheckoutProvider::class)->placeOrder(
            scope: null,
            customerId: (int) $customer->id,
            state: ['paymentMethod' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, 'addressId' => $address->id],
        );

        $this->assertTrue($result['success'] ?? false, (string) ($result['message'] ?? 'placeOrder failed'));
        $orderId = $result['orderId'];

        Event::assertDispatched(
            OrderPlacedEvent::class,
            fn (OrderPlacedEvent $event): bool => $event->email !== null
                && ($event->data['templateName'] ?? null) === 'order-place'
                && (int) ($event->data['invoiceOrderId'] ?? 0) === $orderId
                && ! array_key_exists('attachmentPath', $event->data),
        );
        Event::assertNotDispatched(
            OrderPlacedEvent::class,
            fn (OrderPlacedEvent $event): bool => array_key_exists('attachmentPath', (array) $event->data),
        );
        $this->assertSame($invoicesBefore, $this->invoiceFiles());
    }

    private function enableMail(): void
    {
        RequestMemo::forget(key: 'web-config:value:mail_config');
        RequestMemo::remember(key: 'web-config:value:mail_config', resolver: fn () => ['status' => 1]);
    }

    private function invoiceFiles(): array
    {
        $files = Storage::disk('public')->files('invoices');
        sort($files);

        return array_map(fn (string $file): string => $file.':'.Storage::disk('public')->lastModified($file), $files);
    }

    private function customerWithRetailCart(): User
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->first();

        if ($customer === null) {
            $this->markTestSkipped('Test database has no active customer.');
        }

        Cart::query()->where('customer_id', $customer->id)->delete();

        if (blank($customer->phone)) {
            $customer->forceFill(['phone' => '01700000000'])->save();
        }

        $product = $this->retailProduct();

        $this->actingAs($customer, 'customer')
            ->postJson(route('cart.add'), ['id' => $product->id, 'quantity' => max((int) $product->minimum_order_qty, (int) ceil(self::ORDER_SUBTOTAL / (float) $product->unit_price))])
            ->assertOk();

        $cartGroupId = Cart::query()
            ->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::RETAIL])
            ->value('cart_group_id');

        if ($cartGroupId === null) {
            $this->markTestSkipped('The retail product could not be added to the cart on this fixture.');
        }

        $this->selectShippingMethod(customer: $customer, product: $product, cartGroupId: (string) $cartGroupId);

        return $customer;
    }

    private function selectShippingMethod(User $customer, Model $product, string $cartGroupId): void
    {
        $isOrderWise = ShippingType::query()
            ->where(['seller_id' => (int) $product->user_id, 'context' => BusinessModule::RETAIL])
            ->value('shipping_type') === 'order_wise';

        if (! $isOrderWise) {
            return;
        }

        $method = ShippingMethod::query()
            ->where(['creator_id' => (int) $product->user_id, 'creator_type' => 'seller', 'status' => 1, 'context' => BusinessModule::RETAIL])
            ->first();

        if ($method === null) {
            $this->markTestSkipped('The retail seller has no active order-wise shipping method on this fixture.');
        }

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $method->id]))
            ->assertOk();
    }

    private function retailProduct(): Model
    {
        $product = Product::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->active()
            ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
            ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
            ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->whereColumn('current_stock', '>=', 'minimum_order_qty')
            ->where('minimum_order_qty', '>', 0)
            ->where('unit_price', '>', 0)
            ->whereRaw('current_stock * unit_price >= ?', [self::ORDER_SUBTOTAL * 2])
            ->orderBy('id')
            ->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail physical product without variations.');
        }

        return $product;
    }

    private function addressFor(User $customer): ShippingAddress
    {
        if (getWebConfig(name: 'delivery_country_restriction') || getWebConfig(name: 'delivery_zip_code_area_restriction')) {
            $this->markTestSkipped('Test database restricts delivery areas.');
        }

        return ShippingAddress::query()->firstOrCreate(
            ['customer_id' => $customer->id, 'is_guest' => 0, 'contact_person_name' => 'Builder checkout fixture'],
            [
                'address_type' => 'home',
                'address' => 'Builder road 1',
                'city' => 'Dhaka',
                'zip' => '1200',
                'phone' => '01700000000',
                'country' => 'Bangladesh',
                'latitude' => '23.8',
                'longitude' => '90.4',
                'is_billing' => 0,
            ],
        );
    }

    private function requireCashOnDelivery(): void
    {
        $setting = getWebConfig(name: 'cash_on_delivery');

        if (! (is_array($setting) ? (int) ($setting['status'] ?? 0) === 1 : (bool) $setting)) {
            $this->markTestSkipped('Test database has cash_on_delivery turned off.');
        }
    }
}
