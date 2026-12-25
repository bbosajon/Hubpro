<?php

namespace Tests\Feature\Auction;

use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class OverviewCountsTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const SELLER_ID = 920001;

    #[Test]
    public function seller_counts_match_the_filtered_list_and_use_one_query(): void
    {
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => self::SELLER_ID]);
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => self::SELLER_ID, 'delivery_status' => DeliveryStatus::DELIVERED]);
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => self::SELLER_ID, 'delivery_status' => DeliveryStatus::DELIVERED, 'is_canceled' => 1]);
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => self::SELLER_ID, 'approval_status' => ApprovalStatus::PENDING]);
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => self::SELLER_ID, 'approval_status' => ApprovalStatus::REJECTED, 'delivery_status' => DeliveryStatus::DELIVERED]);
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => self::SELLER_ID + 1, 'delivery_status' => DeliveryStatus::DELIVERED]);

        $service = app(ProductService::class);

        $auctions = $service->getList(dataLimit: 'all', filters: [
            ProductService::FILTER_AUTHOR_ID => self::SELLER_ID,
            ProductService::FILTER_AUTHOR_TYPE => OwnerType::SELLER,
            ProductService::FILTER_PAGE_STATUS => ProductService::PAGE_STATUS_ALL,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $counts = $service->getOverviewCounts(ownerType: OwnerType::SELLER, ownerId: self::SELLER_ID);

        $productQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'auction_products'));

        $this->assertCount(1, $productQueries);
        $this->assertSame($auctions->count(), $counts[ProductService::LIFECYCLE_GROUP_TOTAL]);
        $this->assertSame($auctions->where('delivery_status', DeliveryStatus::DELIVERED)->count(), $counts[ProductService::LIFECYCLE_GROUP_DELIVERED]);
        $this->assertSame(3, $counts[ProductService::LIFECYCLE_GROUP_TOTAL]);
        $this->assertSame(2, $counts[ProductService::LIFECYCLE_GROUP_DELIVERED]);
    }

    #[Test]
    public function inhouse_counts_match_the_filtered_list(): void
    {
        $this->seedAuction(['owner_type' => OwnerType::ADMIN, 'owner_id' => 1, 'delivery_status' => DeliveryStatus::DELIVERED]);
        $this->seedAuction(['owner_type' => OwnerType::ADMIN, 'owner_id' => 1]);

        $service = app(ProductService::class);

        $auctions = $service->getList(dataLimit: 'all', filters: [
            ProductService::FILTER_AUTHOR_TYPE => OwnerType::ADMIN,
            ProductService::FILTER_PAGE_STATUS => ProductService::PAGE_STATUS_ALL,
        ]);

        $counts = $service->getOverviewCounts(ownerType: OwnerType::ADMIN);

        $this->assertSame($auctions->count(), $counts[ProductService::LIFECYCLE_GROUP_TOTAL]);
        $this->assertSame($auctions->where('delivery_status', DeliveryStatus::DELIVERED)->count(), $counts[ProductService::LIFECYCLE_GROUP_DELIVERED]);
    }
}
