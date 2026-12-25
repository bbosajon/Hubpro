<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderDeliveredEvent;
use App\Listeners\CheckoutOrderPlacementListener;
use App\Listeners\OrderDeliveredCreditReferralBonusListener;
use App\Models\Order;
use App\Models\User;
use App\Services\New\ReferralCustomerService;
use App\Services\New\WalletTransactionService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Events\OrderDeliveredEvent as WholesaleOrderDeliveredEvent;
use Modules\Wholesale\app\Listeners\OrderDeliveredCreditReferralBonusListener as WholesaleOrderDeliveredCreditReferralBonusListener;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class ReferralBonusStoredRateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const CURRENT_EARNING_RATE = 20;

    private const SIGN_UP_EARNING_RATE = 5;

    private User $referrer;

    private User $customer;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->pinBusinessSettings(settings: ['ref_earning_status' => 1, 'ref_earning_exchange_rate' => self::CURRENT_EARNING_RATE, 'wallet_status' => 1]);
        RequestMemo::flush();

        $this->referrer = $this->createUser(referredBy: null);
        $this->customer = $this->createUser(referredBy: $this->referrer->id);
    }

    public function test_the_retail_referrer_bonus_pays_the_rate_stored_at_sign_up(): void
    {
        $this->createReferralRecord(earningAmount: self::SIGN_UP_EARNING_RATE);
        $order = $this->createDeliveredOrder(businessModule: BusinessModule::RETAIL);

        app(OrderDeliveredCreditReferralBonusListener::class)->handle(new OrderDeliveredEvent(order: $order, historyUserType: 'admin', actorId: 1, receivedBy: 'admin'));

        $this->assertReferrerEarned(amount: self::SIGN_UP_EARNING_RATE);
    }

    public function test_the_wholesale_referrer_bonus_pays_the_rate_stored_at_sign_up(): void
    {
        $this->createReferralRecord(earningAmount: self::SIGN_UP_EARNING_RATE);
        $order = $this->createDeliveredOrder(businessModule: BusinessModule::WHOLESALE);

        app(WholesaleOrderDeliveredCreditReferralBonusListener::class)->handle(new WholesaleOrderDeliveredEvent(order: $order, historyUserType: 'admin', actorId: 1, receivedBy: 'admin'));

        $this->assertReferrerEarned(amount: self::SIGN_UP_EARNING_RATE);
    }

    public function test_the_checkout_referrer_bonus_pays_the_stored_rate_once_under_the_shared_key(): void
    {
        $this->createReferralRecord(earningAmount: self::SIGN_UP_EARNING_RATE);
        $listener = app(CheckoutOrderPlacementListener::class);
        $creditReferralEarning = new ReflectionMethod($listener, 'creditReferralEarning');

        $creditReferralEarning->invoke($listener, $this->referrer->id, $this->customer->id);
        $creditReferralEarning->invoke($listener, $this->referrer->id, $this->customer->id);

        $this->assertReferrerEarned(amount: self::SIGN_UP_EARNING_RATE);
        $this->assertSame(1, DB::table('wallet_transactions')->where([
            'user_id' => $this->referrer->id,
            'transaction_id' => app(WalletTransactionService::class)->getReferralEarningTransactionId(referredCustomerId: $this->customer->id),
        ])->count());
    }

    public function test_a_customer_without_a_referral_record_earns_the_current_rate(): void
    {
        $service = app(ReferralCustomerService::class);

        $this->assertSame((float) self::CURRENT_EARNING_RATE, $service->getReferrerEarningAmount(referredCustomerId: $this->customer->id));

        $this->createReferralRecord(earningAmount: self::SIGN_UP_EARNING_RATE);

        $this->assertSame((float) self::SIGN_UP_EARNING_RATE, $service->getReferrerEarningAmount(referredCustomerId: $this->customer->id));
    }

    private function assertReferrerEarned(float $amount): void
    {
        $credited = (float) DB::table('wallet_transactions')->where(['user_id' => $this->referrer->id, 'reference' => 'earned_by_referral'])->sum('credit');

        $this->assertEqualsWithDelta($amount, $credited, 0.000001);
        $this->assertEqualsWithDelta($amount, (float) $this->referrer->fresh()->wallet_balance, 0.000001);
    }

    private function createUser(?int $referredBy): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Referral', 'l_name' => 'Rate', 'email' => 'referral-rate-'.uniqid().'@example.test', 'phone' => '+88016'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'),
            'referred_by' => $referredBy,
            'wallet_balance' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function createReferralRecord(float $earningAmount): void
    {
        DB::table('referral_customers')->insert([
            'user_id' => $this->customer->id,
            'refer_by' => $this->referrer->id,
            'ref_by_earning_amount' => $earningAmount,
            'delivered_notify' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createDeliveredOrder(string $businessModule): Order
    {
        return Order::query()->withoutGlobalScopes()->findOrFail(DB::table('orders')->insertGetId([
            'id' => (int) DB::table('orders')->max('id') + 1000,
            'customer_id' => $this->customer->id,
            'is_guest' => 0,
            'customer_type' => 'customer',
            'order_status' => 'delivered',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'order_amount' => 10,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'business_module' => $businessModule,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
