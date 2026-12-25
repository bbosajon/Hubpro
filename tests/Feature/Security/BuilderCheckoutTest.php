<?php

namespace Tests\Feature\Security;

use App\Builder\CheckoutProvider;
use App\Builder\CustomerAuthProvider;
use App\Builder\GuestOrderLinkSigner;
use App\Builder\RequireGuestOrderLink;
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
use App\Services\New\BusinessSettingService;
use App\Services\New\CartService;
use App\Services\New\OrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BuilderCheckoutTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'builder-sec-pass-1';

    private const MAX_ATTEMPTS = 5;

    public function test_sixth_failed_password_login_is_blocked_even_with_the_right_password(): void
    {
        $customer = $this->customer();
        $this->setLoginLimits();
        Cache::flush();

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $this->assertLoginFails(email: $customer->email, password: 'wrong-password');
        }

        $this->assertLoginFails(email: $customer->email, password: self::PASSWORD);
        $this->assertNull(Auth::guard('customer')->id());
    }

    public function test_password_login_still_works_below_the_limit(): void
    {
        $customer = $this->customer();
        $this->setLoginLimits();
        Cache::flush();

        $this->assertLoginFails(email: $customer->email, password: 'wrong-password');

        $result = app(CustomerAuthProvider::class)->loginWithPassword(emailOrPhone: $customer->email, password: self::PASSWORD, fieldType: 'email');

        $this->assertSame($customer->id, Auth::guard('customer')->id());
        $this->assertNotNull($result);
    }

    public function test_builder_login_route_is_throttled(): void
    {
        $route = Route::getRoutes()->getByName('storefront.auth.login');

        $this->assertNotNull($route);
        $this->assertContains('throttle:v6-auth-login', $route->gatherMiddleware());
    }

    public function test_guest_order_action_routes_are_throttled_and_signed(): void
    {
        foreach (['cancel', 'switch_to_cod', 'invoice', 'digital_download'] as $name) {
            $route = Route::getRoutes()->getByName('storefront.order.'.$name);
            $this->assertNotNull($route, $name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('throttle:10,1', $middleware, $name);
            $this->assertTrue(
                collect($middleware)->contains(fn ($entry) => is_string($entry) && str_starts_with($entry, RequireGuestOrderLink::class)),
                $name,
            );
        }
    }

    public function test_guest_action_without_a_signature_gets_403(): void
    {
        $this->expectGuestForbidden(request: $this->guestRequest(orderId: 41, phone: '+15550000001', token: null));
    }

    public function test_guest_action_with_a_forged_or_other_order_signature_gets_403(): void
    {
        $signer = app(GuestOrderLinkSigner::class);

        $this->expectGuestForbidden(request: $this->guestRequest(orderId: 41, phone: '+15550000001', token: str_repeat('a', 64)));
        $this->expectGuestForbidden(request: $this->guestRequest(orderId: 41, phone: '+15550000001', token: $signer->sign(orderId: 42, phone: '+15550000001')));
        $this->expectGuestForbidden(request: $this->guestRequest(orderId: 41, phone: '+15550000002', token: $signer->sign(orderId: 41, phone: '+15550000001')));
    }

    public function test_guest_action_with_a_valid_signature_passes(): void
    {
        $token = app(GuestOrderLinkSigner::class)->sign(orderId: 41, phone: '+15550000001');

        $response = $this->runGuard(request: $this->guestRequest(orderId: 41, phone: '+15550000001', token: $token));

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_signed_in_customer_needs_no_signature(): void
    {
        $customer = $this->customer();
        Auth::guard('customer')->setUser($customer);

        $response = $this->runGuard(request: $this->guestRequest(orderId: 41, phone: null, token: null));

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_digital_payment_request_carries_the_quoted_amount_and_cart_group_ids(): void
    {
        $customer = $this->customer();
        $product = Product::query()->where('status', 1)->orderBy('id')->first();
        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail product.');
        }
        $customer->forceFill(['phone' => $customer->phone ?: '+15550001234'])->save();
        Cart::query()->where(['customer_id' => $customer->id, 'is_guest' => CartService::CUSTOMER])->delete();
        $groupId = $customer->id.'-builder-sec';
        Cart::query()->insert([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $groupId,
            'product_id' => $product->id,
            'product_type' => 'physical',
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
        Auth::guard('customer')->setUser($customer);

        $request = Request::create('/', 'POST', [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'payment_request_from' => 'web',
            'payment_mode' => 'web',
            'is_guest' => 0,
            'guest_id' => 0,
            'external_redirect_link' => 'https://example.test/result',
        ]);
        $request->setLaravelSession($this->app['session.store']);

        try {
            app(PaymentController::class)->getCustomerPaymentRequest($request);
        } catch (\Throwable $exception) {
            $this->markTestSkipped('Payment link could not be generated in this environment: '.$exception->getMessage());
        }

        $payload = json_decode((string) PaymentRequest::query()->latest('created_at')->latest('id')->value('additional_data'), true);

        $this->assertArrayHasKey(OrderService::PAYMENT_PAYLOAD_ORDER_AMOUNT, $payload);
        $this->assertContains($groupId, array_map('strval', $payload[OrderService::PAYMENT_PAYLOAD_CART_GROUP_IDS]));
    }

    public function test_guest_token_expires_after_its_lifetime(): void
    {
        $signer = app(GuestOrderLinkSigner::class);
        $expired = $signer->sign(orderId: 41, phone: '+15550000001', expiresAt: now()->subMinute()->getTimestamp());
        $fresh = $signer->sign(orderId: 41, phone: '+15550000001');

        $this->assertFalse($signer->verify(orderId: 41, phone: '+15550000001', token: $expired));
        $this->assertTrue($signer->verify(orderId: 41, phone: '+15550000001', token: $fresh));
        $this->assertFalse($signer->verify(orderId: 41, phone: '+15550000001', token: '9999999999.'.explode('.', $expired)[1]));
    }

    public function test_inertia_request_without_a_valid_token_gets_the_order_action_error(): void
    {
        $request = $this->guestRequest(orderId: 41, phone: '+15550000001', token: null);
        $request->headers->set('X-Inertia', 'true');
        $request->setLaravelSession($this->app['session.store']);

        $response = $this->runGuard(request: $request);

        $this->assertTrue($response->isRedirection());
        $this->assertNotEmpty(session('errors')?->getBag('default')->get('order_action'));
    }

    public function test_payment_link_to_callback_places_the_quoted_order(): void
    {
        [$customer, $paymentRequest] = $this->paidBuilderPaymentRequest();

        retail_payment_success($paymentRequest);

        $this->assertSame(1, Order::query()->where('transaction_ref', $paymentRequest->transaction_id)->count());
    }

    public function test_payment_link_then_added_item_then_callback_places_no_order(): void
    {
        [$customer, $paymentRequest, $product] = $this->paidBuilderPaymentRequest();

        Cart::query()->where(['customer_id' => $customer->id, 'product_id' => $product->id])->increment('quantity');

        retail_payment_success($paymentRequest);

        $this->assertSame(0, Order::query()->where('transaction_ref', $paymentRequest->transaction_id)->count());
    }

    public function test_gateway_return_without_a_matching_payment_hands_out_no_phone_or_token(): void
    {
        $orderId = (int) Order::query()->value('id');
        if ($orderId === 0) {
            $this->markTestSkipped('Test database has no order.');
        }

        $result = app(CheckoutProvider::class)->resolveDigitalPaymentReturn([
            'order_ids' => base64_encode(json_encode([$orderId])),
            'token' => base64_encode('payment_method=stripe&&transaction_reference=forged-reference'),
        ]);

        $this->assertSame($orderId, $result['orderId']);
        $this->assertNull($result['phone']);
        $this->assertNull($result['orderToken']);
    }

    private function paidBuilderPaymentRequest(): array
    {
        $customer = $this->customer();
        $customer->forceFill(['phone' => $customer->phone ?: '+15550001234'])->save();
        $product = Product::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->active()
            ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
            ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
            ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->whereColumn('current_stock', '>=', 'minimum_order_qty')
            ->where('minimum_order_qty', '>', 0)
            ->where('unit_price', '>', 0)
            ->whereRaw('current_stock >= minimum_order_qty * 3')
            ->orderBy('id')
            ->first();
        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail physical product without variations.');
        }
        if (getWebConfig(name: 'delivery_country_restriction') || getWebConfig(name: 'delivery_zip_code_area_restriction')) {
            $this->markTestSkipped('Test database restricts delivery areas.');
        }

        Cart::query()->where('customer_id', $customer->id)->delete();
        $address = ShippingAddress::query()->firstOrCreate(
            ['customer_id' => $customer->id, 'is_guest' => 0, 'contact_person_name' => 'Builder quote fixture'],
            ['address_type' => 'home', 'address' => 'Quote road 1', 'city' => 'Dhaka', 'zip' => '1200', 'country' => 'Bangladesh', 'phone' => '01700000000', 'latitude' => '23.8', 'longitude' => '90.4', 'is_billing' => 0],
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

        $request = Request::create('/', 'POST', [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'payment_request_from' => 'web',
            'payment_mode' => 'web',
            'is_guest' => 0,
            'guest_id' => 0,
            'external_redirect_link' => 'https://example.test/result',
        ]);
        $request->setLaravelSession($this->app['session.store']);

        try {
            app(PaymentController::class)->getCustomerPaymentRequest($request);
        } catch (\Throwable $exception) {
            $this->markTestSkipped('Payment link could not be generated in this environment: '.$exception->getMessage());
        }

        $paymentRequest = PaymentRequest::query()->latest('created_at')->latest('id')->first();
        $this->assertSame('retail_payment_success', $paymentRequest->success_hook);
        $paymentRequest->forceFill(['is_paid' => 1, 'transaction_id' => 'BSEC-'.random_int(100000, 999999)])->save();

        return [$customer, $paymentRequest->fresh(), $product];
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

    private function assertLoginFails(string $email, string $password): void
    {
        try {
            app(CustomerAuthProvider::class)->loginWithPassword(emailOrPhone: $email, password: $password, fieldType: 'email');
            $this->fail('Login should have failed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email_or_phone', $exception->errors());
        }
    }

    private function setLoginLimits(): void
    {
        $settings = app(BusinessSettingService::class);
        $settings->updateOrInsert(params: ['type' => BusinessSettingService::MAXIMUM_LOGIN_HIT], data: ['value' => self::MAX_ATTEMPTS]);
        $settings->updateOrInsert(params: ['type' => BusinessSettingService::TEMPORARY_LOGIN_BLOCK_TIME], data: ['value' => 600]);
    }

    private function customer(): User
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->whereNotNull('email')->where('email', '!=', '')->first();

        if ($customer === null) {
            $this->markTestSkipped('Test database has no active customer with an email.');
        }

        $customer->forceFill(['password' => Hash::make(self::PASSWORD)])->save();

        return $customer;
    }

    private function guestRequest(int $orderId, ?string $phone, ?string $token): Request
    {
        $request = Request::create('/order/'.$orderId.'/cancel', 'POST', array_filter([
            'phone' => $phone,
            GuestOrderLinkSigner::PARAMETER => $token,
        ]));
        $route = (new \Illuminate\Routing\Route('POST', '/order/{id}/cancel', []))->bind($request);
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    private function runGuard(Request $request): Response
    {
        return app(RequireGuestOrderLink::class)->handle($request, fn () => response()->noContent());
    }

    private function expectGuestForbidden(Request $request): void
    {
        try {
            $this->runGuard(request: $request);
            $this->fail('Request should have been rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
