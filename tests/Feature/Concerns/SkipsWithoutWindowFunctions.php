<?php

namespace Tests\Feature\Concerns;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

trait SkipsWithoutWindowFunctions
{
    protected function hasWindowFunctions(): bool
    {
        $connection = DB::connection();

        if (! $connection instanceof MySqlConnection) {
            return true;
        }

        return version_compare($connection->getServerVersion(), $connection->isMaria() ? '10.2.0' : '8.0.0', '>=');
    }

    protected function skipWithoutWindowFunctions(): void
    {
        if (! $this->hasWindowFunctions()) {
            $this->markTestSkipped('The single-statement page plan uses COUNT(*) OVER (), which this server (MySQL below 8.0 or MariaDB below 10.2) does not have.');
        }
    }

    protected function skipWithWindowFunctions(): void
    {
        if ($this->hasWindowFunctions()) {
            $this->markTestSkipped('This server has window functions, so the separate-total page plan is not used.');
        }
    }
}
