<?php

namespace Tests\Unit;

use App\Utils\FileExistenceCache;
use ReflectionClass;
use Tests\TestCase;

class FileExistenceCacheRefreshTest extends TestCase
{
    private ?string $manifestBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $manifest = FileExistenceCache::manifestPath();
        $this->manifestBackup = is_file($manifest) ? file_get_contents($manifest) : null;
        $this->resetStaticState();
    }

    protected function tearDown(): void
    {
        $manifest = FileExistenceCache::manifestPath();

        if ($this->manifestBackup === null) {
            @unlink($manifest);
        } else {
            file_put_contents($manifest, $this->manifestBackup);
        }

        $this->resetStaticState();

        parent::tearDown();
    }

    public function test_old_manifest_registers_no_terminating_callback(): void
    {
        $manifest = FileExistenceCache::manifestPath();
        file_put_contents($manifest, "<?php\n\nreturn [];\n");
        touch($manifest, time() - 7200);

        $before = $this->terminatingCallbackCount();

        FileExistenceCache::exists(disk: 'public', path: 'missing-file.png');

        $this->assertSame($before, $this->terminatingCallbackCount());
    }

    public function test_missing_manifest_registers_a_terminating_callback(): void
    {
        @unlink(FileExistenceCache::manifestPath());

        $before = $this->terminatingCallbackCount();

        FileExistenceCache::exists(disk: 'public', path: 'missing-file.png');

        $this->assertSame($before + 1, $this->terminatingCallbackCount());
    }

    private function terminatingCallbackCount(): int
    {
        $property = (new ReflectionClass($this->app))->getProperty('terminatingCallbacks');

        return count($property->getValue($this->app));
    }

    private function resetStaticState(): void
    {
        $reflection = new ReflectionClass(FileExistenceCache::class);

        foreach (['memo' => [], 'index' => null, 'indexLoaded' => false, 'manifestMtime' => null, 'refreshChecked' => false] as $name => $value) {
            $reflection->getProperty($name)->setValue(null, $value);
        }
    }
}
