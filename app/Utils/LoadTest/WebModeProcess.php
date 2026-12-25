<?php

namespace App\Utils\LoadTest;

use Closure;
use Illuminate\Support\Facades\Process;

class WebModeProcess
{
    private const ENVIRONMENT = ['APP_RUNNING_IN_CONSOLE' => 'false', 'MAIL_MAILER' => 'log'];

    public function isWebMode(): bool
    {
        return ! app()->runningInConsole();
    }

    public function runArtisan(string $command, array $arguments, string $memoryLimit, Closure $onOutput): int
    {
        return Process::forever()
            ->env(self::ENVIRONMENT)
            ->path(base_path())
            ->run(
                [PHP_BINARY, '-d', 'memory_limit='.$memoryLimit, base_path('artisan'), $command, ...$arguments],
                static fn (string $type, string $output) => $onOutput($output),
            )
            ->exitCode() ?? 1;
    }
}
