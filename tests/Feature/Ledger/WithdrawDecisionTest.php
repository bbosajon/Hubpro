<?php

namespace Tests\Feature\Ledger;

use App\Services\New\VendorWalletService;
use App\Services\New\WithdrawRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WithdrawDecisionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990061;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_pending_withdraw_can_be_decided_only_once(): void
    {
        $withdrawId = $this->withdrawRequest(amount: 100);
        $withdrawRequestService = app(WithdrawRequestService::class);

        $this->assertNotNull($withdrawRequestService->findPendingForDecision(id: $withdrawId));

        $withdrawRequestService->update(id: $withdrawId, data: ['approved' => WithdrawRequestService::APPROVAL_APPROVED]);

        $this->assertNull($withdrawRequestService->findPendingForDecision(id: $withdrawId));
    }

    public function test_approving_moves_the_pending_amount_to_withdrawn_once(): void
    {
        $this->wallet(pendingWithdraw: 100);
        $vendorWalletService = app(VendorWalletService::class);

        $this->assertTrue($vendorWalletService->settleWithdraw(sellerId: self::SELLER_ID, amount: 100, isApproved: true));
        $this->assertFalse($vendorWalletService->settleWithdraw(sellerId: self::SELLER_ID, amount: 100, isApproved: true));

        $wallet = DB::table('seller_wallets')->where('seller_id', self::SELLER_ID)->first();
        $this->assertSame(100.0, (float) $wallet->withdrawn);
        $this->assertSame(0.0, (float) $wallet->pending_withdraw);
    }

    public function test_denying_returns_the_pending_amount_to_earnings(): void
    {
        $this->wallet(pendingWithdraw: 60);

        $this->assertTrue(app(VendorWalletService::class)->settleWithdraw(sellerId: self::SELLER_ID, amount: 60, isApproved: false));

        $wallet = DB::table('seller_wallets')->where('seller_id', self::SELLER_ID)->first();
        $this->assertSame(60.0, (float) $wallet->total_earning);
        $this->assertSame(0.0, (float) $wallet->pending_withdraw);
    }

    private function wallet(float $pendingWithdraw): void
    {
        DB::table('seller_wallets')->insert([
            'seller_id' => self::SELLER_ID, 'total_earning' => 0, 'withdrawn' => 0, 'commission_given' => 0, 'pending_withdraw' => $pendingWithdraw,
            'delivery_charge_earned' => 0, 'collected_cash' => 0, 'total_tax_collected' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function withdrawRequest(float $amount): int
    {
        return (int) DB::table('withdraw_requests')->insertGetId([
            'seller_id' => self::SELLER_ID, 'amount' => $amount, 'approved' => WithdrawRequestService::APPROVAL_PENDING,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
