<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Events\AuctionDeniedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class AdminDenyGuardTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionDeniedEvent::class]);
    }

    #[Test]
    public function a_vendor_auction_without_bids_or_participants_is_denied(): void
    {
        $auction = $this->vendorAuction();

        $outcome = app(ProductService::class)->deny(params: ['id' => $auction->id], deniedNote: 'Unclear photos', adminId: 1);

        $this->assertSame(ProductService::OUTCOME_OK, $outcome);
        $this->assertSame(ApprovalStatus::REJECTED, $auction->fresh()->approval_status);
        Event::assertDispatchedTimes(AuctionDeniedEvent::class, 1);
    }

    #[Test]
    #[DataProvider('undeniableAuctions')]
    public function an_auction_past_review_is_not_denied(array $overrides, bool $hasBid, bool $hasParticipant): void
    {
        $auction = $this->vendorAuction(overrides: $overrides);

        if ($hasBid) {
            DB::table('auction_bids')->insert(['auction_product_id' => $auction->id, 'user_id' => 930001, 'bid_amount' => 120, 'is_withdraw_bid' => 0, 'bid_time' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        if ($hasParticipant) {
            DB::table('auction_participants')->insert(['auction_product_id' => $auction->id, 'user_id' => 930002, 'created_at' => now(), 'updated_at' => now()]);
        }

        $before = $auction->fresh()->only(['approval_status', 'auction_current_status', 'status']);

        $outcome = app(ProductService::class)->deny(params: ['id' => $auction->id], deniedNote: 'Too late', adminId: 1);

        $this->assertSame(ProductService::REASON_STAGE_BLOCKED, $outcome);
        $this->assertSame($before, $auction->fresh()->only(['approval_status', 'auction_current_status', 'status']));
        Event::assertNotDispatched(AuctionDeniedEvent::class);
    }

    public static function undeniableAuctions(): array
    {
        return [
            'with a bid' => [[], true, false],
            'with a participant only' => [[], false, true],
            'owned by the admin' => [['owner_type' => OwnerType::ADMIN, 'owner_id' => 1], false, false],
            'cancelled' => [['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED], false, false],
        ];
    }

    #[Test]
    public function the_panel_answers_a_refused_deny_with_422(): void
    {
        $auction = $this->vendorAuction();
        DB::table('auction_participants')->insert(['auction_product_id' => $auction->id, 'user_id' => 930003, 'created_at' => now(), 'updated_at' => now()]);
        $admin = Admin::query()->forceCreate([
            'name' => 'Deny Guard Admin',
            'email' => 'deny-guard-'.uniqid().'@example.test',
            'password' => bcrypt('unused-password'),
            'admin_role_id' => 1,
            'status' => 1,
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.auction.products.deny', ['id' => $auction->id]), ['denied_note' => 'Too late'], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertStatus(422)
            ->assertJsonPath('status', 0);

        $this->assertSame(ApprovalStatus::APPROVED, $auction->fresh()->approval_status);
    }

    private function vendorAuction(array $overrides = []): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction($overrides + [
            'owner_type' => OwnerType::SELLER,
            'owner_id' => 930101,
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => AuctionStatus::LIVE,
            'total_participants' => 0,
        ])->id);
    }
}
