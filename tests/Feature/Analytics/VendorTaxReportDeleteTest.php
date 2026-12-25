<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Models\VendorTaxReport;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorTaxReportDeleteTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        session(['local' => 'en']);
    }

    public function test_a_vendor_can_delete_their_own_tax_report(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $reportId = $this->seedTaxReport(sellerId: (int) $seller->id);

        $this->actingAs($seller, 'seller')
            ->delete(route('vendor.analytics.tax-report.destroy', $reportId))
            ->assertRedirect();

        $this->assertDatabaseMissing('vendor_tax_reports', ['id' => $reportId]);
    }

    public function test_a_vendor_cannot_delete_another_vendors_tax_report(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $foreignReportId = $this->seedTaxReport(sellerId: self::FIXTURE_OTHER_SELLER_ID);

        $this->actingAs($seller, 'seller')
            ->delete(route('vendor.analytics.tax-report.destroy', $foreignReportId))
            ->assertNotFound();

        $this->assertDatabaseHas('vendor_tax_reports', ['id' => $foreignReportId]);
    }

    public function test_deleting_the_report_on_screen_opens_the_plain_report_page_and_keeps_it_deleted(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $reportParameters = ['generate' => 1, 'date_range_type' => 'custom', 'from' => '2001-01-01', 'to' => '2001-02-01', 'business_module' => AnalyticsPeriod::ALL_MODULES, 'group_by' => OrderDetailAnalyticsService::TAX_GROUP_MONTH];
        $reportUrl = route('vendor.analytics.tax-report', $reportParameters);

        $this->actingAs($seller, 'seller')->get($reportUrl)->assertOk();

        $reportId = (int) VendorTaxReport::query()->where('seller_id', $seller->id)->where('from_date', '2001-01-01')->value('id');

        $this->actingAs($seller, 'seller')
            ->from($reportUrl)
            ->delete(route('vendor.analytics.tax-report.destroy', $reportId))
            ->assertRedirect(route('vendor.analytics.tax-report'));

        $this->assertDatabaseMissing('vendor_tax_reports', ['id' => $reportId]);
    }

    public function test_deleting_another_report_returns_to_the_previous_page(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $olderReportId = $this->seedTaxReport(sellerId: (int) $seller->id, fromDate: '2031-04-01', toDate: '2031-04-30');
        VendorTaxReport::query()->whereKey($olderReportId)->update(['updated_at' => now()->subDay()]);
        $this->seedTaxReport(sellerId: (int) $seller->id);
        $previousUrl = route('vendor.analytics.tax-report', ['generate' => 1]);

        $this->actingAs($seller, 'seller')
            ->from($previousUrl)
            ->delete(route('vendor.analytics.tax-report.destroy', $olderReportId))
            ->assertRedirect($previousUrl);
    }

    public function test_delete_all_removes_only_the_vendors_own_reports(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $ownReportId = $this->seedTaxReport(sellerId: (int) $seller->id);
        $foreignReportId = $this->seedTaxReport(sellerId: self::FIXTURE_OTHER_SELLER_ID);

        $this->actingAs($seller, 'seller')
            ->delete(route('vendor.analytics.tax-report.destroy-all'))
            ->assertRedirect(route('vendor.analytics.tax-report'));

        $this->assertDatabaseMissing('vendor_tax_reports', ['id' => $ownReportId]);
        $this->assertDatabaseHas('vendor_tax_reports', ['id' => $foreignReportId]);
    }

    private function seedTaxReport(int $sellerId, string $fromDate = '2031-05-01', string $toDate = '2031-05-31'): int
    {
        return (int) VendorTaxReport::query()->create([
            'seller_id' => $sellerId,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'business_module' => AnalyticsPeriod::ALL_MODULES,
            'group_by' => OrderDetailAnalyticsService::TAX_GROUP_MONTH,
        ])->id;
    }
}
