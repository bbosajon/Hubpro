<?php

namespace Tests\Feature\Auction;

use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\SalesReportService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class SalesReportCreatedCountTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const CUSTOMER_OWNER_ID = 987654;

    #[Test]
    public function auctions_created_this_year_count_even_when_they_end_next_year(): void
    {
        $this->seedCustomerAuction(['end_time' => now()]);
        $this->seedCustomerAuction(['end_time' => now()->addYear()]);
        $this->seedCustomerAuction([
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addYear(),
            'end_time' => now()->addYear()->addWeek(),
        ]);
        $this->seedCustomerAuction(['created_at' => now()->subYear(), 'end_time' => now()]);

        $report = app(SalesReportService::class)->getViewData(
            ownerTypes: [OwnerType::CUSTOMER],
            dateType: 'this_year',
            from: null,
            to: null,
            search: null,
            ownerId: self::CUSTOMER_OWNER_ID,
        );

        $this->assertSame(3, $report['total_auctions_created']);
    }

    private function seedCustomerAuction(array $overrides): void
    {
        $this->seedAuction(array_merge(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => self::CUSTOMER_OWNER_ID], $overrides));
    }
}
