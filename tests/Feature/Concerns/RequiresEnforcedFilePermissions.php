<?php

namespace Tests\Feature\Concerns;

trait RequiresEnforcedFilePermissions
{
    private function requireEnforcedFilePermissions(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Running as root ignores file permissions, so a read-only file cannot be simulated.');
        }
    }
}
