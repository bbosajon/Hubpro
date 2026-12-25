<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\Shop;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReportVendorOptionSelectTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/report-vendor-option-select-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const UNSELECTED_FIXTURES = 3;

    private string $token;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->token = Str::lower(Str::random(8));
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        parent::tearDown();
    }

    public function test_analytics_tax_report_pre_renders_only_the_fixed_options_and_the_selected_shop(): void
    {
        $shop = $this->createVendor(index: 0)->shop;
        $this->createUnselectedFixtures();
        $inHouseShopId = (string) getInHouseShopConfig()->id;

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.analytics.tax-report', ['type' => 'vendor', 'shop_id' => $shop->id]))
            ->assertOk();

        $this->assertSame($shop->id, $response->viewData('selectedShop')?->id);
        $this->assertSelectOptionValues($response, 'name="shop_id"', ['all', $inHouseShopId, (string) $shop->id]);
        $response->assertSee('data-ajax-url="'.route('admin.report.shop-option-search').'"', false);
        $this->assertFixtureNamesAbsent($response);

        $unfiltered = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.analytics.tax-report', ['type' => 'vendor']))
            ->assertOk();

        $this->assertNull($unfiltered->viewData('selectedShop'));
        $this->assertSelectOptionValues($unfiltered, 'name="shop_id"', ['all', $inHouseShopId]);
    }

    public function test_shop_lookup_lists_matching_shops_of_approved_vendors_only(): void
    {
        $approvedShop = $this->createVendor(index: 1)->shop;
        $pendingShop = $this->createVendor(index: 2, status: 'pending')->shop;

        $options = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.report.shop-option-search', ['searchValue' => $this->token]))
            ->assertOk()
            ->json();

        $this->assertContains(['id' => $approvedShop->id, 'text' => "{$this->token}vendor1 shop"], $options);
        $this->assertNotContains($pendingShop->id, array_column($options, 'id'));
    }

    public function test_an_employee_with_tax_report_access_gets_shop_results(): void
    {
        $vendor = $this->createVendor(index: 1);

        $shopIds = array_column($this->actingAs($this->employeeHolding(permissions: ['reports.tax']), 'admin')
            ->getJson(route('admin.report.shop-option-search', ['searchValue' => $this->token]))
            ->assertOk()
            ->json(), 'id');

        $this->assertContains($vendor->shop->id, $shopIds);
    }

    public function test_an_employee_without_tax_report_access_is_refused_the_shop_lookup(): void
    {
        $this->createVendor(index: 1);

        $this->actingAs($this->employeeHolding(permissions: ['reports.operations']), 'admin')
            ->get(route('admin.report.shop-option-search', ['searchValue' => $this->token]))
            ->assertRedirect();
    }

    private function assertSelectOptionValues(TestResponse $response, string $selectAttribute, array $expectedValues, string $message = ''): void
    {
        $pattern = '/<select[^>]*'.preg_quote($selectAttribute, '/').'[^>]*>(.*?)<\/select>/s';

        $this->assertSame(1, preg_match($pattern, $response->getContent(), $select), "Select with {$selectAttribute} not rendered {$message}");
        preg_match_all('/<option[^>]*value="([^"]*)"/', $select[1], $values);

        $this->assertSame($expectedValues, $values[1], $message);
    }

    private function assertFixtureNamesAbsent(TestResponse $response): void
    {
        foreach (range(1, self::UNSELECTED_FIXTURES) as $index) {
            $response->assertDontSee("{$this->token}vendor{$index}", false);
        }
    }

    private function createUnselectedFixtures(): void
    {
        foreach (range(1, self::UNSELECTED_FIXTURES) as $index) {
            $this->createVendor(index: $index);
        }
    }

    private function createVendor(int $index, string $status = 'approved'): Seller
    {
        $seller = Seller::query()->forceCreate([
            'f_name' => "{$this->token}vendor{$index}",
            'l_name' => 'Fixture',
            'email' => "{$this->token}.vendor{$index}@example.test",
            'phone' => '6'.$index.random_int(10000000, 99999999),
            'password' => bcrypt('secret'),
            'status' => $status,
        ]);

        Shop::query()->forceCreate([
            'seller_id' => $seller->id,
            'name' => "{$this->token}vendor{$index} shop",
            'slug' => "{$this->token}-vendor-shop-{$index}",
            'author_type' => 'vendor',
        ]);

        return $seller->load('shop');
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => "{$this->token} report fixture",
            'status' => 1,
            'module_access' => json_encode(array_values($permissions)),
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => "{$this->token} report employee",
            'email' => "{$this->token}.{$roleId}@example.test",
            'password' => bcrypt('secret'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
