<?php

namespace Tests\Feature\Console;

use App\Traits\ReleasePackageTrait;
use Illuminate\Support\Facades\File;
use ReflectionMethod;
use Tests\TestCase;

class ReleasePackageSecretFilesTest extends TestCase
{
    private const REMOVED_FILES = [
        'storage/oauth-private.key',
        'storage/oauth-public.key',
        'storage/app/apple-login/AuthKey.p8',
        'storage/app/addon-installations.json',
        'config/system-addons.php',
    ];

    private const KEPT_FILES = [
        'storage/app/public/banner.png',
        'storage/app/software-update-completion.json',
    ];

    private string $scratchBasePath;

    private string $originalBasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalBasePath = $this->app->basePath();
        $this->scratchBasePath = sys_get_temp_dir().'/release-package-'.getmypid().'-'.bin2hex(random_bytes(4));

        foreach ([...self::REMOVED_FILES, ...self::KEPT_FILES] as $file) {
            File::ensureDirectoryExists(dirname($this->scratchBasePath.'/'.$file));
            file_put_contents($this->scratchBasePath.'/'.$file, 'fixture');
        }
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBasePath);
        File::deleteDirectory($this->scratchBasePath);

        parent::tearDown();
    }

    public function test_release_packages_drop_keys_the_apple_key_the_addon_installation_record_and_the_activation_config(): void
    {
        $package = new class
        {
            use ReleasePackageTrait;
        };

        $this->app->setBasePath($this->scratchBasePath);

        try {
            (new ReflectionMethod($package, 'removeLocalSecretFiles'))->invoke($package);
        } finally {
            $this->app->setBasePath($this->originalBasePath);
        }

        foreach (self::REMOVED_FILES as $file) {
            $this->assertFileDoesNotExist($this->scratchBasePath.'/'.$file);
        }

        foreach (self::KEPT_FILES as $file) {
            $this->assertFileExists($this->scratchBasePath.'/'.$file);
        }
    }
}
