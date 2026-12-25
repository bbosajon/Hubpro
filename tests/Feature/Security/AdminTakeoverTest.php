<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminTakeoverTest extends TestCase
{
    use DatabaseTransactions;

    private const ROLE_ID = 910901;

    private const OTHER_ROLE_ID = 910902;

    private const EMPLOYEE_ID = 910903;

    private const COLLEAGUE_ID = 910904;

    private const SUPER_ADMIN_ID = 1;

    private const TEAM_PERMISSIONS = ['retail.dashboard', 'retail.pos', 'people.team'];

    private const OWN_PASSWORD = 'Takeover-Fixture#1';

    protected function setUp(): void
    {
        parent::setUp();

        if (str_ends_with(DB::connection()->getDatabaseName(), '_snapshot_test')) {
            $this->markTestSkipped('Refusing to write fixtures into the API snapshot clone.');
        }

        $this->deleteFixtures();
    }

    protected function tearDown(): void
    {
        $this->deleteFixtures();

        parent::tearDown();
    }

    #[Test]
    public function an_employee_cannot_update_another_admins_profile_or_email(): void
    {
        $superAdmin = $this->superAdminAccount();
        $employee = $this->employee();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.profile.update', [self::SUPER_ADMIN_ID]), [
                'name' => 'Hijacked',
                'email' => 'hijacked-profile@example.test',
                'phone' => '0123456789',
                'current_password' => self::OWN_PASSWORD,
            ])
            ->assertForbidden();

        $this->actingAs($employee, 'admin')
            ->patch(route('admin.profile.update', [self::SUPER_ADMIN_ID]), [
                'current_password' => self::OWN_PASSWORD,
                'password' => 'Hijack#Pass1',
                'confirm_password' => 'Hijack#Pass1',
            ])
            ->assertForbidden();

        $this->actingAs($employee, 'admin')
            ->get(route('admin.profile.update', [self::SUPER_ADMIN_ID]))
            ->assertForbidden();

        $after = DB::table('admins')->where('id', self::SUPER_ADMIN_ID)->first();
        $this->assertSame($superAdmin->email, $after->email);
        $this->assertSame($superAdmin->password, $after->password);
    }

    #[Test]
    public function a_wrong_current_password_blocks_an_email_or_password_change(): void
    {
        $employee = $this->employee();
        $passwordBefore = $employee->password;

        $this->actingAs($employee, 'admin')
            ->patch(route('admin.profile.update', [self::EMPLOYEE_ID]), [
                'current_password' => 'not-the-password',
                'password' => 'Hijack#Pass1',
                'confirm_password' => 'Hijack#Pass1',
            ])
            ->assertSessionHasErrors('current_password');

        $this->actingAs($employee, 'admin')
            ->patch(route('admin.profile.update', [self::EMPLOYEE_ID]), [
                'password' => 'Hijack#Pass1',
                'confirm_password' => 'Hijack#Pass1',
            ])
            ->assertSessionHasErrors('current_password');

        $this->actingAs($employee, 'admin')
            ->post(route('admin.profile.update', [self::EMPLOYEE_ID]), [
                'name' => 'Takeover employee',
                'email' => 'takeover-new-email@example.test',
                'phone' => '0123456789',
                'current_password' => 'not-the-password',
            ])
            ->assertSessionHasErrors('current_password');

        $after = DB::table('admins')->where('id', self::EMPLOYEE_ID)->first();
        $this->assertSame($passwordBefore, $after->password);
        $this->assertSame('takeover-employee@example.test', $after->email);
    }

    #[Test]
    public function an_email_must_be_valid_and_unused(): void
    {
        $employee = $this->employee();
        $this->colleague(roleId: self::ROLE_ID);

        foreach (['not-an-email', 'takeover-colleague@example.test'] as $email) {
            $this->actingAs($employee, 'admin')
                ->post(route('admin.profile.update', [self::EMPLOYEE_ID]), [
                    'name' => 'Takeover employee',
                    'email' => $email,
                    'phone' => '0123456789',
                    'current_password' => self::OWN_PASSWORD,
                ])
                ->assertSessionHasErrors('email');
        }

        $this->assertSame('takeover-employee@example.test', DB::table('admins')->where('id', self::EMPLOYEE_ID)->value('email'));
    }

    #[Test]
    public function an_employee_updates_their_own_profile_and_password(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.profile.update', [self::EMPLOYEE_ID]), [
                'name' => 'Takeover renamed',
                'email' => 'takeover-employee@example.test',
                'phone' => '0123456789',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.profile.update', [self::EMPLOYEE_ID]), [
                'name' => 'Takeover renamed',
                'email' => 'takeover-changed@example.test',
                'phone' => '0123456789',
                'current_password' => self::OWN_PASSWORD,
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($employee, 'admin')
            ->patch(route('admin.profile.update', [self::EMPLOYEE_ID]), [
                'current_password' => self::OWN_PASSWORD,
                'password' => 'Brand#New1pass',
                'confirm_password' => 'Brand#New1pass',
            ])
            ->assertSessionHasNoErrors();

        $after = DB::table('admins')->where('id', self::EMPLOYEE_ID)->first();
        $this->assertSame('Takeover renamed', $after->name);
        $this->assertSame('takeover-changed@example.test', $after->email);
        $this->assertTrue(Hash::check('Brand#New1pass', $after->password));
    }

    #[Test]
    public function the_super_admin_account_is_not_found_on_the_employee_screens(): void
    {
        $superAdmin = $this->superAdminAccount();
        $employee = $this->employee();

        $this->actingAs($employee, 'admin')
            ->get(route('admin.people.employee.update', [self::SUPER_ADMIN_ID]))
            ->assertNotFound();

        $this->actingAs($employee, 'admin')
            ->get(route('admin.people.employee.quick-view', ['id' => self::SUPER_ADMIN_ID]))
            ->assertNotFound();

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
            ->post(route('admin.people.employee.status'), ['id' => self::SUPER_ADMIN_ID, 'status' => 0])
            ->assertNotFound();

        $after = DB::table('admins')->where('id', self::SUPER_ADMIN_ID)->first();
        $this->assertSame($superAdmin->email, $after->email);
        $this->assertSame($superAdmin->password, $after->password);
        $this->assertSame(1, (int) $after->admin_role_id);
        $this->assertSame(1, (int) $after->status);
    }

    #[Test]
    public function an_employee_edits_a_colleague_within_their_own_modules(): void
    {
        $employee = $this->employee();
        $this->colleague(roleId: self::ROLE_ID);

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.employee.update', [self::COLLEAGUE_ID]), [
                'name' => 'Colleague renamed',
                'role_id' => self::ROLE_ID,
                'email' => 'takeover-colleague@example.test',
                'phone' => '0123456789',
            ])
            ->assertRedirect(route('admin.people.employee.list'));

        $this->assertSame('Colleague renamed', DB::table('admins')->where('id', self::COLLEAGUE_ID)->value('name'));
    }

    #[Test]
    public function an_employee_cannot_edit_a_role_they_lack_modules_for_their_own_role_or_role_one(): void
    {
        $employee = $this->employee();
        $this->role(id: self::OTHER_ROLE_ID, permissions: ['retail.dashboard']);
        $superRole = DB::table('admin_roles')->where('id', 1)->first();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.custom-role.update', [self::OTHER_ROLE_ID]), [
                'id' => self::OTHER_ROLE_ID,
                'name' => 'Takeover other role',
                'modules' => ['retail.dashboard', 'settings.system'],
            ])
            ->assertRedirect();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.custom-role.update', [self::ROLE_ID]), [
                'id' => self::ROLE_ID,
                'name' => 'Takeover own role',
                'modules' => ['retail.dashboard', 'retail.pos'],
            ])
            ->assertRedirect();

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.custom-role.update', [1]), [
                'id' => 1,
                'name' => 'Hijacked role',
                'modules' => ['retail.dashboard'],
            ])
            ->assertRedirect();

        $this->assertSame(['retail.dashboard'], json_decode(DB::table('admin_roles')->where('id', self::OTHER_ROLE_ID)->value('module_access'), true));
        $this->assertSame(self::TEAM_PERMISSIONS, json_decode(DB::table('admin_roles')->where('id', self::ROLE_ID)->value('module_access'), true));

        if ($superRole !== null) {
            $this->assertSame($superRole->name, DB::table('admin_roles')->where('id', 1)->value('name'));
        }
    }

    #[Test]
    public function an_employee_edits_another_role_within_their_own_modules(): void
    {
        $employee = $this->employee();
        $this->role(id: self::OTHER_ROLE_ID, permissions: ['retail.dashboard']);

        $this->actingAs($employee, 'admin')
            ->post(route('admin.people.custom-role.update', [self::OTHER_ROLE_ID]), [
                'id' => self::OTHER_ROLE_ID,
                'name' => 'Takeover other role',
                'modules' => ['retail.dashboard', 'retail.pos'],
            ])
            ->assertRedirect(route('admin.people.custom-role.list'));

        $this->assertSame(
            ['retail.dashboard', 'retail.pos'],
            json_decode(DB::table('admin_roles')->where('id', self::OTHER_ROLE_ID)->value('module_access'), true)
        );
    }

    private function superAdminAccount(): object
    {
        DB::table('admins')->insertOrIgnore([
            'id' => self::SUPER_ADMIN_ID,
            'name' => 'Takeover master admin',
            'email' => 'takeover-master-admin@example.test',
            'password' => bcrypt('takeover-master-admin'),
            'admin_role_id' => 1,
            'status' => 1,
        ]);

        return DB::table('admins')->where('id', self::SUPER_ADMIN_ID)->first();
    }

    private function role(int $id, array $permissions): void
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => $id],
            ['name' => 'Takeover role '.$id, 'status' => 1, 'module_access' => json_encode($permissions)]
        );
    }

    private function employee(): Admin
    {
        $this->role(id: self::ROLE_ID, permissions: self::TEAM_PERMISSIONS);

        DB::table('admins')->updateOrInsert(
            ['id' => self::EMPLOYEE_ID],
            [
                'name' => 'Takeover employee',
                'email' => 'takeover-employee@example.test',
                'phone' => '0123456789',
                'password' => bcrypt(self::OWN_PASSWORD),
                'admin_role_id' => self::ROLE_ID,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::EMPLOYEE_ID)->load('role');
    }

    private function colleague(int $roleId): void
    {
        DB::table('admins')->updateOrInsert(
            ['id' => self::COLLEAGUE_ID],
            [
                'name' => 'Takeover colleague',
                'email' => 'takeover-colleague@example.test',
                'phone' => '0123456789',
                'password' => bcrypt('takeover-colleague'),
                'admin_role_id' => $roleId,
                'status' => 1,
            ]
        );
    }

    private function deleteFixtures(): void
    {
        DB::table('admins')->whereIn('id', [self::EMPLOYEE_ID, self::COLLEAGUE_ID])->delete();
        DB::table('admin_roles')->whereIn('id', [self::ROLE_ID, self::OTHER_ROLE_ID])->delete();
    }
}
