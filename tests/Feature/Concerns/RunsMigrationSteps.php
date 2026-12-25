<?php

namespace Tests\Feature\Concerns;

use Closure;

trait RunsMigrationSteps
{
    private function runMigrationStep(string $migrationPath, string $step, array $arguments = []): mixed
    {
        $migration = require base_path($migrationPath);

        return Closure::bind(fn () => $this->{$step}(...$arguments), $migration, $migration::class)();
    }
}
