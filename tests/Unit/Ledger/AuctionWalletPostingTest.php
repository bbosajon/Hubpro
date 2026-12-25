<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Services\New\Ledger\LedgerPostingService;
use ReflectionMethod;
use Tests\TestCase;

class AuctionWalletPostingTest extends TestCase
{
    public function test_a_claim_paid_from_the_wallet_is_owed_to_the_auction_owner(): void
    {
        $lines = $this->claimLines(owner: ['auction_owner_type' => LedgerAccount::PARTY_SELLER, 'auction_owner_id' => 5]);

        $this->assertSame(LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, $lines[1]['account']);
        $this->assertSame([LedgerAccount::PARTY_SELLER, 5], $lines[1]['party']);
    }

    public function test_a_claim_on_an_admin_auction_is_in_house_sales(): void
    {
        $lines = $this->claimLines(owner: ['auction_owner_type' => 'admin', 'auction_owner_id' => 1]);

        $this->assertSame(LedgerAccount::INHOUSE_SALES, $lines[1]['account']);
        $this->assertNull($lines[1]['party']);
    }

    public function test_a_wallet_journal_always_carries_a_business_module(): void
    {
        $service = new LedgerPostingService(journal: new Journal);

        $this->assertSame(BusinessModule::AUCTION, $service->walletSegment(walletRow: ['business_module' => null, 'transaction_type' => LedgerPostingService::WALLET_AUCTION_ENTRY_FEE]));
        $this->assertSame(BusinessModule::RETAIL, $service->walletSegment(walletRow: ['business_module' => null, 'transaction_type' => 'add_fund']));
        $this->assertSame(BusinessModule::WHOLESALE, $service->walletSegment(walletRow: ['business_module' => BusinessModule::WHOLESALE, 'transaction_type' => 'add_fund']));
    }

    private function claimLines(array $owner): array
    {
        $walletMapping = new ReflectionMethod(LedgerPostingService::class, 'walletMapping');

        return $walletMapping->invoke(new LedgerPostingService(journal: new Journal), [
            'user_id' => 9,
            'transaction_type' => LedgerPostingService::WALLET_AUCTION_CLAIM_PAYMENT,
            'credit' => 0,
            'debit' => '120',
            'admin_bonus' => 0,
            'reference' => 'auction_claim_payment',
            ...$owner,
        ])['lines'];
    }
}
