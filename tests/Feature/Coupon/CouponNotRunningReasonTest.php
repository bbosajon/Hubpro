<?php

namespace Tests\Feature\Coupon;

use App\Builder\CouponProvider;
use App\Enums\BusinessModule;
use App\Models\User;
use App\Services\New\CouponService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Modules\Wholesale\app\Services\CouponService as WholesaleCouponService;
use Modules\Wholesale\app\Utils\CheckoutViewSections;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CouponNotRunningReasonTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private bool $validatedKeyPermissions;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        $this->validatedKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatedKeyPermissions;

        parent::tearDown();
    }

    public function test_an_active_coupon_past_its_expiry_date_is_reported_as_expired(): void
    {
        $code = $this->insertCoupon(startDate: now()->subDays(10), expireDate: now()->subDay());

        $this->assertSame(CouponService::REASON_COUPON_EXPIRED, $this->cartRejectionReason(code: $code));
    }

    public function test_an_active_coupon_before_its_start_date_is_reported_as_not_started(): void
    {
        $code = $this->insertCoupon(startDate: now()->addDay(), expireDate: now()->addDays(10));

        $this->assertSame(CouponService::REASON_COUPON_NOT_STARTED, $this->cartRejectionReason(code: $code));
    }

    public function test_an_unknown_or_turned_off_coupon_still_reads_as_not_found(): void
    {
        $turnedOffExpiredCode = $this->insertCoupon(startDate: now()->subDays(10), expireDate: now()->subDay(), status: 0);

        $this->assertSame(CouponService::REASON_COUPON_NOT_FOUND, $this->cartRejectionReason(code: 'NOPE'.Str::upper(Str::random(10))));
        $this->assertSame(CouponService::REASON_COUPON_NOT_FOUND, $this->cartRejectionReason(code: $turnedOffExpiredCode));
        $this->assertSame(CouponService::REASON_COUPON_NOT_FOUND, $this->cartRejectionReason(code: ''));
    }

    public function test_a_coupon_expiring_today_is_still_running(): void
    {
        $code = $this->insertCoupon(startDate: now()->subDays(10), expireDate: now());

        $this->assertSame(CouponService::REASON_CART_EMPTY, $this->cartRejectionReason(code: $code));
    }

    public function test_a_wholesale_coupon_is_reported_as_expired_only_by_the_wholesale_service(): void
    {
        $code = $this->insertCoupon(startDate: now()->subDays(10), expireDate: now()->subDay(), businessModule: BusinessModule::WHOLESALE);

        $this->assertSame(WholesaleCouponService::REASON_COUPON_EXPIRED, app(WholesaleCouponService::class)->getNotRunningReason(code: $code));
        $this->assertSame(CouponService::REASON_COUPON_NOT_FOUND, app(CouponService::class)->getNotRunningReason(code: $code));
    }

    public function test_the_storefront_apply_toast_says_the_coupon_has_expired(): void
    {
        $expiredCode = $this->insertCoupon(startDate: now()->subDays(10), expireDate: now()->subDay());
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->postJson(route('coupon.apply'), ['code' => $expiredCode], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJson(['status' => 0, 'messages' => 'This coupon has expired']);

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->postJson(route('coupon.apply'), ['code' => 'NOPE'.Str::upper(Str::random(10))], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJson(['status' => 0, 'messages' => 'Invalid coupon']);
    }

    public function test_the_v6_discount_endpoint_answers_coupon_expired(): void
    {
        $expiredCode = $this->insertCoupon(startDate: now()->subDays(10), expireDate: now()->subDay());
        $notStartedCode = $this->insertCoupon(startDate: now()->addDay(), expireDate: now()->addDays(10));
        Passport::actingAs($this->customer(), [], 'api');

        $this->getJson('api/v6/customer/coupons/discount?code='.$expiredCode, ['lang' => 'en'])
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'coupon_expired_422')
            ->assertJsonPath('message', 'This coupon has expired');

        $this->getJson('api/v6/customer/coupons/discount?code='.$notStartedCode, ['lang' => 'en'])
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'coupon_not_started_422');

        $this->getJson('api/v6/customer/coupons/discount?code=NOPE'.Str::upper(Str::random(10)), ['lang' => 'en'])
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'coupon_code_invalid_422')
            ->assertJsonPath('message', 'Invalid coupon');
    }

    public function test_the_wholesale_checkout_and_builder_word_an_expired_coupon(): void
    {
        app()->setLocale('en');
        session(['local' => 'en']);
        $expiredCode = $this->insertCoupon(startDate: now()->subDays(10), expireDate: now()->subDay());

        $this->assertSame('This coupon has expired', CheckoutViewSections::formatCouponRejectionMessage(reason: CouponService::REASON_COUPON_EXPIRED));
        $this->assertSame('Invalid coupon', CheckoutViewSections::formatCouponRejectionMessage(reason: CouponService::REASON_COUPON_NOT_FOUND));

        $result = app(CouponProvider::class)->validate(code: $expiredCode, customerId: $this->customer()->id, scope: null, cartTotal: 100);

        $this->assertFalse($result['ok']);
        $this->assertSame('This coupon has expired', $result['error']);
    }

    private function cartRejectionReason(string $code): ?string
    {
        return app(CouponService::class)->calculateCartCouponDiscount(
            couponCode: $code,
            customerId: 1,
            customerCouponOrderGroupCount: 0,
            customerOrderCount: 0,
            cartItems: [],
        )['reason'];
    }

    private function insertCoupon(mixed $startDate, mixed $expireDate, int $status = 1, string $businessModule = BusinessModule::RETAIL): string
    {
        $code = 'NR'.Str::upper(Str::random(10));

        DB::table('coupons')->insert([
            'added_by' => 'admin',
            'business_module' => $businessModule,
            'coupon_type' => CouponService::TYPE_DISCOUNT_ON_PURCHASE,
            'coupon_bearer' => CouponService::BEARER_INHOUSE,
            'seller_id' => CouponService::VENDOR_ALL,
            'customer_id' => CouponService::CUSTOMER_ALL,
            'title' => 'Not running reason test',
            'code' => $code,
            'start_date' => $startDate->toDateString(),
            'expire_date' => $expireDate->toDateString(),
            'min_purchase' => 0,
            'max_discount' => 10,
            'discount' => 10,
            'discount_type' => CouponService::DISCOUNT_TYPE_AMOUNT,
            'status' => $status,
            'limit' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $code;
    }

    private function customer(): User
    {
        return User::create([
            'name' => 'Coupon Reason Customer',
            'email' => 'coupon-reason-'.uniqid().'@example.test',
            'phone' => '1'.random_int(100000000, 999999999),
            'password' => bcrypt('password'),
        ]);
    }
}
