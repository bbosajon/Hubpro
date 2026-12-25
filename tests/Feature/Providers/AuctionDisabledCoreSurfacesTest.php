<?php

namespace Tests\Feature\Providers;

use App\Contracts\AuctionAccountSummaryProvider;
use App\Contracts\AuctionHomeProductProvider;
use App\Contracts\CustomerAccountDeletionGuard;
use App\Contracts\VendorAccountDeletionGuard;
use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\BusinessModule\NullAuctionAccountSummaryProvider;
use App\Services\BusinessModule\NullAuctionHomeProductProvider;
use App\Services\BusinessModule\NullCustomerAccountDeletionGuard;
use App\Services\BusinessModule\NullVendorAccountDeletionGuard;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Auction\app\Enums\OwnerType;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\TestDatabase;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class AuctionDisabledCoreSurfacesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use SeedsAuctions;

    private const TESTING_ROOT = __DIR__.'/../../../storage/framework/testing/auction-disabled';

    private const STATUSES_FILE = self::TESTING_ROOT.'/modules_statuses.json';

    private const DEFAULT_THEME = 'default';

    private const STUB_ADMIN_LAYOUT = 'layouts/admin/app';

    private const DISABLED_CUSTOMER_SUMMARY = [
        'auction_products_count' => 0,
        'auction_bids_count' => 0,
        'auction_saved_products_count' => 0,
        'show_auction_menu_for_customer' => false,
    ];

    public function createApplication(): Application
    {
        RequestMemo::flush();
        $this->useApiTestEnvironment();
        $this->writeStatusesWithAuctionDisabled();

        $app = require TestDatabase::basePath().'/bootstrap/app.php';

        $this->tolerateModuleFileRedeclarations($app);
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set('modules.activators.file.statuses-file', self::STATUSES_FILE);
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();
        File::deleteDirectory(self::TESTING_ROOT);

        parent::tearDown();
    }

    public function test_auction_is_off_and_core_contracts_fall_back_to_their_null_defaults(): void
    {
        $this->assertFalse(addon_published_status(moduleName: 'Auction'));
        $this->assertFalse(Route::has('auction.index'));
        $this->assertInstanceOf(NullCustomerAccountDeletionGuard::class, app(CustomerAccountDeletionGuard::class));
        $this->assertInstanceOf(NullVendorAccountDeletionGuard::class, app(VendorAccountDeletionGuard::class));
        $this->assertInstanceOf(NullAuctionAccountSummaryProvider::class, app(AuctionAccountSummaryProvider::class));
        $this->assertInstanceOf(NullAuctionHomeProductProvider::class, app(AuctionHomeProductProvider::class));
    }

    public function test_home_page_renders_without_the_auction_section(): void
    {
        $this->bootDefaultTheme();

        $this->get(route('home'))
            ->assertOk()
            ->assertViewHas('auctionProducts', null);
    }

    public function test_v6_customer_profile_answers_zero_auction_counts(): void
    {
        $customer = $this->customer();
        $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);

        $data = $this->getJson('api/v6/customer/profile', $this->actingAsCustomer($customer))
            ->assertOk()
            ->json('content.data');

        $this->assertSame(self::DISABLED_CUSTOMER_SUMMARY, array_intersect_key($data, self::DISABLED_CUSTOMER_SUMMARY));
    }

    public function test_v6_vendor_profile_answers_zero_auction_wallet_and_hidden_menu(): void
    {
        $data = $this->getJson('api/v6/seller/profile', $this->sellerHeaders($this->seller()))
            ->assertOk()
            ->json('content.data');

        $expected = ['show_auction_menu_for_vendor' => false, 'auction_wallet_visible' => false]
            + array_fill_keys(AuctionAccountSummaryProvider::VENDOR_WALLET_AMOUNT_KEYS, 0);

        $this->assertSame($expected, array_intersect_key($data, $expected));
    }

    public function test_v6_vendor_shop_module_totals_carry_no_auction_entry(): void
    {
        $moduleTotals = $this->getJson('api/v6/seller/shop', $this->sellerHeaders($this->seller()))
            ->assertOk()
            ->json('content.data.module_totals');

        $this->assertArrayHasKey(BusinessModule::RETAIL, $moduleTotals);
        $this->assertArrayNotHasKey(BusinessModule::AUCTION, $moduleTotals);
    }

    public function test_web_account_deletion_ignores_auction_obligations(): void
    {
        $customer = $this->customer();
        $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);

        $this->actingAs($customer, 'customer')
            ->from(route('user-account'))
            ->post(route('account-delete', ['id' => $customer->id]))
            ->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }

    public function test_v6_account_deletion_ignores_auction_obligations(): void
    {
        $customer = $this->customer();
        $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);

        $this->deleteJson('api/v6/customer/account', [], $this->actingAsCustomer($customer))
            ->assertOk()
            ->assertJsonPath('identical_code', config('response.account_deleted.identical_code'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }

    public function test_v6_vendor_account_deletion_ignores_auction_obligations(): void
    {
        $seller = $this->deletableSeller();
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller->id]);

        $this->deleteJson('api/v6/seller/account', [], [...$this->sellerHeaders($seller), 'lang' => 'en'])
            ->assertOk()
            ->assertJsonPath('identical_code', config('response.account_deleted.identical_code'));

        $this->assertDatabaseMissing('sellers', ['id' => $seller->id]);
    }

    public function test_admin_customer_deletion_ignores_auction_obligations(): void
    {
        $customer = $this->customer();
        $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);
        $this->stubAdminLayout();

        $this->actingAs($this->admin(), 'admin')
            ->delete(route('admin.people.customer.delete', ['id' => $customer->id]))
            ->assertRedirect();

        $this->assertSame(['success'], collect(session(ToastMagic::SESSION_KEY, []))->pluck('type')->all());
        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }

    private function writeStatusesWithAuctionDisabled(): void
    {
        $statuses = json_decode((string) file_get_contents(TestDatabase::basePath().'/modules_statuses.json'), true) ?: [];
        $statuses['Auction'] = false;

        if (! is_dir(self::TESTING_ROOT)) {
            mkdir(self::TESTING_ROOT, 0755, true);
        }

        file_put_contents(self::STATUSES_FILE, json_encode($statuses, JSON_PRETTY_PRINT));
    }

    private function bootDefaultTheme(): void
    {
        $themePath = base_path('resources/themes/'.self::DEFAULT_THEME);

        config(['app.theme' => self::DEFAULT_THEME]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function stubAdminLayout(): void
    {
        $path = self::TESTING_ROOT.'/views/'.self::STUB_ADMIN_LAYOUT.'.blade.php';

        File::ensureDirectoryExists(dirname($path));
        File::put($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::TESTING_ROOT.'/views');
        View::getFinder()->flush();
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Auction',
            'l_name' => 'Disabled',
            'phone' => '0170000'.random_int(1000, 9999),
            'email' => 'auction-disabled-'.random_int(1000, 999999).'@example.com',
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

    private function deletableSeller(): Seller
    {
        return Seller::query()->findOrFail(DB::table('sellers')->insertGetId([
            'f_name' => 'Auction',
            'l_name' => 'Disabled',
            'phone' => '+1700'.random_int(1000000, 9999999),
            'email' => 'auction-disabled-seller-'.Str::lower(Str::random(8)).'@example.com',
            'password' => bcrypt('12345678'),
            'status' => 'approved',
            'auth_token' => Str::random(50),
            'created_at' => now(),
            'updated_at' => now(),
        ]));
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
}
