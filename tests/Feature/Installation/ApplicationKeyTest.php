<?php

namespace Tests\Feature\Installation;

use App\Traits\InstallationTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ApplicationKeyTest extends TestCase
{
    public function test_a_fresh_package_environment_gets_an_application_key_on_first_boot(): void
    {
        $environmentName = 'keytest'.bin2hex(random_bytes(4));
        $environmentFile = base_path('.env.'.$environmentName);
        File::copy(base_path('.env.example'), $environmentFile);

        try {
            $this->assertMatchesRegularExpression('/^APP_KEY=$/m', File::get($environmentFile));

            $firstBoot = Process::path(base_path())->env(['APP_KEY' => false])->run(['php', 'artisan', '--env='.$environmentName, 'tinker', '--execute=echo strlen(encrypt("x")) > 0 ? "encrypted" : "failed";']);
            $storedKey = $this->storedApplicationKey(environmentFile: $environmentFile);
            Process::path(base_path())->env(['APP_KEY' => false])->run(['php', 'artisan', '--env='.$environmentName, 'about']);

            $this->assertStringContainsString('encrypted', $firstBoot->output());
            $this->assertMatchesRegularExpression('/^base64:[A-Za-z0-9+\/]{43}=$/', (string) $storedKey);
            $this->assertSame($storedKey, $this->storedApplicationKey(environmentFile: $environmentFile));
        } finally {
            File::delete($environmentFile);
        }
    }

    public function test_the_installer_keeps_the_application_key_the_first_boot_created(): void
    {
        $directory = sys_get_temp_dir().'/installer-key-'.bin2hex(random_bytes(6));
        File::makeDirectory($directory);
        $originalBasePath = $this->app->basePath();
        $firstBootKey = 'base64:'.base64_encode(random_bytes(32));
        $installer = new class
        {
            use InstallationTrail;
        };

        try {
            config(['app.key' => $firstBootKey]);
            session(['admin_name' => 'admin', 'admin_email' => 'admin@example.test', 'purchase_key' => 'k', 'username' => 'u']);
            $this->app->setBasePath($directory);
            $installer::updateEnvironmentFile(Request::create('/', 'GET', ['DB_PASSWORD' => 'x', 'DB_HOST' => 'h', 'DB_DATABASE' => 'd', 'DB_USERNAME' => 'u']));
            $storedKey = $this->storedApplicationKey(environmentFile: $directory.'/.env');
        } finally {
            $this->app->setBasePath($originalBasePath);
            File::deleteDirectory($directory);
        }

        $this->assertSame($firstBootKey, $storedKey);
    }

    private function storedApplicationKey(string $environmentFile): ?string
    {
        preg_match('/^APP_KEY=(.*)$/m', File::get($environmentFile), $matches);

        return isset($matches[1]) ? trim($matches[1], "\"'") : null;
    }
}
