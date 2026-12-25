<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Http\Controllers\Admin\Analytics\DeliverymanReportController;
use App\Http\Controllers\Admin\Analytics\SalesOverviewController;
use App\Http\Controllers\Admin\Analytics\VendorReportController;
use App\Http\Requests\Admin\Analytics\DeliverymanFilterRequest;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Models\Admin;
use App\Services\New\CustomerService;
use App\Services\New\DeliveryManService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class PeopleAndMarketingReportFixesTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        session(['local' => 'en']);
    }

    public function test_customer_search_finds_a_customer_by_full_name_in_the_list_and_the_tab_counts(): void
    {
        DB::table('users')->insert(['f_name' => 'Qafirst', 'l_name' => 'Qalast', 'email' => 'qa-full-name-customer@example.test', 'phone' => '01700990781', 'password' => 'x', 'is_active' => 1]);
        $service = app(CustomerService::class);

        $this->assertSame(1, $service->getList(searchValue: 'Qafirst Qalast', dataLimit: 10)->total());
        $this->assertSame(1, array_sum($service->getStatusCounts(searchValue: 'Qafirst Qalast')));
    }

    public function test_deliveryman_search_finds_a_local_phone_number_typed_with_a_leading_zero(): void
    {
        $this->insertDeliveryMan(phone: '1712990781', fullPhone: '+8801712990781');
        $service = app(DeliveryManService::class);

        foreach (['01712990781', '1712990781', '+8801712990781', '880 1712 990781'] as $searchValue) {
            $this->assertSame(1, $service->getList(searchValue: $searchValue, dataLimit: 10)->total(), $searchValue);
        }

        $this->assertSame(0, $service->getList(searchValue: '01799999999', dataLimit: 10)->total());
    }

    public function test_deliveryman_report_shows_failed_count_active_accounts_and_linked_names_without_courier_wording(): void
    {
        $this->insertDeliveryMan(phone: '1712990782', fullPhone: '+8801712990782', name: 'Linked');
        $data = $this->panelViewData(controllerClass: DeliverymanReportController::class);

        $failed = collect($data['performance'])->firstWhere('label', 'Failed or returned');
        $this->assertMatchesRegularExpression('/^[\d,]+ of [\d,]+ assigned orders · lower is better$/', $failed['note']);
        $this->assertSame(['Active', 'Inactive'], $data['availability']['chart']['labels']);
        $this->assertArrayHasKey('active', $data['availability']);

        $html = $this->adminPage(routeName: 'admin.analytics.deliveryman-report');
        $this->assertStringNotContainsString('Courier', strip_tags($html));
        $this->assertStringNotContainsString('>Action<', $html);
        $this->assertStringContainsString('Active against total deliverymen', $html);
        $this->assertMatchesRegularExpression('/<a href="[^"]+" class="bo-table__link">[^<]*Linked/', $html);
    }

    public function test_marketing_overview_keeps_a_fixed_card_grid_and_offers_no_auction_filter(): void
    {
        $html = $this->adminPage(routeName: 'admin.analytics.marketing-overview', query: ['business_module' => BusinessModule::RETAIL]);

        $this->assertStringContainsString('bo-kpis--split bo-kpis--5', $html);
        $this->assertStringNotContainsString('value="auction"', $html);
    }

    public function test_marketing_overview_refuses_the_auction_filter(): void
    {
        $request = MarketingFilterRequest::create('/admin/analytics/marketing', 'GET', ['business_module' => BusinessModule::AUCTION]);
        $request->setContainer(app())->setRedirector(app('redirect'));

        $this->expectException(ValidationException::class);

        $request->validateResolved();
    }

    public function test_customer_report_search_hint_names_what_it_searches(): void
    {
        $this->assertStringContainsString('Search by name, phone or email', $this->adminPage(routeName: 'admin.analytics.customer-report'));
    }

    public function test_user_overview_captions_leave_deliverymen_out_with_the_auction_filter(): void
    {
        $auction = $this->adminPage(routeName: 'admin.analytics.user-overview', query: ['business_module' => BusinessModule::AUCTION]);
        $all = $this->adminPage(routeName: 'admin.analytics.user-overview');

        $this->assertStringContainsString('Customers and vendors together', $auction);
        $this->assertStringContainsString('New customers and vendors over time', $auction);
        $this->assertStringNotContainsString('deliverymen together', $auction);
        $this->assertStringContainsString('Customers, vendors and deliverymen together', $all);
    }

    public function test_auction_rate_tiles_show_red_only_above_zero(): void
    {
        $controller = app(SalesOverviewController::class);

        $this->assertSame([false, false], array_column($controller->auctionRateTiles(statusCounts: ['delivered' => 3]), 'alert'));
        $this->assertSame([true, false], array_column($controller->auctionRateTiles(statusCounts: ['delivered' => 3, 'canceled' => 1]), 'alert'));
    }

    public function test_bids_are_indexed_by_bid_time_for_the_active_customer_count(): void
    {
        $this->assertNotSame([], DB::select("SHOW INDEX FROM auction_bids WHERE Key_name = 'idx_auction_bids_bid_time_user_id'"));
    }

    public function test_weekly_onboarding_points_add_up_to_new_vendors_in_every_language(): void
    {
        foreach ([1, 9, 16, 23] as $daysAgo) {
            DB::table('sellers')->insert(['f_name' => 'Weekly', 'l_name' => 'Vendor', 'email' => "qa-weekly-{$daysAgo}@example.test", 'phone' => '0170099'.str_pad((string) $daysAgo, 4, '0', STR_PAD_LEFT), 'password' => 'x', 'status' => 'approved', 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()]);
        }

        foreach (['en', 'bn', 'ar', 'hi'] as $locale) {
            session(['local' => $locale]);
            app()->setLocale($locale);
            $data = $this->panelViewData(controllerClass: VendorReportController::class, query: ['period' => AnalyticsPeriod::LAST_30_DAYS, 'interval' => AnalyticsPeriod::INTERVAL_WEEKLY]);

            $this->assertSame(AnalyticsPeriod::INTERVAL_WEEKLY, $data['filters']['interval'], $locale);
            $this->assertSame((int) str_replace(',', '', $data['base'][1]['value']), array_sum($data['onboardingTrend']['series']['vendors']['current']), $locale);
            $this->assertStringStartsWith(now()->subDays(29)->format('d'), $data['onboardingTrend']['labels'][0], $locale);
            $this->assertStringEndsWith(now()->format('d M'), end($data['onboardingTrend']['labels']), $locale);
        }
    }

    private function adminPage(string $routeName, array $query = []): string
    {
        return $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route($routeName, $query))
            ->assertOk()
            ->getContent();
    }

    private function panelViewData(string $controllerClass, array $query = []): array
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');
        $request = DeliverymanFilterRequest::create('/admin/analytics/deliverymen', 'GET', $query);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();
        app()->instance('request', $request);

        return app($controllerClass)->index($request)->getData();
    }

    private function insertDeliveryMan(string $phone, string $fullPhone, string $name = 'Search'): int
    {
        return (int) DB::table('delivery_men')->insertGetId([
            'seller_id' => 0,
            'f_name' => $name,
            'l_name' => 'Rider',
            'phone' => $phone,
            'country_code' => '+880',
            'full_phone' => $fullPhone,
            'email' => strtolower($name).'-'.$phone.'@example.test',
            'password' => 'unused',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
