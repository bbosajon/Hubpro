<?php

namespace Tests\Feature\Analytics;

use App\Models\Admin;
use App\Traits\AnalyticsPresentationTrait;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\ContractTestCase;

class ProfitLossKpiShortMoneyTest extends ContractTestCase
{
    use AppliesHttpViewSettings;

    #[Test]
    public function a_thousands_amount_is_shortened_with_a_capital_k(): void
    {
        $presenter = new class
        {
            use AnalyticsPresentationTrait;
        };

        $this->assertStringContainsString('29.4K', $presenter->compactDisplayMoney(amount: 29353.4, thousandSuffix: 'K'));
        $this->assertStringContainsString('1.5M', $presenter->compactDisplayMoney(amount: 1_520_000, thousandSuffix: 'K'));
        $this->assertStringContainsString('950.00', $presenter->compactDisplayMoney(amount: 950, thousandSuffix: 'K'));
    }

    #[Test]
    public function the_money_kpi_cards_show_the_short_amount_and_keep_the_full_amount_as_a_tooltip(): void
    {
        $this->applyHttpViewSettings();

        $response = $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.analytics.profit-loss-overview'));

        $response->assertOk();
        $moneyCards = array_values(array_filter($response->viewData('cards'), fn (array $card): bool => isset($card['title'])));
        $this->assertNotEmpty($moneyCards);

        foreach ($moneyCards as $card) {
            $this->assertDoesNotMatchRegularExpression('/\d,\d{3}/', $card['value']);
            $response->assertSee('title="'.e($card['title']).'"', false);
        }
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Profit Loss Admin', 'email' => 'profit.loss.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }
}
