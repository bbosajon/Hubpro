<?php

namespace Tests\Feature\Installation;

use App\Http\Controllers\InstallController;
use Tests\TestCase;

class InstallationDumpTest extends TestCase
{
    public function test_the_dump_the_installer_imports_ships_with_the_code(): void
    {
        $dump = base_path(InstallController::INSTALLATION_DUMP);

        $this->assertFileExists($dump);
        $this->assertStringContainsString('CREATE TABLE `business_settings`', file_get_contents($dump));
    }

    public function test_the_imported_dump_names_no_definer_so_a_shared_hosting_user_can_create_its_views(): void
    {
        $sql = InstallController::installationDumpSql();

        $this->assertDoesNotMatchRegularExpression('/\bDEFINER\s*=/i', $sql);
        $this->assertMatchesRegularExpression('/CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `delivery_man_transactions`/', $sql);
    }
}
