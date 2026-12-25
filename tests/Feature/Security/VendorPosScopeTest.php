<?php

namespace Tests\Feature\Security;

use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorPosScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR = 1;

    private const CUSTOMERS_ENDPOINT = 'api/v6/seller/pos/customers';

    private const COUPON_CUSTOMERS_ENDPOINT = 'api/v6/seller/coupons/customers';

    private const WHOLESALE_COUPON_CUSTOMERS_ENDPOINT = 'api/v6/wholesale/seller/coupons/customers';

    private const LEAKED_FIELDS = ['wallet_balance', 'email', 'street_address', 'country', 'city', 'zip'];

    private Seller $seller;

    private int $strangerId;

    private string $strangerPhone;

    private string $strangerEmail;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 1, 'auth_token' => Str::random(50)]);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'seller_pos'], data: ['value' => 1]);
        $this->seller = Seller::query()->findOrFail(self::VENDOR);

        $suffix = Str::lower(Str::random(8));
        $this->strangerPhone = '+9'.random_int(100000000, 999999999);
        $this->strangerEmail = "stranger{$suffix}@example.test";
        $this->strangerId = (int) DB::table('users')->insertGetId([
            'f_name' => 'Zzstranger',
            'l_name' => $suffix,
            'phone' => $this->strangerPhone,
            'email' => $this->strangerEmail,
            'password' => bcrypt(Str::random(20)),
            'wallet_balance' => 777,
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_api_pos_customer_list_returns_only_customers_who_ordered_from_the_seller(): void
    {
        $response = $this->getJson(self::CUSTOMERS_ENDPOINT.'?limit=all', $this->sellerHeaders($this->seller))->assertOk();

        $ids = collect($response->json('content.data'))->pluck('id');
        $this->assertNotContains($this->strangerId, $ids->all());
        $this->assertTrue($ids->isNotEmpty());
        $this->assertSame(
            [],
            $ids->diff(DB::table('orders')->where(['seller_is' => 'seller', 'seller_id' => self::VENDOR])->pluck('customer_id'))->values()->all(),
        );
    }

    public function test_the_api_pos_customer_list_has_no_wallet_or_address_fields(): void
    {
        $row = $this->getJson(self::CUSTOMERS_ENDPOINT, $this->sellerHeaders($this->seller))->assertOk()->json('content.data.0');

        $this->assertNotNull($row);
        foreach (self::LEAKED_FIELDS as $field) {
            $this->assertArrayNotHasKey($field, $row);
        }
    }

    public function test_the_api_pos_customer_list_does_not_find_a_stranger_by_name_or_partial_phone(): void
    {
        foreach (['Zzstranger', substr($this->strangerPhone, 0, -2)] as $search) {
            $ids = collect($this->getJson(self::CUSTOMERS_ENDPOINT.'?'.http_build_query(['search' => $search]), $this->sellerHeaders($this->seller))
                ->assertOk()->json('content.data'))->pluck('id');

            $this->assertNotContains($this->strangerId, $ids->all());
        }
    }

    public function test_the_api_pos_customer_list_finds_a_new_customer_by_exact_phone_or_email_only(): void
    {
        foreach ([$this->strangerPhone, $this->strangerEmail] as $identity) {
            $rows = collect($this->getJson(self::CUSTOMERS_ENDPOINT.'?'.http_build_query(['search' => $identity]), $this->sellerHeaders($this->seller))
                ->assertOk()->json('content.data'));

            $this->assertContains($this->strangerId, $rows->pluck('id')->all());
            $this->assertArrayNotHasKey('wallet_balance', $rows->firstWhere('id', $this->strangerId));
        }
    }

    public function test_the_api_coupon_customer_list_returns_only_the_sellers_customers(): void
    {
        $ids = collect($this->getJson(self::COUPON_CUSTOMERS_ENDPOINT, $this->sellerHeaders($this->seller))
            ->assertOk()->json('content.data'))->pluck('id');

        $this->assertNotContains($this->strangerId, $ids->all());
    }

    public function test_the_wholesale_api_coupon_customer_list_returns_only_the_sellers_customers(): void
    {
        $orderedCustomerId = DB::table('orders')
            ->where(['seller_is' => 'seller', 'seller_id' => self::VENDOR, 'is_guest' => 0])
            ->whereNotNull('customer_id')
            ->value('customer_id');

        $response = $this->getJson(self::WHOLESALE_COUPON_CUSTOMERS_ENDPOINT.'?limit=all', $this->sellerHeaders($this->seller))->assertOk();
        $ids = collect($response->json('content.data'))->pluck('id')->all();

        $this->assertNotContains($this->strangerId, $ids);
        if ($orderedCustomerId !== null) {
            $this->assertContains((int) $orderedCustomerId, $ids);
        }
    }

    public function test_the_web_vendor_customer_lists_are_scoped_and_exact_lookup_works(): void
    {
        $this->actingAs($this->seller, 'seller');

        foreach ([route('vendor.retail.pos.customer-search'), route('vendor.customer.list')] as $url) {
            $this->assertNotContains($this->strangerId, collect($this->getJson($url.'?searchValue=Zzstranger')->assertOk()->json())->pluck('id')->all());
            $this->assertContains($this->strangerId, collect($this->getJson($url.'?'.http_build_query(['searchValue' => $this->strangerPhone]))->assertOk()->json())->pluck('id')->all());
        }

        $own = collect($this->getJson(route('vendor.retail.pos.customer-search'))->assertOk()->json())->pluck('id');
        $this->assertTrue($own->isNotEmpty());
    }

    public function test_the_api_pos_exact_lookup_ignores_a_deactivated_customer(): void
    {
        DB::table('users')->where('id', $this->strangerId)->update(['is_active' => 0]);

        $ids = collect($this->getJson(self::CUSTOMERS_ENDPOINT.'?'.http_build_query(['search' => $this->strangerPhone]), $this->sellerHeaders($this->seller))
            ->assertOk()->json('content.data'))->pluck('id');

        $this->assertNotContains($this->strangerId, $ids->all());
    }

    public function test_the_api_pos_customer_list_always_includes_the_walking_customer_when_asked(): void
    {
        $ids = collect($this->getJson(self::CUSTOMERS_ENDPOINT.'?include_walking_customer=1&limit=all', $this->sellerHeaders($this->seller))
            ->assertOk()->json('content.data'))->pluck('id')->all();

        $this->assertContains(0, $ids);
        $this->assertNotContains(0, collect($this->getJson(self::CUSTOMERS_ENDPOINT.'?limit=all', $this->sellerHeaders($this->seller))->assertOk()->json('content.data'))->pluck('id')->all());
    }

    public function test_the_api_pos_customer_lookup_is_rate_limited(): void
    {
        $status = 200;

        for ($attempt = 0; $attempt < 31 && $status !== 429; $attempt++) {
            $status = $this->getJson(self::CUSTOMERS_ENDPOINT.'?search=nobody', $this->sellerHeaders($this->seller))->getStatusCode();
        }

        $this->assertSame(429, $status);
    }

    public function test_the_api_coupon_customer_list_with_limit_all_does_not_fail(): void
    {
        $response = $this->getJson(self::COUPON_CUSTOMERS_ENDPOINT.'?limit=all', $this->sellerHeaders($this->seller))->assertOk();

        $this->assertNotContains($this->strangerId, collect($response->json('content.data'))->pluck('id')->all());
        $this->assertGreaterThan(0, $response->json('content.total_size'));
    }

    public function test_the_api_refuses_a_wallet_payment_with_a_422(): void
    {
        $this->postJson('api/v6/seller/pos/orders', [
            'customer_id' => 2,
            'payment_method' => 'wallet',
            'modified_cart' => [['id' => 6, 'quantity' => 1, 'price' => 10, 'discounted_price' => 10, 'discount' => 0, 'applied_tax_amount' => 0]],
        ], $this->sellerHeaders($this->seller))->assertUnprocessable()->assertJsonPath('errors.0.error_code', 'payment_method');
    }

    public function test_the_web_pos_refuses_a_wallet_payment_and_the_cart_offers_no_wallet_option(): void
    {
        $this->actingAs($this->seller, 'seller');

        $this->postJson(route('vendor.retail.pos.order-place'), ['type' => 'wallet', 'amount' => 10])
            ->assertUnprocessable()->assertJsonPath('errors.0.error_code', 'type');

        $cartView = file_get_contents(resource_path('views/vendor-views/pos/partials/_cart.blade.php'));
        $this->assertStringNotContainsString('value="wallet"', $cartView);
    }

    public function test_the_sellers_own_pos_order_details_page_renders_and_another_sellers_order_is_not_found(): void
    {
        $ownOrderId = (int) DB::table('orders')->where(['seller_is' => 'seller', 'seller_id' => self::VENDOR])->value('id');
        $otherOrderId = (int) DB::table('orders')->where('seller_is', 'seller')->where('seller_id', '!=', self::VENDOR)->value('id');
        $this->assertGreaterThan(0, $ownOrderId);
        $this->assertGreaterThan(0, $otherOrderId);

        $this->actingAs($this->seller, 'seller');

        $this->post(route('vendor.retail.pos.order-details', ['id' => $ownOrderId]))->assertOk();
        $this->post(route('vendor.retail.pos.order-details', ['id' => $otherOrderId]))->assertNotFound();
    }
}
