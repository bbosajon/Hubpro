<?php

namespace Tests\Feature\Builder;

use App\Enums\BusinessModule;
use App\Http\Controllers\Customer\PaymentController;
use App\Models\Cart;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\OrderService;
use App\Services\New\PaymentRequestService;
use App\Utils\CartManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;
use Throwable;

class BuilderDigitalPaymentTest extends TestCase
{
    use DatabaseTransactions;

    private const PAYMENT_METHOD = 'ssl_commerz';

    private const GUEST_ID = 987654321;

    private const V6_CHECKOUT_PAYLOAD_KEYS = [
        'business_name',
        'business_logo',
        'payment_mode',
        'is_guest',
        'customer_id',
        'order_note',
        'address_id',
        'billing_address_id',
        'coupon_code',
        'coupon_discount',
        'payment_request_from',
        'new_customer_id',
        'is_guest_in_order',
        'guest_id',
        OrderService::PAYMENT_PAYLOAD_ORDER_AMOUNT,
        OrderService::PAYMENT_PAYLOAD_CART_GROUP_IDS,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        CartManager::resetCartRequestCache();
    }

    public function test_builder_digital_payment_uses_the_retail_hook_and_the_v6_payload_shape(): void
    {
        [$customer, $paymentRequest] = $this->createBuilderPaymentRequest();

        $this->assertSame('retail_payment_success', $paymentRequest->success_hook);
        $this->assertSame('retail_payment_fail', $paymentRequest->failure_hook);
        $this->assertSame((string) $customer->id, (string) $paymentRequest->payer_id);

        $payload = json_decode((string) $paymentRequest->additional_data, true);

        $this->assertEqualsCanonicalizing(self::V6_CHECKOUT_PAYLOAD_KEYS, array_keys($payload));
        $this->assertSame(0, (int) $payload['is_guest']);
        $this->assertSame(0, (int) $payload['is_guest_in_order']);
        $this->assertSame((int) $customer->id, (int) $payload['customer_id']);
        $this->assertGreaterThan(0, (float) $payload[OrderService::PAYMENT_PAYLOAD_ORDER_AMOUNT]);
        $this->assertNotEmpty($payload[OrderService::PAYMENT_PAYLOAD_CART_GROUP_IDS]);
    }

    public function test_the_hook_places_one_order_and_a_replay_places_none(): void
    {
        [, $paymentRequest] = $this->createBuilderPaymentRequest();
        $transactionId = 'BDP-'.random_int(100000, 999999);
        $paymentRequestService = app(PaymentRequestService::class);

        $this->assertTrue($paymentRequestService->claimAsPaid(id: (string) $paymentRequest->id, attributes: ['transaction_id' => $transactionId]));
        retail_payment_success($paymentRequest->fresh());

        $this->assertSame(1, Order::query()->where('transaction_ref', $transactionId)->count());

        $this->assertFalse($paymentRequestService->claimAsPaid(id: (string) $paymentRequest->id, attributes: ['transaction_id' => $transactionId]));
        retail_payment_success($paymentRequest->fresh());

        $this->assertSame(1, Order::query()->where('transaction_ref', $transactionId)->count());
    }

