<?php

namespace Tests\Feature\Wallet;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Events\CustomerWalletDebitRequestedEvent;
use App\Models\User;
use App\Services\New\WalletTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Events\AuctionCommissionWalletPaymentRequestedEvent;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class AuctionWalletLedgerTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const START_BALANCE = 100;

    private const CLAIM_AMOUNT = 30;

    private const COMMISSION = 12.5;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function claimOwners(): array
    {
        return [
            'seller owner' => [OwnerType::SELLER, 7, LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, LedgerAccount::PARTY_SELLER],
            'customer owner' => [OwnerType::CUSTOMER, 8, LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, LedgerAccount::PARTY_CUSTOMER],
            'admin owner' => [OwnerType::ADMIN, 1, LedgerAccount::INHOUSE_SALES, null],
        ];
    }

    #[DataProvider('claimOwners')]
    public function test_a_wallet_claim_journal_credits_the_auction_owner(string $ownerType, int $ownerId, string $creditAccount, ?string $creditParty): void
    {
        $customer = $this->createCustomer();

        $debit = new CustomerWalletDebitRequestedEvent(
            customerId: $customer->id,
            amount: self::CLAIM_AMOUNT,
            transactionType: WalletTransactionService::TRANSACTION_TYPE_AUCTION_CLAIM_PAYMENT,
            reference: 'auction_claim_payment',
            businessModule: BusinessModule::AUCTION,
            auctionOwnerType: $ownerType,
            auctionOwnerId: $ownerId,
        );
        event($debit);

        $this->assertNotNull($debit->walletTransaction);
        $this->assertSame((float) (self::START_BALANCE - self::CLAIM_AMOUNT), (float) $customer->fresh()->wallet_balance);

        $creditLine = $this->journalLines(transactionId: (string) $debit->walletTransaction->transaction_id)->firstWhere('credit', '>', 0);

        $this->assertSame($creditAccount, $creditLine->code);
        $this->assertSame($creditParty, $creditLine->party_type);
        $this->assertSame($creditParty === null ? null : (string) $ownerId, $creditParty === null ? null : (string) $creditLine->party_id);
        $this->assertEqualsWithDelta(self::CLAIM_AMOUNT, (float) $creditLine->credit, 0.0001);
    }

    public function test_a_customer_owner_pays_the_commission_from_the_wallet(): void
    {
        $customer = $this->createCustomer();
        $auctionId = $this->commissionAuction(owner: $customer);

        $outcome = $this->payCommission(auctionId: $auctionId, owner: $customer);

        $this->assertSame(CommissionService::OUTCOME_OK, $outcome);
        $this->assertSame((float) self::START_BALANCE - self::COMMISSION, (float) $customer->fresh()->wallet_balance);
        $this->assertTrue(DB::table('auction_commission_payments')->where(['auction_product_id' => $auctionId, 'payment_method' => CommissionService::METHOD_WALLET])->exists());
        $this->assertSame(1, DB::table('wallet_transactions')->where(['user_id' => $customer->id, 'transaction_type' => WalletTransactionService::TRANSACTION_TYPE_AUCTION_COMMISSION_PAYMENT])->count());
        $this->assertSame(1, (int) DB::table('auction_products')->where('id', $auctionId)->value('admin_commission_given'));
    }

    public function test_a_customer_owner_without_enough_balance_is_refused_and_nothing_is_written(): void
    {
        $customer = $this->createCustomer(balance: 5);
        $auctionId = $this->commissionAuction(owner: $customer);

        $outcome = $this->payCommission(auctionId: $auctionId, owner: $customer);

        $this->assertSame(CommissionService::REASON_INSUFFICIENT_BALANCE, $outcome);
        $this->assertNothingWritten(customer: $customer, auctionId: $auctionId, balance: 5);
    }

    public function test_a_customer_owner_with_the_wallet_turned_off_gets_a_failed_wallet_payment(): void
    {
        $customer = $this->createCustomer();
        $auctionId = $this->commissionAuction(owner: $customer);
        $this->putAuctionSetting(type: 'wallet_status', value: 0);

        $outcome = $this->payCommission(auctionId: $auctionId, owner: $customer);

        $this->assertSame(CommissionService::REASON_WALLET_PAYMENT_FAILED, $outcome);
        $this->assertNothingWritten(customer: $customer, auctionId: $auctionId, balance: self::START_BALANCE);
    }

    private function assertNothingWritten(User $customer, int $auctionId, float $balance): void
    {
        $this->assertSame($balance, (float) $customer->fresh()->wallet_balance);
        $this->assertFalse(DB::table('auction_commission_payments')->where('auction_product_id', $auctionId)->exists());
        $this->assertSame(0, DB::table('wallet_transactions')->where('user_id', $customer->id)->count());
        $this->assertSame(0, (int) DB::table('auction_products')->where('id', $auctionId)->value('admin_commission_given'));
    }

    private function payCommission(int $auctionId, User $owner): ?string
    {
        $payment = new AuctionCommissionWalletPaymentRequestedEvent(
            auctionProductId: $auctionId,
            ownerParams: ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $owner->id],
            wallet: $owner,
        );
        event($payment);

        return $payment->outcome;
    }

    private function commissionAuction(User $owner): int
    {
        return $this->seedAuction([
            'owner_type' => OwnerType::CUSTOMER,
            'owner_id' => $owner->id,
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'admin_commission' => self::COMMISSION,
            'admin_commission_given' => 0,
            'end_time' => now()->subHour(),
        ])->id;
    }

    private function journalLines(string $transactionId)
    {
        return DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_journals.idempotency_key', 'wallet:'.$transactionId)
            ->get(['ledger_accounts.code', 'ledger_entries.party_type', 'ledger_entries.party_id', 'ledger_entries.debit', 'ledger_entries.credit']);
    }

    private function createCustomer(float $balance = self::START_BALANCE): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Auction', 'l_name' => 'Wallet', 'email' => 'auction-wallet-'.uniqid().'@example.test', 'phone' => '+88016'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'), 'wallet_balance' => $balance, 'loyalty_point' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
