<?php

namespace Tests\Feature\Installation;

use App\Http\Controllers\InstallController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ForceImportWipeTest extends TestCase
{
    public function test_force_import_also_drops_the_views_the_ledger_migration_leaves_behind(): void
    {
        Artisan::spy();

        try {
            $this->app->make(InstallController::class)->forceImportSQL();
        } finally {
            DB::purge();
        }

        Artisan::shouldHaveReceived('call')->with('db:wipe', ['--drop-views' => true, '--force' => true])->once();
    }
}
