<?php

namespace App\Traits;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait MigrationReplacementTrait
{
    private function hasRunEveryReplacedMigration(array $replacedMigrations): bool
    {
        if (! Schema::hasTable('migrations')) {
            return false;
        }

        $replacedMigrations = array_values(array_unique($replacedMigrations));
        $recordedCount = DB::table('migrations')->whereIn('migration', $replacedMigrations)->distinct()->count('migration');

        return $recordedCount === count($replacedMigrations);
    }

    private function hasRunReplacedMigration(string $replacedMigration): bool
    {
        return Schema::hasTable('migrations') && DB::table('migrations')->where('migration', $replacedMigration)->exists();
    }

    private function runUnlessReplacedMigrationRan(string $replacedMigration, Closure $step): void
    {
        if (! $this->hasRunReplacedMigration(replacedMigration: $replacedMigration)) {
            $step();
        }
    }
}
