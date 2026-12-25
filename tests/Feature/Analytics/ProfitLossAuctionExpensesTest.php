<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class ProfitLossAuctionExpensesTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }

    #[Test]
    public function the_auction_module_shows_no_expense_card_bar_or_line(): void
    {
        if (! array_key_exists(BusinessModule::AUCTION, businessModuleManager()->permittedBusinessModules())) {
            $this->markTestSkipped('The Auction module is not permitted on this install.');
        }

        $response = $this->profitLoss(module: BusinessModule::AUCTION);

        $this->assertFalse($response->viewData('showsExpenses'));
        $this->assertNotContains(translate('Total expenses'), array_column($response->viewData('cards'), 'label'));
        $this->assertNotContains(translate('Expenses'), array_column($response->viewData('flow'), 'label'));
        $this->assertNotContains(translate('Total expenses'), array_column($response->viewData('contributionTotals'), 'label'));
        $this->assertNotContains(translate('Expenses'), array_column($response->viewData('trend')['chart']['lines'], 'name'));
        $this->assertCount(count($response->viewData('trend')['chart']['lines']), $response->viewData('trend')['chart']['colors']);
        $response->assertDontSee(translate('Expenses share'));
        $response->assertDontSee(translate('Module earnings against expenses'));
        $response->assertSee('bo-kpis--fit-3', false);
    }

    #[Test]
    public function the_retail_module_keeps_every_expense_part(): void
    {
        $response = $this->profitLoss(module: BusinessModule::RETAIL);

        $this->assertTrue($response->viewData('showsExpenses'));
        $this->assertContains(translate('Total expenses'), array_column($response->viewData('cards'), 'label'));
        $this->assertContains(translate('Expenses'), array_column($response->viewData('flow'), 'label'));
        $this->assertContains(translate('Expenses'), array_column($response->viewData('trend')['chart']['lines'], 'name'));
        $response->assertSee(translate('Expenses share'));
        $response->assertDontSee('bo-kpis--fit-3', false);
    }

    private function profitLoss(string $module): TestResponse
    {
        return $this->get(route('admin.analytics.profit-loss-overview', [
            'period' => AnalyticsPeriod::CUSTOM,
            'from' => '2099-05-10',
            'to' => '2099-05-10',
            'business_module' => $module,
        ]))->assertOk();
    }
}
