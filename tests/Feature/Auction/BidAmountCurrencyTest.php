<?php

namespace Tests\Feature\Auction;

use App\Models\User;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Bid\BidService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class BidAmountCurrencyTest extends ContractTestCase
{
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const LEADING_BID_USD = 130;

    private const NEXT_MINIMUM_USD = 140;

    private const RATES_WITH_AN_UNEVEN_APP_CURRENCY = [...self::RATES_QUOTED_AGAINST_USD, 'RTO' => 0.7071];

    private static int $bidderBatch = 0;

    protected string $apiPrefix = 'api/v6';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Event::fake([AuctionNewBidPlacedEvent::class, AuctionNewParticipationEvent::class]);
        foreach (['auction_entry_fee_amount_status' => 0, 'auction_entry_fee_amount_value' => 0] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }
        AppCache::forgetAll();
        RequestMemo::flush();
    }

    #[Test]
    public function a_web_bid_equal_to_the_shown_minimum_in_the_session_currency_is_stored_as_the_usd_minimum(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
        $auction = $this->auctionLedAt(usd: self::LEADING_BID_USD);
        $this->useSessionCurrency(code: 'ALT');
        $shownMinimum = (float) webCurrencyConverterOnlyDigit(amount: self::NEXT_MINIMUM_USD);

        $this->assertSame(86.15, $shownMinimum);
        $this->actingAs($this->bidder(), 'customer')
            ->postJson(route('auction.bids.place'), ['auction_product_id' => $auction->id, 'bid_amount' => $shownMinimum])
            ->assertOk()
            ->assertJsonPath('status', 1);

        $this->assertSame((float) self::NEXT_MINIMUM_USD, (float) $auction->fresh()->current_highest_bid_amount);
    }

    #[Test]
    public function a_web_bid_one_minor_unit_under_the_shown_minimum_is_refused(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
        $auction = $this->auctionLedAt(usd: self::LEADING_BID_USD);
        $this->useSessionCurrency(code: 'ALT');

        $response = $this->actingAs($this->bidder(), 'customer')
            ->postJson(route('auction.bids.place'), ['auction_product_id' => $auction->id, 'bid_amount' => 86.14]);

        $response->assertStatus(422)->assertJsonPath('status', 0);
        $this->assertEqualsWithDelta(self::NEXT_MINIMUM_USD, (float) $response->json('minimum_bid_required'), 0.000001);
        $this->assertSame((float) self::LEADING_BID_USD, (float) $auction->fresh()->current_highest_bid_amount);
    }

    #[Test]
    public function a_web_bid_above_the_minimum_is_stored_in_usd(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'BDT');
        $auction = $this->auctionLedAt(usd: self::LEADING_BID_USD);
        $this->useSessionCurrency(code: 'BDT');

        $this->actingAs($this->bidder(), 'customer')
            ->postJson(route('auction.bids.place'), ['auction_product_id' => $auction->id, 'bid_amount' => 12600])
            ->assertOk();

        $this->assertEqualsWithDelta(150, (float) $auction->fresh()->current_highest_bid_amount, 0.000001);
    }

    #[Test]
    public function a_web_rollback_to_the_shown_minimum_is_stored_as_the_usd_minimum(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
        $auction = $this->auctionLedAt(usd: self::LEADING_BID_USD);
        $leader = $this->bidder();
        app(BidService::class)->place(auction: $auction->fresh(), userId: (int) $leader->id, bidAmount: 200, isShopClosed: false);
        $this->useSessionCurrency(code: 'ALT');

        $this->actingAs($leader, 'customer')
            ->postJson(route('auction.bids.rollback'), ['auction_product_id' => $auction->id, 'bid_amount' => (float) webCurrencyConverterOnlyDigit(amount: self::NEXT_MINIMUM_USD)])
            ->assertOk()
            ->assertJsonPath('status', 1);

        $this->assertSame((float) self::NEXT_MINIMUM_USD, (float) $auction->fresh()->current_highest_bid_amount);
    }

    #[Test]
    public function a_v6_rollback_on_an_auction_with_no_maximum_decrement_is_refused(): void
    {
        $this->pinCurrencies(rates: self::RATES_WITH_AN_UNEVEN_APP_CURRENCY, defaultCode: 'BDT');
        $auction = $this->auctionLedAt(usd: self::LEADING_BID_USD, maximumDecrement: 0);
        $leaderId = $this->actingAsApiCustomer();
        app(BidService::class)->place(auction: $auction->fresh(), userId: $leaderId, bidAmount: 200, isShopClosed: false);

        $this->putJson('api/v6/auction/bids/rollback', [
            'auction_product_id' => $auction->id,
            'bid_amount' => 150,
            'currency_code' => 'USD',
        ], ['Accept' => 'application/json', 'X-localization' => 'en'])
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'auction_rollback_not_allowed_403');

        $this->assertSame(200.0, (float) $auction->fresh()->current_highest_bid_amount);
    }

    public static function apiBidCases(): array
    {
        return [
            'the shown minimum in an uneven app currency' => ['RTO', 98.99, true, self::NEXT_MINIMUM_USD],
            'one minor unit under the shown minimum' => ['RTO', 98.98, false, self::LEADING_BID_USD],
            'no currency reads the default currency' => [null, 11760, true, self::NEXT_MINIMUM_USD],
            'a usd bid is taken as usd' => ['USD', 150, true, 150],
        ];
    }

    #[Test]
    #[DataProvider('apiBidCases')]
    public function a_v6_bid_is_read_in_the_sent_currency_and_the_shown_minimum_is_accepted(?string $currencyCode, float $bidAmount, bool $isAccepted, float $expectedHighestUsd): void
    {
        $this->pinCurrencies(rates: self::RATES_WITH_AN_UNEVEN_APP_CURRENCY, defaultCode: 'BDT');
        $auction = $this->auctionLedAt(usd: self::LEADING_BID_USD);
        $this->actingAsApiCustomer();

        $response = $this->apiPost('auction/bids', array_filter([
            'auction_product_id' => $auction->id,
            'bid_amount' => $bidAmount,
            'currency_code' => $currencyCode,
        ], fn ($value): bool => $value !== null));

        $isAccepted
            ? $response->assertOk()->assertJsonPath('identical_code', 'auction_bid_placed_200')
            : $response->assertStatus(422)->assertJsonPath('identical_code', 'auction_bid_below_minimum_422');
        $this->assertEqualsWithDelta($expectedHighestUsd, (float) $auction->fresh()->current_highest_bid_amount, 0.000001);
    }

    #[Test]
    public function a_v6_rollback_to_the_shown_minimum_in_the_sent_currency_is_stored_as_the_usd_minimum(): void
    {
        $this->pinCurrencies(rates: self::RATES_WITH_AN_UNEVEN_APP_CURRENCY, defaultCode: 'BDT');
        $auction = $this->auctionLedAt(usd: self::LEADING_BID_USD);
        $leaderId = $this->actingAsApiCustomer();
        app(BidService::class)->place(auction: $auction->fresh(), userId: $leaderId, bidAmount: 200, isShopClosed: false);

        $this->putJson('api/v6/auction/bids/rollback', [
            'auction_product_id' => $auction->id,
            'bid_amount' => (float) usdToAnotherCurrencyConverter(currencyCode: 'RTO', amount: self::NEXT_MINIMUM_USD),
            'currency_code' => 'RTO',
        ], ['Accept' => 'application/json', 'X-localization' => 'en'])
            ->assertOk()
            ->assertJsonPath('identical_code', 'auction_bid_rolled_back_200');

        $this->assertSame((float) self::NEXT_MINIMUM_USD, (float) $auction->fresh()->current_highest_bid_amount);
    }

    private function auctionLedAt(float $usd, float $maximumDecrement = 100): AuctionProduct
    {
        $auction = AuctionProduct::query()->findOrFail($this->seedAuction(['maximum_decrement_amount' => $maximumDecrement])->id);
        $outcome = app(BidService::class)->place(auction: $auction, userId: (int) $this->bidder()->id, bidAmount: $usd, isShopClosed: false);
        $this->assertSame(BidService::OUTCOME_OK, $outcome['outcome']);

        return $auction->fresh();
    }

    private function bidder(): User
    {
        $batch = ++self::$bidderBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Currency Bidder', 'f_name' => 'Currency', 'l_name' => 'Bidder',
            'email' => "auction.currency.bidder.{$batch}@example.test",
            'phone' => '+1700300'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'), 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
