<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Admin;
use App\Models\BusinessSetting;
use App\Services\New\BusinessSettingService;
use App\Services\New\SocialProfileService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

class AppleLoginKeyStorageTest extends TestCase
{
    use DatabaseTransactions;
    use RunsMigrationSteps;

    private const KEY_DIRECTORY = BusinessSettingService::APPLE_LOGIN_KEY_DIRECTORY;

    private const MIGRATION = 'database/migrations/2026_10_19_000000_convert_language_codes_and_secure_settings.php';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(BusinessSettingService::PRIVATE_FILE_DISK);
        Storage::fake('public');
    }

    public function test_an_uploaded_key_is_stored_on_the_private_disk_and_replaces_the_previous_one(): void
    {
        $admin = $this->superAdmin();
        $this->storeAppleCredential(serviceFile: 'old-key.p8');
        Storage::disk(BusinessSettingService::PRIVATE_FILE_DISK)->put(self::KEY_DIRECTORY.'old-key.p8', 'old');

        $this->withoutMiddleware(ActivationCheckMiddleware::class)
            ->actingAs($admin, 'admin')
            ->post(route('admin.settings.third-party.social-login.update-apple', ['service' => 'apple']), [
                'client_id' => 'com.example.app',
                'team_id' => 'TEAM123456',
                'key_id' => 'KEY1234567',
                'service_file' => UploadedFile::fake()->createWithContent('AuthKey.p8', $this->ecPrivateKey()),
            ])
            ->assertRedirect();

        $storedFile = $this->storedAppleCredential()['service_file'];

        $this->assertNotSame('old-key.p8', $storedFile);
        Storage::disk(BusinessSettingService::PRIVATE_FILE_DISK)->assertExists(self::KEY_DIRECTORY.$storedFile);
        Storage::disk(BusinessSettingService::PRIVATE_FILE_DISK)->assertMissing(self::KEY_DIRECTORY.'old-key.p8');
        Storage::disk('public')->assertMissing(self::KEY_DIRECTORY.$storedFile);
    }

    public function test_apple_profile_is_fetched_with_the_privately_stored_key(): void
    {
        Storage::disk(BusinessSettingService::PRIVATE_FILE_DISK)->put(self::KEY_DIRECTORY.'apple-key.p8', $this->ecPrivateKey());
        $idTokenClaims = ['sub' => 'apple-user-1', 'email' => 'jane.doe@example.com'];

        Http::fake([
            'appleid.apple.com/*' => Http::response([
                'id_token' => 'header.'.base64_encode(json_encode($idTokenClaims)).'.signature',
            ]),
        ]);

        $profile = app(SocialProfileService::class)->fetchProfile(
            medium: SocialProfileService::MEDIUM_APPLE,
            token: '',
            uniqueId: 'authorization-code',
            appleConfig: ['service_file' => 'apple-key.p8', 'team_id' => 'TEAM123456', 'key_id' => 'KEY1234567', 'client_id' => 'com.example.app'],
        );

        $this->assertSame('apple-user-1', $profile['social_id'] ?? null);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/auth/token') && substr_count((string) $request['client_secret'], '.') === 2);
    }

    public function test_apple_profile_is_refused_when_the_key_only_exists_on_the_public_disk(): void
    {
        Storage::disk('public')->put(self::KEY_DIRECTORY.'public-key.p8', $this->ecPrivateKey());
        Http::fake();

        $profile = app(SocialProfileService::class)->fetchProfile(
            medium: SocialProfileService::MEDIUM_APPLE,
            token: '',
            uniqueId: 'authorization-code',
            appleConfig: ['service_file' => 'public-key.p8', 'team_id' => 'TEAM123456'],
        );

        $this->assertNull($profile);
        Http::assertNothingSent();
    }

    public function test_the_migration_moves_a_public_key_to_the_private_disk_and_can_run_twice(): void
    {
        $this->storeAppleCredential(serviceFile: 'legacy-key.p8');
        Storage::disk('public')->put(self::KEY_DIRECTORY.'legacy-key.p8', 'legacy-contents');

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveAppleLoginKeyToPrivateStorage');
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveAppleLoginKeyToPrivateStorage');

        Storage::disk('public')->assertMissing(self::KEY_DIRECTORY.'legacy-key.p8');
        $this->assertSame('legacy-contents', Storage::disk(BusinessSettingService::PRIVATE_FILE_DISK)->get(self::KEY_DIRECTORY.'legacy-key.p8'));
        $this->assertSame('legacy-key.p8', $this->storedAppleCredential()['service_file']);
    }

    private function superAdmin(): Admin
    {
        $adminId = DB::table('admins')->insertGetId([
            'name' => 'Apple key test admin',
            'email' => 'apple-key-'.uniqid().'@example.com',
            'password' => bcrypt('secret'),
            'admin_role_id' => 1,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($adminId);
    }

    private function storeAppleCredential(string $serviceFile): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'apple_login'], ['value' => json_encode([[
            'login_medium' => 'apple',
            'client_id' => '',
            'client_secret' => '',
            'status' => 1,
            'team_id' => '',
            'key_id' => '',
            'service_file' => $serviceFile,
            'redirect_url' => '',
        ]])]);
    }

    private function storedAppleCredential(): array
    {
        return json_decode((string) BusinessSetting::query()->where('type', 'apple_login')->value('value'), true)[0] ?? [];
    }

    private function ecPrivateKey(): string
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $privateKey);

        return $privateKey;
    }
}
