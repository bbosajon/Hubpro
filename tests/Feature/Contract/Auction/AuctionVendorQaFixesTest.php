<?php

namespace Tests\Feature\Contract\Auction;

use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AuctionVendorQaFixesTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    #[Test]
    public function the_active_filter_lists_only_active_or_only_inactive_auctions(): void
    {
        $seller = $this->seedV6Seller();
        $active = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'status' => 1]);
        $inactive = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'status' => 0]);

        $inactiveIds = $this->listedIds($seller, 'auction_active_status=0');
        $activeIds = $this->listedIds($seller, 'auction_active_status=1');
        $allIds = $this->listedIds($seller, '');

        $this->assertSame([$inactive->id], $inactiveIds);
        $this->assertSame([$active->id], $activeIds);
        $this->assertEqualsCanonicalizing([$active->id, $inactive->id], $allIds);
    }

    #[Test]
    public function the_counts_report_pending_separately_from_rejected(): void
    {
        $seller = $this->seedV6Seller();
        foreach ([ApprovalStatus::PENDING, ApprovalStatus::PENDING, ApprovalStatus::PENDING, ApprovalStatus::REJECTED] as $approval) {
            $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'approval_status' => $approval]);
        }

        $counts = $this->apiGet('auction/seller/products?limit=50', $this->bearer($seller['token']))
            ->assertOk()
            ->json('content.counts');

        $this->assertSame(3, $counts['pending']);
        $this->assertSame(1, $counts['rejected']);
        $this->assertSame(4, $counts['request']);
    }

    #[Test]
    public function the_owner_marking_the_claim_paid_is_not_told_that_it_was_verified(): void
    {
        $seller = $this->seedV6Seller();
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $seller['id'],
            'winner_user_id' => $this->actingAsApiCustomer(),
        ])->id);
        Event::fake([AuctionClaimPaymentVerifiedEvent::class]);
        $service = app(ProductService::class);

        $service->announceClaimPaymentStatus(
            auction: $auction,
            paymentStatus: PaymentStatus::PAID,
            isDeliveryReady: false,
            ownerParams: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id']],
        );
        $service->announceClaimPaymentStatus(
            auction: $auction,
            paymentStatus: PaymentStatus::PAID,
            isDeliveryReady: false,
            ownerParams: ['owner_type' => OwnerType::ADMIN, 'owner_id' => 1],
        );

        $dispatched = Event::dispatched(AuctionClaimPaymentVerifiedEvent::class)->map(fn (array $call) => $call[0]->notifyOwner)->all();
        $this->assertSame([false, true], $dispatched);
    }

    /** @return list<int> */
    private function listedIds(array $seller, string $query): array
    {
        return collect($this->apiGet("auction/seller/products?limit=50&{$query}", $this->bearer($seller['token']))->assertOk()->json('content.data'))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
    }
}
