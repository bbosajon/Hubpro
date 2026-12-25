<?php

namespace Tests\Feature\Auction;

use App\Services\Cache\AppCache;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\DashboardService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class DashboardTotalsTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    #[Test]
    public function the_lifecycle_total_tracked_matches_the_total_auctions_card_and_leaves_out_denied_requests(): void
    {
        $before = $this->dashboardTotals();

        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'approval_status' => ApprovalStatus::REJECTED, 'status' => 0, 'auction_current_status' => AuctionStatus::UPCOMING]);
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'approval_status' => ApprovalStatus::PENDING, 'status' => 0, 'auction_current_status' => AuctionStatus::UPCOMING]);
        $this->seedAuction(['owner_type' => OwnerType::CUSTOMER]);

        $after = $this->dashboardTotals();

        $this->assertSame(2, $after['total_auctions'] - $before['total_auctions']);
        $this->assertSame(2, $after['total_tracked'] - $before['total_tracked']);
        $this->assertSame($after['total_auctions'], $after['total_tracked']);
    }

    #[Test]
    public function the_admin_auction_request_badge_counts_only_pending_requests(): void
    {
        $counts = [ApprovalStatus::PENDING => 5, ApprovalStatus::REJECTED => 1, 'request' => 6];

        $this->assertSame(5, getAuctionSidebarBadgeData('admin/auction/products/vendors/list/pending', $counts)['count']);
        $this->assertSame(1, getAuctionSidebarBadgeData('admin/auction/products/vendors/list/rejected', $counts)['count']);
        $this->assertSame(5, getAuctionSidebarBadgeData('vendor/auction/products/list/request', $counts)['count']);
    }

    /** @return array{total_auctions: int, total_tracked: int} */
    private function dashboardTotals(): array
    {
        AppCache::forgetAll();

        $dashboardService = app(DashboardService::class);

        return [
            'total_auctions' => (int) $dashboardService->getCachedBusinessAnalytics()['total_auctions'],
            'total_tracked' => (int) $dashboardService->getCachedLifecycleBoard()['total_tracked'],
        ];
    }
}
