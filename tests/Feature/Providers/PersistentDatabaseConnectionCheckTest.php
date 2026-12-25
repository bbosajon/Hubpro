<?php

namespace Tests\Feature\Providers;

use App\Http\Controllers\InstallController;
use Tests\TestCase;

class PersistentDatabaseConnectionCheckTest extends TestCase
{
    public function test_correct_database_details_pass_the_check(): void
    {
        $database = config('database.connections.mysql_testing');

        $this->assertTrue(app(InstallController::class)->checkPersistentDatabaseConnection(
            db_host: $database['host'],
            db_name: $database['database'],
            db_user: $database['username'],
            db_pass: $database['password'],
        ));
    }

    public function test_a_wrong_password_fails_the_check_without_retrying(): void
    {
        $database = config('database.connections.mysql_testing');
        $startedAt = microtime(true);

        $this->assertFalse(app(InstallController::class)->checkPersistentDatabaseConnection(
            db_host: $database['host'],
            db_name: $database['database'],
            db_user: $database['username'],
            db_pass: $database['password'].'-wrong',
        ));

        $this->assertLessThan(1, microtime(true) - $startedAt);
    }
}
