<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Services\New\AdminRoleService;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class SoftwareUpdatePageAccessTest extends TestCase
{
    use AppliesHttpViewSettings;

    private function actAsAdmin(int $roleId, array $modules = ['settings.system']): void
    {
        $admin = new Admin(['admin_role_id' => $roleId, 'status' => 1]);
        $admin->id = $roleId === AdminRoleService::SUPER_ADMIN_ROLE_ID ? 1 : 999999;
        $admin->setRelation('role', new AdminRole(['status' => 1, 'module_access' => json_encode($modules)]));

        $this->actingAs($admin, 'admin');
    }

    public function test_an_employee_with_the_system_module_cannot_open_the_software_update_page(): void
    {
        $this->actAsAdmin(roleId: 2);

        $this->get('admin/settings/system-setup/software-update')->assertForbidden();
    }

    public function test_the_master_admin_opens_the_software_update_page(): void
    {
        $this->applyHttpViewSettings();
        $this->actAsAdmin(roleId: AdminRoleService::SUPER_ADMIN_ROLE_ID);

        $this->get('admin/settings/system-setup/software-update')
            ->assertOk()
            ->assertSee('software-update-form', false);
    }
}
