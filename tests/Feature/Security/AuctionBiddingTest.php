<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Modules\Auction\app\Http\Middleware\AuctionCustomerApiListingAccessMiddleware;
use Modules\Auction\app\Http\Requests\Customer\Bid\PlaceRequest;
use Modules\Auction\app\Http\Requests\Shared\Product\SaveRequest;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\BidService;
use Modules\Auction\app\Services\New\Bid\LeadBidderService;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AuctionBiddingTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionNewBidPlacedEvent::class, AuctionNewParticipationEvent::class]);
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 1);
        $this->useSetting(type: 'auction_entry_fee_amount_value', value: 10);
    }

    #[Test]
    #[DataProvider('unsettledParticipants')]
    public function a_participant_without_a_settled_fee_cannot_bid(array $participant): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customer();
        $this->participate($auction, $customer, $participant);

        $outcome = $this->bidService()->place(auction: $auction, userId: (int) $customer->id, bidAmount: 100, isShopClosed: false);

        $this->assertSame(BidService::REASON_ENTRY_FEE_REQUIRED, $outcome['outcome']);
        $this->assertSame(0, DB::table('auction_bids')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    public function a_bid_loaded_before_the_auction_was_cancelled_is_refused(): void
    {
        $auction = $this->liveAuction(['entry_fee_required' => 0]);
        $customer = $this->customer();
        DB::table('auction_products')->where('id', $auction->id)->update(['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED]);

        $outcome = $this->bidService()->place(auction: $auction, userId: (int) $customer->id, bidAmount: 150, isShopClosed: false);

        $this->assertSame(BidService::REASON_NOT_LIVE, $outcome['outcome']);
        $this->assertSame(0, DB::table('auction_bids')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    #[DataProvider('unsettledParticipants')]
    public function a_participant_without_a_settled_fee_can_neither_lead_nor_claim(array $participant): void
    {
        $auction = $this->endedAuction();
        $customer = $this->customer();
        $this->participate($auction, $customer, $participant);
        $bidId = $this->insertBid($auction, $customer, 150);
        DB::table('auction_products')->where('id', $auction->id)->update(['winning_bid_id' => $bidId]);
        $auction = $auction->fresh();

        $this->assertNull($this->leadBidderService()->getHighestActiveBid($auction));
        $this->assertNull($this->leadBidderService()->resolveLeadBid($auction));
        $this->assertNull($this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $customer->id));
        $this->assertNull($this->leadBidderService()->findBidEligibleAt($auction, $bidId, (int) $customer->id, now()));
    }

    #[Test]
    public function a_paid_participant_can_join_bid_outbid_lead_and_claim(): void
    {
        $auction = $this->endedAuction();
        $live = $this->liveAuction();
        $first = $this->customer();
        $second = $this->customer();
        foreach ([$first, $second] as $customer) {
            $this->participate($live, $customer, $this->paidParticipant());
        }

        $firstBid = $this->bidService()->place(auction: $live, userId: (int) $first->id, bidAmount: 100, isShopClosed: false);
        $secondBid = $this->bidService()->place(auction: $live->fresh(), userId: (int) $second->id, bidAmount: 120, isShopClosed: false);

        $this->assertSame(BidService::OUTCOME_OK, $firstBid['outcome']);
        $this->assertSame(BidService::OUTCOME_OK, $secondBid['outcome']);
        $this->assertSame((int) $second->id, (int) $this->leadBidderService()->resolveLeadBid($live->fresh())->user_id);

        $this->participate($auction, $first, $this->paidParticipant());
        $bidId = $this->insertBid($auction, $first, 150);
        $this->assertSame($bidId, (int) $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $first->id)->id);
    }

    #[Test]
    public function an_upcoming_auction_can_still_be_joined_free_and_a_paid_row_is_not_downgraded(): void
    {
        $upcoming = $this->liveAuction(['start_time' => now()->addHour(), 'end_time' => now()->addDay(), 'auction_current_status' => AuctionStatus::UPCOMING]);
        $freeJoiner = $this->customer();
        $payer = $this->customer();
        $this->participate($upcoming, $payer, $this->paidParticipant());

        $freeOutcome = app(EntryFeeService::class)->join($upcoming, (int) $freeJoiner->id);
        $payerOutcome = app(EntryFeeService::class)->join($upcoming, (int) $payer->id);

        $this->assertSame(EntryFeeService::OUTCOME_JOINED, $freeOutcome);
        $this->assertSame(EntryFeeService::OUTCOME_JOINED, $payerOutcome);
        $this->assertTrue(DB::table('auction_participants')->where(['auction_product_id' => $upcoming->id, 'user_id' => $freeJoiner->id])->exists());
        $paid = DB::table('auction_participants')->where(['auction_product_id' => $upcoming->id, 'user_id' => $payer->id])->first();
        $this->assertSame(PaymentStatus::PAID, $paid->entry_fee_paid_status);
        $this->assertSame(PaymentStatus::VERIFIED, $paid->entry_fee_payment_status);
        $this->assertSame(20.0, (float) $paid->entry_fee_paid_amount);
        $this->assertSame(EntryFeeService::METHOD_WALLET, $paid->entry_fee_payment_method);
    }

    #[Test]
    public function the_owner_cannot_bid_or_lower_a_bid_on_their_own_listing(): void
    {
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $owner = $this->customer();
        $auction = $this->liveAuction(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $owner->id, 'entry_fee_required' => null]);

        $bid = $this->bidService()->place(auction: $auction, userId: (int) $owner->id, bidAmount: 100, isShopClosed: false);
        $rollback = $this->bidService()->rollback(auction: $auction, userId: (int) $owner->id, newAmount: 90, isShopClosed: false);

        $this->assertSame(BidService::REASON_OWN_AUCTION, $bid['outcome']);
        $this->assertSame(BidService::REASON_OWN_AUCTION, $rollback['outcome']);
        $this->assertSame(0, DB::table('auction_bids')->where('auction_product_id', $auction->id)->count());
        $this->assertArrayHasKey(BidService::REASON_OWN_AUCTION, BidService::REASON_RESPONSE_KEYS);
    }

    #[Test]
    public function another_customer_can_still_bid_on_a_customer_listing(): void
    {
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $owner = $this->customer();
        $bidder = $this->customer();
        $auction = $this->liveAuction(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $owner->id, 'entry_fee_required' => null]);

        $outcome = $this->bidService()->place(auction: $auction, userId: (int) $bidder->id, bidAmount: 100, isShopClosed: false);

        $this->assertSame(BidService::OUTCOME_OK, $outcome['outcome']);
    }

    #[Test]
    public function a_withdrawal_after_the_end_time_is_refused_and_changes_nothing(): void
    {
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $bidder = $this->customer();
        $auction = $this->liveAuction(['end_time' => now()->subMinute(), 'current_highest_bid_amount' => 100, 'total_bids' => 1]);
        $this->insertBid($auction, $bidder, 100);

        $outcome = $this->bidService()->withdraw(auction: $auction, userId: (int) $bidder->id);

        $this->assertSame(BidService::REASON_NOT_LIVE, $outcome['outcome']);
        $this->assertSame(0, DB::table('auction_bids')->where('auction_product_id', $auction->id)->where('is_withdraw_bid', 1)->count());
        $this->assertSame(100.0, (float) $auction->fresh()->current_highest_bid_amount);
        $this->assertSame(1, (int) $auction->fresh()->total_bids);
    }

    #[Test]
    public function a_withdrawal_inside_the_window_recomputes_from_the_locked_row(): void
    {
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $first = $this->customer();
        $second = $this->customer();
        $auction = $this->liveAuction(['current_highest_bid_amount' => 120, 'total_bids' => 2]);
        $staleCopy = AuctionProduct::query()->findOrFail($auction->id);
        $this->insertBid($auction, $first, 100);
        $this->insertBid($auction, $second, 120);
        DB::table('auction_products')->where('id', $auction->id)->update(['total_bids' => 5]);

        $outcome = $this->bidService()->withdraw(auction: $staleCopy, userId: (int) $second->id);

        $this->assertSame(BidService::OUTCOME_OK, $outcome['outcome']);
        $this->assertSame(100.0, (float) $auction->fresh()->current_highest_bid_amount);
        $this->assertSame(4, (int) $auction->fresh()->total_bids);
    }

    #[Test]
    public function a_zero_increment_and_an_oversized_amount_fail_validation(): void
    {
        $incrementRules = ['minimum_increment_amount' => (new SaveRequest(app(ProductService::class)))->rules()['minimum_increment_amount']];
        $bidRules = (new PlaceRequest)->rules();

        $this->assertTrue(Validator::make(['minimum_increment_amount' => 0], $incrementRules)->fails());
        $this->assertTrue(Validator::make(['minimum_increment_amount' => -1], $incrementRules)->fails());
        $this->assertFalse(Validator::make(['minimum_increment_amount' => 5], $incrementRules)->fails());
        $this->assertTrue(Validator::make(['auction_product_id' => 1, 'bid_amount' => 1e30], $bidRules)->fails());
        $this->assertTrue(Validator::make(['auction_product_id' => 1, 'bid_amount' => 250.5], $bidRules)->passes());
    }

    #[Test]
    public function the_v6_customer_store_refuses_a_zero_increment_and_stores_nothing(): void
    {
        $this->useSetting(type: 'active_auction_for_customer', value: 1);
        $this->actingAsApiCustomer();
        $before = DB::table('auction_products')->count();

        $response = $this->postJson('api/v6/auction/products', [
            'name' => ['Zero increment probe'],
            'starting_price' => 10,
            'minimum_increment_amount' => 0,
        ]);

        $response->assertStatus(422);
        $this->assertTrue(collect($response->json('errors'))->contains(fn ($error): bool => ($error['code'] ?? $error['error_code'] ?? null) === 'minimum_increment_amount'));
        $this->assertSame($before, DB::table('auction_products')->count());
    }

    #[Test]
    public function the_rollback_route_answers_429_once_the_limit_is_passed(): void
    {
        $customer = $this->customer();

        $statuses = [];
        for ($attempt = 0; $attempt < 11; $attempt++) {
            $statuses[] = $this->actingAs($customer, 'customer')->postJson(route('auction.bids.rollback'), [])->getStatusCode();
        }

        $this->assertNotContains(429, array_slice($statuses, 0, 10));
        $this->assertSame(429, $statuses[10]);
    }

    #[Test]
    #[DataProvider('throttledRoutes')]
    public function bid_claim_and_entry_fee_routes_carry_a_throttle(string $routeName): void
    {
        $middleware = Route::getRoutes()->getByName($routeName)?->gatherMiddleware() ?? [];

        $this->assertNotEmpty(array_filter($middleware, fn ($entry): bool => is_string($entry) && str_starts_with($entry, 'throttle:')), "{$routeName} has no throttle.");
    }

    #[Test]
    #[DataProvider('gatedListingRoutes')]
    public function a_signed_in_customer_is_refused_listing_writes_when_customer_auctions_are_disabled(string $routeName, array $parameters): void
    {
        $this->useSetting(type: 'active_auction_for_customer', value: 0);
        $customer = $this->customer();

        $response = $this->actingAs($customer, 'customer')->postJson(route($routeName, $parameters), []);

        $response->assertForbidden();
        $this->assertSame(0, DB::table('auction_products')->where('name', 'like', 'Gate probe%')->count());
    }

    #[Test]
    public function the_api_gate_answers_through_the_response_formatter_and_covers_store_update_and_relaunch(): void
    {
        $middleware = app(AuctionCustomerApiListingAccessMiddleware::class);
        $next = fn () => response()->json(['passed' => true]);

        $this->useSetting(type: 'active_auction_for_customer', value: 0);
        $refused = $middleware->handle(Request::create('/api/v6/customer/auction/products', 'POST'), $next);
        $this->useSetting(type: 'active_auction_for_customer', value: 1);
        $allowed = $middleware->handle(Request::create('/api/v6/customer/auction/products', 'POST'), $next);

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame('auction_customer_listing_disabled_403', json_decode($refused->getContent(), true)['identical_code']);
        $this->assertTrue(json_decode($allowed->getContent(), true)['passed']);

        $gated = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => in_array('POST', $route->methods(), true))
            ->filter(fn ($route): bool => in_array($route->uri(), ['api/v6/auction/products', 'api/v6/auction/products/{id}', 'api/v6/auction/products/{id}/relaunch'], true))
            ->filter(fn ($route): bool => in_array(AuctionCustomerApiListingAccessMiddleware::class, $route->gatherMiddleware(), true));

        $this->assertCount(3, $gated);
    }

    #[Test]
    public function turning_the_fee_on_after_the_auction_ended_keeps_the_winner_and_the_claim(): void
    {
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $winner = $this->customer();
        $second = $this->customer();
        $auction = $this->endedAuction(['entry_fee_required' => null]);
        $this->participate($auction, $winner, ['entry_fee_payment_method' => null]);
        $this->participate($auction, $second, ['entry_fee_payment_method' => null]);
        $winningBid = $this->insertBid($auction, $winner, 200);
        $this->insertBid($auction, $second, 150);
        DB::table('auction_products')->where('id', $auction->id)->update(['winner_user_id' => $winner->id, 'winning_bid_id' => $winningBid]);

        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 1);
        $auction = $auction->fresh();

        $this->assertSame($winningBid, (int) $this->leadBidderService()->resolveLeadBid($auction)->id);
        $this->assertSame($winningBid, (int) $this->leadBidderService()->getHighestActiveBid($auction)->id);
        $this->assertSame($winningBid, (int) $this->leadBidderService()->resolveClaimEligibleBid($auction, (int) $winner->id)->id);
        $this->leadBidderService()->assignNextEligibleBidder($auction);
        $this->assertSame((int) $winner->id, (int) $auction->fresh()->winner_user_id);
    }

    #[Test]
    public function a_live_auction_without_the_fee_snapshot_keeps_accepting_free_bidders_after_the_fee_is_turned_on(): void
    {
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);
        $auction = $this->liveAuction(['entry_fee_required' => null]);
        $bidder = $this->customer();
        $this->assertSame(BidService::OUTCOME_OK, $this->bidService()->place(auction: $auction, userId: (int) $bidder->id, bidAmount: 100, isShopClosed: false)['outcome']);

        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 1);
        $other = $this->customer();
        $lead = $this->leadBidderService()->getHighestActiveBid($auction->fresh());

        $this->assertSame((int) $bidder->id, (int) $lead->user_id);
        $this->assertSame(BidService::OUTCOME_OK, $this->bidService()->place(auction: $auction->fresh(), userId: (int) $other->id, bidAmount: 120, isShopClosed: false)['outcome']);
    }

    #[Test]
    public function an_auction_with_a_zero_starting_price_requires_no_fee_even_with_the_fee_on(): void
    {
        $products = app(ProductService::class);
        $bidder = $this->customer();
        $free = $this->liveAuction(['starting_price' => 0, 'entry_fee_required' => $products->shouldRequireEntryFee(0)]);
        $paid = $this->liveAuction(['starting_price' => 100, 'entry_fee_required' => $products->shouldRequireEntryFee(100)]);

        $this->assertFalse($products->shouldRequireEntryFee(0));
        $this->assertTrue($products->shouldRequireEntryFee(100));
        $this->assertSame(BidService::OUTCOME_OK, $this->bidService()->place(auction: $free, userId: (int) $bidder->id, bidAmount: 10, isShopClosed: false)['outcome']);
        $this->assertSame(BidService::REASON_ENTRY_FEE_REQUIRED, $this->bidService()->place(auction: $paid, userId: (int) $bidder->id, bidAmount: 100, isShopClosed: false)['outcome']);
    }

    public static function unsettledParticipants(): array
    {
        return [
            'free join with no payment method' => [['entry_fee_payment_method' => null]],
            'pending offline fee' => [['entry_fee_payment_method' => EntryFeeService::METHOD_OFFLINE, 'entry_fee_payment_status' => PaymentStatus::PENDING]],
            'denied offline fee' => [['entry_fee_payment_method' => EntryFeeService::METHOD_OFFLINE, 'entry_fee_payment_status' => PaymentStatus::DENIED]],
        ];
    }

    public static function throttledRoutes(): array
    {
        return array_map(fn (string $name): array => [$name], [
            'auction.bids.place',
            'auction.bids.withdraw',
            'auction.bids.rollback',
            'auction.entry-fee.pay',
            'auction.claim.process',
            'auction.participate.payment',
        ]);
    }

    public static function gatedListingRoutes(): array
    {
        return [['auction.acution-create-product.add', []], ['auction.auction-update-product.update', ['id' => 1]]];
    }

    private function paidParticipant(): array
    {
        return [
            'entry_fee_paid_status' => PaymentStatus::PAID,
            'entry_fee_paid_amount' => 20,
            'entry_fee_payment_method' => EntryFeeService::METHOD_WALLET,
            'entry_fee_payment_status' => PaymentStatus::VERIFIED,
        ];
    }

    private function participate(object $auction, User $customer, array $overrides): void
    {
        DB::table('auction_participants')->insert(array_merge([
            'auction_product_id' => $auction->id,
            'user_id' => $customer->id,
            'entry_fee_paid_status' => PaymentStatus::UNPAID,
            'entry_fee_paid_amount' => 0,
            'entry_fee_payment_status' => PaymentStatus::PENDING,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function insertBid(object $auction, User $customer, float $amount): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auction->id,
            'user_id' => $customer->id,
            'bid_amount' => $amount,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function endedAuction(array $overrides = []): AuctionProduct
    {
        return $this->liveAuction($overrides + [
            'start_time' => now()->subDays(2),
            'end_time' => now()->subHour(),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
        ]);
    }

    private function liveAuction(array $overrides = []): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction($overrides + ['entry_fee_required' => 1])->id);
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Bidding Customer',
            'f_name' => 'Bidding',
            'l_name' => 'Customer',
            'email' => "auction.bidding.{$batch}@example.test",
            'phone' => '+1700200'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function bidService(): BidService
    {
        return app(BidService::class);
    }

    private function leadBidderService(): LeadBidderService
    {
        return app(LeadBidderService::class);
    }

    private function useSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => is_array($value) ? json_encode($value) : $value]);
        AppCache::forgetAll();
        RequestMemo::flush();
    }
}
