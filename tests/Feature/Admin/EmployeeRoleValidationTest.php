<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeRoleValidationTest extends TestCase
{
    use DatabaseTransactions;

    private const SUPER_ADMIN_ROLE_ID = 1;

    private const ACTOR_ROLE_ID = 900941;

    private const WIDER_ROLE_ID = 900942;

    private const ACTOR_ID = 900943;

    private const TARGET_ID = 900944;

    private const SUPER_ACTOR_ID = 900945;

    private const MISSING_ROLE_ID = 900949;

    private const INACTIVE_ROLE_ID = 900946;

    private const INACTIVE_HOLDER_ID = 900947;

    protected function setUp(): void
    {
        parent::setUp();

        if (str_ends_with(DB::connection()->getDatabaseName(), '_snapshot_test')) {
            $this->markTestSkipped('Refusing to write fixtures into the API snapshot clone.');
        }

        $this->createRole(id: self::ACTOR_ROLE_ID, permissions: ['people.team']);
        $this->createRole(id: self::WIDER_ROLE_ID, permissions: ['people.team', 'retail.pos']);
        $this->createAdmin(id: self::SUPER_ACTOR_ID, roleId: self::SUPER_ADMIN_ROLE_ID);
        $this->createAdmin(id: self::ACTOR_ID, roleId: self::ACTOR_ROLE_ID);
        $this->createAdmin(id: self::TARGET_ID, roleId: self::ACTOR_ROLE_ID);
    }

    public static function invalidRoles(): array
    {
        return [
            'super admin role' => [self::SUPER_ADMIN_ROLE_ID],
            'missing role' => [self::MISSING_ROLE_ID],
            'not a number' => ['manager'],
        ];
    }

    #[DataProvider('invalidRoles')]
    public function test_an_employee_update_with_an_invalid_role_is_refused(int|string $roleId): void
    {
        $this->actingAs($this->admin(id: self::SUPER_ACTOR_ID), 'admin')
            ->post(route('admin.people.employee.update', ['id' => self::TARGET_ID]), [
                'name' => 'Role validation target',
                'email' => 'role-validation-'.self::TARGET_ID.'@example.test',
                'role_id' => $roleId,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('role_id');

        $this->assertSame(self::ACTOR_ROLE_ID, (int) DB::table('admins')->where('id', self::TARGET_ID)->value('admin_role_id'));
    }

    #[DataProvider('invalidRoles')]
    public function test_an_employee_add_with_an_invalid_role_is_refused(int|string $roleId): void
    {
        $this->actingAs($this->admin(id: self::SUPER_ACTOR_ID), 'admin')
            ->post(route('admin.people.employee.add-new-post'), [
                'name' => 'Role validation new',
                'email' => 'role-validation-new@example.test',
                'phone' => '0123456789',
                'role_id' => $roleId,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('role_id');

        $this->assertDatabaseMissing('admins', ['email' => 'role-validation-new@example.test']);
    }

    public function test_the_edit_form_does_not_open_for_an_employee_whose_role_the_actor_cannot_manage(): void
    {
        DB::table('admins')->where('id', self::TARGET_ID)->update(['admin_role_id' => self::WIDER_ROLE_ID]);

        $this->actingAs($this->admin(id: self::ACTOR_ID), 'admin')
            ->get(route('admin.people.employee.update', ['id' => self::TARGET_ID]))
            ->assertRedirect(route('admin.people.employee.list'));
    }

    public function test_an_inactive_role_cannot_be_assigned_but_an_employee_keeps_the_one_he_holds(): void
    {
        $this->createRole(id: self::INACTIVE_ROLE_ID, permissions: ['people.team'], status: 0);
        $this->createAdmin(id: self::INACTIVE_HOLDER_ID, roleId: self::INACTIVE_ROLE_ID);
        $superActor = $this->admin(id: self::SUPER_ACTOR_ID);

        $this->actingAs($superActor, 'admin')
            ->post(route('admin.people.employee.update', ['id' => self::TARGET_ID]), $this->updatePayload(id: self::TARGET_ID, roleId: self::INACTIVE_ROLE_ID))
            ->assertSessionHasErrors('role_id');
        $this->assertSame(self::ACTOR_ROLE_ID, (int) DB::table('admins')->where('id', self::TARGET_ID)->value('admin_role_id'));

        $this->actingAs($superActor, 'admin')
            ->post(route('admin.people.employee.update', ['id' => self::INACTIVE_HOLDER_ID]), $this->updatePayload(id: self::INACTIVE_HOLDER_ID, roleId: self::INACTIVE_ROLE_ID))
            ->assertSessionDoesntHaveErrors('role_id');

        $this->actingAs($superActor, 'admin')
            ->post(route('admin.people.employee.add-new-post'), [
                'name' => 'Role validation new',
                'email' => 'role-validation-new@example.test',
                'phone' => '0123456789',
                'role_id' => self::INACTIVE_ROLE_ID,
            ])
            ->assertSessionHasErrors('role_id');
    }

    private function updatePayload(int $id, int $roleId): array
    {
        return ['name' => 'Role validation '.$id, 'email' => 'role-validation-'.$id.'@example.test', 'role_id' => $roleId];
    }

    private function createRole(int $id, array $permissions, int $status = 1): void
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => $id],
            ['name' => 'Role validation '.$id, 'status' => $status, 'module_access' => json_encode($permissions)]
        );
    }

    private function createAdmin(int $id, int $roleId): void
    {
        DB::table('admins')->updateOrInsert(
            ['id' => $id],
            [
                'name' => 'Role validation '.$id,
                'email' => 'role-validation-'.$id.'@example.test',
                'phone' => '01'.$id,
                'password' => bcrypt('role-validation-'.$id),
                'admin_role_id' => $roleId,
                'status' => 1,
            ]
        );
    }

    private function admin(int $id): Admin
    {
        return Admin::query()->findOrFail($id);
    }
}
