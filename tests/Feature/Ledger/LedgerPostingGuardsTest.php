<?php

namespace Tests\Feature\Ledger;

use App\Observers\Ledger\WalletTransactionLedgerObserver;
use App\Providers\LedgerObserverServiceProvider;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\WalletTransactionService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class LedgerPostingGuardsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
    }

    public function test_a_disabled_ledger_is_reported_and_still_books_wallet_moves(): void
    {
        config(['ledger.enabled' => false]);

        $this->assertSame(LedgerPostingService::RESULT_LEDGER_DISABLED, app(LedgerPostingService::class)->postWalletTransaction(walletRow: $this->adminCreditRow()));
        $this->assertNotNull(app(WalletTransactionService::class)->create(data: $this->adminCreditRow()));
    }

    public function test_a_disabled_ledger_writes_no_outbox_row(): void
    {
        config(['ledger.enabled' => false, 'ledger.live_posting' => true]);
        $outboxRowsBefore = DB::table('ledger_outbox')->count();

        (new class(app(LedgerPostingService::class)) extends WalletTransactionLedgerObserver
        {
            public function trigger(): void
            {
                $this->postLive(event: 'guard.test', sourceId: 1);
            }
        })->trigger();

        $this->assertSame($outboxRowsBefore, DB::table('ledger_outbox')->count());
    }

    public function test_a_ledger_on_another_database_refuses_posts_and_wallet_moves(): void
    {
        Log::spy();
        config([
            'database.connections.ledger_elsewhere' => [...config('database.connections.'.config('database.default')), 'database' => 'ledger_elsewhere_db'],
            'ledger.database.connection' => 'ledger_elsewhere',
        ]);

        $this->assertFalse(app(LedgerPostingService::class)->isLedgerOnAppConnection());
        $this->assertSame(LedgerPostingService::RESULT_REFUSED, app(LedgerPostingService::class)->postWalletTransaction(walletRow: $this->adminCreditRow()));
        $this->assertSame(LedgerPostingService::RESULT_REFUSED, app(LedgerPostingService::class)->postWalletTransaction(walletRow: $this->adminCreditRow()));
        $this->assertNull(app(WalletTransactionService::class)->create(data: $this->adminCreditRow()));

        Log::shouldHaveReceived('critical')->once();
    }

    public function test_another_connection_name_for_the_same_database_is_accepted(): void
    {
        config([
            'database.connections.ledger_alias' => config('database.connections.'.config('database.default')),
            'ledger.database.connection' => 'ledger_alias',
        ]);

        $this->assertTrue(app(LedgerPostingService::class)->isLedgerOnAppConnection());
    }

    public function test_boot_never_throws_for_a_separate_ledger_connection(): void
    {
        config(['ledger.database.connection' => 'ledger_elsewhere']);

        (new LedgerObserverServiceProvider($this->app))->boot();

        $this->addToAssertionCount(1);
    }

    private function adminCreditRow(): array
    {
        return [
            'id' => null,
            'user_id' => 987654,
            'transaction_id' => (string) Str::uuid(),
            'reference' => 'guard test',
            'transaction_type' => WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
            'credit' => 5,
            'debit' => 0,
            'admin_bonus' => 0,
            'balance' => 5,
            'payment_method' => null,
            'created_at' => (string) now(),
        ];
    }
}
