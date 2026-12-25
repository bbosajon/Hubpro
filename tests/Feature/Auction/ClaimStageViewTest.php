<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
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
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Services\New\Bid\LeadBidderService;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class ClaimStageViewTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const CLAIM_MINUTES = 120;

    private const DELIVERED_LOCK_MESSAGE = 'Payment status cannot be changed once the auction is delivered';

    private array $languageFiles = [];

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        DB::table('business_settings')->updateOrInsert(['type' => 'auction_entry_fee_amount_status'], ['value' => 0]);
        $this->putAuctionSetting(type: 'auction_winner_claim_time_limit', value: ['status' => 1, 'value' => self::CLAIM_MINUTES, 'unit' => 'minute']);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_list_and_detail_show_waiting_for_winner_for_an_ended_auction_without_a_winner(): void
    {
        $admin = $this->superAdmin();
        $auctionId = $this->endedAuctionWithoutWinner(ownerType: OwnerType::ADMIN, ownerId: 1);

        $list = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.list', ['type' => 'inhouse', 'auction_status' => AuctionStatus::READY_TO_CLAIM, 'searchValue' => (string) $auctionId]))
            ->assertOk();

        $this->assertSame(LeadBidderService::CLAIM_STAGE_WAITING_FOR_WINNER, $list->viewData('claimStages')[$auctionId]['stage'] ?? null);
        $list->assertSee('Waiting for winner');

        $detail = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.view', ['id' => $auctionId]))
            ->assertOk();

        $this->assertSame(LeadBidderService::CLAIM_STAGE_WAITING_FOR_WINNER, $detail->viewData('claimStage')['stage']);
        $detail->assertSee('Waiting for winner')->assertDontSee('Claim Expired');
    }

    #[Test]
    public function the_vendor_detail_shows_waiting_for_winner_and_locks_the_payment_toggle_once_delivered(): void
    {
        $vendor = Seller::query()->where('status', 'approved')->orderBy('id')->first();

        if ($vendor === null) {
            $this->markTestSkipped('The test database has no approved vendor.');
        }

        $waitingId = $this->endedAuctionWithoutWinner(ownerType: OwnerType::SELLER, ownerId: (int) $vendor->id);

        $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.auction.products.view', ['id' => $waitingId]))
            ->assertOk()
            ->assertViewHas('claimStage', fn (?array $stage): bool => ($stage['stage'] ?? null) === LeadBidderService::CLAIM_STAGE_WAITING_FOR_WINNER)
            ->assertSee('Waiting for winner');

        $deliveredId = $this->deliveredAuction(ownerType: OwnerType::SELLER, ownerId: (int) $vendor->id);

        $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.auction.products.view', ['id' => $deliveredId]))
            ->assertOk()
            ->assertSee(self::DELIVERED_LOCK_MESSAGE);
    }

    #[Test]
    public function the_admin_detail_locks_the_payment_toggle_once_delivered(): void
    {
        $deliveredId = $this->deliveredAuction(ownerType: OwnerType::ADMIN, ownerId: 1);

        $this->actingAs($this->superAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.view', ['id' => $deliveredId]))
            ->assertOk()
            ->assertSee(self::DELIVERED_LOCK_MESSAGE);
    }

    public static function themes(): array
    {
        return ['default' => ['default'], 'theme_aster' => ['theme_aster']];
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function the_storefront_detail_shows_waiting_for_winner_from_the_shared_stage(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->putAuctionSetting(type: 'auction_expired_visibility_duration', value: ['status' => 0, 'value' => 10, 'unit' => 'day']);
        $auctionId = $this->endedAuctionWithoutWinner(ownerType: OwnerType::ADMIN, ownerId: 1);
        $slug = DB::table('auction_products')->where('id', $auctionId)->value('slug');

        $response = $this->withSession(['local' => 'en'])->get(route('auction.product-details', ['slug' => $slug]));

        if ($response->isRedirect()) {
            $this->markTestSkipped('The storefront auction detail is not visible on this database.');
        }

        $response->assertOk()
            ->assertViewHas('claimStage', fn (?array $stage): bool => ($stage['stage'] ?? null) === LeadBidderService::CLAIM_STAGE_WAITING_FOR_WINNER)
            ->assertSee('Waiting for winner');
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

    private function endedAuctionWithoutWinner(string $ownerType, int $ownerId): int
    {
        $auction = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'start_time' => now()->subDay(),
            'end_time' => now()->subMinutes(self::CLAIM_MINUTES * 3),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'total_bids' => 1,
            'current_highest_bid_amount' => 150,
        ]);
        $this->insertBid(auctionId: $auction->id, userId: (int) $this->customer()->id);

        return $auction->id;
    }

    private function deliveredAuction(string $ownerType, int $ownerId): int
    {
        $winner = $this->customer();
        $auction = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'delivery_status' => DeliveryStatus::DELIVERED,
            'current_highest_bid_amount' => 150,
            'winner_user_id' => $winner->id,
        ]);
        $bidId = $this->insertBid(auctionId: $auction->id, userId: (int) $winner->id);
        DB::table('auction_products')->where('id', $auction->id)->update(['winning_bid_id' => $bidId]);
        DB::table('auction_transactions')->insert([
            'transaction_id' => uniqid('claim-stage-view-', true),
            'auction_product_id' => $auction->id,
            'user_id' => $winner->id,
            'bid_id' => $bidId,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => 150,
            'payment_method' => ClaimService::METHOD_CASH_ON_DELIVERY,
            'payment_status' => PaymentStatus::PAID,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $auction->id;
    }

    private function insertBid(int $auctionId, int $userId): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => 150,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2),
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Claim Stage View Customer',
            'f_name' => 'Claim',
            'l_name' => 'View',
            'email' => "auction.claim.stage.view.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700700'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::query()->where('admin_role_id', 1)->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no master admin.');
        }

        $this->applyHttpViewSettings();

        return $admin;
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
