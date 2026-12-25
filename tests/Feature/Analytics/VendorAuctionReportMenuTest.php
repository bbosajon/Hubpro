<?php

namespace Tests\Feature\Analytics;

use App\Utils\AnalyticsMenu;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class VendorAuctionReportMenuTest extends TestCase
{
    private const OLD_AUCTION_REPORT_URL = 'vendor/auction/reports';

    public function test_the_vendor_report_area_has_no_auction_report_section(): void
    {
        $this->assertNotContains('vendor-analytics-auction', config('business_modules.common.analytics.panels.vendor.sections'));
    }

    public function test_no_vendor_analytics_menu_item_opens_an_old_auction_report(): void
    {
        $urls = collect(AnalyticsMenu::sections(panel: AnalyticsMenu::PANEL_VENDOR))
            ->flatMap(fn (array $section): array => $section['items'])
            ->pluck('url');

        $this->assertNotEmpty($urls);
        $urls->each(fn (string $url) => $this->assertStringNotContainsString(self::OLD_AUCTION_REPORT_URL, $url));
    }

    public function test_the_old_vendor_auction_report_pages_stay_reachable_by_url(): void
    {
        if (! Route::has('vendor.auction.reports.sales')) {
            $this->markTestSkipped('Auction addon routes are not registered.');
        }

        foreach (['vendor.auction.reports.sales', 'vendor.auction.reports.vat-report', 'vendor.auction.reports.transaction-history'] as $routeName) {
            $this->assertTrue(Route::has($routeName), $routeName);
        }
    }
}
