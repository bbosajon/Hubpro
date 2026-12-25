<?php

namespace Tests\Feature\Analytics;

use App\Models\Admin;
use App\Models\Seller;
use App\Services\BusinessModule\BusinessModuleManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class SingleBusinessModuleFilterTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const RETAIL = 'retail';

    private const MODULE_SWITCH_PATTERN = '/<select[^>]*name="business_module"/';

    public static function adminPages(): array
    {
        return [
            'sales overview' => ['admin.analytics.sales-overview', ['Sales by module']],
            'order overview' => ['admin.analytics.order-overview', ['Orders by module']],
            'tax overview' => ['admin.analytics.tax-overview', ['Tax by module', 'Admin tax analysis', 'Customer tax']],
            'marketing overview' => ['admin.analytics.marketing-overview', ['Total campaigns', 'Campaign sales']],
            'expenses overview' => ['admin.analytics.expenses-overview', ['By module']],
            'business overview' => ['admin.analytics.business-overview', ['Wholesale campaigns']],
        ];
    }

    #[Test]
    #[DataProvider('adminPages')]
    public function an_admin_page_with_only_retail_hides_the_module_switch_and_module_guide_rows(string $pageRoute, array $hiddenFigures): void
    {
        $this->keepOnlyRetail();
        $this->signInAdmin();

        $response = $this->get(route($pageRoute))->assertOk();

        $this->assertDoesNotMatchRegularExpression(self::MODULE_SWITCH_PATTERN, $response->getContent());
        $this->assertSame(self::RETAIL, $response->viewData('filters')['business_module']);
        $this->assertFalse($response->viewData('filters')['has_module_choice']);
        $this->assertSame([], array_intersect($hiddenFigures, array_column($response->viewData('guide')['rows'], 'figure')));
        $this->assertSame([], array_filter($response->viewData('guide')['breakdowns'], fn (array $breakdown): bool => $breakdown['is_module_comparison']));
    }

    #[Test]
    public function a_request_for_a_named_module_is_not_replaced_by_the_only_module(): void
    {
        $this->keepOnlyRetail();
        $this->signInAdmin();

        $response = $this->get(route('admin.analytics.sales-overview', ['business_module' => 'wholesale']));

        $this->assertNotSame(self::RETAIL, $response->viewData('filters')['business_module'] ?? null);
    }

    #[Test]
    public function a_vendor_page_with_only_retail_hides_the_module_switch(): void
    {
        $this->keepOnlyRetail();
        $this->signInVendor();

        $response = $this->get(route('vendor.analytics.sales'))->assertOk();

        $this->assertDoesNotMatchRegularExpression(self::MODULE_SWITCH_PATTERN, $response->getContent());
        $this->assertSame(self::RETAIL, $response->viewData('filters')['business_module']);
        $this->assertNotContains('Sales by module', array_column($response->viewData('guide')['rows'], 'figure'));
    }

    #[Test]
    public function the_vendor_tax_report_form_with_only_retail_hides_the_module_field(): void
    {
        $this->keepOnlyRetail();
        $this->signInVendor();

        $response = $this->get(route('vendor.analytics.tax-report'))->assertOk();

        $this->assertDoesNotMatchRegularExpression(self::MODULE_SWITCH_PATTERN, $response->getContent());
        $this->assertSame(self::RETAIL, $response->viewData('form')['business_module']);
    }

    #[Test]
    public function an_admin_page_with_several_modules_keeps_the_module_switch(): void
    {
        $this->signInAdmin();

        if (count(app(BusinessModuleManager::class)->permittedBusinessModules()) < 2) {
            $this->markTestSkipped('Only one business module is available in this environment.');
        }

        $response = $this->get(route('admin.analytics.sales-overview'))->assertOk();

        $response->assertSee('name="business_module"', false);
        $this->assertTrue($response->viewData('filters')['has_module_choice']);
        $this->assertContains('Sales by module', array_column($response->viewData('guide')['rows'], 'figure'));
    }

    private function keepOnlyRetail(): void
    {
        config(['business_modules.modules' => [self::RETAIL => config('business_modules.modules.'.self::RETAIL)]]);
        $this->app->forgetInstance(BusinessModuleManager::class);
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
