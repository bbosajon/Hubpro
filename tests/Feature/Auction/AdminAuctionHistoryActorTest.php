<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionApprovedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Events\AuctionDeniedEvent;
use Modules\Auction\app\Models\AuctionEditHistory;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class AdminAuctionHistoryActorTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            AuctionApprovedEvent::class,
            AuctionDeniedEvent::class,
            AuctionDeliveryStatusChangedEvent::class,
        ]);
    }

    #[Test]
    public function an_admin_delivery_status_change_records_the_admin_on_the_history(): void
    {
        $admin = $this->superAdmin();
        $auctionId = $this->paidClaimAuctionId();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.auction.products.delivery-status'), ['id' => $auctionId, 'delivery_status' => DeliveryStatus::ON_THE_WAY])
            ->assertOk();

        $this->assertHistoryActor(auctionId: $auctionId, type: AuctionEditHistory::TYPE_ON_THE_WAY, adminId: $admin->id);
    }

    #[Test]
    public function an_admin_approval_records_the_admin_on_the_history(): void
    {
        $admin = $this->superAdmin();
        $auctionId = $this->pendingVendorAuctionId();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.auction.products.approve'), ['id' => $auctionId])
            ->assertOk();

        $this->assertHistoryActor(auctionId: $auctionId, type: AuctionEditHistory::TYPE_APPROVED, adminId: $admin->id);
    }

    #[Test]
    public function an_admin_approval_stamps_the_approving_admin_and_time(): void
    {
        $admin = $this->superAdmin();
        $auctionId = $this->pendingVendorAuctionId();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.auction.products.approve'), ['id' => $auctionId])
            ->assertOk();

        $auction = DB::table('auction_products')->where('id', $auctionId)->first(['approved_by_admin_id', 'approved_at']);
        $this->assertSame($admin->id, (int) $auction->approved_by_admin_id);
        $this->assertNotNull($auction->approved_at);
    }

    #[Test]
    public function re_approving_an_approved_auction_keeps_the_first_approval_stamp(): void
    {
        $firstApprovedAt = now()->subDays(3)->startOfSecond();
        $auctionId = $this->seedAuction([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => 1,
            'approval_status' => ApprovalStatus::APPROVED,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(2),
            'approved_by_admin_id' => null,
            'approved_at' => $firstApprovedAt,
        ])->id;

        $this->actingAs($this->superAdmin(), 'admin')
            ->postJson(route('admin.auction.products.approve'), ['id' => $auctionId])
            ->assertOk();

        $auction = DB::table('auction_products')->where('id', $auctionId)->first(['approved_by_admin_id', 'approved_at']);
        $this->assertNull($auction->approved_by_admin_id);
        $this->assertSame($firstApprovedAt->toDateTimeString(), (string) $auction->approved_at);
    }

    #[Test]
    public function an_admin_denial_records_the_admin_on_the_history(): void
    {
        $admin = $this->superAdmin();
        $auctionId = $this->pendingVendorAuctionId();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.auction.products.deny', ['id' => $auctionId]), ['denied_note' => 'Photos are missing'])
            ->assertRedirect();

        $this->assertHistoryActor(auctionId: $auctionId, type: AuctionEditHistory::TYPE_DENIED, adminId: $admin->id);
    }

    private function assertHistoryActor(int $auctionId, string $type, int $adminId): void
    {
        $history = AuctionEditHistory::query()
            ->where('auction_product_id', $auctionId)
            ->where('type', $type)
            ->latest('id')
            ->first();

        $this->assertNotNull($history, "No {$type} history row was written.");
        $this->assertSame($adminId, (int) $history->user_id);
        $this->assertSame(OwnerType::ADMIN, $history->user_type);
    }

    private function pendingVendorAuctionId(): int
    {
        return $this->seedAuction([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => 1,
            'approval_status' => ApprovalStatus::PENDING,
            'auction_current_status' => ApprovalStatus::PENDING,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(2),
        ])->id;
    }

    private function paidClaimAuctionId(): int
    {
        $winner = $this->customer();

        $auctionId = $this->seedAuction([
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'current_highest_bid_amount' => 100,
            'winner_user_id' => $winner->id,
            'delivery_status' => DeliveryStatus::READY_TO_DELIVERY,
        ])->id;

        $bidId = DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $winner->id,
            'bid_amount' => 100,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2)->subHour(),
            'created_at' => now()->subDays(2)->subHour(),
            'updated_at' => now()->subDays(2)->subHour(),
        ]);

        DB::table('auction_products')->where('id', $auctionId)->update(['winning_bid_id' => $bidId]);

        AuctionTransaction::query()->create([
            'auction_product_id' => $auctionId,
            'user_id' => $winner->id,
            'bid_id' => $bidId,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => 100,
            'payment_method' => ClaimService::METHOD_OFFLINE,
            'payment_status' => PaymentStatus::PAID,
        ]);

        return $auctionId;
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'History Actor Customer',
            'f_name' => 'History',
            'l_name' => 'Actor',
            'email' => "auction.history.actor.{$batch}@example.test",
            'phone' => '+1700700'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'History Actor Admin', 'email' => 'history.actor.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }
}
