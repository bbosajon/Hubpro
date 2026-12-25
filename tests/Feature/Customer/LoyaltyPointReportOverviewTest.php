<?php

namespace Tests\Feature\Customer;

use App\Enums\BusinessModule;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class LoyaltyPointReportOverviewTest extends TestCase
{
    use DatabaseTransactions;
    use AppliesHttpViewSettings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applyHttpViewSettings();
    }

    public function test_the_common_tab_shows_only_the_debit_card(): void
    {
        $response = $this->reportFor(module: BusinessModule::COMMON);

        $response->assertViewHas('showsDebitOnly', true);
        $response->assertSee('Debit (Points)', false);
        $response->assertDontSee('Credit (Points)', false);
        $response->assertDontSee('Balance (Points)', false);
    }

    public function test_the_retail_tab_shows_balance_credit_and_debit_cards(): void
    {
        $response = $this->reportFor(module: BusinessModule::RETAIL);

        $response->assertViewHas('showsDebitOnly', false);
        $response->assertSee('Balance (Points)', false);
        $response->assertSee('Credit (Points)', false);
        $response->assertSee('Debit (Points)', false);
    }

    private function reportFor(string $module): TestResponse
    {
        $admin = Admin::query()->where('admin_role_id', 1)->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('No super admin in the test database.');
        }

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.customer.loyalty.report', ['business_module' => $module]))
            ->assertOk();
    }
}
