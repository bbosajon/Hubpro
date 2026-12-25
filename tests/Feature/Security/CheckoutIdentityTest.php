<?php

namespace Tests\Feature\Security;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Cart;
use App\Models\PaymentRequest;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Rules\AllowedRedirectLink;
use App\Services\Cache\AppCache;
use App\Services\New\CartService;
use App\Services\New\ShippingMethodService;
use App\Services\New\ShippingTypeService;
use App\Services\New\WalletFundService;
use App\Utils\RequestMemo;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CheckoutIdentityTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const WEB_PAYMENT_REQUEST = 'customer.web-payment-request';

    private const API_DIGITAL_URI = '/api/v6/customer/payments/digital';

    private const API_CASH_ON_DELIVERY_URI = '/api/v6/customer/orders/cash-on-delivery';

    private const API_OFFLINE_PAYMENT_URI = '/api/v6/customer/orders/offline-payment';

    private const FOREIGN_LINK = 'https://evil.example.org/phish';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_an_anonymous_app_payment_request_naming_another_customer_is_refused(): void
    {
        $victim = $this->customer();
        $before = DB::table('payment_requests')->count();

        $this->post(route(self::WEB_PAYMENT_REQUEST), [
            'payment_method' => 'stripe',
            'payment_platform' => 'app',
            'payment_request_from' => 'app',
            'customer_id' => $victim->id,
            'is_guest' => 0,
            'address_id' => 1,
        ])->assertStatus(401);

        $this->assertSame($before, DB::table('payment_requests')->count());
    }

    public function test_an_app_payment_request_with_a_bearer_token_is_not_refused_as_anonymous(): void
    {
        $customer = $this->customer();

        $response = $this->post(route(self::WEB_PAYMENT_REQUEST), [
            'payment_method' => 'stripe',
            'payment_platform' => 'app',
            'payment_request_from' => 'app',
            'customer_id' => 0,
            'is_guest' => 0,
        ], $this->actingAsCustomer($customer));

        $this->assertNotSame(401, $response->getStatusCode());
    }

    public function test_an_app_payment_request_with_a_foreign_redirect_link_is_refused(): void
    {
        $customer = $this->customer();
        $before = DB::table('payment_requests')->count();

        $this->actingAs($customer, 'customer')->post(route(self::WEB_PAYMENT_REQUEST), [
            'payment_method' => 'stripe',
            'payment_platform' => 'web',
            'payment_request_from' => 'app',
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'external_redirect_link' => self::FOREIGN_LINK,
        ])->assertStatus(403);

        $this->assertSame($before, DB::table('payment_requests')->count());
    }

    public function test_the_api_digital_payment_refuses_a_foreign_redirect_link_with_422(): void
    {
        $customer = $this->customer();

        $this->postJson(self::API_DIGITAL_URI, [
            'payment_method' => 'stripe',
            'payment_platform' => 'web',
            'external_redirect_link' => self::FOREIGN_LINK,
        ], $this->actingAsCustomer($customer))->assertStatus(422);
    }

    public function test_the_redirect_allowlist_accepts_the_app_host_and_configured_schemes_only(): void
    {
        config(['app.url' => 'https://shop.example.test', 'app.payment_redirect_schemes' => ['sixvalley']]);

        $this->assertTrue(AllowedRedirectLink::isAllowed(link: null));
        $this->assertTrue(AllowedRedirectLink::isAllowed(link: 'https://shop.example.test/payment/done'));
        $this->assertTrue(AllowedRedirectLink::isAllowed(link: 'sixvalley://payment/done'));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: self::FOREIGN_LINK));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: 'https://shop.example.test.evil.example.org/x'));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: 'https://shop.example.test@evil.example.org/x'));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: 'javascript:alert(1)'));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: '//evil.example.org/x'));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: 'otherapp://payment/done'));
    }

    public function test_the_redirect_allowlist_accepts_the_host_the_shop_is_browsed_on(): void
    {
        config(['app.url' => 'https://shop.example.test']);
        $this->app->instance('request', Request::create('http://127.0.0.1:8000/checkout-payment'));

        $this->assertTrue(AllowedRedirectLink::isAllowed(link: 'http://127.0.0.1:8000/web-payment'));
        $this->assertTrue(AllowedRedirectLink::isAllowed(link: 'https://shop.example.test/web-payment'));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: self::FOREIGN_LINK));
        $this->assertFalse(AllowedRedirectLink::isAllowed(link: 'http://127.0.0.1.evil.example.org/web-payment'));
    }

    public function test_a_web_payment_request_browsed_on_another_host_than_app_url_keeps_its_redirect_link(): void
    {
        $customer = $this->customer();
        config(['app.url' => 'https://shop.example.test']);
        $browsedHost = 'http://127.0.0.1:8000';

        $response = $this->actingAs($customer, 'customer')->post($browsedHost.route(self::WEB_PAYMENT_REQUEST, absolute: false), [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'payment_request_from' => 'app',
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'external_redirect_link' => $browsedHost.route('web-payment-success', absolute: false),
        ]);

        $this->assertStringNotContainsString('The redirect link is not allowed', (string) $response->getContent());
    }

    public function test_a_customer_cannot_view_or_edit_a_guest_address_sharing_the_customer_id(): void
    {
        $customer = $this->customer();
        $guestAddress = $this->address(customerId: (int) $customer->id, isGuest: 1, name: 'Guest owner');

        $this->actingAs($customer, 'customer')
            ->get(route('address-edit', ['id' => $guestAddress->id]))
            ->assertRedirect();

        $this->actingAs($customer, 'customer')->post(route('address-update'), $this->addressPayload(id: $guestAddress->id, name: 'Changed by customer'));

        $this->assertSame('Guest owner', ShippingAddress::query()->whereKey($guestAddress->id)->value('contact_person_name'));
    }

    public function test_a_customer_still_updates_their_own_account_address(): void
    {
        $customer = $this->customer();
        $address = $this->address(customerId: (int) $customer->id, isGuest: 0, name: 'Own address');

        $this->actingAs($customer, 'customer')->post(route('address-update'), $this->addressPayload(id: $address->id, name: 'Renamed address'));

        $this->assertSame('Renamed address', ShippingAddress::query()->whereKey($address->id)->value('contact_person_name'));
    }

    public function test_cash_on_delivery_is_refused_on_web_and_api_when_the_toggle_is_off(): void
    {
        $customer = $this->customer();
        $this->setPaymentToggle(type: 'cash_on_delivery', enabled: false);

        $this->actingAs($customer, 'customer')
            ->post(route('checkout-complete'), ['payment_method' => 'cash_on_delivery'])
            ->assertRedirect(route('checkout-payment'));

        $this->postJson(self::API_CASH_ON_DELIVERY_URI, [], $this->actingAsCustomer($customer))
            ->assertStatus(403)
            ->assertJsonFragment(['identical_code' => 'order_cash_on_delivery_disabled_403']);
    }

    public function test_offline_payment_is_refused_on_web_and_api_when_the_toggle_is_off(): void
    {
        $customer = $this->customer();
        $this->setPaymentToggle(type: 'offline_payment', enabled: false);

        $this->actingAs($customer, 'customer')
            ->post(route('offline-payment-checkout-complete'), ['payment_method' => 'offline_payment'])
            ->assertRedirect(route('checkout-payment'));

        $this->postJson(self::API_OFFLINE_PAYMENT_URI, [], $this->actingAsCustomer($customer))
            ->assertStatus(403)
            ->assertJsonFragment(['identical_code' => 'order_offline_payment_disabled_403']);
    }

    public function test_a_bearer_token_app_request_creates_the_payment_request_for_the_token_customer(): void
    {
        $customer = $this->customer();
        $groupId = $this->checkedCart(customerId: (int) $customer->id, isGuest: CartService::CUSTOMER);
        $before = PaymentRequest::query()->count();

        $this->post(route(self::WEB_PAYMENT_REQUEST), [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'app',
            'payment_request_from' => 'app',
            'customer_id' => 0,
            'is_guest' => 1,
            'guest_id' => 999999,
            'coupon_discount' => 999,
        ], $this->actingAsCustomer($customer));

        $this->assertSame($before + 1, PaymentRequest::query()->count());
        $payload = $this->latestPayload();
        $this->assertSame((int) $customer->id, (int) $payload['customer_id']);
        $this->assertSame(0, (int) $payload['is_guest']);
        $this->assertContains($groupId, array_map('strval', $payload['cart_group_ids']));
    }

    public function test_an_allowed_deep_link_passes_end_to_end_and_is_stored_on_the_payment_request(): void
    {
        config(['app.payment_redirect_schemes' => ['sixvalley']]);
        $customer = $this->customer();
        $this->checkedCart(customerId: (int) $customer->id, isGuest: CartService::CUSTOMER);

        $before = PaymentRequest::query()->count();

        $response = $this->actingAs($customer, 'customer')->post(route(self::WEB_PAYMENT_REQUEST), [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'payment_request_from' => 'app',
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'external_redirect_link' => 'sixvalley://payment/done',
        ]);

        $this->assertSame($before + 1, PaymentRequest::query()->count(), (string) $response->getContent());
        $this->assertSame(1, PaymentRequest::query()->where('external_redirect_link', 'sixvalley://payment/done')->count());
    }

    public function test_a_forged_web_guest_id_cannot_attach_another_guests_carts(): void
    {
        $ownGuest = 880001;
        $victimGuest = 880002;
        $victimGroup = $this->checkedCart(customerId: $victimGuest, isGuest: CartService::GUEST);
        $before = PaymentRequest::query()->count();

        $this->withSession(['guest_id' => $ownGuest])->post(route(self::WEB_PAYMENT_REQUEST), [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'payment_request_from' => 'web',
            'is_guest' => 1,
            'guest_id' => $victimGuest,
            'customer_id' => $victimGuest,
        ]);

        $this->assertSame($before, PaymentRequest::query()->count());
        $this->assertFalse(PaymentRequest::query()->where('additional_data', 'like', '%'.$victimGroup.'%')->exists());
    }

    public function test_the_api_ignores_a_posted_coupon_discount(): void
    {
        $customer = $this->customer();
        $this->checkedCart(customerId: (int) $customer->id, isGuest: CartService::CUSTOMER);
        $before = PaymentRequest::query()->count();

        $this->postJson(self::API_DIGITAL_URI, [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'coupon_discount' => 999,
        ], $this->actingAsCustomer($customer));

        $this->assertSame($before + 1, PaymentRequest::query()->count());
        $this->assertEquals(0, $this->latestPayload()['coupon_discount']);
    }

    public function test_the_api_refuses_a_foreign_address_id(): void
    {
        $customer = $this->customer();
        $other = User::query()->where('id', '!=', $customer->id)->where('id', '>', 0)->first();
        $this->checkedCart(customerId: (int) $customer->id, isGuest: CartService::CUSTOMER);
        $foreign = $this->address(customerId: (int) ($other?->id ?? $customer->id + 1000000), isGuest: 0, name: 'Foreign');
        $before = PaymentRequest::query()->count();

        $this->postJson(self::API_DIGITAL_URI, [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'address_id' => $foreign->id,
        ], $this->actingAsCustomer($customer))
            ->assertStatus(403)
            ->assertJsonFragment(['identical_code' => 'order_address_not_found_403']);

        $this->assertSame($before, PaymentRequest::query()->count());
    }

    public function test_a_customer_cannot_delete_a_guest_address_sharing_the_customer_id(): void
    {
        $customer = $this->customer();
        $guestAddress = $this->address(customerId: (int) $customer->id, isGuest: 1, name: 'Guest owner');

        $this->actingAs($customer, 'customer')->post(route('address-delete'), ['id' => $guestAddress->id]);

        $this->assertTrue(ShippingAddress::query()->whereKey($guestAddress->id)->exists());
    }

    public function test_a_gateway_exception_message_does_not_reach_the_api_response(): void
    {
        $customer = $this->customer();
        $this->checkedCart(customerId: (int) $customer->id, isGuest: CartService::CUSTOMER);
        $this->mock(WalletFundService::class, fn ($mock) => $mock->shouldReceive('generateCheckoutPaymentLink')->andThrow(new Exception('secret-gateway-detail')));

        $response = $this->postJson(self::API_DIGITAL_URI, [
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
        ], $this->actingAsCustomer($customer));

        $this->assertStringNotContainsString('secret-gateway-detail', (string) $response->getContent());
        $response->assertJsonFragment(['identical_code' => 'digital_payment_link_failed_403']);
    }

    private function checkedCart(int $customerId, int $isGuest): string
    {
        $product = Product::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->active()
            ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
            ->where('added_by', 'admin')
            ->where(fn ($query) => $query->whereNull('colors')->orWhere('colors', '[]'))
            ->where(fn ($query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->where('unit_price', '>', 0)
            ->where('current_stock', '>', 5)
            ->first();
        if ($product === null) {
            $this->markTestSkipped('Test database has no active in-house retail physical product.');
        }

        Cart::query()->where(['customer_id' => $customerId, 'is_guest' => $isGuest])->delete();
        $groupId = $customerId.'-identity-sec';
        Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customerId,
            'is_guest' => $isGuest,
            'cart_group_id' => $groupId,
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => 2,
            'price' => $product->unit_price,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $product->slug,
            'name' => $product->name,
            'thumbnail' => $product->thumbnail,
            'seller_id' => CartService::IN_HOUSE_CART_SELLER_ID,
            'seller_is' => 'admin',
            'shipping_cost' => 0,
            'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE,
        ]);
        DB::table('cart_shippings')->insert([
            'cart_group_id' => $groupId,
            'shipping_method_id' => $this->activeInHouseShippingMethodId(),
            'shipping_cost' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('business_settings')->updateOrInsert(['type' => 'minimum_order_amount_status'], ['value' => 0]);
        AppCache::forgetGroup(CacheGroup::SETTINGS);
        RequestMemo::flush();

        return $groupId;
    }

    private function activeInHouseShippingMethodId(): int
    {
        return (int) ShippingMethod::query()->create([
            'creator_id' => ShippingMethodService::IN_HOUSE_CREATOR_ID,
            'creator_type' => ShippingMethodService::CREATOR_ADMIN,
            'title' => 'Checkout identity shipping fixture',
            'duration' => '3 days',
            'cost' => 0,
            'status' => 1,
            'context' => BusinessModule::RETAIL,
        ])->id;
    }

    private function latestPayload(): array
    {
        return json_decode((string) PaymentRequest::query()->latest('created_at')->latest('id')->value('additional_data'), true) ?? [];
    }

    private function customer(): User
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->first();

        if ($customer === null) {
            $this->markTestSkipped('Test database has no active customer.');
        }

        return $customer;
    }

    private function address(int $customerId, int $isGuest, string $name): ShippingAddress
    {
        return ShippingAddress::query()->create([
            'customer_id' => $customerId,
            'is_guest' => $isGuest,
            'contact_person_name' => $name,
            'address_type' => 'home',
            'address' => 'Test road 1',
            'city' => 'Dhaka',
            'zip' => '1200',
            'country' => 'Bangladesh',
            'phone' => '01700000000',
        ]);
    }

    private function addressPayload(int $id, string $name): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'address_type' => 'home',
            'address' => 'Changed road',
            'city' => 'Dhaka',
            'zip' => '1200',
            'country' => 'Bangladesh',
            'phone' => '01700000000',
        ];
    }

    private function setPaymentToggle(string $type, bool $enabled): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode(['status' => $enabled ? 1 : 0])]);
        AppCache::forgetGroup(CacheGroup::SETTINGS);
        RequestMemo::flush();
    }
}
