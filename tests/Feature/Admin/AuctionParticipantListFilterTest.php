<?php

namespace Tests\Feature\Admin;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class AuctionParticipantListFilterTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-auction-participant-filter-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! businessModuleManager()->isAvailableInPanel(BusinessModule::AUCTION)) {
            $this->markTestSkipped('Auction addon is not available in the panel.');
        }

        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        parent::tearDown();
    }

    public function test_the_auction_filter_lists_vendors_with_an_approved_auction(): void
    {
        $auctionVendorId = $this->requireFixture(
            DB::table('auction_products')->where('owner_type', 'seller')->where('approval_status', 'approved')->value('owner_id'),
            'approved vendor auction',
        );
        $vendorWithoutAuction = Seller::query()
            ->whereNotIn('id', DB::table('auction_products')->where('owner_type', 'seller')->select('owner_id'))
            ->first();

        $vendorIds = $this->adminGet(route('admin.people.vendors.vendor-list', ['product_business_module' => BusinessModule::AUCTION]))
            ->viewData('vendors')->getCollection()->pluck('id');

        $this->assertContains((int) $auctionVendorId, $vendorIds->all());

        if ($vendorWithoutAuction !== null) {
            $this->assertNotContains($vendorWithoutAuction->id, $vendorIds->all());
        }
    }

    public function test_the_auction_filter_lists_customers_who_created_an_auction_or_placed_a_bid(): void
    {
        $bidderId = (int) $this->requireFixture(DB::table('auction_bids')->value('user_id'), 'auction bid');
        $creatorId = DB::table('auction_products')->where('owner_type', 'customer')->value('owner_id');
        $outsider = User::query()->create([
            'f_name' => 'Zebulonnoauction',
            'l_name' => 'Customer',
            'phone' => '0190000'.random_int(1000, 9999),
            'email' => 'no-auction-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
        ]);

        $response = $this->adminGet(route('admin.people.customer.list', ['order_business_module' => BusinessModule::AUCTION]));
        $customerIds = $response->viewData('customers')->getCollection()->pluck('id')->all();

        $this->assertContains($bidderId, $customerIds);
        $this->assertNotContains($outsider->id, $customerIds);

        if ($creatorId !== null) {
            $this->assertContains((int) $creatorId, $customerIds);
        }

        $this->assertGreaterThan(0, $response->viewData('totalCustomers'));
    }

    private function adminGet(string $url): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');

        return $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get($url)->assertOk();
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}
