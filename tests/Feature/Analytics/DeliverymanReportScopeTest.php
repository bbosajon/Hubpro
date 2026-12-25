<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Http\Controllers\Admin\Analytics\DeliverymanReportController;
use App\Http\Requests\Admin\Analytics\DeliverymanFilterRequest;
use App\Models\Admin;
use App\Services\New\Analytics\DeliverymanWalletAnalyticsService;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class DeliverymanReportScopeTest extends TestCase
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

    public function test_the_page_offers_all_in_house_and_vendor_scopes(): void
    {
        $html = $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.analytics.deliveryman-report', ['scope' => AnalyticsPeriod::SCOPE_VENDOR]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('name="scope"', $html);
        $this->assertMatchesRegularExpression('/<option value="vendor"\s+selected>/', $html);
    }

    public function test_the_list_shows_only_deliverymen_owned_by_the_chosen_scope(): void
    {
        $sellerId = (int) DB::table('sellers')->value('id');
        $this->insertDeliveryMan(sellerId: 0, name: 'Scopehouse');
        $this->insertDeliveryMan(sellerId: $sellerId, name: 'Scopevendor');

        $names = fn (string $scope): array => array_column($this->viewData(query: ['scope' => $scope, 'search' => 'Rider Scope'])['deliveryManRows'], 'name');

        $this->assertEqualsCanonicalizing(['Scopehouse Rider Scope', 'Scopevendor Rider Scope'], $names(AnalyticsPeriod::SCOPE_ALL));
        $this->assertSame(['Scopehouse Rider Scope'], $names(AnalyticsPeriod::SCOPE_ADMIN));
        $this->assertSame(['Scopevendor Rider Scope'], $names(AnalyticsPeriod::SCOPE_VENDOR));
    }

    public function test_in_house_and_vendor_figures_add_up_to_all(): void
    {
        $this->insertDeliveryMan(sellerId: (int) DB::table('sellers')->value('id'), name: 'Scopesum');
        $query = ['period' => AnalyticsPeriod::THIS_YEAR];
        $all = $this->viewData(query: [...$query, 'scope' => AnalyticsPeriod::SCOPE_ALL]);
        $inHouse = $this->viewData(query: [...$query, 'scope' => AnalyticsPeriod::SCOPE_ADMIN]);
        $vendor = $this->viewData(query: [...$query, 'scope' => AnalyticsPeriod::SCOPE_VENDOR]);

        foreach ([0, 1] as $card) {
            $this->assertSame($this->number($all['overview'][$card]['value']), $this->number($inHouse['overview'][$card]['value']) + $this->number($vendor['overview'][$card]['value']));
        }

        $this->assertSame($this->number($all['availability']['active']), $this->number($inHouse['availability']['active']) + $this->number($vendor['availability']['active']));
        $this->assertSame($this->number($all['strip']['pending_payouts']), $this->number($inHouse['strip']['pending_payouts']) + $this->number($vendor['strip']['pending_payouts']));

        $wallets = app(DeliverymanWalletAnalyticsService::class);
        $this->assertEqualsWithDelta($wallets->getTotalCashInHand(), $wallets->getTotalCashInHand(ownerIs: OrderService::SELLER_IS_ADMIN) + $wallets->getTotalCashInHand(ownerIs: OrderService::SELLER_IS_SELLER), 0.001);
        $this->assertEqualsWithDelta($wallets->getTotalWithdrawableBalance(), $wallets->getTotalWithdrawableBalance(ownerIs: OrderService::SELLER_IS_ADMIN) + $wallets->getTotalWithdrawableBalance(ownerIs: OrderService::SELLER_IS_SELLER), 0.001);

        $withdraws = app(WithdrawRequestAnalyticsService::class);
        $recipient = WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN;
        $this->assertSame($withdraws->countPendingRequests(recipient: $recipient), $withdraws->countPendingRequests(recipient: $recipient, deliveryManOwnerIs: OrderService::SELLER_IS_ADMIN) + $withdraws->countPendingRequests(recipient: $recipient, deliveryManOwnerIs: OrderService::SELLER_IS_SELLER));
    }

    public function test_an_unknown_scope_is_refused(): void
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.analytics.deliveryman-report', ['scope' => 'partner']))
            ->assertSessionHasErrors('scope');
    }

    private function number(string $value): int
    {
        return (int) str_replace(',', '', $value);
    }

    private function viewData(array $query): array
    {
        $this->actingAs(Admin::query()->where('admin_role_id', 1)->firstOrFail(), 'admin');
        $request = DeliverymanFilterRequest::create('/admin/analytics/deliverymen', 'GET', $query);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();
        app()->instance('request', $request);

        return app(DeliverymanReportController::class)->index($request)->getData();
    }

    private function insertDeliveryMan(int $sellerId, string $name): int
    {
        $phone = (string) random_int(1700000000, 1799999999);

        return (int) DB::table('delivery_men')->insertGetId([
            'seller_id' => $sellerId,
            'f_name' => $name,
            'l_name' => 'Rider Scope',
            'phone' => $phone,
            'country_code' => '+880',
            'full_phone' => '+880'.$phone,
            'email' => strtolower($name).'-'.$phone.'@example.test',
            'password' => 'unused',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
