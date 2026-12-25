<?php

namespace Tests\Feature\Security;

use App\Enums\AuthErrorCode;
use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Cart;
use App\Models\GuestUser;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Services\New\CartService;
use App\Services\New\GuestUserService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class GuestIdentityTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const GUEST_ISSUE_URI = 'api/v6/get-guest-id';

    private const ADDRESS_URI = 'api/v6/customer/addresses';

    private const CART_URI = 'api/v6/customer/cart';

    private const CART_SHIPPING_METHODS_URI = 'api/v6/customer/cart/shipping-methods';

    private const SHIPPING_METHODS_URI = 'api/v6/customer/shipping-methods';

    private const CASH_ON_DELIVERY_URI = 'api/v6/customer/orders/cash-on-delivery';

    private const OFFLINE_PAYMENT_URI = 'api/v6/customer/orders/offline-payment';

    private const DIGITAL_PAYMENT_URI = 'api/v6/customer/payments/digital';

    private const MERGE_URI = 'api/v6/customer/cart/merge-guest';

    private const REFERRAL_DISCOUNT_URI = 'api/v6/customer/cart/referral-discount';

    private const WHOLESALE_MERGE_URI = 'api/v6/wholesale/customer/cart/merge-guest';

    private const ASSISTANT_URI = 'api/v6/ai/assistant/sessions';

    private const TOKEN_HEADER = 'X-Guest-Token';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        config(['app.guest_id_legacy_until' => now()->addMonth()->toDateString()]);
        $this->setGuestCheckout(enabled: true);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_the_guest_endpoint_issues_a_token_and_stores_only_its_hash(): void
    {
        $body = $this->getJson(self::GUEST_ISSUE_URI)->assertOk()->json('content');

        $this->assertNotEmpty($body['guest_token']);
        $this->assertSame(43, strlen($body['guest_token']));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $body['guest_token']);

        $guest = GuestUser::query()->findOrFail($body['guest_id']);

        $this->assertSame(hash('sha256', $body['guest_token']), $guest->token_hash);
        $this->assertNotSame($body['guest_token'], $guest->token_hash);

        $second = $this->getJson(self::GUEST_ISSUE_URI)->assertOk()->json('content');

        $this->assertNotSame($body['guest_token'], $second['guest_token']);
    }

    public function test_the_guest_endpoint_allows_ten_issues_a_minute_per_ip_and_answers_the_eleventh_with_429(): void
    {
        $guestCount = GuestUser::query()->count();

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->getJson(self::GUEST_ISSUE_URI)->assertOk();
        }

        $this->getJson(self::GUEST_ISSUE_URI)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertJsonPath('identical_code', 'too_many_requests_429')
            ->assertJsonPath('errors.0.error_code', AuthErrorCode::TOO_MANY_REQUESTS)
            ->assertJsonPath('message', translate('Too many attempts. Please try again later'));

        $this->assertSame($guestCount + 10, GuestUser::query()->count());

        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])->getJson(self::GUEST_ISSUE_URI)->assertOk();
    }

    public function test_a_guest_with_its_token_is_accepted(): void
    {
        $guest = $this->issueGuest();

        $this->getJson(self::ADDRESS_URI.'?guest_id='.$guest['id'], [self::TOKEN_HEADER => $guest['token']])->assertOk();
        $this->getJson(self::CART_URI, [self::TOKEN_HEADER => $guest['token']])->assertOk();
    }

    public function test_a_guest_token_alone_lists_only_that_guests_addresses(): void
    {
        $guest = $this->issueGuest();
        $other = $this->issueGuest();
        $ownAddressId = $this->insertGuestAddress(guestId: $guest['id'], contactPersonName: 'Token owner');
        $otherAddressId = $this->insertGuestAddress(guestId: $other['id'], contactPersonName: 'Other guest');

        $addressIds = $this->getJson(self::ADDRESS_URI, [self::TOKEN_HEADER => $guest['token']])
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data.*.id');

        $this->assertContains($ownAddressId, $addressIds);
        $this->assertNotContains($otherAddressId, $addressIds);
    }

    public function test_the_referral_discount_ignores_a_guest_token_and_answers_a_signed_in_customer(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'registered customer');
        $guest = $this->issueGuest();
        $uri = self::REFERRAL_DISCOUNT_URI.'?coupon_discount=0';

        $this->getJson($uri, [self::TOKEN_HEADER => $guest['token']])
            ->assertUnauthorized()
            ->assertJsonPath('identical_code', 'unauthorized_401')
            ->assertJsonPath('errors.0.error_code', AuthErrorCode::UNAUTHENTICATED);

        $this->getJson($uri.'&guest_id='.$guest['id'], [self::TOKEN_HEADER => $guest['token']])
            ->assertUnauthorized()
            ->assertJsonPath('identical_code', 'unauthorized_401');

        $this->getJson($uri, $this->actingAsCustomer($customer))
            ->assertOk()
            ->assertJsonStructure(['content' => ['data' => ['amount']]]);
    }

    public function test_a_guest_id_with_a_wrong_or_other_guests_token_is_refused(): void
    {
        $victim = $this->issueGuest();
        $attacker = $this->issueGuest();

        $this->getJson(self::ADDRESS_URI.'?guest_id='.$victim['id'], [self::TOKEN_HEADER => $attacker['token']])
            ->assertUnauthorized()
            ->assertJsonPath('identical_code', 'guest_identity_invalid_401');

        $this->getJson(self::ADDRESS_URI.'?guest_id='.$victim['id'], [self::TOKEN_HEADER => 'not-a-real-token'])
            ->assertUnauthorized()
            ->assertJsonPath('identical_code', 'guest_identity_invalid_401');

        $this->getJson(self::CART_URI, [self::TOKEN_HEADER => 'not-a-real-token'])->assertUnauthorized();
    }

    public function test_a_bare_guest_id_is_refused_for_a_guest_that_was_issued_a_token(): void
    {
        $victim = $this->issueGuest();

        $this->getJson(self::ADDRESS_URI.'?guest_id='.$victim['id'])->assertUnauthorized();
        $this->getJson(self::CART_URI.'?guest_id='.$victim['id'])->assertUnauthorized();
    }

    public function test_an_unissued_guest_id_cannot_be_recreated_by_a_token_caller(): void
    {
        $nextId = (int) GuestUser::query()->max('id') + 500;

        $this->getJson(self::ADDRESS_URI.'?guest_id='.$nextId, [self::TOKEN_HEADER => 'forged'])->assertUnauthorized();

        $this->assertNull(GuestUser::query()->find($nextId));
    }

    public function test_a_legacy_guest_id_works_inside_the_window_and_is_logged(): void
    {
        $legacy = $this->legacyGuest();

        Log::spy();

        $this->getJson(self::CART_URI.'?guest_id='.$legacy->id)->assertOk();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $context === ['guest_id' => $legacy->id])->once();
    }

    public function test_a_legacy_guest_id_is_refused_after_the_window(): void
    {
        $legacy = $this->legacyGuest();

        config(['app.guest_id_legacy_until' => now()->subDay()->toDateString()]);

        $this->getJson(self::CART_URI.'?guest_id='.$legacy->id)
            ->assertUnauthorized()
            ->assertJsonPath('identical_code', 'guest_identity_invalid_401');
    }

    public function test_the_token_still_works_after_the_window(): void
    {
        $guest = $this->issueGuest();

        config(['app.guest_id_legacy_until' => now()->subDay()->toDateString()]);

        $this->getJson(self::ADDRESS_URI.'?guest_id='.$guest['id'], [self::TOKEN_HEADER => $guest['token']])->assertOk();
    }

    public function test_a_guest_keeps_cart_shipping_and_address_access_while_guest_checkout_is_off(): void
    {
        $guest = $this->issueGuest();
        $legacy = $this->legacyGuest();
        $headers = [self::TOKEN_HEADER => $guest['token']];

        $this->setGuestCheckout(enabled: false);

        $this->getJson(self::CART_URI.'?guest_id='.$guest['id'], $headers)->assertOk();
        $this->getJson(self::CART_URI.'?guest_id='.$legacy->id)->assertOk();
        $this->getJson(self::CART_SHIPPING_METHODS_URI.'?guest_id='.$guest['id'], $headers)->assertOk();
        $this->getJson(self::SHIPPING_METHODS_URI.'?seller_id=1&seller_is=admin&guest_id='.$guest['id'], $headers)->assertOk();
        $this->getJson(self::ADDRESS_URI.'?guest_id='.$guest['id'], $headers)->assertOk();
    }

    public function test_a_guest_cannot_place_an_order_while_guest_checkout_is_off(): void
    {
        $guest = $this->issueGuest();
        $headers = [self::TOKEN_HEADER => $guest['token']];

        $this->setGuestCheckout(enabled: false);

        $placements = [
            self::CASH_ON_DELIVERY_URI => ['guest_id' => $guest['id']],
            self::OFFLINE_PAYMENT_URI => ['guest_id' => $guest['id']],
            self::DIGITAL_PAYMENT_URI => ['guest_id' => $guest['id'], 'payment_method' => 'ssl_commerz', 'payment_platform' => 'app'],
        ];

        foreach ($placements as $uri => $body) {
            $this->postJson($uri, $body, $headers)
                ->assertForbidden()
                ->assertJsonPath('identical_code', 'guest_checkout_disabled_403');
        }

        $this->assertFalse(DB::table('orders')->where(['customer_id' => $guest['id'], 'is_guest' => 1])->exists());
    }

    public function test_a_signed_in_customer_is_unaffected_by_guest_checkout_being_off(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'registered customer');

        $this->setGuestCheckout(enabled: false);

        $this->getJson(self::ADDRESS_URI, $this->actingAsCustomer($customer))->assertOk();
    }

    public function test_the_resolver_compares_the_id_to_the_token_owner(): void
    {
        $service = app(GuestUserService::class);
        $victim = $this->issueGuest();
        $attacker = $this->issueGuest();

        $this->assertSame($attacker['id'], $service->resolveIdentity(guestId: (string) $attacker['id'], token: $attacker['token'])['guest']->id);
        $this->assertSame(GuestUserService::REASON_INVALID, $service->resolveIdentity(guestId: (string) $victim['id'], token: $attacker['token'])['reason']);
        $this->assertSame($attacker['id'], $service->resolveIdentity(guestId: null, token: $attacker['token'])['guest']->id);
        $this->assertSame(['guest' => null, 'reason' => null], $service->resolveIdentity(guestId: null, token: null));
    }

    public function test_merging_a_guest_cart_requires_the_guest_token(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'registered customer');
        $victim = $this->issueGuest();
        $cartId = $this->insertGuestCart(guestId: $victim['id']);

        foreach ([self::MERGE_URI, self::WHOLESALE_MERGE_URI] as $uri) {
            $this->postJson($uri, ['cart_guest_id' => $victim['id']], $this->actingAsCustomer($customer))->assertUnauthorized();
            $this->postJson($uri, ['cart_guest_id' => $victim['id']], $this->actingAsCustomer($customer) + [self::TOKEN_HEADER => $this->issueGuest()['token']])->assertUnauthorized();
        }

        $this->assertDatabaseHas('carts', ['id' => $cartId, 'customer_id' => $victim['id'], 'is_guest' => 1]);
    }

    public function test_merging_a_guest_cart_with_the_token_moves_it(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'registered customer');
        $guest = $this->issueGuest();
        $cartId = $this->insertGuestCart(guestId: $guest['id']);

        $this->postJson(self::MERGE_URI, ['cart_guest_id' => $guest['id']], $this->actingAsCustomer($customer) + [self::TOKEN_HEADER => $guest['token']])->assertOk();

        $this->assertDatabaseMissing('carts', ['id' => $cartId, 'customer_id' => $guest['id'], 'is_guest' => 1]);
    }

    public function test_another_guests_assistant_session_cannot_be_read_or_started_without_proof(): void
    {
        $victim = $this->issueGuest();
        $attacker = $this->issueGuest();

        $session = $this->postJson(self::ASSISTANT_URI, ['guest_id' => (string) $victim['id']], [self::TOKEN_HEADER => $victim['token']])
            ->assertCreated()
            ->json('content.session');

        $this->getJson(self::ASSISTANT_URI.'/'.$session['id'].'?guest_id='.$victim['id'], [self::TOKEN_HEADER => $victim['token']])->assertOk();
        $this->getJson(self::ASSISTANT_URI.'/'.$session['id'].'?guest_id='.$victim['id'], [self::TOKEN_HEADER => $attacker['token']])->assertNotFound();
        $this->getJson(self::ASSISTANT_URI.'/'.$session['id'].'?guest_id='.$victim['id'])->assertNotFound();
        $this->deleteJson(self::ASSISTANT_URI.'/'.$session['id'].'?guest_id='.$victim['id'])->assertNotFound();
        $this->postJson(self::ASSISTANT_URI, ['guest_id' => (string) $victim['id']])->assertUnauthorized();

        $this->assertDatabaseHas('ai_chat_sessions', ['id' => $session['id']]);
    }

    public function test_a_legacy_guest_id_is_refused_on_every_write_and_personal_data_endpoint(): void
    {
        $legacy = $this->legacyGuest();
        $id = $legacy->id;
        $cartId = $this->insertGuestCart(guestId: $id);
        $addressId = DB::table('shipping_addresses')->insertGetId([
            'customer_id' => $id,
            'is_guest' => 1,
            'contact_person_name' => 'Legacy owner',
            'address_type' => 'home',
            'address' => 'Road 1',
            'city' => 'Dhaka',
            'zip' => '1200',
            'country' => 'Bangladesh',
            'phone' => '01700000000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $requests = [
            ['GET', self::ADDRESS_URI.'?guest_id='.$id, []],
            ['PUT', self::ADDRESS_URI.'/'.$addressId, $this->addressPayload() + ['guest_id' => $id]],
            ['DELETE', self::ADDRESS_URI.'/'.$addressId.'?guest_id='.$id, []],
            ['POST', self::CART_URI.'/items', ['guest_id' => $id, 'id' => 1, 'quantity' => 1]],
            ['PUT', self::CART_URI.'/items/'.$cartId, ['guest_id' => $id, 'quantity' => 5]],
            ['DELETE', self::CART_URI.'/items/'.$cartId, ['guest_id' => $id]],
            ['GET', 'api/v6/customer/orders/1/invoice?guest_id='.$id, []],
            ['GET', 'api/v6/customer/orders/1?guest_id='.$id, []],
            ['PUT', 'api/v6/customer/orders/1/cancel', ['guest_id' => $id]],
            ['POST', 'api/v6/customer/orders/cash-on-delivery', ['guest_id' => $id]],
            ['PUT', 'api/v6/customer/device-token', ['guest_id' => $id, 'cm_firebase_token' => 'legacy-token']],
        ];

        foreach ($requests as [$method, $uri, $payload]) {
            $response = $this->json($method, $uri, $payload);

            $this->assertSame(401, $response->getStatusCode(), $method.' '.$uri);
            $this->assertSame('guest_identity_invalid_401', $response->json('identical_code'), $method.' '.$uri);
        }

        $this->assertDatabaseHas('carts', ['id' => $cartId, 'quantity' => 1]);
        $this->assertDatabaseHas('shipping_addresses', ['id' => $addressId, 'contact_person_name' => 'Legacy owner']);
        $this->assertNull(GuestUser::query()->find($id)->fcm_token);
    }

    public function test_a_legacy_guest_id_passes_on_the_read_only_endpoints_that_return_no_personal_data(): void
    {
        $legacy = $this->legacyGuest();
        $this->insertGuestCart(guestId: $legacy->id);

        $this->getJson(self::CART_URI.'?guest_id='.$legacy->id)->assertOk();
        $this->getJson('api/v6/customer/cart/shipping-type?guest_id='.$legacy->id.'&seller_id=1&seller_is=admin')->assertOk();
        $this->getJson('api/v6/customer/cart/shipping-methods?guest_id='.$legacy->id)->assertOk();
    }

    public function test_a_legacy_guest_id_that_was_never_issued_is_not_recreated(): void
    {
        $unissued = (int) GuestUser::query()->max('id') + 5;

        $this->getJson(self::CART_URI.'?guest_id='.$unissued)->assertUnauthorized();

        $this->assertNull(GuestUser::query()->find($unissued));
    }

    public function test_a_guest_id_with_trailing_characters_cannot_drive_another_guests_cart_through_the_assistant(): void
    {
        $victim = $this->legacyGuest();
        $attacker = $this->issueGuest();
        $cartId = $this->insertGuestCart(guestId: $victim->id);
        $forgedId = $victim->id.'abc';
        $sessionCount = DB::table('ai_chat_sessions')->count();

        $this->postJson(self::ASSISTANT_URI, ['guest_id' => $forgedId])->assertUnauthorized();
        $this->postJson(self::ASSISTANT_URI, ['guest_id' => $forgedId], [self::TOKEN_HEADER => $attacker['token']])->assertUnauthorized();

        $this->assertSame($sessionCount, DB::table('ai_chat_sessions')->count());
        $this->assertDatabaseHas('carts', ['id' => $cartId, 'customer_id' => $victim->id]);
    }

    public function test_the_assistant_still_accepts_an_opaque_uuid_guest_id(): void
    {
        $uuid = (string) Str::uuid();

        $this->postJson(self::ASSISTANT_URI, ['guest_id' => $uuid])
            ->assertCreated()
            ->assertJsonPath('content.guest_id', $uuid);
    }

    public function test_a_token_guest_completes_add_to_cart_an_order_and_the_invoice(): void
    {
        $this->requireCashOnDelivery();
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->active()
                ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
                ->where('added_by', 'admin')
                ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->where('minimum_order_qty', '>', 0)
                ->whereColumn('current_stock', '>=', 'minimum_order_qty')
                ->where('unit_price', '>', 0)
                ->whereRaw('current_stock * unit_price >= ?', [5000])
                ->first(),
            'active in-house retail physical product without variations',
        );
        $quantity = max((int) $product->minimum_order_qty, (int) ceil(2000 / (float) $product->unit_price));
        $guest = $this->issueGuest();
        $headers = [self::TOKEN_HEADER => $guest['token']];
        $query = ['guest_id' => $guest['id']];

        $this->postJson(self::CART_URI.'/items', $query + ['id' => $product->id, 'quantity' => $quantity], $headers)->assertOk();
        $cartGroupId = Cart::query()->where(['customer_id' => $guest['id'], 'is_guest' => 1])->value('cart_group_id');
        $this->assertNotNull($cartGroupId);

        $shippingMethod = ShippingMethod::query()->where(['status' => 1, 'context' => BusinessModule::RETAIL, 'creator_type' => 'admin'])->first();

        if ($shippingMethod !== null) {
            $this->putJson('api/v6/customer/cart/shipping-methods', $query + ['cart_group_id' => $cartGroupId, 'id' => $shippingMethod->id], $headers);
        }

        $addressId = $this->postJson(self::ADDRESS_URI, $query + $this->addressPayload(), $headers)->assertCreated()->json('content.data.id');

        $orderIds = $this->postJson('api/v6/customer/orders/cash-on-delivery', $query + [
            'address_id' => $addressId,
            'billing_address_id' => $addressId,
        ], $headers)->assertOk()->json('content.data.order_ids');

        $this->assertNotEmpty($orderIds);
        $this->assertDatabaseHas('orders', ['id' => $orderIds[0], 'customer_id' => $guest['id'], 'is_guest' => 1]);

        $this->defineThemeViewNames();

        $this->getJson('api/v6/customer/orders/'.$orderIds[0].'/invoice?guest_id='.$guest['id'], $headers)->assertOk();
        $this->getJson('api/v6/customer/orders/'.$orderIds[0].'/invoice?guest_id='.$guest['id'])->assertUnauthorized();
    }

    public function test_the_web_assistant_ignores_a_numeric_guest_id_that_is_not_the_session_guest(): void
    {
        $victim = $this->issueGuest();

        $session = $this->postJson(self::ASSISTANT_URI, ['guest_id' => (string) $victim['id']], [self::TOKEN_HEADER => $victim['token']])->json('content.session');

        $this->getJson('ai/assistant/sessions/'.$session['id'].'?guest_id='.$victim['id'])->assertNotFound();
        $this->withSession(['guest_id' => $victim['id']])->getJson('ai/assistant/sessions/'.$session['id'].'?guest_id='.$victim['id'])->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function addressPayload(): array
    {
        return [
            'contact_person_name' => 'Token guest',
            'address_type' => 'home',
            'address' => 'Road 1',
            'city' => 'Dhaka',
            'zip' => '1200',
            'country' => 'Bangladesh',
            'phone' => '01700000000',
            'latitude' => 23.8,
            'longitude' => 90.4,
            'is_billing' => 0,
        ];
    }

    private function defineThemeViewNames(): void
    {
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/'.config('app.theme').'/file_names.php'));
        }
    }

    private function requireCashOnDelivery(): void
    {
        if (! app(BusinessSettingService::class)->isPaymentMethodEnabled(setting: BusinessSettingService::CASH_ON_DELIVERY)) {
            $this->markTestSkipped('Cash on delivery is disabled on this fixture.');
        }
    }

    /**
     * @return array{id: int, token: string}
     */
    private function issueGuest(): array
    {
        $issued = app(GuestUserService::class)->issue(ipAddress: '127.0.0.1');

        return ['id' => (int) $issued['guest']->id, 'token' => $issued['token']];
    }

    private function insertGuestAddress(int $guestId, string $contactPersonName): int
    {
        return (int) DB::table('shipping_addresses')->insertGetId([
            'customer_id' => $guestId,
            'is_guest' => 1,
            'contact_person_name' => $contactPersonName,
            'address_type' => 'home',
            'address' => 'Road 1',
            'city' => 'Dhaka',
            'zip' => '1200',
            'country' => 'Bangladesh',
            'phone' => '01700000000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function legacyGuest(): GuestUser
    {
        return GuestUser::query()->create(['ip_address' => '127.0.0.1']);
    }

    private function insertGuestCart(int $guestId): int
    {
        return (int) DB::table('carts')->insertGetId([
            'business_module' => 'retail',
            'customer_id' => $guestId,
            'is_guest' => 1,
            'product_type' => 'physical',
            'quantity' => 1,
            'price' => 10,
            'discount' => 0,
            'is_checked' => 1,
            'seller_is' => 'admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function setGuestCheckout(bool $enabled): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'guest_checkout'], ['value' => $enabled ? '1' : '0']);
        AppCache::forgetGroup(CacheGroup::SETTINGS);
        RequestMemo::flush();
    }
}
