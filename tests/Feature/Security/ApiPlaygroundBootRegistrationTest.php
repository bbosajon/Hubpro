<?php

namespace Tests\Feature\Security;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class ApiPlaygroundBootRegistrationTest extends TestCase
{
    private function playgroundRouteUris(string $flag): array
    {
        $process = new Process(
            command: [PHP_BINARY, '-d', 'memory_limit=1G', 'artisan', 'route:list', '--json', '--path=api-playground'],
            cwd: base_path(),
            env: ['APP_ENV' => 'local', 'API_PLAYGROUND_ENABLED' => $flag],
            timeout: 120,
        );
        $process->run();

        $routes = json_decode(substr($process->getOutput(), (int) strpos($process->getOutput(), '[')), true) ?? [];

        return array_column($routes, 'uri');
    }

    public function test_a_real_boot_in_local_with_the_flag_on_registers_the_playground_routes(): void
    {
        $uris = $this->playgroundRouteUris('true');

        $this->assertContains('api-playground', $uris);
        $this->assertContains('api-playground/execute', $uris);
    }

    public function test_a_real_boot_in_local_with_the_flag_off_registers_nothing(): void
    {
        $this->assertSame([], $this->playgroundRouteUris('false'));
    }
}
