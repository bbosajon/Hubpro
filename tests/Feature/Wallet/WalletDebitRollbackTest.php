<?php

namespace Tests\Feature\Wallet;

use App\Enums\BusinessModule;
use App\Events\LoyaltyPointConversionRequestedEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Listeners\LoyaltyPointConversionListener;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\PaymentRequest;
use App\Models\Product;
use App\Models\User;
use App\Services\New\CustomerService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class WalletDebitRollbackTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const START_BALANCE = 100;

    private const START_POINTS = 100;

    private const REFUND_POINTS = 40;

    private const LINE_PRICE = 40;

    private const SUPER_ADMIN_ROLE_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->rememberLanguageFiles();

        foreach (['wallet_status' => 1, 'loyalty_point_status' => 1, 'wallet_add_refund' => 1, 'refund_day_limit' => 7] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        $this->flushSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_gateway_top_up_credits_the_usd_amount_after_the_rate_changes_mid_session(): void
    {
        $customer = $this->createCustomer();
        DB::table('add_fund_bonus_categories')->update(['is_active' => 0]);
        $currencyId = $this->pinMultiCurrency(defaultCurrencyRate: 100);
        session()->put('default', 100.0);
        session()->put('usd', 1.0);
        DB::table('currencies')->where('id', $currencyId)->update(['exchange_rate' => 50]);
        $this->flushSettings();

        add_fund_to_wallet_success($this->paidTopUp(customerId: $customer->id, amount: 10));

        $this->assertSame((float) self::START_BALANCE + 10, round((float) $customer->fresh()->wallet_balance, 6));
    }

    public function test_a_loyalty_conversion_whose_point_debit_is_refused_rolls_back_the_wallet_credit(): void
    {
        $customer = $this->createCustomer();
        $this->refusePointDebits();
        $journalsBefore = DB::table('ledger_journals')->count();

        $event = new LoyaltyPointConversionRequestedEvent(customerId: $customer->id, point: 50, exchangeRate: 10.0);
        app(LoyaltyPointConversionListener::class)->handle($event);

        $this->assertNull($event->walletTransaction);
        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertSame((float) self::START_POINTS, (float) $customer->fresh()->loyalty_point);
        $this->assertSame($journalsBefore, DB::table('ledger_journals')->count());
        $this->assertSame(0, DB::table('wallet_transactions')->where('user_id', $customer->id)->count());
    }

    public static function refundModules(): array
    {
        return [
            'retail' => [BusinessModule::RETAIL],
            'wholesale' => [BusinessModule::WHOLESALE],
        ];
    }

    #[DataProvider('refundModules')]
    public function test_an_admin_refund_whose_point_reversal_is_refused_changes_nothing(string $businessModule): void
    {
        if ($businessModule === BusinessModule::WHOLESALE) {
            $this->skipUnlessWholesaleAddonPublished();
        }

        $customer = $this->createCustomer();
        $refundId = $this->createPendingRefund(customer: $customer, businessModule: $businessModule);
        $this->refusePointDebits();
        $journalsBefore = DB::table('ledger_journals')->count();

        $response = $this->actingAs($this->admin(), 'admin')->post($this->refundStatusUrl(businessModule: $businessModule), [
            'id' => $refundId,
            'refund_status' => 'refunded',
            'approved_note' => 'Approved by test',
            'payment_method' => 'customer_wallet',
            'payment_info' => 'Wallet credit',
        ]);

        $this->assertStringContainsString($this->pointRefusalMessage(businessModule: $businessModule), $this->refusalText(response: $response, businessModule: $businessModule));
        $this->assertSame('pending', DB::table('refund_requests')->where('id', $refundId)->value('status'));
        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertSame((float) self::START_POINTS, (float) $customer->fresh()->loyalty_point);
        $this->assertSame(0, DB::table('wallet_transactions')->where('user_id', $customer->id)->count());
        $this->assertSame(0, DB::table('loyalty_point_transactions')->where('user_id', $customer->id)->count());
        $this->assertSame($journalsBefore, DB::table('ledger_journals')->count());
    }

    private function pointRefusalMessage(string $businessModule): string
    {
        return $businessModule === BusinessModule::WHOLESALE
            ? translate('The customer does not have enough loyalty points to take this refund')
            : translate('Customer does not have sufficient loyalty points to take a refund for this order');
    }

    private function refusalText(TestResponse $response, string $businessModule): string
    {
        return $businessModule === BusinessModule::WHOLESALE
            ? (string) collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->implode(' ')
            : (string) $response->json('error');
    }

    private function refusePointDebits(): void
    {
        $customerService = Mockery::mock(app(CustomerService::class));
        $customerService->shouldReceive('applyLoyaltyPointTransaction')->andReturnFalse();
        $this->app->instance(CustomerService::class, $customerService);
    }

    private function refundStatusUrl(string $businessModule): string
    {
        return $businessModule === BusinessModule::WHOLESALE
            ? route('admin.wholesale.refund-section.refund.status-update')
            : route('admin.retail.refund-section.refund.refund-status-update');
    }

    private function createPendingRefund(User $customer, string $businessModule): int
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => $businessModule,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'order_type' => 'default_type',
            'order_group_id' => 'wallet-rollback-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::LINE_PRICE,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'created_at' => now(),
        ])->save();

        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product')->replicate();
        $product->forceFill([
            'business_module' => $businessModule,
            'slug' => 'wallet-rollback-'.Str::lower(Str::random(12)),
            'code' => 'WRB'.random_int(10000, 99999),
        ])->save();

        $line = new OrderDetail;
        $line->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => 1,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Wallet rollback fixture', 'product_type' => 'physical']),
            'qty' => 1,
            'price' => self::LINE_PRICE,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variation' => [],
            'delivery_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 1,
            'refund_request' => 1,
            'refund_started_at' => now(),
        ])->save();

        DB::table('order_details_rewards')->insert([
            'order_id' => $order->id,
            'order_details_id' => $line->id,
            'reward_type' => 'loyalty_point',
            'reward_amount' => self::REFUND_POINTS,
            'reward_delivered' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('refund_requests')->insertGetId([
            'order_details_id' => $line->id,
            'customer_id' => $customer->id,
            'status' => 'pending',
            'amount' => self::LINE_PRICE,
            'admin_commission_share' => 0,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'refund_reason' => 'Wallet rollback fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function paidTopUp(int $customerId, float $amount): PaymentRequest
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => (string) $customerId,
            'receiver_id' => '100',
            'payment_amount' => $amount,
            'success_hook' => 'add_fund_to_wallet_success',
            'failure_hook' => 'add_fund_to_wallet_fail',
            'transaction_id' => 'rate-drift-'.Str::lower(Str::random(16)),
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($paymentRequestId);
    }

    private function pinMultiCurrency(float $defaultCurrencyRate): int
    {
        DB::table('currencies')->updateOrInsert(['code' => 'USD'], ['name' => 'USD', 'symbol' => '$', 'exchange_rate' => 1, 'status' => 1]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Rate drift', 'symbol' => 'RD', 'code' => 'RDC', 'exchange_rate' => $defaultCurrencyRate, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

        foreach (['currency_model' => 'multi_currency', 'system_default_currency' => $currencyId] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        $this->flushSettings();

        return $currencyId;
    }

    private function flushSettings(): void
    {
        forgetWebConfig();
        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', self::SUPER_ADMIN_ROLE_ID)->orderBy('id')->first(), 'super admin');
    }

    private function createCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Wallet', 'l_name' => 'Rollback', 'email' => 'wallet-rollback-'.uniqid().'@example.test', 'phone' => '+88017'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'), 'wallet_balance' => self::START_BALANCE, 'loyalty_point' => self::START_POINTS,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
