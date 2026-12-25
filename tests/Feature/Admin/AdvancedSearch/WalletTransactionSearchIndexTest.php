<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use Alimrun\Ledger\Events\JournalPosted;
use Alimrun\Ledger\Models\Journal;
use App\Models\WalletTransaction;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WalletTransactionSearchIndexTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const RECORD_TYPE = 'wallet_transactions';

    private const REFERENCE_RANK = -1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['search.driver' => 'like']);
    }

    public function test_a_posted_wallet_journal_indexes_its_customer_wallet_entries_and_its_transaction_id_finds_them(): void
    {
        $transaction = $this->requireFixture(fixture: $this->firstWalletTransaction(), description: 'customer wallet ledger entry');
        DB::table('advanced_search_records')->where('record_type', self::RECORD_TYPE)->where('record_id', $transaction->id)->delete();
        $journalId = (int) DB::table('ledger_entries')->where('id', $transaction->id)->value('journal_id');

        event(new JournalPosted(Journal::query()->findOrFail($journalId)));

        $record = DB::table('advanced_search_records')->where('record_type', self::RECORD_TYPE)->where('record_id', $transaction->id)->first();
        $candidates = app(AdvancedSearchRecordService::class)->getMatchingRecords(keyword: (string) $transaction->transaction_id, recordTypes: [self::RECORD_TYPE]);

        $this->assertNotNull($record);
        $this->assertSame(mb_strtolower((string) $transaction->transaction_id), $record->title);
        $this->assertNull($record->seller_id);
        $this->assertSame(self::REFERENCE_RANK, collect($candidates)->firstWhere('record_id', $transaction->id)['title_rank'] ?? null);
    }

    public function test_the_index_reader_walks_the_customer_wallet_ledger_and_narrows_to_one_customer(): void
    {
        $transaction = $this->requireFixture(fixture: $this->firstWalletTransaction(), description: 'customer wallet ledger entry');
        $userIds = [];

        app(WalletTransactionService::class)->eachChunkById(
            chunkSize: 100,
            callback: function (Collection $transactions) use (&$userIds): void {
                array_push($userIds, ...$transactions->pluck('user_id')->all());
            },
            filters: ['user_id' => $transaction->user_id],
        );

        $this->assertNotEmpty($userIds);
        $this->assertSame([(int) $transaction->user_id], array_values(array_unique($userIds)));
    }

    private function firstWalletTransaction(): ?WalletTransaction
    {
        $transaction = null;

        app(WalletTransactionService::class)->eachChunkById(chunkSize: 100, callback: function (Collection $transactions) use (&$transaction): bool {
            $transaction = $transactions->first(fn (WalletTransaction $row): bool => (string) $row->transaction_id !== '');

            return $transaction === null;
        });

        return $transaction;
    }
}
