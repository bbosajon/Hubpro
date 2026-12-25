<?php

namespace Tests\Unit\Auction;

use Modules\Auction\app\Models\AuctionBid;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Withdraw\PayoutCalculator;
use Tests\TestCase;

class PayoutCalculatorCommissionTest extends TestCase
{
    public function test_commission_already_paid_is_not_taken_again(): void
    {
        $breakdown = (new PayoutCalculator)->forAuction(auction: $this->auction(isCommissionGiven: true));

        $this->assertSame(0.0, $breakdown->commissionAmount);
        $this->assertSame(110.0, $breakdown->vendorReceivable);
    }

    public function test_unpaid_commission_is_taken_from_the_payout(): void
    {
        $breakdown = (new PayoutCalculator)->forAuction(auction: $this->auction(isCommissionGiven: false));

        $this->assertSame(15.0, $breakdown->commissionAmount);
        $this->assertSame(95.0, $breakdown->vendorReceivable);
    }

    private function auction(bool $isCommissionGiven): AuctionProduct
    {
        $auction = new AuctionProduct;
        $auction->forceFill(['shipping_fee' => 10, 'total_tax_amount' => 0, 'admin_commission' => 15, 'admin_commission_given' => $isCommissionGiven]);
        $auction->setRelation('winningBid', (new AuctionBid)->forceFill(['bid_amount' => 100]));

        return $auction;
    }
}
