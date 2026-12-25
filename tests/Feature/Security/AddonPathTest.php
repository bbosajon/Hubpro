<?php

namespace Tests\Feature\Security;

use App\Services\New\AddonService;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddonPathTest extends TestCase
{
    private const INSTALLED_ADDON = 'Modules/Wholesale';

    private string $decoyDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->decoyDirectory = 'storage/framework/testing/addon-path-'.uniqid();
        File::ensureDirectoryExists(base_path($this->decoyDirectory.'/Addon'));
        File::put(base_path($this->decoyDirectory.'/Addon/info.php'), "<?php return ['name' => 'decoy'];");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path($this->decoyDirectory));

        parent::tearDown();
    }

    public static function pathsOutsideTheModulesFolder(): array
    {
        return [
            'project folder' => ['{decoy}'],
            'traversal out of Modules' => ['Modules/../{decoy}'],
            'nested path inside Modules' => ['Modules/Wholesale/../../{decoy}'],
            'absolute path' => ['/{decoy}'],
        ];
    }

    #[DataProvider('pathsOutsideTheModulesFolder')]
    public function test_delete_refuses_a_folder_outside_modules(string $path): void
    {
        $this->assertFalse(app(AddonService::class)->delete(id: $this->resolve($path)));
        $this->assertDirectoryExists(base_path($this->decoyDirectory));
    }

    #[DataProvider('pathsOutsideTheModulesFolder')]
    public function test_find_does_not_load_an_info_file_outside_modules(string $path): void
    {
        $this->assertNull(app(AddonService::class)->find(id: $this->resolve($path)));
    }

    public function test_find_still_reads_an_installed_addon(): void
    {
        if (! is_file(base_path(self::INSTALLED_ADDON.'/Addon/info.php'))) {
            $this->markTestSkipped(self::INSTALLED_ADDON.' is not installed in this checkout.');
        }

        $this->assertIsArray(app(AddonService::class)->find(id: self::INSTALLED_ADDON));
    }

    public function test_delete_refuses_a_modules_folder_that_is_not_an_addon(): void
    {
        $this->assertFalse(app(AddonService::class)->delete(id: 'Modules/NoSuchAddon'));
    }

    private function resolve(string $path): string
    {
        return str_replace('{decoy}', $this->decoyDirectory, $path);
    }
}
