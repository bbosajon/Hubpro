<?php

namespace Tests\Feature\Auction;

use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class SellerAuctionClaimTaxTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    #[Test]
    public function the_seller_detail_carries_the_tax_the_winner_paid(): void
    {
        $seller = $this->seedV6Seller();
        $claimed = $this->seedAuction([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $seller['id'],
            'shop_id' => $seller['shop_id'],
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'delivery_status' => DeliveryStatus::READY_TO_DELIVERY,
            'total_tax_amount' => 3.47,
        ]);
        $unclaimed = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']]);

        $claimedData = $this->apiGet("auction/seller/products/{$claimed->id}", $this->bearer($seller['token']))->assertOk()->json('content.data');
        $unclaimedData = $this->apiGet("auction/seller/products/{$unclaimed->id}", $this->bearer($seller['token']))->assertOk()->json('content.data');

        $this->assertEqualsWithDelta(3.47, $claimedData['total_tax_amount'], 0.0001);
        $this->assertArrayHasKey('total_tax_amount', $unclaimedData);
        $this->assertNull($unclaimedData['total_tax_amount']);
    }
}
