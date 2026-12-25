<?php

namespace Tests\Feature\Security;

use App\Events\LoyaltyPointConversionRequestedEvent;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Listeners\LoyaltyPointConversionListener;
use App\Models\User;
use App\Services\New\CustomerService;
use App\Services\New\WalletTransactionService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Mockery\MockInterface;
use Modules\Wholesale\app\Enums\CheckoutPaymentMethod;
use Modules\Wholesale\app\Enums\CheckoutSessionKey;
use Modules\Wholesale\app\Listeners\CheckoutOrderPlacementListener as WholesaleCheckoutOrderPlacementListener;
use Modules\Wholesale\app\Services\CartService;
use Modules\Wholesale\app\Services\OrderPlacementService as WholesaleOrderPlacementService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class WalletConcurrencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const START_BALANCE = 100;

    private const START_POINTS = 100;

    private const DEBIT_AMOUNT = 30;

    private const EXCHANGE_RATE = 10;

    private const ABSOLUTE_BALANCE_WRITE_PATTERN = "/updateWalletBalance|data:\s*\[\s*'(wallet_balance|loyalty_point)'\s*=>|->(wallet_balance|loyalty_point)\s*(=[^=>]|[+-]=)|\[\s*'(wallet_balance|loyalty_point)'\s*\]\s*(=[^=>]|[+-]=)|->(increment|decrement)\(\s*'(wallet_balance|loyalty_point)'|->(update|fill|forceFill|create|insert|updateOrInsert|updateOrCreate)\([^;]*'(wallet_balance|loyalty_point)'\s*=>/s";

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_wallet_debit_finishing_after_a_loyalty_conversion_keeps_the_converted_credit(): void
    {
        $customer = $this->createCustomer();
        $staleCustomer = app(CustomerService::class)->find(id: $customer->id);

        $this->convertPoints(customerId: $customer->id, points: 100);

        $debitEntry = app(WalletTransactionService::class)->createWalletEntry(
            customerId: $staleCustomer->id,
            currentBalance: (float) $staleCustomer->wallet_balance,
            amount: self::DEBIT_AMOUNT,
            transactionType: WalletTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            reference: 'order_place',
            isAmountInUsd: true,
        );
        app(CustomerService::class)->applyWalletTransaction(id: $staleCustomer->id, credit: (float) $debitEntry->credit, debit: (float) $debitEntry->debit, bonus: (float) $debitEntry->admin_bonus);

        $this->assertSame(
            (float) (self::START_BALANCE - self::DEBIT_AMOUNT + (self::START_POINTS / self::EXCHANGE_RATE)),
            (float) $customer->fresh()->wallet_balance,
        );
        $this->assertSame(0.0, (float) $customer->fresh()->loyalty_point);
    }

    public function test_a_loyalty_conversion_after_a_stale_wallet_debit_read_keeps_the_debit(): void
    {
        $customer = $this->createCustomer();
        $service = app(CustomerService::class);
        $staleCustomer = $service->find(id: $customer->id);
        $debitEntry = app(WalletTransactionService::class)->createWalletEntry(
            customerId: $staleCustomer->id,
            currentBalance: (float) $staleCustomer->wallet_balance,
            amount: self::DEBIT_AMOUNT,
            transactionType: WalletTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            reference: 'order_place',
            isAmountInUsd: true,
        );

        $service->applyWalletTransaction(id: $staleCustomer->id, credit: (float) $debitEntry->credit, debit: (float) $debitEntry->debit, bonus: (float) $debitEntry->admin_bonus);
        $this->convertPoints(customerId: $customer->id, points: 50);

        $this->assertSame(
            (float) (self::START_BALANCE - self::DEBIT_AMOUNT + (50 / self::EXCHANGE_RATE)),
            (float) $customer->fresh()->wallet_balance,
        );
        $this->assertSame(50.0, (float) $customer->fresh()->loyalty_point);
    }

    public function test_relative_balance_methods_ignore_a_stale_model(): void
    {
        $customer = $this->createCustomer();
        $service = app(CustomerService::class);
        $service->find(id: $customer->id);

        DB::table('users')->where('id', $customer->id)->update(['wallet_balance' => 500, 'loyalty_point' => 40]);

        $this->assertTrue($service->incrementWalletBalance(id: $customer->id, amount: 25));
        $this->assertTrue($service->decrementWalletBalance(id: $customer->id, amount: 5));
        $this->assertTrue($service->incrementLoyaltyPoint(id: $customer->id, points: 10));
        $this->assertTrue($service->decrementLoyaltyPoint(id: $customer->id, points: 20));

        $this->assertSame(520.0, (float) $customer->fresh()->wallet_balance);
        $this->assertSame(30.0, (float) $customer->fresh()->loyalty_point);
    }

    public function test_relative_methods_report_a_missing_customer(): void
    {
        $service = app(CustomerService::class);

        $this->assertFalse($service->incrementWalletBalance(id: 987654321, amount: 5));
        $this->assertFalse($service->decrementLoyaltyPoint(id: 987654321, points: 5));
    }

    public function test_a_conversion_without_enough_points_leaves_both_balances_unchanged(): void
    {
        $customer = $this->createCustomer();

        $this->convertPoints(customerId: $customer->id, points: 101);

        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertSame((float) self::START_POINTS, (float) $customer->fresh()->loyalty_point);
    }

    public function test_no_service_writes_a_computed_absolute_wallet_balance(): void
    {
        $offenders = [];

        foreach ([app_path(), base_path('Modules')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = $file->getPathname();

                if ($file->getExtension() !== 'php' || str_contains($path, '/Tests/')) {
                    continue;
                }

                if (preg_match(self::ABSOLUTE_BALANCE_WRITE_PATTERN, file_get_contents($path)) === 1) {
                    $offenders[] = $path;
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_the_absolute_write_guard_catches_every_write_shape(): void
    {
        $writes = [
            '$customer->wallet_balance = $balance - $amount;',
            '$customer->loyalty_point += $points;',
            '$customer[\'wallet_balance\'] = $balance;',
            '$query->increment(\'wallet_balance\', $amount);',
            '$customer->update([\'loyalty_point\' => $points]);',
            'User::query()->where(\'id\', $id)->update([\'f_name\' => $name, \'wallet_balance\' => $balance]);',
        ];

        foreach ($writes as $write) {
            $this->assertSame(1, preg_match(self::ABSOLUTE_BALANCE_WRITE_PATTERN, '<?php '.$write), $write);
        }

        $this->assertSame(0, preg_match(self::ABSOLUTE_BALANCE_WRITE_PATTERN, "<?php return ['wallet_balance' => (float) \$customer->wallet_balance];"));
    }

    public function test_the_customer_model_refuses_mass_assigned_balances(): void
    {
        $customer = new User(['f_name' => 'Guarded', 'wallet_balance' => 999, 'loyalty_point' => 999]);

        $this->assertSame('Guarded', $customer->f_name);
        $this->assertNull($customer->getAttributes()['wallet_balance'] ?? null);
        $this->assertNull($customer->getAttributes()['loyalty_point'] ?? null);
    }

    public function test_a_customer_with_no_stored_balance_receives_exactly_the_credit(): void
    {
        $customer = $this->createCustomer(withBalances: false);
        $service = app(CustomerService::class);

        $this->assertSame(0.0, (float) $customer->fresh()->wallet_balance);
        $this->assertTrue($service->incrementWalletBalance(id: $customer->id, amount: 7.5));
        $this->assertTrue($service->incrementLoyaltyPoint(id: $customer->id, points: 12));

        $this->assertSame(7.5, (float) $customer->fresh()->wallet_balance);
        $this->assertSame(12.0, (float) $customer->fresh()->loyalty_point);
    }

    public function test_the_balance_columns_cannot_hold_null(): void
    {
        $columns = collect(Schema::getColumns('users'))
            ->whereIn('name', ['wallet_balance', 'loyalty_point'])
            ->mapWithKeys(fn (array $column): array => [$column['name'] => $column['nullable']])
            ->sortKeys()
            ->all();

        $this->assertSame(['loyalty_point' => false, 'wallet_balance' => false], $columns);
    }

    public function test_a_wholesale_wallet_checkout_with_a_balance_spent_elsewhere_is_refused_without_placing_orders(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        $customer = $this->createCustomer();
        $staleCustomer = app(CustomerService::class)->find(id: $customer->id);
        DB::table('users')->where('id', $customer->id)->update(['wallet_balance' => 5]);

        $this->proxyMock(WholesaleOrderPlacementService::class, fn (MockInterface $placement) => $placement->shouldNotReceive('placeOrders'));
        $this->payableCartAmount(amount: 50);

        try {
            $this->placeWholesaleWalletOrder(customerId: $staleCustomer->id);
            $this->fail('The checkout should have been refused.');
        } catch (InsufficientWalletBalanceException) {
            $this->assertSame(5.0, (float) $customer->fresh()->wallet_balance);
            $this->assertSame(0, DB::table('wallet_transactions')->where('user_id', $customer->id)->count());
        }
    }

    public function test_a_wholesale_wallet_checkout_with_enough_balance_debits_it_once(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        $customer = $this->createCustomer();
        $this->proxyMock(WholesaleOrderPlacementService::class, fn (MockInterface $placement) => $placement->shouldReceive('placeOrders')->once()->andReturn(['order_ids' => [], 'order_group_id' => 'g', 'forget_session_keys' => []]));
        $this->payableCartAmount(amount: 40);

        $this->placeWholesaleWalletOrder(customerId: $customer->id);

        $this->assertSame((float) (self::START_BALANCE - 40), (float) $customer->fresh()->wallet_balance);
    }

    public function test_a_debit_larger_than_the_balance_is_refused_and_changes_nothing(): void
    {
        $customer = $this->createCustomer();
        $service = app(CustomerService::class);

        $this->assertFalse($service->decrementWalletBalance(id: $customer->id, amount: self::START_BALANCE + 0.01));
        $this->assertFalse($service->decrementLoyaltyPoint(id: $customer->id, points: self::START_POINTS + 1));

        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertSame((float) self::START_POINTS, (float) $customer->fresh()->loyalty_point);
    }

    public function test_a_debit_of_exactly_the_balance_empties_it(): void
    {
        $customer = $this->createCustomer();

        $this->assertTrue(app(CustomerService::class)->decrementWalletBalance(id: $customer->id, amount: self::START_BALANCE));

        $this->assertSame(0.0, (float) $customer->fresh()->wallet_balance);
    }

    public function test_the_second_of_two_debits_that_together_exceed_the_balance_is_refused(): void
    {
        $customer = $this->createCustomer();
        $service = app(CustomerService::class);

        $this->assertTrue($service->decrementWalletBalance(id: $customer->id, amount: 70));
        $this->assertFalse($service->decrementWalletBalance(id: $customer->id, amount: 40));

        $this->assertSame(30.0, (float) $customer->fresh()->wallet_balance);
    }

    public function test_a_refused_debit_applies_no_part_of_the_wallet_transaction(): void
    {
        $customer = $this->createCustomer();

        $this->assertFalse(app(CustomerService::class)->applyWalletTransaction(id: $customer->id, credit: 5, debit: self::START_BALANCE + 1));
        $this->assertFalse(app(CustomerService::class)->applyLoyaltyPointTransaction(id: $customer->id, credit: 5, debit: self::START_POINTS + 1));

        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertSame((float) self::START_POINTS, (float) $customer->fresh()->loyalty_point);
    }

    public function test_a_wholesale_wallet_checkout_in_multi_currency_checks_and_debits_the_usd_total(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        $customer = $this->createCustomer();
        $this->pinMultiCurrency(defaultCurrencyRate: 100);
        $this->proxyMock(WholesaleOrderPlacementService::class, fn (MockInterface $placement) => $placement->shouldReceive('placeOrders')->once()->andReturn(['order_ids' => [], 'order_group_id' => 'g', 'forget_session_keys' => []]));
        $this->payableCartAmount(amount: 40);

        $this->placeWholesaleWalletOrder(customerId: $customer->id);

        $this->assertSame((float) (self::START_BALANCE - 40), (float) $customer->fresh()->wallet_balance);
    }

    public function test_a_wholesale_wallet_checkout_in_multi_currency_is_refused_when_only_the_smaller_converted_total_is_covered(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        $customer = $this->createCustomer();
        DB::table('users')->where('id', $customer->id)->update(['wallet_balance' => 30]);
        $this->pinMultiCurrency(defaultCurrencyRate: 0.5);
        $this->proxyMock(WholesaleOrderPlacementService::class, fn (MockInterface $placement) => $placement->shouldNotReceive('placeOrders'));
        $this->payableCartAmount(amount: 40);

        try {
            $this->placeWholesaleWalletOrder(customerId: $customer->id);
            $this->fail('The checkout should have been refused.');
        } catch (InsufficientWalletBalanceException) {
            $this->assertSame(30.0, (float) $customer->fresh()->wallet_balance);
            $this->assertSame(0, DB::table('wallet_transactions')->where('user_id', $customer->id)->count());
        }
    }

    private function pinMultiCurrency(float $defaultCurrencyRate): void
    {
        DB::table('currencies')->updateOrInsert(['code' => 'USD'], ['name' => 'USD', 'symbol' => '$', 'exchange_rate' => 1, 'status' => 1]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Wallet race', 'symbol' => 'WR', 'code' => 'WRC', 'exchange_rate' => $defaultCurrencyRate, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

        foreach (['currency_model' => 'multi_currency', 'system_default_currency' => $currencyId] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        forgetWebConfig();
        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    private function proxyMock(string $class, callable $expectations): void
    {
        $proxy = Mockery::mock(app($class));
        $expectations($proxy);
        $this->app->instance($class, $proxy);
    }

    private function payableCartAmount(float $amount): void
    {
        $this->proxyMock(CartService::class, fn (MockInterface $cart) => $cart->shouldReceive('getPayableAmount')->andReturn($amount));
    }

    private function placeWholesaleWalletOrder(int $customerId): array
    {
        $method = new \ReflectionMethod(WholesaleCheckoutOrderPlacementListener::class, 'placeOrdersInTransaction');

        return $method->invoke(
            app(WholesaleCheckoutOrderPlacementListener::class),
            $customerId,
            array_fill_keys(CheckoutSessionKey::ALL, null),
            CheckoutPaymentMethod::WALLET,
            [],
        );
    }

    private function createCustomer(bool $withBalances = true): User
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 1]);
        DB::table('business_settings')->updateOrInsert(['type' => 'loyalty_point_status'], ['value' => 1]);

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Wallet', 'l_name' => 'Race', 'email' => 'wallet-race-'.uniqid().'@example.test', 'phone' => '+88019'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'),
            ...($withBalances ? ['wallet_balance' => self::START_BALANCE, 'loyalty_point' => self::START_POINTS] : []),
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function convertPoints(int $customerId, int $points): void
    {
        $event = new LoyaltyPointConversionRequestedEvent(customerId: $customerId, point: $points, exchangeRate: (float) self::EXCHANGE_RATE);

        app(LoyaltyPointConversionListener::class)->handle($event);
    }
}
