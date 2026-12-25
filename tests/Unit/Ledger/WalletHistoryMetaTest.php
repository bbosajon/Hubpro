<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use App\Services\New\Ledger\LedgerPostingService;
use PHPUnit\Framework\TestCase;

class WalletHistoryMetaTest extends TestCase
{
    public function test_a_wallet_entry_keeps_its_type_reference_and_bonus_on_the_journal(): void
    {
        $meta = $this->service()->walletMeta(walletRow: ['transaction_id' => 'uuid-1', 'transaction_type' => 'add_fund', 'reference' => 'add_funds_to_wallet', 'admin_bonus' => '35.5']);

        $this->assertSame(['wallet_transaction_id' => 'uuid-1', 'wallet_type' => 'add_fund', 'reference' => 'add_funds_to_wallet', 'admin_bonus' => '35.5'], $meta);
    }

    public function test_empty_wallet_facts_are_left_out(): void
    {
        $meta = $this->service()->walletMeta(walletRow: ['transaction_id' => 'uuid-2', 'transaction_type' => 'add_fund_by_admin', 'reference' => null, 'admin_bonus' => 0]);

        $this->assertSame(['wallet_transaction_id' => 'uuid-2', 'wallet_type' => 'add_fund_by_admin'], $meta);
    }

    public function test_a_cash_collection_keeps_who_collected_it(): void
    {
        $meta = $this->service()->cashCollectionMeta(collection: ['transaction_id' => 'uuid-3', 'collected_by' => LedgerPostingService::OWNER_VENDOR, 'collector_id' => 7]);

        $this->assertSame(['transaction_id' => 'uuid-3', 'collected_by' => 'seller', 'collector_id' => '7'], $meta);
    }

    private function service(): LedgerPostingService
    {
        return new LedgerPostingService(journal: new Journal);
    }
}
