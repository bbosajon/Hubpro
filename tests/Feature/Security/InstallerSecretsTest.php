<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\InstallController;
use App\Services\New\SoftwareUpdateService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;
use ReflectionMethod;
use Tests\TestCase;

class InstallerSecretsTest extends TestCase
{
    private const SHIPPED_PUBLIC_KEY_SHA256 = '23aabdd8927c802a933084e3188927eeda3604121280b3c7ae7c5985d0102a66';

    private ?string $originalKeyPath = null;

    private string $keyDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalKeyPath = Passport::$keyPath;
        $this->keyDirectory = storage_path('framework/testing/installer-keys-'.uniqid());
        File::ensureDirectoryExists($this->keyDirectory);
        Passport::loadKeysFrom($this->keyDirectory);
        config(['passport.private_key' => null, 'passport.public_key' => null]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->keyDirectory);
        Passport::$keyPath = $this->originalKeyPath;

        parent::tearDown();
    }

    public function test_env_example_ships_without_an_application_key_and_in_production_mode(): void
    {
        $values = $this->readEnvExample();

        $this->assertSame('', $values['APP_KEY']);
        $this->assertSame('production', $values['APP_ENV']);
        $this->assertSame('false', $values['APP_DEBUG']);
        $this->assertSame('live', $values['APP_MODE']);
    }

    public function test_installer_step_regenerates_the_passport_keys(): void
    {
        file_put_contents(Passport::keyPath('oauth-private.key'), 'existing private key');
        file_put_contents(Passport::keyPath('oauth-public.key'), 'existing public key');

        $kernel = app(Kernel::class);
        Artisan::shouldReceive('call')->andReturnUsing(
            fn (string $command, array $parameters = []): int => $command === 'migrate' ? 0 : $kernel->call($command, $parameters)
        );

        $method = new ReflectionMethod(InstallController::class, 'migrateImportedDatabase');
        $response = $method->invoke(app(InstallController::class));

        $this->assertStringEndsWith('step5', $response->getTargetUrl());
        $this->assertNotSame('existing private key', file_get_contents(Passport::keyPath('oauth-private.key')));
        $this->assertNotSame('existing public key', file_get_contents(Passport::keyPath('oauth-public.key')));
    }

    public function test_regenerated_public_key_differs_from_the_shipped_fingerprint(): void
    {
        $this->assertTrue(app(SoftwareUpdateService::class)->regeneratePassportKeys());

        $fingerprint = hash('sha256', trim((string) file_get_contents(Passport::keyPath('oauth-public.key'))));

        $this->assertNotSame(self::SHIPPED_PUBLIC_KEY_SHA256, $fingerprint);
        $this->assertFalse(app(SoftwareUpdateService::class)->usesShippedPassportKey());
    }

    public function test_update_replaces_a_public_key_that_matches_the_shipped_fingerprint(): void
    {
        $shippedKey = $this->readShippedPublicKey();
        file_put_contents(Passport::keyPath('oauth-private.key'), 'old private key');
        file_put_contents(Passport::keyPath('oauth-public.key'), $shippedKey);
        $service = app(SoftwareUpdateService::class);

        $this->assertTrue($service->usesShippedPassportKey());
        $this->assertTrue($service->createMissingPassportKeys());

        $this->assertNotSame($shippedKey, file_get_contents(Passport::keyPath('oauth-public.key')));
        $this->assertFalse($service->usesShippedPassportKey());
    }

    public function test_update_keeps_keys_that_do_not_match_the_shipped_fingerprint(): void
    {
        file_put_contents(Passport::keyPath('oauth-private.key'), 'custom private key');
        file_put_contents(Passport::keyPath('oauth-public.key'), 'custom public key');

        $this->assertFalse(app(SoftwareUpdateService::class)->usesShippedPassportKey());
        $this->assertTrue(app(SoftwareUpdateService::class)->createMissingPassportKeys());

        $this->assertSame('custom public key', file_get_contents(Passport::keyPath('oauth-public.key')));
    }

    public function test_root_htaccess_and_nginx_snippet_deny_the_sensitive_paths(): void
    {
        $htaccess = (string) file_get_contents(base_path('.htaccess'));

        foreach (['\.(?!well-known', 'installation', 'bootstrap/cache', 'vendor', 'database', 'tests', 'docs', 'openspec', 'architecture-audit', 'phpunit\.xml', 'docker-compose', '^\.env', 'sql|log|key|p8|lock|md|json'] as $fragment) {
            $this->assertStringContainsString($fragment, $htaccess);
        }

        preg_match_all('/^\s*RewriteRule (\S+) - \[F,NC\]$/m', $htaccess, $denyRules);
        $this->assertNotEmpty($denyRules[1]);

        foreach ($denyRules[1] as $pattern) {
            $this->assertTrue(str_starts_with($pattern, '^/*') || str_starts_with($pattern, '\.(?:key'), $pattern);
        }

        $this->assertStringContainsString('Require all denied', (string) file_get_contents(base_path('storage/.htaccess')));
        $this->assertStringContainsString('Require all denied', (string) file_get_contents(base_path('installation/.htaccess')));
        $this->assertStringContainsString('Require all granted', (string) file_get_contents(base_path('storage/app/public/.htaccess')));
        $this->assertStringContainsString('deny all', (string) file_get_contents(base_path('installation/nginx-security.conf')));
    }

    public function test_the_end_to_end_test_folders_and_saved_sessions_are_never_served(): void
    {
        $htaccess = (string) file_get_contents(base_path('.htaccess'));
        $nginx = (string) file_get_contents(base_path('installation/nginx-security.conf'));
        preg_match('/^\s*RewriteRule (\^\/\*\(\?:installation\S+) - \[F,NC\]$/m', $htaccess, $folderRule);

        $this->assertNotEmpty($folderRule);

        foreach (['tests-e2e', 'test-results', 'playwright', 'playwright-report'] as $folder) {
            $this->assertMatchesRegularExpression('#'.str_replace('#', '\\#', $folderRule[1]).'#i', $folder.'/x');
            $this->assertMatchesRegularExpression('#'.str_replace('#', '\\#', $folderRule[1]).'#i', $folder.'/.auth/admin.json');
            $this->assertStringContainsString($folder.'/', $nginx);
        }
    }

    public function test_vendor_panel_urls_reach_the_app_while_composer_files_stay_unserved(): void
    {
        $htaccess = (string) file_get_contents(base_path('.htaccess'));
        $nginx = (string) file_get_contents(base_path('installation/nginx-security.conf'));
        preg_match_all('/^\s*RewriteRule (\S+) - \[F,NC\]$/m', $htaccess, $denyRules);

        foreach ($denyRules[1] as $pattern) {
            $this->assertDoesNotMatchRegularExpression('#'.str_replace('#', '\\#', $pattern).'#i', 'vendor/auth/login', $pattern);
        }

        $this->assertMatchesRegularExpression('/^\s*RewriteRule \^\/\*vendor\(\?:\/\|\$\) index\.php \[L,NC\]$/m', $htaccess);
        $this->assertStringNotContainsString('|vendor/|', $nginx);
        $this->assertMatchesRegularExpression('#location \^~ /vendor/ \{\s*rewrite \^ /index\.php last;\s*\}#', $nginx);
    }

    public function test_key_and_private_key_files_are_ignored_by_git(): void
    {
        $patterns = file(base_path('.gitignore'), FILE_IGNORE_NEW_LINES);

        $this->assertContains('*.p8', $patterns);
        $this->assertContains('*.key', $patterns);
        $this->assertFileDoesNotExist(public_path('assets/back-end/Apple-AuthKey.p8'));
    }

    private function readEnvExample(): array
    {
        $values = [];

        foreach (file(base_path('.env.example'), FILE_IGNORE_NEW_LINES) as $line) {
            if (str_contains($line, '=') && ! str_starts_with($line, '#')) {
                [$name, $value] = explode('=', $line, 2);
                $values[$name] = $value;
            }
        }

        return $values;
    }

    private function readShippedPublicKey(): string
    {
        $key = file_get_contents(base_path('tests/Fixtures/shipped-oauth-public-key.txt'));

        $this->assertSame(self::SHIPPED_PUBLIC_KEY_SHA256, hash('sha256', trim($key)));

        return $key;
    }
}
