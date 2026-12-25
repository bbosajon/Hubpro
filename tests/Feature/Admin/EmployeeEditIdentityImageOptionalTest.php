<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class EmployeeEditIdentityImageOptionalTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;

    private const SUPER_ADMIN_ROLE_ID = 1;

    private const EMPLOYEE_ROLE_ID = 900951;

    private const MASTER_ADMIN_ID = 900952;

    private const EMPLOYEE_ID = 900953;

    protected function setUp(): void
    {
        parent::setUp();

        if (str_ends_with(DB::connection()->getDatabaseName(), '_snapshot_test')) {
            $this->markTestSkipped('Refusing to write fixtures into the API snapshot clone.');
        }

        DB::table('admin_roles')->updateOrInsert(
            ['id' => self::EMPLOYEE_ROLE_ID],
            ['name' => 'Identity image '.self::EMPLOYEE_ROLE_ID, 'status' => 1, 'module_access' => json_encode(['people.team'])]
        );
        $this->createAdmin(id: self::MASTER_ADMIN_ID, roleId: self::SUPER_ADMIN_ROLE_ID);
        $this->createAdmin(id: self::EMPLOYEE_ID, roleId: self::EMPLOYEE_ROLE_ID);
        $this->applyHttpViewSettings();
    }

    public function test_the_edit_form_marks_the_identity_image_picker_optional(): void
    {
        $content = $this->actingAs(Admin::query()->findOrFail(self::MASTER_ADMIN_ID), 'admin')
            ->get(route('admin.people.employee.update', ['id' => self::EMPLOYEE_ID]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/data-field-name="identity_image\[\]"\s+data-required="false"/', $content);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="identity_image\[\]"[^>]*required/', $content);
    }

    private function createAdmin(int $id, int $roleId): void
    {
        DB::table('admins')->updateOrInsert(
            ['id' => $id],
            [
                'name' => 'Identity image '.$id,
                'email' => 'identity-image-'.$id.'@example.test',
                'phone' => '01'.$id,
                'password' => bcrypt('identity-image-'.$id),
                'admin_role_id' => $roleId,
                'status' => 1,
            ]
        );
    }
}
