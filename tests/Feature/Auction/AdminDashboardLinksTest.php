<?php

namespace Tests\Feature\Auction;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Models\Admin;
use Illuminate\Support\Facades\URL;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\ContractTestCase;

class AdminDashboardLinksTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use RequiresAuctionAddon;

    private const TEST_ROOT_URL = 'http://localhost';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => self::TEST_ROOT_URL]);
        URL::forceRootUrl(self::TEST_ROOT_URL);
    }

    protected function tearDown(): void
    {
        URL::forceRootUrl(null);

        parent::tearDown();
    }

    #[Test]
    public function figures_counting_every_owner_open_no_list(): void
    {
        $html = $this->getDashboardAsAdmin();

        foreach ([AuctionStatus::LIVE, AuctionStatus::UPCOMING, AuctionStatus::READY_TO_CLAIM, AuctionStatus::PURCHASE_COMPLETE, AuctionStatus::ON_THE_WAY, AuctionStatus::DELIVERED] as $status) {
            $this->assertStringNotContainsString($this->href(route('admin.auction.products.list', ['type' => 'inhouse', 'auction_status' => $status])), $html);
        }

        $this->assertSame(1, substr_count($html, $this->href(route('admin.auction.products.list', ['type' => 'inhouse', 'auction_status' => 'all']))));
        $this->assertStringNotContainsString($this->href(route('admin.analytics.sales-overview', ['business_module' => BusinessModule::AUCTION, 'scope' => AnalyticsPeriod::SCOPE_ADMIN])), $html);
        $this->assertStringNotContainsString($this->href(route('admin.analytics.sales-overview', ['business_module' => BusinessModule::AUCTION, 'scope' => AnalyticsPeriod::SCOPE_VENDOR])), $html);
        $this->assertStringNotContainsString('href=""', $html);
        $this->assertStringNotContainsString('<a class="business-analytics', $html);
        $this->assertStringNotContainsString('<a class="auction-lifecycle__step', $html);
    }

    #[Test]
    public function the_auction_source_bars_scoped_to_one_owner_type_keep_their_lists(): void
    {
        $html = $this->getDashboardAsAdmin();

        $this->assertStringContainsString($this->href(route('admin.auction.products.list', ['type' => 'inhouse', 'auction_status' => 'all'])), $html);
        $this->assertStringContainsString($this->href(route('admin.auction.products.list', ['type' => 'vendors', 'auction_status' => 'all', 'owner_types' => [ProductService::AUTHOR_TYPE_VENDOR]])), $html);
        $this->assertStringContainsString($this->href(route('admin.auction.products.list', ['type' => 'vendors', 'auction_status' => 'all', 'owner_types' => [ProductService::AUTHOR_TYPE_CUSTOMER]])), $html);
    }

    private function href(string $url): string
    {
        return 'href="'.e($url).'"';
    }

    private function getDashboardAsAdmin(): string
    {
        $admin = Admin::query()->where('admin_role_id', 1)->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no master admin.');
        }

        $this->applyHttpViewSettings();

        $html = (string) $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.dashboard.index'))
            ->assertOk()
            ->getContent();

        return $this->dashboardContent(html: $html);
    }

    private function dashboardContent(string $html): string
    {
        $start = strpos($html, 'auction-dashboard"');
        $end = strpos($html, 'id="auction-sales-trend"');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
