<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Services\BusinessModule\BusinessModuleManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmployeePermissionEnforcementTest extends TestCase
{
    use DatabaseTransactions;

    private const ROLE_ID = 900901;

    private const EMPLOYEE_ID = 900902;

    private const WIDER_ROLE_ID = 900903;

    private const COLLEAGUE_ID = 900904;

    private const FIXTURE_SUPER_ADMIN_ID = 900905;

    private const SUPER_ADMIN_ID = 1;

    private const TEAM_PERMISSIONS = ['retail.dashboard', 'retail.pos', 'people.team'];

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/employee-permission-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const GUARDED_ROUTES = [
        'retail.pos' => ['admin.retail.pos.index', []],
        'retail.catalog' => ['admin.retail.products.list', ['type' => 'in-house']],
        'retail.orders' => ['admin.retail.orders.list', ['status' => 'all']],
        'retail.marketing' => ['admin.retail.notification.index', []],
        'wholesale.dashboard' => ['admin.wholesale.dashboard.index', []],
        'people.customers' => ['admin.people.customer.list', []],
        'people.team' => ['admin.people.custom-role.list', []],
        'people.support' => ['admin.people.support-ticket.view', []],
        'reports.finance' => ['admin.analytics.financial-overview', []],
        'reports.operations' => ['admin.analytics.sales-overview', []],
        'settings.business' => ['admin.settings.business-settings.web-config.index', []],
        'settings.system' => ['admin.settings.system-setup.environment-setup', []],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (str_ends_with(DB::connection()->getDatabaseName(), '_snapshot_test')) {
            $this->markTestSkipped('Refusing to write fixtures into the API snapshot clone.');
        }

        $this->deleteFixtures();
        $this->stubAdminLayout();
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
    public function every_guarded_route_denies_an_employee_whose_role_lacks_its_key(): void
    {
        $employee = $this->employeeHolding(['retail.dashboard']);

        foreach (self::GUARDED_ROUTES as $permission => [$routeName, $parameters]) {
            $this->assertTrue(
                $this->hasRoute($routeName),
                "Route {$routeName} for {$permission} no longer exists."
            );

            $this->actingAs($employee, 'admin')
                ->get(route($routeName, $parameters))
                ->assertRedirect(route('admin.retail.dashboard.index'));
        }
    }

    #[Test]
    public function granting_the_key_opens_the_route_it_guards(): void
    {
        foreach (self::GUARDED_ROUTES as $permission => [$routeName, $parameters]) {
            $employee = $this->employeeHolding(array_unique([
                'retail.dashboard',
                $this->anchorFor($permission),
                $permission,
            ]));

            $response = $this->actingAs($employee, 'admin')->get(route($routeName, $parameters));

            $this->assertNotSame(
                route('admin.retail.dashboard.index'),
                $response->headers->get('Location'),
                "Route {$routeName} still denied an employee holding {$permission}."
            );
        }
    }

    #[Test]
    public function the_dashboard_key_is_what_opens_a_business_module(): void
    {
        $employee = $this->employeeHolding(['retail.dashboard', 'retail.pos']);

        $this->actingAs($employee, 'admin')
            ->get(route('admin.retail.dashboard.index'))
            ->assertOk();

        $this->actingAs($employee, 'admin')
            ->get(route('admin.wholesale.dashboard.index'))
            ->assertRedirect(route('admin.retail.dashboard.index'));
    }

    #[Test]
    public function the_business_switcher_offers_only_the_modules_the_role_can_open(): void
    {
        $this->actingAs($this->employeeHolding(['wholesale.dashboard', 'wholesale.orders']), 'admin');

        app()->forgetInstance(BusinessModuleManager::class);
        $manager = app(BusinessModuleManager::class);

        $this->assertSame(['wholesale'], array_keys($manager->permittedBusinessModules()));
    }

    #[Test]
    public function a_deactivated_role_locks_the_employee_out_of_everything(): void
    {
        $employee = $this->employeeHolding(['retail.dashboard', 'retail.pos'], roleStatus: 0);

        $this->actingAs($employee, 'admin')
            ->get(route('admin.retail.pos.index'))
            ->assertForbidden();
    }

    #[Test]
    public function an_employee_cannot_create_a_role_with_a_permission_they_lack(): void
    {
        $this->actingAs($this->employeeHolding(self::TEAM_PERMISSIONS), 'admin')
            ->post(route('admin.people.custom-role.store'), [
                'name' => 'Escalation fixture role',
                'modules' => ['retail.dashboard', 'settings.system'],
            ])
            ->assertRedirect();

        $this->assertFalse(DB::table('admin_roles')->where('name', 'Escalation fixture role')->exists());
    }

    #[Test]
    public function an_employee_can_create_a_role_within_their_own_permissions(): void
    {
        $this->actingAs($this->employeeHolding(self::TEAM_PERMISSIONS), 'admin')
            ->post(route('admin.people.custom-role.store'), [
                'name' => 'Escalation fixture role',
                'modules' => ['retail.dashboard', 'retail.pos'],
            ])
            ->assertRedirect(route('admin.people.custom-role.list'));

        $this->assertTrue(DB::table('admin_roles')->where('name', 'Escalation fixture role')->exists());
    }

    #[Test]
    public function an_employee_cannot_widen_a_role_beyond_their_own_permissions(): void
    {
        $employee = $this->employeeHolding(self::TEAM_PERMISSIONS);
        $this->createRole(id: self::WIDER_ROLE_ID, permissions: ['retail.dashboard']);

        foreach ([self::WIDER_ROLE_ID, self::ROLE_ID] as $roleId) {
            $before = DB::table('admin_roles')->where('id', $roleId)->value('module_access');

            $this->actingAs($employee, 'admin')
                ->post(route('admin.people.custom-role.update', [$roleId]), [
                    'id' => $roleId,
                    'name' => 'Escalation role '.$roleId,
                    'modules' => ['retail.dashboard', 'retail.pos', 'people.team', 'settings.system'],
                ])
                ->assertRedirect();

            $this->assertSame($before, DB::table('admin_roles')->where('id', $roleId)->value('module_access'));
        }
    }

    #[Test]
    public function an_employee_cannot_manage_a_role_wider_than_their_own(): void
    {
        $employee = $this->employeeHolding(self::TEAM_PERMISSIONS);
        $this->createRole(id: self::WIDER_ROLE_ID, permissions: ['retail.dashboard', 'settings.system']);

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.custom-role.employee-role-status'), ['id' => self::WIDER_ROLE_ID, 'status' => 0])
            ->assertOk();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.custom-role.delete'), ['id' => self::WIDER_ROLE_ID])
            ->assertOk()
            ->assertJsonPath('success', 0);

        $this->assertSame(1, (int) DB::table('admin_roles')->where('id', self::WIDER_ROLE_ID)->value('status'));
    }

    #[Test]
    public function nobody_changes_the_super_admin_role(): void
    {
        $role = DB::table('admin_roles')->where('id', 1)->first();
        $this->requireRow($role, 'the super admin role');

        foreach ([$this->employeeHolding(self::TEAM_PERMISSIONS), $this->fixtureSuperAdmin()] as $actor) {
            $this->actingAs($actor, 'admin')
                ->post(route('admin.people.custom-role.update', [1]), [
                    'id' => 1,
                    'name' => 'Hijacked role',
                    'modules' => ['retail.dashboard'],
                ])
                ->assertRedirect();

            $this->actingAs($actor, 'admin')
                ->post(route('admin.people.custom-role.employee-role-status'), ['id' => 1, 'status' => 0])
                ->assertOk();
        }

        $after = DB::table('admin_roles')->where('id', 1)->first();
        $this->assertSame($role->name, $after->name);
        $this->assertSame($role->module_access, $after->module_access);
        $this->assertSame((int) $role->status, (int) $after->status);
    }

    #[Test]
    public function an_employee_cannot_edit_or_deactivate_the_super_admin_account(): void
    {
        $superAdmin = $this->superAdminAccount();
        $employee = $this->employeeHolding(self::TEAM_PERMISSIONS);

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.update', [self::SUPER_ADMIN_ID]), [
                'name' => 'Hijacked',
                'role_id' => self::ROLE_ID,
                'email' => 'hijacked-super-admin@example.test',
                'phone' => '0123456789',
                'password' => 'Hijack#Pass1',
                'confirm_password' => 'Hijack#Pass1',
            ])
            ->assertNotFound();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.status'), ['id' => self::SUPER_ADMIN_ID, 'status' => 0]);

        $after = DB::table('admins')->where('id', self::SUPER_ADMIN_ID)->first();
        $this->assertSame($superAdmin->email, $after->email);
        $this->assertSame($superAdmin->password, $after->password);
        $this->assertSame((int) $superAdmin->admin_role_id, (int) $after->admin_role_id);
        $this->assertSame((int) $superAdmin->status, (int) $after->status);
    }

    #[Test]
    public function an_employee_cannot_change_their_own_role_or_status(): void
    {
        $employee = $this->employeeHolding(self::TEAM_PERMISSIONS);
        $this->createRole(id: self::WIDER_ROLE_ID, permissions: ['retail.dashboard']);

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.update', [self::EMPLOYEE_ID]), [
                'name' => 'Permission enforcement employee',
                'role_id' => self::WIDER_ROLE_ID,
                'email' => 'permission-enforcement@example.test',
                'phone' => '0123456789',
            ])
            ->assertRedirect();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.status'), ['id' => self::EMPLOYEE_ID, 'status' => 0]);

        $after = DB::table('admins')->where('id', self::EMPLOYEE_ID)->first();
        $this->assertSame(self::ROLE_ID, (int) $after->admin_role_id);
        $this->assertSame(1, (int) $after->status);
    }

    #[Test]
    public function an_employee_cannot_assign_a_role_wider_than_their_own(): void
    {
        $employee = $this->employeeHolding(self::TEAM_PERMISSIONS);
        $this->createRole(id: self::WIDER_ROLE_ID, permissions: ['retail.dashboard', 'settings.system']);
        $this->createColleague(roleId: self::ROLE_ID);

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.update', [self::COLLEAGUE_ID]), [
                'name' => 'Escalation colleague',
                'role_id' => self::WIDER_ROLE_ID,
                'email' => 'escalation-colleague@example.test',
                'phone' => '0123456789',
            ])
            ->assertRedirect();

        $this->assertSame(self::ROLE_ID, (int) DB::table('admins')->where('id', self::COLLEAGUE_ID)->value('admin_role_id'));
    }

    #[Test]
    public function an_employee_cannot_take_over_an_employee_whose_role_is_wider(): void
    {
        $employee = $this->employeeHolding(self::TEAM_PERMISSIONS);
        $this->createRole(id: self::WIDER_ROLE_ID, permissions: ['retail.dashboard', 'settings.system']);
        $this->createColleague(roleId: self::WIDER_ROLE_ID);
        $passwordBefore = DB::table('admins')->where('id', self::COLLEAGUE_ID)->value('password');

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.update', [self::COLLEAGUE_ID]), [
                'name' => 'Escalation colleague',
                'role_id' => self::WIDER_ROLE_ID,
                'email' => 'escalation-colleague@example.test',
                'phone' => '0123456789',
                'password' => 'Hijack#Pass1',
                'confirm_password' => 'Hijack#Pass1',
            ])
            ->assertRedirect();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.status'), ['id' => self::COLLEAGUE_ID, 'status' => 0]);

        $after = DB::table('admins')->where('id', self::COLLEAGUE_ID)->first();
        $this->assertSame($passwordBefore, $after->password);
        $this->assertSame(1, (int) $after->status);
    }

    #[Test]
    public function an_employee_cannot_rewrite_another_admins_profile(): void
    {
        $superAdmin = $this->superAdminAccount();
        $employee = $this->employeeHolding(['retail.dashboard']);

        $this->actingAs($employee, 'admin')
            ->post(route('admin.profile.update', [self::SUPER_ADMIN_ID]), [
                'name' => 'Hijacked',
                'email' => 'hijacked-profile@example.test',
                'phone' => '0123456789',
            ]);

        $this->actingAs($employee, 'admin')
            ->patch(route('admin.profile.update', [self::SUPER_ADMIN_ID]), [
                'password' => 'Hijack#Pass1',
                'confirm_password' => 'Hijack#Pass1',
            ]);

        $after = DB::table('admins')->where('id', self::SUPER_ADMIN_ID)->first();
        $this->assertSame($superAdmin->email, $after->email);
        $this->assertSame($superAdmin->password, $after->password);
    }

    #[Test]
    public function the_super_admin_still_grants_any_permission_and_manages_employees(): void
    {
        $superAdmin = $this->fixtureSuperAdmin();
        $this->employeeHolding(self::TEAM_PERMISSIONS);
        $this->createRole(id: self::WIDER_ROLE_ID, permissions: ['retail.dashboard', 'settings.system']);

        $this->actingAs($superAdmin, 'admin')
            ->post(route('admin.people.custom-role.store'), [
                'name' => 'Escalation fixture role',
                'modules' => ['retail.dashboard', 'settings.system'],
            ])
            ->assertRedirect(route('admin.people.custom-role.list'));

        $this->actingAs($superAdmin, 'admin')
            ->post(route('admin.people.employee.update', [self::EMPLOYEE_ID]), [
                'name' => 'Permission enforcement employee',
                'role_id' => self::WIDER_ROLE_ID,
                'email' => 'permission-enforcement@example.test',
                'phone' => '0123456789',
                'password' => 'Promoted#Pass1',
                'confirm_password' => 'Promoted#Pass1',
            ])
            ->assertRedirect(route('admin.people.employee.list'));

        $this->actingAs($superAdmin, 'admin')
            ->post(route('admin.people.employee.status'), ['id' => self::EMPLOYEE_ID, 'status' => 0]);

        $after = DB::table('admins')->where('id', self::EMPLOYEE_ID)->first();
        $this->assertTrue(DB::table('admin_roles')->where('name', 'Escalation fixture role')->exists());
        $this->assertSame(self::WIDER_ROLE_ID, (int) $after->admin_role_id);
        $this->assertTrue(Hash::check('Promoted#Pass1', $after->password));
        $this->assertSame(0, (int) $after->status);
    }

    private function requireRow(?object $row, string $label): void
    {
        if ($row === null) {
            $this->markTestSkipped("The test database has no {$label}.");
        }
    }

    private function superAdminAccount(): object
    {
        DB::table('admins')->insertOrIgnore([
            'id' => self::SUPER_ADMIN_ID,
            'name' => 'Escalation master admin',
            'email' => 'escalation-master-admin@example.test',
            'password' => bcrypt('escalation-master-admin'),
            'admin_role_id' => 1,
            'status' => 1,
        ]);

        return DB::table('admins')->where('id', self::SUPER_ADMIN_ID)->first();
    }

    private function createRole(int $id, array $permissions): void
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => $id],
            ['name' => 'Escalation role '.$id, 'status' => 1, 'module_access' => json_encode($permissions)]
        );
    }

    private function createColleague(int $roleId): void
    {
        DB::table('admins')->updateOrInsert(
            ['id' => self::COLLEAGUE_ID],
            [
                'name' => 'Escalation colleague',
                'email' => 'escalation-colleague@example.test',
                'phone' => '0123456789',
                'password' => bcrypt('escalation-colleague'),
                'admin_role_id' => $roleId,
                'status' => 1,
            ]
        );
    }

    private function fixtureSuperAdmin(): Admin
    {
        DB::table('admins')->updateOrInsert(
            ['id' => self::FIXTURE_SUPER_ADMIN_ID],
            [
                'name' => 'Escalation super admin',
                'email' => 'escalation-super-admin@example.test',
                'password' => bcrypt('escalation-super-admin'),
                'admin_role_id' => 1,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::FIXTURE_SUPER_ADMIN_ID);
    }

    private function anchorFor(string $permission): string
    {
        [$prefix] = explode('.', $permission);

        return in_array($prefix, ['retail', 'wholesale', 'auction'], true) ? $prefix.'.dashboard' : $permission;
    }

    private function hasRoute(string $name): bool
    {
        return app('router')->has($name);
    }

    private function employeeHolding(array $permissions, int $roleStatus = 1): Admin
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => self::ROLE_ID],
            [
                'name' => 'Permission enforcement fixture',
                'status' => $roleStatus,
                'module_access' => json_encode(array_values($permissions)),
            ]
        );

        DB::table('admins')->updateOrInsert(
            ['id' => self::EMPLOYEE_ID],
            [
                'name' => 'Permission enforcement employee',
                'email' => 'permission-enforcement@example.test',
                'password' => bcrypt('permission-enforcement'),
                'admin_role_id' => self::ROLE_ID,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::EMPLOYEE_ID)->load('role');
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
        DB::table('admins')->whereIn('id', [self::EMPLOYEE_ID, self::COLLEAGUE_ID, self::FIXTURE_SUPER_ADMIN_ID])->delete();
        DB::table('admin_roles')->whereIn('id', [self::ROLE_ID, self::WIDER_ROLE_ID])->delete();
    }
}
