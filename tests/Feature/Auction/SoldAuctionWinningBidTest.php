<?php

namespace Tests\Feature\Auction;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionProduct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class SoldAuctionWinningBidTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const EXPIRED_TOP_BID = 80;

    private const RUNNER_UP_WINNING_BID = 75;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    public static function themes(): array
    {
        return ['default' => ['default'], 'theme_aster' => ['theme_aster']];
    }

    #[Test]
    public function a_sold_auction_reports_the_reassigned_winners_bid_and_keeps_the_highest_bid(): void
    {
        [$expiredBidder, $winner] = $this->customers();
        $auction = $this->seedReassignedSale(expiredBidderId: $expiredBidder->id, winnerId: $winner->id);

        $product = AuctionProduct::query()->with('winningBid')->findOrFail($auction->id);

        $this->assertSame((float) self::RUNNER_UP_WINNING_BID, $product->getSoldBidAmount());
        $this->assertSame((float) self::EXPIRED_TOP_BID, (float) $product->current_highest_bid_amount);
    }

    #[Test]
    public function a_live_or_cancelled_auction_has_no_sold_bid_amount(): void
    {
        [$expiredBidder, $winner] = $this->customers();
        $live = $this->seedAuction();
        $cancelled = $this->seedReassignedSale(expiredBidderId: $expiredBidder->id, winnerId: $winner->id, overrides: ['is_canceled' => 1]);

        $this->assertNull(AuctionProduct::query()->with('winningBid')->findOrFail($live->id)->getSoldBidAmount());
        $this->assertNull(AuctionProduct::query()->with('winningBid')->findOrFail($cancelled->id)->getSoldBidAmount());
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function the_storefront_detail_shows_the_winning_bid_of_a_sold_auction(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        [$expiredBidder, $winner] = $this->customers();
        $auction = $this->seedReassignedSale(expiredBidderId: $expiredBidder->id, winnerId: $winner->id);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $auction->slug]));

        $response->assertOk()
            ->assertViewHas('card', fn (array $card): bool => $card['soldBidAmount'] === (float) self::RUNNER_UP_WINNING_BID)
            ->assertSee('Winning Bid');
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function a_live_auction_detail_keeps_the_highest_bid_label(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $auction = $this->seedAuction(['current_highest_bid_amount' => self::EXPIRED_TOP_BID]);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $auction->slug]));

        $response->assertOk()
            ->assertViewHas('card', fn (array $card): bool => $card['soldBidAmount'] === null)
            ->assertDontSee('Winning Bid');
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function the_owners_profile_detail_shows_the_winning_bid_of_a_sold_auction(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        [$expiredBidder, $winner, $owner] = $this->customers(count: 3);
        $auction = $this->seedReassignedSale(expiredBidderId: $expiredBidder->id, winnerId: $winner->id, overrides: [
            'owner_type' => OwnerType::CUSTOMER,
            'owner_id' => $owner->id,
        ]);

        $response = $this->actingAs($owner, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.profile-view.author-product-details', ['slug' => $auction->slug]));

        $response->assertOk()
            ->assertViewHas('soldBidAmount', (float) self::RUNNER_UP_WINNING_BID)
            ->assertSee('Winning Bid');
    }

    private function seedReassignedSale(int $expiredBidderId, int $winnerId, array $overrides = []): object
    {
        $auction = $this->seedAuction([
            'start_time' => now()->subHours(3),
            'end_time' => now()->subMinutes(10),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            ...$overrides,
        ]);

        $this->seedBid(auctionId: $auction->id, userId: $expiredBidderId, amount: self::EXPIRED_TOP_BID, claimStartedAt: now()->subHours(2));
        $winningBidId = $this->seedBid(auctionId: $auction->id, userId: $winnerId, amount: self::RUNNER_UP_WINNING_BID, claimStartedAt: now()->subMinutes(5));

        DB::table('auction_products')->where('id', $auction->id)->update([
            'current_highest_bid_amount' => self::EXPIRED_TOP_BID,
            'winner_user_id' => $winnerId,
            'winning_bid_id' => $winningBidId,
        ]);

        return $auction;
    }

    private function seedBid(int $auctionId, int $userId, float $amount, mixed $claimStartedAt): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_auto_bid' => 0,
            'is_withdraw_bid' => 0,
            'is_rollback_bid' => 0,
            'claim_start_time' => $claimStartedAt,
            'bid_time' => now()->subHours(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function bootTheme(string $theme): void
    {
        config(['app.theme' => $theme]);

        $themePath = base_path('resources/themes/'.$theme);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function customers(int $count = 2): array
    {
        $customers = User::query()->where('is_active', 1)->orderBy('id')->limit($count)->get();

        if ($customers->count() < $count) {
            $this->markTestSkipped('The test database needs '.$count.' active customers.');
        }

        return $customers->all();
    }
}