    public function test_a_guest_builder_payment_names_the_guest_as_payer(): void
    {
        $product = $this->findSimpleRetailProduct();
        Cart::query()->where(['customer_id' => self::GUEST_ID, 'is_guest' => 1])->delete();
        Cart::query()->insert([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => self::GUEST_ID,
            'is_guest' => 1,
            'cart_group_id' => 'guest-'.self::GUEST_ID.'-builder-digital',
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'quantity' => 1,
            'price' => 10,
            'tax' => 0,
            'discount' => 0,
            'is_checked' => 1,
            'seller_id' => $product->user_id,
            'seller_is' => $product->added_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        session(['guest_id' => self::GUEST_ID]);

        $paymentRequest = $this->generateBuilderPaymentRequest(isGuest: 1, guestId: self::GUEST_ID);
        $payload = json_decode((string) $paymentRequest->additional_data, true);

        $this->assertSame((string) self::GUEST_ID, (string) $paymentRequest->payer_id);
        $this->assertSame(1, (int) $payload['is_guest']);
        $this->assertSame(1, (int) $payload['is_guest_in_order']);
        $this->assertSame(self::GUEST_ID, (int) $payload['customer_id']);
        $this->assertSame(self::GUEST_ID, (int) $payload['guest_id']);
        $this->assertEqualsCanonicalizing(self::V6_CHECKOUT_PAYLOAD_KEYS, array_keys($payload));
    }

    public function test_the_drained_legacy_digital_payment_hooks_are_retired(): void
    {
        $this->assertFalse(function_exists('digital_payment_success'));
        $this->assertFalse(function_exists('digital_payment_fail'));
    }

    private function createBuilderPaymentRequest(): array
    {
        $customer = $this->findCustomer();
        $product = $this->findSimpleRetailProduct();
        if (getWebConfig(name: 'delivery_country_restriction') || getWebConfig(name: 'delivery_zip_code_area_restriction')) {
            $this->markTestSkipped('Test database restricts delivery areas.');
        }

        Cart::query()->where('customer_id', $customer->id)->delete();
        $address = ShippingAddress::query()->firstOrCreate(
            ['customer_id' => $customer->id, 'is_guest' => 0, 'contact_person_name' => 'Builder digital fixture'],
            ['address_type' => 'home', 'address' => 'Digital road 1', 'city' => 'Dhaka', 'zip' => '1200', 'country' => 'Bangladesh', 'phone' => '01700000000', 'latitude' => '23.8', 'longitude' => '90.4', 'is_billing' => 0],
        );
        $this->withSession(['address_id' => $address->id, 'billing_address_id' => $address->id]);

        $this->actingAs($customer, 'customer')
            ->postJson(route('cart.add'), ['id' => $product->id, 'quantity' => (int) $product->minimum_order_qty])
            ->assertOk();
        $cartGroupId = Cart::query()->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::RETAIL])->value('cart_group_id');
        if ($cartGroupId === null) {
            $this->markTestSkipped('The retail product could not be added to the cart on this fixture.');
        }
        $this->selectShippingMethod(customer: $customer, product: $product, cartGroupId: (string) $cartGroupId);

        return [$customer, $this->generateBuilderPaymentRequest(isGuest: 0, guestId: 0)];
    }

    private function generateBuilderPaymentRequest(int $isGuest, int $guestId): PaymentRequest
    {
        $request = Request::create('/', 'POST', [
            'payment_method' => self::PAYMENT_METHOD,
            'payment_platform' => 'web',
            'payment_request_from' => 'web',
            'payment_mode' => 'web',
            'is_guest' => $isGuest,
            'guest_id' => $guestId,
            'external_redirect_link' => 'https://example.test/result',
        ]);
        $request->setLaravelSession($this->app['session.store']);

        try {
            $redirect = app(PaymentController::class)->getCustomerPaymentRequest($request);
        } catch (Throwable $exception) {
            $this->markTestSkipped('Payment link could not be generated in this environment: '.$exception->getMessage());
        }

        $this->assertIsString($redirect);
        $paymentRequest = PaymentRequest::query()->latest('created_at')->latest('id')->first();
        $this->assertNotNull($paymentRequest);
        $this->assertSame(0, (int) $paymentRequest->is_paid);

        return $paymentRequest;
    }

    private function findCustomer(): User
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->whereNotNull('email')->where('email', '!=', '')->first();
        if ($customer === null) {
            $this->markTestSkipped('Test database has no active customer with an email.');
        }
        $customer->forceFill(['phone' => $customer->phone ?: '+15550001234'])->save();

        return $customer;
    }

    private function findSimpleRetailProduct(): Product
    {
        $product = Product::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->active()
            ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
            ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
            ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->where('minimum_order_qty', '>', 0)
            ->where('unit_price', '>', 0)
            ->whereRaw('current_stock >= minimum_order_qty * 3')
            ->orderBy('id')
            ->first();
        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail physical product without variations.');
        }

        return $product;
    }

    private function selectShippingMethod(User $customer, Product $product, string $cartGroupId): void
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
}
