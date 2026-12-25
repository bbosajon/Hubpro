<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Modules\AI\app\Models\AISetting;
use Modules\Courier\app\Models\CourierProviderSetting;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AdminRoutePermissionTest extends TestCase
{
    use DatabaseTransactions;

    private const ROLE_ID = 900911;

    private const EMPLOYEE_ID = 900912;

    private const FULL_ACCESS_ID = 900913;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-route-permission-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const AUTO_FILL_INPUT = ['name' => 'Fixture', 'langCode' => 'en'];

    private const PRODUCT_SCREENS = [
        'retail.catalog' => 'admin.retail.product.title-auto-fill',
        'wholesale.catalog' => 'admin.wholesale.product.title-auto-fill',
        'auction.inhouse' => 'admin.auction.product.title-auto-fill',
        'settings.content' => 'admin.settings.content.blog.title-auto-fill',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (str_ends_with(DB::connection()->getDatabaseName(), '_snapshot_test')) {
            $this->markTestSkipped('Refusing to write fixtures into the API snapshot clone.');
        }

        $this->deleteFixtures();
        $this->stubAdminLayout();
        Http::fake();
    }

    protected function tearDown(): void
    {
        $this->deleteFixtures();

        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        parent::tearDown();
    }

    #[Test]
    public function an_employee_without_third_party_settings_cannot_open_or_save_ai_settings(): void
    {
        $employee = $this->employeeHolding(['retail.dashboard', 'retail.orders']);
        $before = AISetting::query()->count();

        $this->actingAs($employee, 'admin')
            ->get(route('admin.settings.third-party.ai-setting.index'))
            ->assertRedirect(route('admin.retail.dashboard.index'));

        $response = $this->actingAs($employee, 'admin')
            ->post(route('admin.settings.third-party.ai-setting.store'), [
                'api_key' => 'fake-key-'.bin2hex(random_bytes(8)),
                'organization_id' => 'fake-org',
                'status' => 1,
            ]);

        $this->assertDenied($response);
        $this->assertSame($before, AISetting::query()->count());
        $this->assertSame(0, AISetting::query()->where('organization_id', 'fake-org')->count());
    }

    #[Test]
    public function an_employee_without_third_party_settings_cannot_open_or_save_courier_config(): void
    {
        $employee = $this->employeeHolding(['retail.dashboard', 'retail.orders']);
        $before = CourierProviderSetting::query()->count();

        $this->assertDenied($this->actingAs($employee, 'admin')->get(route('admin.settings.courier.config.index')));

        $this->assertDenied($this->actingAs($employee, 'admin')->put(route('admin.settings.courier.config.update'), [
            'provider' => 'shiprocket',
            'status' => 1,
        ]));

        $this->assertSame($before, CourierProviderSetting::query()->count());
    }

    #[Test]
    public function a_full_access_employee_passes_the_third_party_gate(): void
    {
        $admin = $this->fullAccessAdmin();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.settings.third-party.ai-setting.index'))
            ->assertOk();

        $this->assertNotDenied($this->actingAs($admin, 'admin')->get(route('admin.settings.courier.config.index')));
    }

    #[Test]
    public function an_employee_without_the_order_modules_cannot_open_the_invoice(): void
    {
        $employee = $this->employeeHolding(['retail.dashboard', 'retail.catalog']);

        $this->assertDenied($this->actingAs($employee, 'admin')->get(route('admin.retail.orders.generate-invoice', ['id' => 1])));
    }

    #[Test]
    public function every_screen_that_links_the_invoice_still_reaches_it(): void
    {
        foreach (['retail.orders', 'retail.pos', 'people.customers', 'people.vendors'] as $permission) {
            $employee = $this->employeeHolding(['retail.dashboard', $permission]);

            $this->assertNotDenied(
                $this->actingAs($employee, 'admin')->get(route('admin.retail.orders.generate-invoice', ['id' => 0])),
                $permission
            );
        }

        $this->assertNotDenied(
            $this->actingAs($this->fullAccessAdmin(), 'admin')->get(route('admin.retail.orders.generate-invoice', ['id' => 0]))
        );
    }

    #[Test]
    public function an_employee_without_the_product_module_cannot_use_an_auto_fill_route(): void
    {
        $employee = $this->employeeHolding(['retail.dashboard']);

        foreach (self::PRODUCT_SCREENS as $permission => $routeName) {
            $this->assertDenied(
                $this->actingAs($employee, 'admin')->postJson(route($routeName), self::AUTO_FILL_INPUT),
                $permission
            );
        }
    }

    #[Test]
    public function an_employee_holding_the_product_module_passes_its_auto_fill_gate(): void
    {
        foreach (self::PRODUCT_SCREENS as $permission => $routeName) {
            $employee = $this->employeeHolding(['retail.dashboard', $permission]);

            $this->assertNotDenied(
                $this->actingAs($employee, 'admin')->postJson(route($routeName), self::AUTO_FILL_INPUT),
                $permission
            );
        }
    }

    #[Test]
    public function a_full_access_employee_passes_every_auto_fill_gate(): void
    {
        $admin = $this->fullAccessAdmin();

        foreach (self::PRODUCT_SCREENS as $routeName) {
            $this->assertNotDenied($this->actingAs($admin, 'admin')->postJson(route($routeName), self::AUTO_FILL_INPUT), $routeName);
        }
    }

    private function isPermissionRefusal($response): bool
    {
        if ($response->isRedirection()) {
            return $response->headers->get('Location') === route('admin.retail.dashboard.index');
        }

        return $response->getStatusCode() === Response::HTTP_FORBIDDEN
            && str_contains($response->getContent(), translate('No module permission is assigned to your role'));
    }

    private function assertDenied($response, string $label = ''): void
    {
        $denied = $this->isPermissionRefusal($response);

        $this->assertTrue($denied, "{$label} was not refused, status ".$response->getStatusCode());
    }

    private function assertNotDenied($response, string $label = ''): void
    {
        $denied = $this->isPermissionRefusal($response);

        $this->assertFalse($denied, "{$label} was refused by the permission gate.");
    }

    private function employeeHolding(array $permissions): Admin
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => self::ROLE_ID],
            ['name' => 'Route permission fixture', 'status' => 1, 'module_access' => json_encode(array_values($permissions))]
        );

        DB::table('admins')->updateOrInsert(
            ['id' => self::EMPLOYEE_ID],
            [
                'name' => 'Route permission employee',
                'email' => 'route-permission@example.test',
                'password' => bcrypt('route-permission'),
                'admin_role_id' => self::ROLE_ID,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::EMPLOYEE_ID)->load('role');
    }

    private function fullAccessAdmin(): Admin
    {
        DB::table('admins')->updateOrInsert(
            ['id' => self::FULL_ACCESS_ID],
            [
                'name' => 'Route permission super admin',
                'email' => 'route-permission-super@example.test',
                'password' => bcrypt('route-permission-super'),
                'admin_role_id' => 1,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::FULL_ACCESS_ID);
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

    private function deleteFixtures(): void
    {
        DB::table('admins')->whereIn('id', [self::EMPLOYEE_ID, self::FULL_ACCESS_ID])->delete();
        DB::table('admin_roles')->where('id', self::ROLE_ID)->delete();
    }
}
