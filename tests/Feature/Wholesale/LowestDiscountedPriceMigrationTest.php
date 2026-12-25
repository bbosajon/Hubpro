<?php

namespace Tests\Feature\Wholesale;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class LowestDiscountedPriceMigrationTest extends TestCase
{
    private const RECOMPUTE_COMMAND = 'wholesale:recompute-discounted-prices';

    private const MIGRATION = 'Modules/Wholesale/database/migrations/2026_11_23_120000_recompute_lowest_discounted_prices.php';

    public function test_the_update_migration_recomputes_the_wholesale_lowest_discounted_prices_once(): void
    {
        $registeredCommands = Artisan::all();

        if (! array_key_exists(self::RECOMPUTE_COMMAND, $registeredCommands)) {
            $this->markTestSkipped('The Wholesale module is not enabled in this environment.');
        }

        Artisan::shouldReceive('all')->andReturn($registeredCommands);
        Artisan::shouldReceive('call')->once()->with(self::RECOMPUTE_COMMAND)->andReturn(0);

        (require base_path(self::MIGRATION))->up();
    }

    public function test_the_update_migration_never_fails_when_the_command_is_not_registered(): void
    {
        Artisan::shouldReceive('all')->andReturn([]);
        Artisan::shouldReceive('call')->never();

        (require base_path(self::MIGRATION))->up();
    }

    public function test_the_install_dump_records_the_migration_so_a_fresh_install_skips_it(): void
    {
        $this->assertStringContainsString(
            "'".basename(self::MIGRATION, '.php')."'",
            file_get_contents(base_path('installation/backup/database.sql')),
        );
    }
}
