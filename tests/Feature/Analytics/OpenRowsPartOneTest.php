<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Traits\ComparablePeriodTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class OpenRowsPartOneTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    public static function promotionPages(): array
    {
        return [
            'promotional deals' => ['admin.analytics.promotional-deals'],
            'coupon performance' => ['admin.analytics.coupon-performance'],
            'discount performance' => ['admin.analytics.discount-performance'],
        ];
    }

    #[Test]
    #[DataProvider('promotionPages')]
    public function a_promotion_page_never_offers_or_accepts_auction(string $pageRoute): void
    {
        $this->signInAdmin();

        $response = $this->get(route($pageRoute))->assertOk();

        $this->assertArrayNotHasKey('auction', $response->viewData('filters')['modules']);
        $this->get(route($pageRoute, ['business_module' => 'auction']))->assertSessionHasErrors('business_module');
    }

    #[Test]
    public function eight_days_or_more_offer_daily_and_weekly(): void
    {
        $periods = new class
        {
            use ComparablePeriodTrait;
        };
        $start = Carbon::parse('2026-11-01');

        $this->assertSame([AnalyticsPeriod::INTERVAL_DAILY], $periods->availableIntervals(start: $start, end: $start->copy()->addDays(6)->endOfDay()));
        $this->assertSame([AnalyticsPeriod::INTERVAL_DAILY, AnalyticsPeriod::INTERVAL_WEEKLY], $periods->availableIntervals(start: $start, end: $start->copy()->addDays(7)->endOfDay()));
        $this->assertSame([AnalyticsPeriod::INTERVAL_DAILY, AnalyticsPeriod::INTERVAL_WEEKLY], $periods->availableIntervals(start: $start, end: $start->copy()->addDays(9)->endOfDay()));
    }

    #[Test]
    public function coupon_details_have_no_action_column(): void
    {
        $this->signInAdmin();

        $response = $this->get(route('admin.analytics.coupon-performance'))->assertOk();

        foreach ($response->viewData('couponRows') as $row) {
            $this->assertArrayNotHasKey('edit_url', $row);
        }
        $this->assertStringNotContainsString('>Action</th>', $response->getContent());
    }

    #[Test]
    public function the_marketing_trend_has_no_campaign_tab_without_wholesale(): void
    {
        config(['business_modules.modules' => ['retail' => config('business_modules.modules.retail')]]);
        $this->app->forgetInstance(BusinessModuleManager::class);
        $this->signInAdmin();

        $trend = $this->get(route('admin.analytics.marketing-overview'))->assertOk()->viewData('trend');

        $this->assertSame(['sales', 'redemptions'], array_keys($trend['tabs']));
        $this->assertArrayNotHasKey('campaign_sales', $trend['series']);
        $this->assertArrayNotHasKey('campaign_sales', $trend['money']);
    }

    #[Test]
    public function the_deliveryman_comparison_reads_incentive_earned(): void
    {
        $this->signInAdmin();

        $response = $this->get(route('admin.analytics.deliveryman-report'))->assertOk();

        $response->assertSee('Incentive earned');
        $response->assertDontSee('Delivery charges earned');
    }

    #[Test]
    public function the_vendor_catalog_type_split_shows_only_for_retail(): void
    {
        $this->signInVendor();

        $allModules = $this->get(route('vendor.analytics.products'))->assertOk();
        $retail = $this->get(route('vendor.analytics.products', ['business_module' => 'retail']))->assertOk();

        $wholesale = $this->get(route('vendor.analytics.products', ['business_module' => 'wholesale']))->assertOk();

        $this->assertFalse($allModules->viewData('portfolio')['has_type_split']);
        $this->assertFalse($wholesale->viewData('portfolio')['has_type_split']);
        $wholesale->assertDontSee('bo-portfolio__split', false);
        $this->assertTrue($retail->viewData('portfolio')['has_type_split']);
        $retail->assertSee('bo-portfolio__split', false);
        $this->assertNotContains('How your portfolio is split by type', array_column($allModules->viewData('guide')['breakdowns'], 'title'));
    }

    #[Test]
    public function the_vendor_tax_top_lists_say_they_are_tax(): void
    {
        $this->signInVendor();

        $response = $this->get(route('vendor.analytics.tax'))->assertOk();

        $response->assertSee('Top items by tax');
        $response->assertSee('Top categories by tax');
        $response->assertSee('Tax collected on delivered orders');
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }

    private function signInVendor(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller'), 'seller');
        $this->withSession(['local' => 'en']);
    }
}
