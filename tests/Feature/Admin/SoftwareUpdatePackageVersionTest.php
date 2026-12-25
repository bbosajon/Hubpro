<?php

namespace Tests\Feature\Admin;

use App\Services\New\SoftwareUpdateService;
use Tests\TestCase;
use ZipArchive;

class SoftwareUpdatePackageVersionTest extends TestCase
{
    private const PACKAGE_RELATIVE_PATH = 'storage/app/uploads/update.zip';

    private ?string $existingPackage = null;

    private bool $isPackageDirectoryCreated = false;

    protected function setUp(): void
    {
        parent::setUp();

        $packagePath = base_path(self::PACKAGE_RELATIVE_PATH);

        if (is_file($packagePath)) {
            $this->existingPackage = (string) file_get_contents($packagePath);
        }

        if (! is_dir(dirname($packagePath))) {
            mkdir(dirname($packagePath), 0755, true);
            $this->isPackageDirectoryCreated = true;
        }
    }

    protected function tearDown(): void
    {
        $packagePath = base_path(self::PACKAGE_RELATIVE_PATH);

        if ($this->existingPackage !== null) {
            file_put_contents($packagePath, $this->existingPackage);
        } elseif (is_file($packagePath)) {
            unlink($packagePath);
        }

        if ($this->isPackageDirectoryCreated) {
            rmdir(dirname($packagePath));
        }

        parent::tearDown();
    }

    public function test_a_two_digit_minor_version_beats_a_single_digit_one(): void
    {
        $this->writePackage(versions: ['16.9', '16.10', '16.2']);

        $this->assertSame('16.10', app(SoftwareUpdateService::class)->getPackageVersion());
    }

    public function test_the_highest_version_wins_whatever_order_the_entries_are_in(): void
    {
        $this->writePackage(versions: ['16.10', '16.9']);

        $this->assertSame('16.10', app(SoftwareUpdateService::class)->getPackageVersion());
    }

    public function test_a_package_without_a_version_file_has_no_version(): void
    {
        $this->writePackage(versions: []);

        $this->assertNull(app(SoftwareUpdateService::class)->getPackageVersion());
    }

    public function test_a_package_of_the_installed_version_is_recognised_as_installed(): void
    {
        $this->writePackage(versions: ['16.7']);

        $service = app(SoftwareUpdateService::class);

        $this->assertTrue($service->isInstalledPackage(installedVersion: '16.7'));
        $this->assertFalse($service->isNewerPackage(installedVersion: '16.7'));
    }

    public function test_an_older_or_newer_package_is_not_recognised_as_installed(): void
    {
        $this->writePackage(versions: ['16.7']);

        $service = app(SoftwareUpdateService::class);

        $this->assertFalse($service->isInstalledPackage(installedVersion: '16.8'));
        $this->assertFalse($service->isInstalledPackage(installedVersion: '16.6'));
    }

    public function test_a_package_without_a_version_file_is_not_recognised_as_installed(): void
    {
        $this->writePackage(versions: []);

        $this->assertFalse(app(SoftwareUpdateService::class)->isInstalledPackage(installedVersion: '16.7'));
    }

    private function writePackage(array $versions): void
    {
        $zip = new ZipArchive;
        $zip->open(base_path(self::PACKAGE_RELATIVE_PATH), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('package/readme.txt', 'release');

        foreach ($versions as $index => $version) {
            $zip->addFromString("release-{$index}/app/Library/Constant.php", "<?php\nclass Constant\n{\n    const SOFTWARE_VERSION = '{$version}';\n}\n");
        }

        $zip->close();
    }
}
