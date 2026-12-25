<?php

namespace Tests\Feature\Providers;

use Tests\TestCase;

class RouteProviderTemplatesTest extends TestCase
{
    private const LIVE_PROVIDER = 'app/Providers/RouteServiceProvider.php';

    private const LIVE_TEMPLATE = 'app/Providers/RouteServiceProvider.txt';

    private const INSTALL_TEMPLATE = 'installation/activate_install_routes.txt';

    private const UPDATE_TEMPLATE = 'installation/activate_update_routes.txt';

    public function test_the_live_template_is_byte_identical_to_the_live_provider(): void
    {
        $this->assertSame(file_get_contents(base_path(self::LIVE_PROVIDER)), file_get_contents(base_path(self::LIVE_TEMPLATE)));
    }

    public function test_the_live_provider_never_maps_the_installer(): void
    {
        $this->assertStringNotContainsString('$this->mapInstallRoutes();', $this->mapBody(self::LIVE_PROVIDER));
    }

    public function test_the_install_template_maps_only_the_installer(): void
    {
        $body = $this->mapBody(self::INSTALL_TEMPLATE);

        $this->assertStringContainsString('$this->mapInstallRoutes();', $body);
        $this->assertStringNotContainsString('$this->mapAPIv6Routes();', $body);
        $this->assertStringNotContainsString("\n        \$this->mapUpdateRoutes();", $body);
    }

    public function test_the_update_template_maps_only_the_update_screen(): void
    {
        $body = $this->mapBody(self::UPDATE_TEMPLATE);

        $this->assertStringContainsString('$this->mapUpdateRoutes();', $body);
        $this->assertStringNotContainsString("\n            \$this->mapInstallRoutes();", $body);
        $this->assertStringNotContainsString('$this->mapAPIv6Routes();', $body);
    }

    public function test_every_template_defines_the_same_rate_limiters_as_the_live_provider(): void
    {
        $live = $this->limiterNames(self::LIVE_PROVIDER);

        $this->assertNotEmpty($live);
        $this->assertSame($live, $this->limiterNames(self::INSTALL_TEMPLATE));
        $this->assertSame($live, $this->limiterNames(self::UPDATE_TEMPLATE));
    }

    public function test_every_template_is_valid_php(): void
    {
        foreach ([self::LIVE_TEMPLATE, self::INSTALL_TEMPLATE, self::UPDATE_TEMPLATE] as $template) {
            $copy = tempnam(sys_get_temp_dir(), 'provider').'.php';
            copy(base_path($template), $copy);
            exec('php -l '.escapeshellarg($copy).' 2>&1', $output, $status);
            unlink($copy);

            $this->assertSame(0, $status, $template.' does not parse');
        }
    }

    private function mapBody(string $relativePath): string
    {
        preg_match('/public function map\(\)\s*\{(.*?)\n    \}/s', file_get_contents(base_path($relativePath)), $matches);

        return $matches[1] ?? '';
    }

    private function limiterNames(string $relativePath): array
    {
        preg_match_all('/RateLimiter::for\(([^,]+),/', file_get_contents(base_path($relativePath)), $matches);

        return $matches[1];
    }
}
