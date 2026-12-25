<?php

namespace Tests\Unit\Ledger;

use App\Enums\LedgerAccount;
use App\Models\WithdrawRequest;
use App\Observers\Ledger\WithdrawRequestLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\WithdrawRequestService;
use Mockery;
use Tests\TestCase;

class WithdrawPayoutPartyTest extends TestCase
{
    public function test_a_vendor_owned_deliveryman_withdraw_is_booked_to_the_deliveryman(): void
    {
        $payout = $this->recordedPayout(request: new WithdrawRequest(['seller_id' => 7, 'delivery_man_id' => 12, 'amount' => 50, 'approved' => 0]));

        $this->assertSame(LedgerAccount::PARTY_DELIVERY_MAN, $payout['party_type']);
        $this->assertSame(12, $payout['party_id']);
    }

    public function test_a_vendor_withdraw_is_booked_to_the_vendor(): void
    {
        $payout = $this->recordedPayout(request: new WithdrawRequest(['seller_id' => 7, 'delivery_man_id' => null, 'amount' => 50, 'approved' => 0]));

        $this->assertSame(LedgerAccount::PARTY_SELLER, $payout['party_type']);
        $this->assertSame(7, $payout['party_id']);
    }

    private function recordedPayout(WithdrawRequest $request): array
    {
        $captured = [];
        $ledgerPostingService = Mockery::mock(LedgerPostingService::class);
        $ledgerPostingService->shouldReceive('postPayout')->once()->andReturnUsing(function (array $payout) use (&$captured): array {
            $captured = $payout;

            return [LedgerPostingService::RESULT_POSTED];
        });

        $request->id = 1;
        (new WithdrawRequestLedgerObserver(ledgerPostingService: $ledgerPostingService, withdrawRequestService: Mockery::mock(WithdrawRequestService::class)))
            ->recordPayout(request: $request, origin: LedgerPostingService::ORIGIN_BACKFILL);

        return $captured;
    }
}
