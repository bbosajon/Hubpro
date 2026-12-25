<?php

namespace Tests\Feature\Analytics;

use App\Enums\ExportFileNames\Admin\Analytics;
use App\Exports\Analytics\ProductDetailsExport;
use App\Exports\Analytics\VendorProductDetailsExport;
use App\Models\Admin;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\ProductAnalyticsService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class AuctionProductOverviewTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31', 'business_module' => 'auction'];

    private const REPORT_PERMISSIONS = ['reports.operations', 'retail.dashboard'];

    private const IN_PERIOD = '2031-05-10 10:00:00';

    private const PREVIOUS_PERIOD = '2031-04-10 10:00:00';

    private const AFTER_PERIOD = '2031-07-10 10:00:00';

    private int $sequence = 0;

    private Seller $seller;

    private Seller $otherSeller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $this->applyHttpViewSettings();
        Cache::flush();
        session(['local' => 'en']);
        $this->pinBusinessSettings(['auction_feature_status' => 1, 'active_auction_for_vendor' => 1]);
        $sellers = Seller::query()->orderBy('id')->limit(2)->get();

        if ($sellers->count() < 2) {
            $this->markTestSkipped('Two sellers are required.');
        }

        [$this->seller, $this->otherSeller] = [$sellers[0], $sellers[1]];
        $this->seedAuctions();
    }

    public function test_admin_sees_the_sales_and_revenue_of_auctions_created_in_the_period(): void
    {
        $response = $this->adminPage()->assertOk();
        $totals = app(ProductAnalyticsService::class)->getPerformanceSummary(from: Carbon::parse('2031-05-01'), to: Carbon::parse('2031-05-31 23:59:59'), limit: 8)['totals'];

        $this->assertTrue($response->viewData('isAuctionReport'));
        $this->assertSame('3', $response->viewData('totals')[1]['value']);
        $this->assertEqualsWithDelta(300.0, $totals['sales'], 0.0001);
        $this->assertEqualsWithDelta(250.0, $totals['revenue'], 0.0001);
        $this->assertEqualsWithDelta(200.0, $totals['inhouse_sales'], 0.0001);
        $this->assertEqualsWithDelta(70.0, $totals['vendor_sales'], 0.0001);
        $this->assertEqualsWithDelta(30.0, $totals['customer_sales'], 0.0001);
        $this->assertSame(3, $totals['orders']);
    }

    public function test_admin_top_lists_rank_winning_bids_and_label_the_owner(): void
    {
        $performance = $this->adminPage()->viewData('performance');
        $rows = $performance['lists']['sales'];

        $this->assertSame(['AOT Inhouse sold', 'AOT Vendor sold', 'AOT Customer sold'], array_column($rows, 'name'));
        $this->assertSame(['In-house', 'Vendor', 'Customer'], array_column($rows, 'owner_label'));
    }

    public function test_admin_page_replaces_stock_and_margin_with_auction_figures(): void
    {
        $response = $this->adminPage();

        $response->assertSee('Sold auctions')->assertDontSee('Out of stock')->assertDontSee('In-house margin');
        $this->assertSame(['In-house orders'], array_column($response->viewData('inhouse')['cards'], 'label'));
        $this->assertArrayHasKey('customer', $response->viewData('portfolio'));
    }

    public function test_admin_page_shows_no_revenue_figures_in_any_module(): void
    {
        foreach (['all', 'retail', 'wholesale', 'auction'] as $module) {
            $response = $this->adminPage(['business_module' => $module])->assertOk();

            $this->assertSame(['Total sales', 'Total orders'], array_column($response->viewData('totals'), 'label'));
            $response->assertDontSee('Total revenue')->assertDontSee('In-house revenue')->assertDontSee('How total revenue is made up');
        }

        $this->assertSame(['In-house orders', 'In-house item sales', 'In-house margin'], array_column($this->adminPage(['business_module' => 'retail'])->viewData('inhouse')['cards'], 'label'));
    }

    public function test_admin_details_show_only_period_sales_and_the_auction_status(): void
    {
        $rows = collect($this->adminPage(['search' => 'AOT'])->viewData('productRows'))->keyBy('name');

        $this->assertSame('Sold', $rows['AOT Inhouse sold']['status']['label']);
        $this->assertSame('Customer', $rows['AOT Customer sold']['owner_label']);
        $this->assertSame('Unsold', $rows['AOT Vendor unsold']['status']['label']);
        $this->assertSame('In review', $rows['AOT Vendor pending']['status']['label']);
        $this->assertSame('0', $rows['AOT Vendor previous']['orders']);
    }

    public function test_admin_details_name_the_customer_who_owns_a_customer_auction(): void
    {
        $customer = $this->requireFixture(DB::table('users')->where('id', 1)->first(['id', 'f_name', 'l_name']), 'customer');
        $rows = collect($this->adminPage(['search' => 'AOT'])->viewData('productRows'))->keyBy('name');

        $this->assertSame(trim($customer->f_name.' '.$customer->l_name), $rows['AOT Customer sold']['store']);
        $this->assertSame(route('admin.people.customer.view', ['user_id' => 1]), $rows['AOT Customer sold']['store_url']);
    }

    public function test_previous_period_is_used_for_growth_and_not_for_the_current_totals(): void
    {
        $totals = $this->adminPage()->viewData('totals');

        $this->assertSame('3', $totals[1]['value']);
        $this->assertSame('up', $totals[1]['growth']['direction']);
    }

    public function test_saved_auctions_replace_the_wishlist_section(): void
    {
        $response = $this->adminPage();
        $wishlist = $response->viewData('wishlist');

        $response->assertSee('Most saved auctions')->assertDontSee('Most wishlisted products');
        $this->assertSame('1', $wishlist['total']);
        $this->assertSame('Saved auctions', $wishlist['chart']['currentLabel']);
    }

    public function test_vendor_sees_only_their_own_auctions(): void
    {
        $response = $this->actingAs($this->seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.products', self::PERIOD))->assertOk();

        $this->assertTrue($response->viewData('isAuctionReport'));
        $this->assertSame('1', $response->viewData('totals')[1]['value']);
        $this->assertSame(['AOT Vendor sold'], array_column($response->viewData('topProducts')['lists']['sales'], 'name'));
        $this->assertNotContains('AOT Other vendor', array_column($response->viewData('productRows'), 'name'));
        $this->assertNotContains('AOT Inhouse sold', array_column($response->viewData('productRows'), 'name'));
        $response->assertDontSee('Rating distribution')->assertDontSee('Out of stock');
    }

    public function test_vendor_export_lists_only_their_auctions_without_stock_or_rating(): void
    {
        Excel::fake();

        $this->actingAs($this->seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.products.export', self::PERIOD + ['search' => 'AOT']))->assertOk();

        Excel::assertDownloaded(Analytics::VENDOR_PRODUCT_DETAILS, function (VendorProductDetailsExport $export): bool {
            $section = $export->view()->getData()['sections'][0];

            return ! in_array('Stock', $section['headers'], true)
                && ! in_array('Rating', $section['headers'], true)
                && ! in_array('AOT Other vendor', array_column($section['rows'], 1), true)
                && in_array('AOT Vendor sold', array_column($section['rows'], 1), true);
        });
    }

    public function test_admin_export_lists_auctions_with_their_owner_and_no_stock(): void
    {
        Excel::fake();
        config(['exports.queue_threshold' => 1000000]);
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.analytics.product-overview.export', self::PERIOD + ['search' => 'AOT']))->assertOk();

        Excel::assertDownloaded('product-details.xlsx', function (ProductDetailsExport $export): bool {
            $section = $export->view()->getData()['sections'][0];
            $owners = array_column($section['rows'], 2, 1);

            return ! in_array('Stock', $section['headers'], true)
                && in_array('Saved', $section['headers'], true)
                && $owners['AOT Customer sold'] === 'Customer'
                && $owners['AOT Inhouse sold'] === 'In-house';
        });
    }

    public function test_all_modules_adds_auctions_to_every_product_figure_and_hides_out_of_stock(): void
    {
        $all = $this->adminPage(['business_module' => 'all', 'search' => 'AOT']);
        $count = fn (string $module): int => (int) str_replace(',', '', $this->adminPage(['business_module' => $module])->viewData('portfolio')['total']);
        $rows = collect($all->viewData('productRows'))->keyBy('name');

        $this->assertFalse($all->viewData('isAuctionReport'));
        $this->assertFalse($all->viewData('portfolio')['out_of_stock']['is_shown']);
        $this->assertSame($count('retail') + $count('wholesale') + $count('auction'), (int) str_replace(',', '', $all->viewData('portfolio')['total']));
        $this->assertArrayHasKey('customer', $all->viewData('portfolio'));
        $this->assertTrue($all->viewData('hasModuleColumn'));
        $this->assertSame('Auction', $rows['AOT Inhouse sold']['module']);
        $this->assertSame('Customer', $rows['AOT Customer sold']['owner_label']);
        $this->assertSame(7, $all->viewData('products')->total());
        $this->assertSame(3, (int) collect($all->viewData('performance')['lists']['orders'])->filter(fn (array $row): bool => str_starts_with($row['name'], 'AOT'))->count());
    }

    public function test_vendor_all_modules_adds_their_own_auctions_only(): void
    {
        $vendorPage = fn (array $query) => $this->actingAs($this->seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.products', $query + self::PERIOD))->assertOk();
        $all = $vendorPage(['business_module' => 'all', 'search' => 'AOT']);
        $auction = $vendorPage(['business_module' => 'auction', 'search' => 'AOT']);
        $names = array_column($all->viewData('productRows'), 'name');

        $this->assertFalse($all->viewData('isAuctionReport'));
        $this->assertContains('AOT Vendor sold', $names);
        $this->assertNotContains('AOT Inhouse sold', $names);
        $this->assertNotContains('AOT Other vendor', $names);
        $this->assertSame($auction->viewData('products')->total(), $all->viewData('products')->total());
        $this->assertSame(['Auction'], array_values(array_unique(array_column($all->viewData('productRows'), 'module'))));
    }

    public function test_retail_and_wholesale_keep_the_out_of_stock_card(): void
    {
        foreach (['retail', 'wholesale'] as $module) {
            $response = $this->adminPage(['business_module' => $module]);

            $this->assertFalse($response->viewData('isAuctionReport'));
            $this->assertTrue($response->viewData('portfolio')['out_of_stock']['is_shown']);
            $response->assertSee('Out of stock')->assertDontSee('Sold auctions');
        }

        $this->adminPage(['business_module' => 'retail'])->assertSee('Most wishlisted products');
    }

    public function test_the_vendor_out_of_stock_card_follows_the_module(): void
    {
        $vendorPage = fn (string $module) => $this->actingAs($this->seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.products', ['business_module' => $module] + self::PERIOD));

        $this->assertFalse($vendorPage('all')->viewData('portfolio')['out_of_stock']['is_shown']);
        $vendorPage('all')->assertDontSee('Auctions are not included here');

        foreach (['retail', 'wholesale'] as $module) {
            $this->assertTrue($vendorPage($module)->viewData('portfolio')['out_of_stock']['is_shown']);
            $vendorPage($module)->assertSee('Out of stock');
        }
    }

    public function test_a_vendor_with_auctions_switched_off_sees_no_auction_data(): void
    {
        $this->pinBusinessSetting(type: 'active_auction_for_vendor', value: 0);

        $response = $this->actingAs($this->seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.products', self::PERIOD));

        $this->assertFalse($response->viewData('isAuctionReport'));
        $this->assertNotContains('AOT Vendor sold', array_column($response->viewData('productRows'), 'name'));
    }

    public function test_an_employee_without_auction_access_sees_no_auction_data(): void
    {
        $employee = $this->employeeWithoutAuctionAccess();

        $response = $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.analytics.product-overview', self::PERIOD));

        $this->assertFalse($response->viewData('isAuctionReport'));
        $this->assertSame('0', $response->viewData('totals')[1]['value']);

        $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.analytics.product-overview.export', self::PERIOD))
            ->assertForbidden();
    }

    private function employeeWithoutAuctionAccess(): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'AOT reports only',
            'module_access' => json_encode(self::REPORT_PERMISSIONS),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $adminId = DB::table('admins')->insertGetId([
            'name' => 'AOT employee',
            'email' => 'aot-employee-'.uniqid().'@example.test',
            'phone' => '0199'.random_int(1000000, 9999999),
            'admin_role_id' => $roleId,
            'password' => 'x',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Admin::query()->findOrFail($adminId);
    }

    private function adminPage(array $query = [])
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');

        return $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.analytics.product-overview', $query + self::PERIOD));
    }

    private function seedAuctions(): void
    {
        $inhouse = $this->auction(name: 'AOT Inhouse sold', ownerType: OwnerType::ADMIN, ownerId: 1, createdAt: self::IN_PERIOD, status: AuctionStatus::PURCHASE_COMPLETE, bid: 200);
        $this->auction(name: 'AOT Vendor sold', ownerType: OwnerType::SELLER, ownerId: $this->seller->id, createdAt: self::IN_PERIOD, status: AuctionStatus::DELIVERED, bid: 70, commission: 30);
        $this->auction(name: 'AOT Customer sold', ownerType: OwnerType::CUSTOMER, ownerId: 1, createdAt: self::IN_PERIOD, status: AuctionStatus::ON_THE_WAY, bid: 30, commission: 20);
        $this->auction(name: 'AOT Vendor unsold', ownerType: OwnerType::SELLER, ownerId: $this->seller->id, createdAt: self::IN_PERIOD, status: AuctionStatus::UNSOLD);
        $this->auction(name: 'AOT Vendor pending', ownerType: OwnerType::SELLER, ownerId: $this->seller->id, createdAt: self::IN_PERIOD, status: AuctionStatus::UPCOMING, approval: ApprovalStatus::PENDING, activeStatus: 0);
        $this->auction(name: 'AOT Vendor previous', ownerType: OwnerType::SELLER, ownerId: $this->seller->id, createdAt: self::PREVIOUS_PERIOD, status: AuctionStatus::PURCHASE_COMPLETE, bid: 45);
        $this->auction(name: 'AOT Other vendor', ownerType: OwnerType::SELLER, ownerId: $this->otherSeller->id, createdAt: self::AFTER_PERIOD, status: AuctionStatus::PURCHASE_COMPLETE, bid: 900);

        DB::table('auction_saved_products')->insert(['auction_product_id' => $inhouse, 'user_id' => 1, 'created_at' => self::IN_PERIOD, 'updated_at' => self::IN_PERIOD]);
    }

    private function auction(string $name, string $ownerType, int $ownerId, string $createdAt, string $status, ?float $bid = null, float $commission = 0, string $approval = ApprovalStatus::APPROVED, int $activeStatus = 1): int
    {
        $this->sequence++;
        $auctionId = DB::table('auction_products')->insertGetId([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'name' => $name,
            'slug' => 'aot-'.$this->sequence.'-'.uniqid(),
            'category_id' => 1,
            'item_condition' => 'new',
            'product_type' => 'physical',
            'status' => $activeStatus,
            'approval_status' => $approval,
            'auction_current_status' => $status,
            'admin_commission' => $commission,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        if ($bid !== null) {
            $bidId = DB::table('auction_bids')->insertGetId(['auction_product_id' => $auctionId, 'user_id' => 1, 'bid_amount' => $bid, 'bid_time' => $createdAt, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
            DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => 1, 'winning_bid_id' => $bidId]);
        }

        return $auctionId;
    }
}
