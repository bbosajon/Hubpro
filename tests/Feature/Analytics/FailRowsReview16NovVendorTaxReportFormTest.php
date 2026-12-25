<?php

namespace Tests\Feature\Analytics;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class FailRowsReview16NovVendorTaxReportFormTest extends TestCase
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

    #[Test]
    public function the_vendor_form_groups_custom_dates_like_admin_and_wires_the_date_order_check(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);

        $content = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax-report', ['date_range_type' => 'custom', 'from' => '2031-05-01', 'to' => '2031-05-31']))
            ->assertOk()
            ->assertSee('class="bo-tax-form__dates " data-tax-custom-dates', false)
            ->assertSee('data-tax-date-from', false)
            ->assertSee('data-tax-date-to', false)
            ->assertSee('data-tax-date-error', false)
            ->assertSee('The end date must be on or after the start date')
            ->assertSee('js/admin/analytics/tax-report.js', false)
            ->assertSee('<button type="submit" class="btn bo-btn-primary">Generate tax report</button>', false)
            ->assertDontSee('bo-btn-dark', false)
            ->getContent();

        $this->assertSame(1, substr_count($content, 'data-tax-custom-dates'));
    }
}
