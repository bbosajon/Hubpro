<?php

namespace Tests\Feature\Auction;

use App\Models\Seller;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class CanceledAuctionRelaunchTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_an_owner_update_of_a_canceled_auction_sends_it_to_the_auction_request_list(): void
    {
        $auction = $this->canceledLiveAuction();

        $updated = $this->updateAsOwner(auction: $auction, startTime: now()->addDay(), endTime: now()->addDays(3));

        $this->assertInstanceOf(AuctionProduct::class, $updated);

        $fresh = $auction->fresh();
        $this->assertFalse((bool) $fresh->is_canceled);
        $this->assertSame(ApprovalStatus::PENDING, $fresh->approval_status);
        $this->assertSame(ApprovalStatus::PENDING, $fresh->auction_current_status);
        $this->assertSame(now()->addDays(3)->format('Y-m-d H:i'), $fresh->end_time->format('Y-m-d H:i'));
    }

    public function test_a_canceled_auction_with_bids_is_not_relaunched(): void
    {
        $auction = $this->canceledLiveAuction();

        DB::table('auction_bids')->insert([
            'auction_product_id' => $auction->id,
            'user_id' => 930002,
            'bid_amount' => 110,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $outcome = $this->updateAsOwner(auction: $auction, startTime: now()->addDay(), endTime: now()->addDays(3));

        $this->assertSame(ProductService::REASON_CANCELED_HAS_BIDS, $outcome);
        $this->assertTrue((bool) $auction->fresh()->is_canceled);
    }

    public function test_a_canceled_auction_is_not_relaunched_with_an_end_time_in_the_past(): void
    {
        $auction = $this->canceledLiveAuction();

        $outcome = $this->updateAsOwner(auction: $auction, startTime: now()->subDays(2), endTime: now()->subHour());

        $this->assertSame(ProductService::REASON_RELAUNCH_ENDS_IN_PAST, $outcome);
        $this->assertTrue((bool) $auction->fresh()->is_canceled);
    }

    public function test_an_admin_update_of_a_canceled_live_auction_relaunches_it_with_the_new_schedule(): void
    {
        $auction = $this->canceledLiveAuction();

        $updated = $this->updateAsOwner(auction: $auction, startTime: now()->addDay(), endTime: now()->addDays(3), approvalStatus: ApprovalStatus::APPROVED);

        $this->assertInstanceOf(AuctionProduct::class, $updated);

        $fresh = $auction->fresh();
        $this->assertFalse((bool) $fresh->is_canceled);
        $this->assertSame(ApprovalStatus::APPROVED, $fresh->approval_status);
        $this->assertSame(AuctionStatus::UPCOMING, $fresh->auction_current_status);
        $this->assertSame(now()->addDays(3)->format('Y-m-d H:i'), $fresh->end_time->format('Y-m-d H:i'));
    }

    public function test_an_admin_update_of_a_canceled_auction_with_bids_is_refused_as_not_relaunchable(): void
    {
        $auction = $this->canceledLiveAuction();

        DB::table('auction_bids')->insert([
            'auction_product_id' => $auction->id,
            'user_id' => 930002,
            'bid_amount' => 110,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $outcome = $this->updateAsOwner(auction: $auction, startTime: now()->addDay(), endTime: now()->addDays(3), approvalStatus: ApprovalStatus::APPROVED);

        $this->assertSame(ProductService::REASON_CANCELED_HAS_BIDS, $outcome);
        $this->assertTrue((bool) $auction->fresh()->is_canceled);
    }

    private function canceledLiveAuction(): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction([
            ...$this->vendorOwner(),
            'is_canceled' => 1,
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => AuctionStatus::LIVE,
            'start_time' => now()->subDays(2),
            'end_time' => now()->addDay(),
        ])->id);
    }

    private function updateAsOwner(AuctionProduct $auction, mixed $startTime, mixed $endTime, string $approvalStatus = ApprovalStatus::PENDING): mixed
    {
        $payload = [
            'lang' => ['en'],
            'name' => [$auction->getRawOriginal('name')],
            'description' => ['Relaunched auction'],
            'category_id' => $auction->category_id,
            'starting_price' => 100,
            'minimum_increment_amount' => 10,
            'shipping_fee' => 0,
            'auction_start_time' => $startTime->format('Y-m-d H:i:s'),
            'auction_end_time' => $endTime->format('Y-m-d H:i:s'),
        ];

        return app(ProductService::class)->update(
            request: FormRequest::create('/', 'POST', $payload),
            product: $auction,
            approvalStatus: $approvalStatus,
        );
    }

    private function vendorOwner(): array
    {
        return ['owner_type' => OwnerType::SELLER, 'owner_id' => Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail()->id];
    }
}
