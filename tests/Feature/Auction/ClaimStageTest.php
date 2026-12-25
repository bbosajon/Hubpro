<?php

namespace Tests\Feature\Auction;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Passport;
use Mockery;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionExpiredEvent;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Modules\Auction\app\Events\AuctionWinnerAssignmentRequestedEvent;
use Modules\Auction\app\Models\AuctionEditHistory;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\LeadBidderService;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class ClaimStageTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    protected string $apiPrefix = 'api/v6';

    private const CLAIM_MINUTES = 120;

    private const PAGE_URL = 'api/v6/categories';

    private static int $customerBatch = 0;

    private bool $validatedKeyPermissions = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validatedKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;

        DB::table('business_settings')->updateOrInsert(['type' => 'auction_entry_fee_amount_status'], ['value' => 0]);
        $this->putAuctionSetting(type: 'auction_winner_claim_time_limit', value: ['status' => 1, 'value' => self::CLAIM_MINUTES, 'unit' => 'minute']);

        Event::fake([AuctionExpiredEvent::class, AuctionNewParticipationEvent::class]);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatedKeyPermissions;

        parent::tearDown();
    }

    #[Test]
    public function a_page_visit_after_bidding_ends_chooses_the_winner_without_the_scheduled_job(): void
    {
        $bidder = $this->customer();
        $auction = $this->seedAuction(['start_time' => now()->subDay(), 'end_time' => now()->subMinute(), 'auction_current_status' => AuctionStatus::LIVE, 'total_bids' => 1]);
        $bidId = $this->insertBid(auctionId: $auction->id, userId: (int) $bidder->id, amount: 150);

        $this->getJson(self::PAGE_URL)->assertOk();

        $fresh = AuctionProduct::query()->findOrFail($auction->id);
        $this->assertSame(AuctionStatus::READY_TO_CLAIM, $fresh->auction_current_status);
        $this->assertSame((int) $bidder->id, (int) $fresh->winner_user_id);
        $this->assertSame($bidId, (int) $fresh->winning_bid_id);
        $this->assertNotNull(DB::table('auction_bids')->where('id', $bidId)->value('claim_start_time'));
        $this->assertTrue(DB::table('auction_edit_histories')->where([
            'auction_product_id' => $auction->id,
            'type' => AuctionEditHistory::TYPE_WIN,
            'user_id' => $bidder->id,
            'user_type' => OwnerType::CUSTOMER,
        ])->exists());
        $this->assertSame(LeadBidderService::CLAIM_STAGE_OPEN, $fresh->claimStage());
        $this->assertFalse($fresh->isFinalizing());
        Event::assertDispatched(AuctionExpiredEvent::class);
    }

    #[Test]
    public function one_failing_auction_does_not_stop_the_winner_pass_for_the_others(): void
    {
        $failing = $this->endedAuctionAwaitingWinner();
        $healthy = $this->endedAuctionAwaitingWinner();
        $realService = app(LeadBidderService::class);

        $this->app->instance(LeadBidderService::class, Mockery::mock(LeadBidderService::class, function ($mock) use ($failing, $realService): void {
            $mock->shouldReceive('assignNextEligibleBidder')->andReturnUsing(
                fn (AuctionProduct $auctionProduct): bool => $auctionProduct->id === $failing['auction_id']
                    ? throw new RuntimeException('broken auction')
                    : $realService->assignNextEligibleBidder(auctionProduct: $auctionProduct),
            );
        }));

        $assignment = new AuctionWinnerAssignmentRequestedEvent(auctionProductIds: [$failing['auction_id'], $healthy['auction_id']]);
        event($assignment);

        $this->assertSame(1, $assignment->failedCount);
        $this->assertSame(1, $assignment->assignedCount);
        $this->assertSame($healthy['bidder_id'], (int) AuctionProduct::query()->findOrFail($healthy['auction_id'])->winner_user_id);
        $this->assertNull(AuctionProduct::query()->findOrFail($failing['auction_id'])->winner_user_id);
    }

    #[Test]
    public function an_ended_auction_without_a_winner_is_waiting_for_a_winner_not_claim_expired(): void
    {
        $auction = $this->endedAuctionAwaitingWinner(endedMinutesAgo: self::CLAIM_MINUTES * 3);

        $stage = $this->stageOf(auctionId: $auction['auction_id']);

        $this->assertSame(LeadBidderService::CLAIM_STAGE_WAITING_FOR_WINNER, $stage['stage']);
        $this->assertTrue(AuctionProduct::query()->findOrFail($auction['auction_id'])->isFinalizing());
    }

    #[Test]
    public function a_winner_inside_the_window_has_an_open_claim_until_the_window_ends(): void
    {
        $claimStartedAt = now()->subMinutes(30)->startOfSecond();
        $auctionId = $this->auctionWithWinner(claimStartedAt: $claimStartedAt);

        $stage = $this->stageOf(auctionId: $auctionId);

        $this->assertSame(LeadBidderService::CLAIM_STAGE_OPEN, $stage['stage']);
        $this->assertSame($claimStartedAt->copy()->addMinutes(self::CLAIM_MINUTES)->toDateTimeString(), $stage['claim_ends_at']->toDateTimeString());
    }

    #[Test]
    public function a_winner_past_the_window_with_nobody_to_roll_to_is_claim_expired(): void
    {
        $auctionId = $this->auctionWithWinner(claimStartedAt: now()->subMinutes(self::CLAIM_MINUTES + 5));

        $this->assertSame(LeadBidderService::CLAIM_STAGE_EXPIRED, $this->stageOf(auctionId: $auctionId)['stage']);
        $this->assertFalse(AuctionProduct::query()->findOrFail($auctionId)->isFinalizing());
    }

    #[Test]
    public function a_winner_past_the_window_with_a_runner_up_waits_for_the_next_winner(): void
    {
        $auctionId = $this->auctionWithWinner(claimStartedAt: now()->subMinutes(self::CLAIM_MINUTES + 5));
        $this->insertBid(auctionId: $auctionId, userId: (int) $this->customer()->id, amount: 120);

        $this->assertSame(LeadBidderService::CLAIM_STAGE_WAITING_FOR_WINNER, $this->stageOf(auctionId: $auctionId)['stage']);
    }

    #[Test]
    public function a_winner_with_a_settled_claim_is_claimed_even_before_the_status_moves(): void
    {
        $auctionId = $this->auctionWithWinner(claimStartedAt: now()->subMinutes(self::CLAIM_MINUTES + 5));
        $auction = AuctionProduct::query()->findOrFail($auctionId);
        DB::table('auction_transactions')->insert([
            'transaction_id' => uniqid('claim-stage-', true),
            'auction_product_id' => $auctionId,
            'user_id' => $auction->winner_user_id,
            'bid_id' => $auction->winning_bid_id,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => 150,
            'payment_method' => ClaimService::METHOD_CASH_ON_DELIVERY,
            'payment_status' => PaymentStatus::UNPAID,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(LeadBidderService::CLAIM_STAGE_CLAIMED, $this->stageOf(auctionId: $auctionId)['stage']);
    }

    #[Test]
    public function the_v6_detail_reports_the_same_claim_stage(): void
    {
        $auction = $this->endedAuctionAwaitingWinner();
        $slug = DB::table('auction_products')->where('id', $auction['auction_id'])->value('slug');
        DB::table('business_settings')->updateOrInsert(['type' => 'auction_expired_visibility_duration'], ['value' => json_encode(['status' => 0, 'value' => 10, 'unit' => 'day'])]);
        forgetWebConfig();

        if (blank(config('passport.public_key')) && ! is_readable(storage_path('oauth-public.key'))) {
            $this->markTestSkipped('Passport keys are missing, so the v6 customer guard cannot boot.');
        }

        $response = $this->apiGet('auction/products/'.$slug)->assertOk();

        $this->assertSame(LeadBidderService::CLAIM_STAGE_WAITING_FOR_WINNER, $response->json('content.data.claim_stage'));
        $this->assertTrue($response->json('content.data.is_finalizing'));
    }

    /** @return array{stage: string, claim_ends_at: mixed} */
    private function stageOf(int $auctionId): array
    {
        $stage = app(LeadBidderService::class)->getClaimStage(auctionProduct: AuctionProduct::query()->findOrFail($auctionId));

        $this->assertNotNull($stage);

        return $stage;
    }

    /** @return array{auction_id: int, bidder_id: int} */
    private function endedAuctionAwaitingWinner(int $endedMinutesAgo = 5): array
    {
        $bidder = $this->customer();
        $auction = $this->seedAuction([
            'start_time' => now()->subDay(),
            'end_time' => now()->subMinutes($endedMinutesAgo),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'total_bids' => 1,
        ]);
        $this->insertBid(auctionId: $auction->id, userId: (int) $bidder->id, amount: 150);

        return ['auction_id' => $auction->id, 'bidder_id' => (int) $bidder->id];
    }

    private function auctionWithWinner(mixed $claimStartedAt): int
    {
        $winner = $this->customer();
        $auction = $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'total_bids' => 1,
            'winner_user_id' => $winner->id,
        ]);
        $bidId = $this->insertBid(auctionId: $auction->id, userId: (int) $winner->id, amount: 150, claimStartedAt: $claimStartedAt);
        DB::table('auction_products')->where('id', $auction->id)->update(['winning_bid_id' => $bidId]);

        return $auction->id;
    }

    private function insertBid(int $auctionId, int $userId, float $amount, mixed $claimStartedAt = null): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_withdraw_bid' => 0,
            'claim_start_time' => $claimStartedAt,
            'bid_time' => now()->subDays(2),
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Claim Stage Customer',
            'f_name' => 'Claim',
            'l_name' => 'Stage',
            'email' => "auction.claim.stage.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700600'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
