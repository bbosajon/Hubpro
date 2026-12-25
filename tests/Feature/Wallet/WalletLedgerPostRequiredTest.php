<?php

namespace Tests\Feature\Wallet;

use App\Events\AddFundToWalletEvent;
use App\Events\LoyaltyPointConversionRequestedEvent;
use App\Models\Admin;
use App\Models\User;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\WalletTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WalletLedgerPostRequiredTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const START_BALANCE = 100;

    private const START_POINTS = 100;

    private const EXCHANGE_RATE = 10;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 1]);
        DB::table('business_settings')->updateOrInsert(['type' => 'loyalty_point_status'], ['value' => 1]);
        forgetWebConfig();
    }

    public function test_admin_add_fund_leaves_the_balance_when_the_journal_is_not_posted(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        $this->postWalletJournalsAs(result: LedgerPostingService::RESULT_NOTHING_TO_POST);
        $customer = $this->createCustomer();

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.wallet.add-fund'), ['customer_id' => $customer->id, 'amount' => 10, 'reference' => 'ledger check'])
            ->assertOk()
            ->assertJsonPath('errors.0.error_code', 'transaction');

        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
        Event::assertNotDispatched(AddFundToWalletEvent::class);
    }

    public function test_admin_add_fund_rolls_the_balance_back_when_the_journal_post_fails(): void
    {
        $postingService = Mockery::mock(app(LedgerPostingService::class));
        $postingService->shouldReceive('postWalletTransaction')->andThrow(new RuntimeException('ledger down'));
        $this->app->instance(LedgerPostingService::class, $postingService);
        $customer = $this->createCustomer();

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.wallet.add-fund'), ['customer_id' => $customer->id, 'amount' => 10, 'reference' => 'ledger check'])
            ->assertServerError();

        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
    }

    public function test_a_posted_admin_add_fund_still_credits_the_wallet(): void
    {
        Event::fake([AddFundToWalletEvent::class]);
        $customer = $this->createCustomer();

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.wallet.add-fund'), ['customer_id' => $customer->id, 'amount' => 10, 'reference' => 'ledger check'])
            ->assertOk()
            ->assertJsonMissingPath('errors');

        $this->assertGreaterThan((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
    }

    public function test_a_loyalty_conversion_whose_journal_is_not_posted_changes_neither_balance(): void
    {
        $this->postWalletJournalsAs(result: LedgerPostingService::RESULT_NOTHING_TO_POST);
        $customer = $this->createCustomer();
        $event = new LoyaltyPointConversionRequestedEvent(customerId: $customer->id, point: 50, exchangeRate: (float) self::EXCHANGE_RATE);

        event($event);

        $this->assertNull($event->walletTransaction);
        $this->assertSame((float) self::START_BALANCE, (float) $customer->fresh()->wallet_balance);
        $this->assertSame((float) self::START_POINTS, (float) $customer->fresh()->loyalty_point);
    }

    public function test_a_replayed_wallet_entry_is_not_booked_twice(): void
    {
        $service = app(WalletTransactionService::class);
        $entry = ['transaction_type' => WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, 'credit' => 10, 'debit' => 0, 'admin_bonus' => 0];

        $this->assertTrue($service->isEntryBooked(entry: $entry, postingResult: LedgerPostingService::RESULT_POSTED));
        $this->assertFalse($service->isEntryBooked(entry: $entry, postingResult: LedgerPostingService::RESULT_ALREADY_POSTED));
        $this->assertFalse($service->isEntryBooked(entry: $entry, postingResult: LedgerPostingService::RESULT_NOTHING_TO_POST));
        $this->assertTrue($service->isEntryBooked(entry: [...$entry, 'credit' => 0], postingResult: LedgerPostingService::RESULT_NOTHING_TO_POST));
        $this->assertTrue($service->isEntryBooked(entry: [...$entry, 'transaction_type' => WalletTransactionService::TRANSACTION_TYPE_ORDER_PLACE], postingResult: LedgerPostingService::RESULT_NOTHING_TO_POST));
    }

    private function postWalletJournalsAs(string $result): void
    {
        $postingService = Mockery::mock(app(LedgerPostingService::class));
        $postingService->shouldReceive('postWalletTransaction')->andReturn($result);
        $this->app->instance(LedgerPostingService::class, $postingService);
    }

    private function createCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Ledger', 'l_name' => 'Required', 'email' => 'ledger-required-'.uniqid().'@example.test', 'phone' => '+88017'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'),
            'wallet_balance' => self::START_BALANCE, 'loyalty_point' => self::START_POINTS,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'admin');
    }
}
