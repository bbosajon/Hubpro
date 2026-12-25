<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use Alimrun\Ledger\Models\Journal;
use App\Enums\LedgerAccount;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\WalletTransactionService;
use App\Utils\RequestMemo;
use ArrayObject;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletTransactionSearchIndexScopeTest extends TestCase
{
    use DatabaseTransactions;

    private const RECORD_TYPE = 'wallet_transactions';

    private const SELLER_ID = 990071;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        config(['ledger.enabled' => true, 'search.driver' => 'like']);
    }

    public function test_a_journal_without_a_customer_wallet_line_never_reads_the_wallet_ledger(): void
    {
        $collectionId = 'scope-test-'.Str::uuid();
        $queries = $this->captureQueries();

        $result = app(LedgerPostingService::class)->postVendorCashCollected(collection: [
            'id' => $collectionId,
            'amount' => 25,
            'seller_id' => self::SELLER_ID,
            'collected_at' => (string) now(),
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
        $this->assertNotNull(Journal::query()->where('idempotency_key', 'vendor_cash:'.$collectionId)->first());
        $this->assertSame([], array_values(array_filter($queries->getArrayCopy(), fn (string $sql): bool => str_contains($sql, 'journal_bonuses'))));
    }

    public function test_a_posted_customer_wallet_credit_indexes_exactly_its_wallet_entry(): void
    {
        $customerId = $this->createCustomer();
        $transactionId = (string) Str::uuid();

        $result = app(LedgerPostingService::class)->postWalletTransaction(walletRow: [
            'id' => null,
            'user_id' => $customerId,
            'transaction_id' => $transactionId,
            'reference' => 'scope test',
            'transaction_type' => WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN,
            'credit' => 5,
            'debit' => 0,
            'admin_bonus' => 0,
            'balance' => 5,
            'payment_method' => null,
            'created_at' => (string) now(),
        ]);

        $journal = Journal::query()->where('idempotency_key', app(LedgerPostingService::class)->walletTransactionKey(transactionId: $transactionId))->firstOrFail();
        $walletEntryIds = $journal->entries()
            ->where('party_type', LedgerAccount::PARTY_CUSTOMER)
            ->whereHas('account', fn ($account) => $account->where('code', LedgerAccount::CUSTOMER_WALLET))
            ->pluck('id')
            ->all();
        $indexedIds = DB::table('advanced_search_records')
            ->where('record_type', self::RECORD_TYPE)
            ->whereIn('record_id', $journal->entries()->pluck('id')->all())
            ->pluck('record_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
        $this->assertCount(1, $walletEntryIds);
        $this->assertSame([(int) $walletEntryIds[0]], $indexedIds);
    }

    private function createCustomer(): int
    {
        return (int) DB::table('users')->insertGetId([
            'name' => 'Wallet index customer', 'f_name' => 'Wallet', 'l_name' => 'Customer', 'email' => 'wallet-index-'.Str::lower(Str::random(10)).'@example.com',
            'phone' => '01'.random_int(100000000, 999999999), 'password' => bcrypt(Str::random(16)), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function captureQueries(): ArrayObject
    {
        $queries = new ArrayObject;

        DB::listen(function (QueryExecuted $query) use ($queries): void {
            $queries->append($query->sql);
        });

        return $queries;
    }
}
