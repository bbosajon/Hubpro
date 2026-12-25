<?php

namespace Tests\Feature\Providers;

use App\Contracts\AuctionAccountSummaryProvider;
use App\Contracts\AuctionHomeProductProvider;
use App\Contracts\CustomerAccountDeletionGuard;
use App\Contracts\VendorAccountDeletionGuard;
use App\Enums\AuthErrorCode;
use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\BusinessModule\NullAuctionAccountSummaryProvider;
use App\Traits\AccountDeletionBlockMessageTrait;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Auction\app\Services\New\AccountSummaryProvider;
use Modules\Auction\app\Services\New\CustomerAccountDeletionGuard as AuctionCustomerAccountDeletionGuard;
use Modules\Auction\app\Services\New\HomeProductProvider;
use Modules\Auction\app\Services\New\VendorAccountDeletionGuard as AuctionVendorAccountDeletionGuard;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class AuctionCoreContractBindingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use SeedsAuctions;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/auction-contract-binding-views';

    private const STUB_ADMIN_LAYOUT = 'layouts/admin/app';

    private const ACTIVE_AUCTION_REASON = 'response.account_delete_auction_active';

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();

        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('The Auction addon is not published.');
        }

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();
        File::deleteDirectory(self::STUB_VIEW_ROOT);
        RequestMemo::flush();

        parent::tearDown();
    }

    public function test_auction_binds_its_implementations_of_the_core_contracts(): void
    {
        $this->assertInstanceOf(AuctionCustomerAccountDeletionGuard::class, app(CustomerAccountDeletionGuard::class));
        $this->assertInstanceOf(AuctionVendorAccountDeletionGuard::class, app(VendorAccountDeletionGuard::class));
        $this->assertInstanceOf(AccountSummaryProvider::class, app(AuctionAccountSummaryProvider::class));
        $this->assertInstanceOf(HomeProductProvider::class, app(AuctionHomeProductProvider::class));
    }

    public function test_summaries_keep_the_keys_of_the_disabled_shape(): void
    {
        $customer = $this->customer();
        $this->joinAuction(auctionId: $this->seedAuction()->id, userId: $customer->id);
        $seller = $this->seller();
        $nullProvider = new NullAuctionAccountSummaryProvider;
        $provider = app(AuctionAccountSummaryProvider::class);

        $customerSummary = $provider->customerSummary(customerId: $customer->id);

        $this->assertSame(array_keys($nullProvider->customerSummary(customerId: $customer->id)), array_keys($customerSummary));
        $this->assertSame(1, $customerSummary['auction_bids_count']);
        $this->assertTrue($customerSummary['show_auction_menu_for_customer']);
        $this->assertSame(array_keys($nullProvider->vendorSummary(sellerId: $seller->id)), array_keys($provider->vendorSummary(sellerId: $seller->id)));
    }

    public function test_controllers_word_every_blocking_reason_with_its_response_message(): void
    {
        $wording = new class
        {
            use AccountDeletionBlockMessageTrait;

            public function messageFor(string $blockingReason): string
            {
                return $this->accountDeletionBlockMessage(blockingReason: $blockingReason);
            }
        };

        foreach (array_keys(config('response')) as $key) {
            if (! str_starts_with($key, 'account_delete_auction_')) {
                continue;
            }

            $this->assertSame(config('response.'.$key.'.message'), $wording->messageFor(blockingReason: 'response.'.$key));
        }
    }

    public function test_admin_customer_deletion_blocked_by_an_active_auction_shows_the_message_not_the_key(): void
    {
        $customer = $this->customer();
        $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);
        $this->stubAdminLayout();

        $this->actingAs($this->admin(), 'admin')
            ->delete(route('admin.people.customer.delete', ['id' => $customer->id]))
            ->assertRedirect();

        $toasts = collect(session(ToastMagic::SESSION_KEY, []));

        $this->assertSame(['error'], $toasts->pluck('type')->all());
        $this->assertSame([config(self::ACTIVE_AUCTION_REASON.'.message')], $toasts->pluck('message')->all());
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_v6_account_deletion_blocked_by_an_active_auction_answers_the_response_config(): void
    {
        $customer = $this->customer();
        $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);

        $this->deleteJson('api/v6/customer/account', [], $this->actingAsCustomer($customer))
            ->assertForbidden()
            ->assertJsonPath('identical_code', config(self::ACTIVE_AUCTION_REASON.'.identical_code'))
            ->assertJsonPath('errors.0.error_code', AuthErrorCode::ACCOUNT_DELETE_BLOCKED);

        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_v6_customer_profile_carries_the_auction_summary(): void
    {
        $customer = $this->customer();
        $this->joinAuction(auctionId: $this->seedAuction()->id, userId: $customer->id);

        $this->getJson('api/v6/customer/profile', $this->actingAsCustomer($customer))
            ->assertOk()
            ->assertJsonPath('content.data.auction_bids_count', 1)
            ->assertJsonPath('content.data.show_auction_menu_for_customer', true);
    }

    public function test_v6_vendor_shop_module_totals_follow_the_auction_panel_availability(): void
    {
        $moduleTotals = $this->getJson('api/v6/seller/shop', $this->sellerHeaders($this->seller()))
            ->assertOk()
            ->json('content.data.module_totals');

        if (! businessModuleManager()->isAvailableInPanel(BusinessModule::AUCTION)) {
            $this->assertArrayNotHasKey(BusinessModule::AUCTION, $moduleTotals);

            return;
        }

        $this->assertSame(['total_auction_created', 'total_delivered'], array_keys($moduleTotals[BusinessModule::AUCTION]));
    }

    public function test_home_products_follow_the_auction_feature_switch(): void
    {
        $products = app(AuctionHomeProductProvider::class)->homeProducts(limit: 8, withCustomerActivity: false);

        if (! getWebConfig(name: 'auction_feature_status')) {
            $this->assertNull($products);

            return;
        }

        $this->assertInstanceOf(Collection::class, $products);
        $this->assertLessThanOrEqual(8, $products->count());
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_ADMIN_LAYOUT.'.blade.php';

        File::ensureDirectoryExists(dirname($path));
        File::put($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Auction',
            'l_name' => 'Enabled',
            'phone' => '0180000'.random_int(1000, 9999),
            'email' => 'auction-enabled-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);
    }

    private function seller(): Seller
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->whereHas('shop')->first(),
            'an approved seller with a shop',
        );

        $seller->forceFill(['auth_token' => Str::random(50)])->save();

        return $seller->fresh();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function placeBid(int $auctionId, int $userId): void
    {
        DB::table('auction_bids')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => 150,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function joinAuction(int $auctionId, int $userId): void
    {
        DB::table('auction_participants')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'entry_fee_paid_status' => 'paid',
            'entry_fee_paid_amount' => 0,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
