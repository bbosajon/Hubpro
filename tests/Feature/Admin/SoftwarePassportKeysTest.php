<?php

namespace Tests\Feature\Admin;

use App\Services\New\SoftwareUpdateService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;
use Tests\TestCase;

class SoftwarePassportKeysTest extends TestCase
{
    private ?string $originalKeyPath = null;

    private string $keyDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalKeyPath = Passport::$keyPath;
        $this->keyDirectory = storage_path('framework/testing/passport-keys-'.uniqid());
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

    public function test_missing_passport_keys_are_created(): void
    {
        $this->assertTrue(app(SoftwareUpdateService::class)->createMissingPassportKeys());

        $this->assertFileExists(Passport::keyPath('oauth-private.key'));
        $this->assertFileExists(Passport::keyPath('oauth-public.key'));
    }

    public function test_existing_passport_keys_are_kept(): void
    {
        file_put_contents(Passport::keyPath('oauth-private.key'), 'existing private key');
        file_put_contents(Passport::keyPath('oauth-public.key'), 'existing public key');

        $this->assertTrue(app(SoftwareUpdateService::class)->createMissingPassportKeys());

        $this->assertSame('existing private key', file_get_contents(Passport::keyPath('oauth-private.key')));
        $this->assertSame('existing public key', file_get_contents(Passport::keyPath('oauth-public.key')));
    }

    public function test_a_lone_public_key_is_replaced_by_a_fresh_pair(): void
    {
        file_put_contents(Passport::keyPath('oauth-public.key'), 'orphaned public key');

        $this->assertTrue(app(SoftwareUpdateService::class)->createMissingPassportKeys());

        $this->assertFileExists(Passport::keyPath('oauth-private.key'));
        $this->assertNotSame('orphaned public key', file_get_contents(Passport::keyPath('oauth-public.key')));
    }

    public function test_keys_are_created_without_the_console_only_passport_command(): void
    {
        Artisan::spy();

        $this->assertTrue(app(SoftwareUpdateService::class)->regeneratePassportKeys());

        Artisan::shouldNotHaveReceived('call', ['passport:keys', ['--force' => true]]);
        $this->assertStringStartsWith('-----BEGIN', file_get_contents(Passport::keyPath('oauth-private.key')));
        $this->assertStringStartsWith('-----BEGIN PUBLIC KEY-----', file_get_contents(Passport::keyPath('oauth-public.key')));
        $this->assertSame('600', substr(sprintf('%o', fileperms(Passport::keyPath('oauth-private.key'))), -3));
    }

    public function test_keys_configured_through_the_environment_need_no_files(): void
    {
        config(['passport.private_key' => 'environment private key', 'passport.public_key' => 'environment public key']);

        $this->assertTrue(app(SoftwareUpdateService::class)->createMissingPassportKeys());

        $this->assertFileDoesNotExist(Passport::keyPath('oauth-private.key'));
    }
}
