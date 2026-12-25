<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Settings\EnvironmentSettingsController;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EnvironmentSettingsOpcacheTest extends TestCase
{
    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/environment-opcache-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        parent::setUp();

        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    protected function tearDown(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (is_file($path)) {
            unlink($path);
        }

        File::deleteDirectory(self::STUB_VIEW_ROOT);

        parent::tearDown();
    }

    #[Test]
    public function warning_shows_when_opcache_is_disabled(): void
    {
        $html = $this->renderIndex(status: false);

        $this->assertStringContainsString('id="opcache-warning"', $html);
        $this->assertStringContainsString('OPcache is disabled', $html);
        $this->assertStringNotContainsString('id="opcache-summary"', $html);
    }

    #[Test]
    public function summary_shows_memory_when_opcache_is_enabled(): void
    {
        $html = $this->renderIndex(status: [
            'opcache_enabled' => true,
            'memory_usage' => ['used_memory' => 2097152, 'free_memory' => 1048576],
        ]);

        $this->assertStringContainsString('id="opcache-summary"', $html);
        $this->assertStringContainsString('2 MB', $html);
        $this->assertStringContainsString('1 MB', $html);
        $this->assertStringNotContainsString('OPcache is disabled', $html);
    }

    #[Test]
    public function status_unavailable_but_configured_is_not_reported_as_disabled(): void
    {
        $html = $this->renderIndex(status: false, isConfigured: true);

        $this->assertStringNotContainsString('OPcache is disabled', $html);
        $this->assertStringNotContainsString('id="opcache-summary"', $html);
    }

    #[Test]
    public function status_unavailable_but_configured_still_warns_on_low_file_limit(): void
    {
        $html = $this->renderIndex(status: false, isConfigured: true, maxAcceleratedFiles: 4000);

        $this->assertStringContainsString('id="opcache-warning"', $html);
        $this->assertStringContainsString('OPcache cannot hold every application file', $html);
        $this->assertStringNotContainsString('OPcache is disabled', $html);
    }

    private function renderIndex(array|false $status, bool $isConfigured = false, ?int $maxAcceleratedFiles = null): string
    {
        $controller = new class($status, $isConfigured, $maxAcceleratedFiles) extends EnvironmentSettingsController
        {
            public function __construct(private readonly array|false $status, private readonly bool $isConfigured, private readonly ?int $maxFiles) {}

            protected function getMaxAcceleratedFiles(): int
            {
                return $this->maxFiles ?? parent::getMaxAcceleratedFiles();
            }

            protected function isOpcacheConfigured(): bool
            {
                return $this->isConfigured;
            }

            protected function getOpcacheStatus(): array|false
            {
                return $this->status;
            }
        };

        return $controller->index(request())->render();
    }
}
