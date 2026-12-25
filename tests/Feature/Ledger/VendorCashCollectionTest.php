<?php

namespace Tests\Feature\Ledger;

use App\Services\New\VendorWalletService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorCashCollectionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990055;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_collecting_cash_lowers_what_the_vendor_holds(): void
    {
        $this->wallet(collectedCash: 500);
        $walletService = app(VendorWalletService::class);

        $this->assertTrue($walletService->deductCollectedCash(sellerId: self::SELLER_ID, amount: 200));
        $this->assertSame(300.0, $walletService->getCollectedCash(sellerId: self::SELLER_ID));
    }

    public function test_more_cash_than_the_vendor_holds_cannot_be_collected(): void
    {
        $this->wallet(collectedCash: 100);
        $walletService = app(VendorWalletService::class);

        $this->assertFalse($walletService->deductCollectedCash(sellerId: self::SELLER_ID, amount: 150));
        $this->assertSame(100.0, $walletService->getCollectedCash(sellerId: self::SELLER_ID));
    }

    public function test_cash_a_vendor_takes_from_its_deliveryman_is_added_to_what_it_holds(): void
    {
        $this->wallet(collectedCash: 100);
        $walletService = app(VendorWalletService::class);

        $walletService->addCollectedCash(sellerId: self::SELLER_ID, amount: 40);

        $this->assertSame(140.0, $walletService->getCollectedCash(sellerId: self::SELLER_ID));
    }

    public function test_collected_cash_pays_the_commission_due_first_and_moves_it_to_given(): void
    {
        $this->wallet(collectedCash: 100, commissionGiven: 4, commissionDue: 10);

        $paidCommission = app(VendorWalletService::class)->settleCommissionDueFromCollectedCash(sellerId: self::SELLER_ID, collectedAmount: 6);

        $this->assertSame(6.0, $paidCommission);
        $this->assertWallet(commissionGiven: 10, commissionDue: 4);
    }

    public function test_collecting_more_than_the_commission_due_clears_it_and_no_more(): void
    {
        $this->wallet(collectedCash: 100, commissionDue: 10);

        app(VendorWalletService::class)->settleCommissionDueFromCollectedCash(sellerId: self::SELLER_ID, collectedAmount: 100);

        $this->assertWallet(commissionGiven: 10, commissionDue: 0);
    }

    public function test_a_returned_cash_order_takes_its_commission_off_the_due(): void
    {
        $this->wallet(collectedCash: 118, commissionDue: 5);

        app(VendorWalletService::class)->applySettlementDeltas(sellerId: self::SELLER_ID, deltas: ['commission_given' => 0, 'commission_due' => 5, 'collected_cash' => 118], direction: VendorWalletService::DIRECTION_DEBIT);

        $this->assertWallet(commissionGiven: 0, commissionDue: 0);
    }

    public function test_a_returned_cash_order_whose_commission_was_already_collected_takes_it_off_given(): void
    {
        $this->wallet(collectedCash: 0, commissionGiven: 5, commissionDue: 2);

        app(VendorWalletService::class)->applySettlementDeltas(sellerId: self::SELLER_ID, deltas: ['commission_given' => 0, 'commission_due' => 5, 'collected_cash' => 0], direction: VendorWalletService::DIRECTION_DEBIT);

        $this->assertWallet(commissionGiven: 2, commissionDue: 0);
    }

    public function test_the_wallet_summary_asks_to_pay_a_retail_commission_due_before_withdraw(): void
    {
        $this->wallet(collectedCash: 118, commissionGiven: 3, commissionDue: 5);

        $summary = app(VendorWalletService::class)->getSummary(sellerId: self::SELLER_ID, auctionWallet: null);

        $this->assertSame(5.0, $summary['commissionDue']);
        $this->assertSame(0.0, $summary['auctionCommissionDue']);
        $this->assertSame(8.0, $summary['commissionTotal']);
        $this->assertFalse($summary['isWithdrawLocked']);
        $this->assertSame(VendorWalletService::ACTION_PAY_DUE, $summary['withdrawAction']);
    }

    public function test_a_withdrawable_balance_stays_locked_while_a_commission_due_is_open(): void
    {
        $this->wallet(collectedCash: 0, commissionDue: 5, totalEarning: 200);

        $summary = app(VendorWalletService::class)->getSummary(sellerId: self::SELLER_ID, auctionWallet: null);

        $this->assertSame(VendorWalletService::ACTION_PAY_DUE, $summary['withdrawAction']);
        $this->assertTrue(app(VendorWalletService::class)->hasCommissionDue(sellerId: self::SELLER_ID));
    }

    public function test_a_withdrawable_balance_without_commission_due_can_be_withdrawn(): void
    {
        $this->wallet(collectedCash: 0, totalEarning: 200);

        $summary = app(VendorWalletService::class)->getSummary(sellerId: self::SELLER_ID, auctionWallet: null);

        $this->assertSame(VendorWalletService::ACTION_WITHDRAW, $summary['withdrawAction']);
        $this->assertFalse(app(VendorWalletService::class)->hasCommissionDue(sellerId: self::SELLER_ID));
    }

    private function assertWallet(float $commissionGiven, float $commissionDue): void
    {
        $wallet = DB::table('seller_wallets')->where('seller_id', self::SELLER_ID)->first();

        $this->assertEqualsWithDelta($commissionGiven, (float) $wallet->commission_given, 0.0001);
        $this->assertEqualsWithDelta($commissionDue, (float) $wallet->commission_due, 0.0001);
    }

    private function wallet(float $collectedCash, float $commissionGiven = 0, float $commissionDue = 0, float $totalEarning = 0): void
    {
        DB::table('seller_wallets')->insert([
            'seller_id' => self::SELLER_ID, 'total_earning' => $totalEarning, 'withdrawn' => 0, 'commission_given' => $commissionGiven, 'commission_due' => $commissionDue, 'pending_withdraw' => 0,
            'delivery_charge_earned' => 0, 'collected_cash' => $collectedCash, 'total_tax_collected' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
