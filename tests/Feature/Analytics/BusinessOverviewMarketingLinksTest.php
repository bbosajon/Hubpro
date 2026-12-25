<?php

namespace Tests\Feature\Analytics;

use App\Http\Controllers\Admin\Analytics\BusinessOverviewController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class BusinessOverviewMarketingLinksTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        session(['local' => 'en']);
    }

    public function test_marketing_summary_view_links_open_the_matching_report_pages(): void
    {
        $data = $this->panelViewData(controllerClass: BusinessOverviewController::class);
        $urls = array_column($data['marketing'], 'url', 'tone');

        $this->assertSame(route('admin.analytics.promotional-deals'), $urls['promotion']);
        $this->assertSame(route('admin.analytics.coupon-performance'), $urls['coupon']);
        $this->assertSame(route('admin.analytics.discount-performance'), $urls['discount']);

        if (isset($urls['campaign'])) {
            $this->assertSame(route('admin.analytics.marketing-overview'), $urls['campaign']);
        }
    }
}
