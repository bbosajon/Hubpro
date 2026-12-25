<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class AuctionClaimTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    #[Test]
    #[DataProvider('lockedTerms')]
    public function a_live_auction_refuses_a_change_to_its_bidding_terms(string $field, mixed $value): void
    {
        $auction = $this->auction(['auction_current_status' => AuctionStatus::LIVE]);

        $outcome = $this->update($auction, [$field => $value]);

        $this->assertSame(ProductService::REASON_EDIT_LOCKED, $outcome);
        $this->assertSame(100.0, (float) $auction->fresh()->starting_price);
    }

    #[Test]
    #[DataProvider('lockedTerms')]
    public function an_auction_with_a_bid_refuses_a_change_to_its_bidding_terms_even_when_not_live(string $field, mixed $value): void
    {
        $auction = $this->auction([
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(3),
        ]);
        $this->placeBid($auction->id);

        $outcome = $this->update($auction, [$field => $value]);

        $this->assertSame(ProductService::REASON_EDIT_LOCKED, $outcome);
    }

    #[Test]
    public function an_auction_without_bids_that_has_not_started_can_still_change_its_terms(): void
    {
        $auction = $this->auction([
            'auction_current_status' => AuctionStatus::UPCOMING,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(3),
        ]);

        $outcome = $this->update($auction, ['starting_price' => 150]);

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $outcome);
        $this->assertSame(150.0, (float) $auction->fresh()->starting_price);
    }

    #[Test]
    public function a_listing_pending_approval_with_a_past_start_can_still_be_rescheduled(): void
    {
        $auction = $this->auction([
            'approval_status' => ApprovalStatus::PENDING,
            'auction_current_status' => ApprovalStatus::PENDING,
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
        ]);

        $outcome = $this->update($auction, [
            'auction_start_time' => now()->addDay()->format('Y-m-d H:i:s'),
            'auction_end_time' => now()->addDays(3)->format('Y-m-d H:i:s'),
        ], ApprovalStatus::PENDING);

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $outcome);
        $this->assertTrue($auction->fresh()->start_time->isFuture());
    }

    #[Test]
    public function a_locked_auction_keeps_its_stored_terms_when_a_sub_cent_or_sub_minute_change_slips_through(): void
    {
        $auction = $this->auction([
            'auction_current_status' => AuctionStatus::LIVE,
            'end_time' => now()->addDay()->startOfMinute(),
        ]);
        $storedEnd = $auction->end_time->format('Y-m-d H:i:s');

        $outcome = $this->update($auction, [
            'starting_price' => 100.004,
            'auction_end_time' => $auction->end_time->copy()->addSeconds(20)->format('Y-m-d H:i:s'),
            'name' => ['Renamed Live Auction'],
        ]);

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $outcome);
        $this->assertSame(100.0, (float) $auction->fresh()->starting_price);
        $this->assertSame($storedEnd, $auction->fresh()->end_time->format('Y-m-d H:i:s'));
        $this->assertSame('Renamed Live Auction', $auction->fresh()->getRawOriginal('name'));
    }

    #[Test]
    public function other_fields_stay_editable_once_the_auction_has_bids(): void
    {
        $auction = $this->auction();
        $this->placeBid($auction->id);

        $outcome = $this->update($auction, ['name' => ['Renamed Auction']]);

        $this->assertNotSame(ProductService::REASON_EDIT_LOCKED, $outcome);
        $this->assertSame('Renamed Auction', $auction->fresh()->getRawOriginal('name'));
        $this->assertSame(100.0, (float) $auction->fresh()->starting_price);
    }

    #[Test]
    #[DataProvider('startedStatuses')]
    public function an_owner_content_edit_keeps_a_started_auction_approved_and_in_its_stage(string $status): void
    {
        $auction = $this->auction([
            'auction_current_status' => $status,
            ...($status === AuctionStatus::LIVE ? [] : ['start_time' => now()->subDays(3), 'end_time' => now()->subDay()]),
        ]);

        $outcome = $this->update($auction, ['name' => ['Renamed By Owner']], ApprovalStatus::PENDING);

        $this->assertInstanceOf(AuctionProduct::class, $outcome);
        $this->assertSame(ApprovalStatus::APPROVED, $auction->fresh()->approval_status);
        $this->assertSame($status, $auction->fresh()->auction_current_status);
        $this->assertSame('Renamed By Owner', $auction->fresh()->getRawOriginal('name'));
    }

    public static function startedStatuses(): array
    {
        return [
            'live' => [AuctionStatus::LIVE],
            'ready to claim' => [AuctionStatus::READY_TO_CLAIM],
            'purchase complete' => [AuctionStatus::PURCHASE_COMPLETE],
            'delivered' => [AuctionStatus::DELIVERED],
            'unsold' => [AuctionStatus::UNSOLD],
        ];
    }

    public static function lockedTerms(): array
    {
        return [
            'starting price' => ['starting_price', 500],
            'bid increment' => ['minimum_increment_amount', 99],
            'shipping fee' => ['shipping_fee', 40],
            'start time' => ['auction_start_time', '2030-01-01 10:00:00'],
            'end time' => ['auction_end_time', '2030-01-05 10:00:00'],
        ];
    }

    private function auction(array $overrides = []): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction($overrides)->id);
    }

    private function placeBid(int $auctionId): void
    {
        DB::table('auction_bids')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => 930001,
            'bid_amount' => 100,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function update(AuctionProduct $auction, array $changes, string $approvalStatus = ApprovalStatus::APPROVED): mixed
    {
        $payload = array_merge([
            'lang' => ['en'],
            'name' => [$auction->getRawOriginal('name')],
            'description' => ['Same description'],
            'category_id' => $auction->category_id,
            'starting_price' => (float) $auction->starting_price,
            'minimum_increment_amount' => (float) $auction->minimum_increment_amount,
            'maximum_decrement_amount' => (float) $auction->maximum_decrement_amount,
            'shipping_fee' => (float) $auction->shipping_fee,
            'auction_start_time' => $auction->start_time->format('Y-m-d H:i:s'),
            'auction_end_time' => $auction->end_time->format('Y-m-d H:i:s'),
        ], $changes);

        return app(ProductService::class)->update(
            request: FormRequest::create('/', 'POST', $payload),
            product: $auction,
            approvalStatus: $approvalStatus,
        );
    }
}
