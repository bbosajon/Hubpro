<?php

namespace Tests\Feature\Installation;

use App\Traits\InstallationTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class InstallerEnvironmentTest extends TestCase
{
    public function test_the_installer_names_the_environment_production_and_writes_no_unused_log_key(): void
    {
        $directory = sys_get_temp_dir().'/installer-environment-'.bin2hex(random_bytes(6));
        File::makeDirectory($directory);
        $originalBasePath = $this->app->basePath();
        $installer = new class
        {
            use InstallationTrail;
        };

        try {
            File::put($directory.'/.env', "APP_ENV=local\nLOG_LEVEL=warning\n");
            session(['admin_name' => 'admin', 'admin_email' => 'admin@example.test', 'purchase_key' => 'k', 'username' => 'u']);
            $this->app->setBasePath($directory);
            $installer::updateEnvironmentFile(Request::create('/', 'GET', ['DB_PASSWORD' => 'x', 'DB_HOST' => 'h', 'DB_DATABASE' => 'd', 'DB_USERNAME' => 'u']));
            $environment = File::get($directory.'/.env');
        } finally {
            $this->app->setBasePath($originalBasePath);
            File::deleteDirectory($directory);
        }

        $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $environment);
        $this->assertDoesNotMatchRegularExpression('/^APP_LOG_LEVEL=/m', $environment);
        $this->assertMatchesRegularExpression('/^LOG_LEVEL=warning$/m', $environment);
    }
}
