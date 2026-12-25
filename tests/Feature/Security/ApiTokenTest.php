<?php

namespace Tests\Feature\Security;

use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Auth\DeliverymanAuthService;
use App\Services\New\Auth\VendorAuthService;
use App\Services\New\DeliveryManService;
use App\Services\New\SoftwareUpdateService;
use App\Services\New\VendorService;
use App\Traits\InstallationTrail;
use Carbon\Carbon;
use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

class ApiTokenTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RunsMigrationSteps;

    private const AUTH_TOKEN_MIGRATION = 'database/migrations/2026_10_27_095000_upgrade_passport_and_harden_auth_tokens.php';

    private const VENDOR_PROFILE_URI = 'api/v6/seller/profile';

    private const DELIVERY_MAN_PROFILE_URI = 'api/v6/delivery-man/profile';

    private const AI_LIMIT_CHECK_URI = 'api/v3/seller/product/generate-limit-check';

    private const TOKEN_LIFETIME_DAYS = 90;

    private Seller $seller;

    private DeliveryMan $deliveryMan;

    private VendorAuthService $vendorAuthService;

    private DeliverymanAuthService $deliverymanAuthService;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->vendorAuthService = app(VendorAuthService::class);
        $this->deliverymanAuthService = app(DeliverymanAuthService::class);

        $this->seller = Seller::query()->where('status', 'approved')->orderBy('id')->first()
            ?? $this->markTestSkipped('No approved seller in the test database.');
        $this->deliveryMan = DeliveryMan::query()->where('is_active', 1)->orderBy('id')->first()
            ?? $this->markTestSkipped('No active delivery man in the test database.');
    }

    public function test_vendor_token_is_stored_as_a_sha256_hash_with_a_90_day_expiry(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);

        $row = DB::table('sellers')->where('id', $this->seller->id)->first();

        $this->assertNotSame($token, $row->auth_token);
        $this->assertSame(hash('sha256', $token), $row->auth_token);
        $this->assertEqualsWithDelta(
            now()->addDays(self::TOKEN_LIFETIME_DAYS)->timestamp,
            strtotime($row->auth_token_expires_at),
            120,
        );
    }

    public function test_delivery_man_token_is_stored_as_a_sha256_hash_with_a_90_day_expiry(): void
    {
        $token = $this->deliverymanAuthService->issueAccessToken(account: $this->deliveryMan);

        $row = DB::table('delivery_men')->where('id', $this->deliveryMan->id)->first();

        $this->assertNotSame($token, $row->auth_token);
        $this->assertSame(hash('sha256', $token), $row->auth_token);
        $this->assertEqualsWithDelta(
            now()->addDays(self::TOKEN_LIFETIME_DAYS)->timestamp,
            strtotime($row->auth_token_expires_at),
            120,
        );
    }

    public function test_plain_vendor_token_reaches_a_v6_vendor_endpoint_and_the_frozen_ai_v3_endpoint(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);

        $this->bearerGet(self::VENDOR_PROFILE_URI, $token)->assertOk();

        $aiResponse = $this->bearerGet(self::AI_LIMIT_CHECK_URI, $token);
        $this->assertNotSame(401, $aiResponse->getStatusCode());
        $this->assertArrayNotHasKey('auth-001', $aiResponse->json() ?? []);
    }

    public function test_ai_v3_endpoint_shape_for_an_unauthorised_caller_is_unchanged(): void
    {
        $this->bearerGet(self::AI_LIMIT_CHECK_URI, str_repeat('a', 50))
            ->assertStatus(401)
            ->assertExactJson(['auth-001' => translate('Your existing session token does not authorize you anymore')]);
    }

    public function test_plain_delivery_man_token_reaches_a_v6_delivery_man_endpoint(): void
    {
        $token = $this->deliverymanAuthService->issueAccessToken(account: $this->deliveryMan);

        $this->bearerGet(self::DELIVERY_MAN_PROFILE_URI, $token)->assertOk();
    }

    public function test_stored_vendor_hash_is_not_accepted_as_a_bearer_token(): void
    {
        $this->vendorAuthService->issueAccessToken(account: $this->seller);
        $stored = DB::table('sellers')->where('id', $this->seller->id)->value('auth_token');

        $this->bearerGet(self::VENDOR_PROFILE_URI, $stored)->assertStatus(401);
        $this->bearerGet(self::AI_LIMIT_CHECK_URI, $stored)->assertStatus(401);
    }

    public function test_stored_delivery_man_hash_is_not_accepted_as_a_bearer_token(): void
    {
        $this->deliverymanAuthService->issueAccessToken(account: $this->deliveryMan);
        $stored = DB::table('delivery_men')->where('id', $this->deliveryMan->id)->value('auth_token');

        $this->bearerGet(self::DELIVERY_MAN_PROFILE_URI, $stored)->assertStatus(401);
    }

    public function test_expired_vendor_token_is_rejected_by_v6_and_legacy_middleware(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);
        DB::table('sellers')->where('id', $this->seller->id)->update(['auth_token_expires_at' => now()->subMinute()]);

        $this->bearerGet(self::VENDOR_PROFILE_URI, $token)->assertStatus(401);
        $this->bearerGet(self::AI_LIMIT_CHECK_URI, $token)->assertStatus(401);
    }

    public function test_expired_delivery_man_token_is_rejected(): void
    {
        $token = $this->deliverymanAuthService->issueAccessToken(account: $this->deliveryMan);
        DB::table('delivery_men')->where('id', $this->deliveryMan->id)->update(['auth_token_expires_at' => now()->subMinute()]);

        $this->bearerGet(self::DELIVERY_MAN_PROFILE_URI, $token)->assertStatus(401);
    }

    public function test_token_without_an_expiry_stays_valid_until_the_backfill_runs(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);
        DB::table('sellers')->where('id', $this->seller->id)->update(['auth_token_expires_at' => null]);

        $this->bearerGet(self::VENDOR_PROFILE_URI, $token)->assertOk();
    }

    public function test_backfill_gives_legacy_tokens_an_expiry_once_and_keeps_them_valid(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);
        $existing = now()->addDays(10)->startOfSecond();
        $other = Seller::query()->where('id', '!=', $this->seller->id)->first();
        DB::table('sellers')->where('id', $this->seller->id)->update(['auth_token_expires_at' => null]);
        if ($other !== null) {
            DB::table('sellers')->where('id', $other->id)->update(['auth_token' => hash('sha256', 'x'), 'auth_token_expires_at' => $existing]);
        }

        $this->runMigrationStep(migrationPath: self::AUTH_TOKEN_MIGRATION, step: 'backfillAuthTokenExpiry');

        $expiry = DB::table('sellers')->where('id', $this->seller->id)->value('auth_token_expires_at');
        $this->assertNotNull($expiry);
        $this->assertTrue(Carbon::parse($expiry)->between(now()->addDays(89), now()->addDays(91)));
        $this->bearerGet(self::VENDOR_PROFILE_URI, $token)->assertOk();

        $this->runMigrationStep(migrationPath: self::AUTH_TOKEN_MIGRATION, step: 'backfillAuthTokenExpiry');

        $this->assertSame($expiry, DB::table('sellers')->where('id', $this->seller->id)->value('auth_token_expires_at'));
        if ($other !== null) {
            $this->assertSame($existing->toDateTimeString(), DB::table('sellers')->where('id', $other->id)->value('auth_token_expires_at'));
        }
    }

    public function test_hashing_migration_sets_an_expiry_on_legacy_rows(): void
    {
        $plain = 'legacyplaintoken'.str_repeat('y', 34);
        DB::table('sellers')->where('id', $this->seller->id)->update(['auth_token' => $plain, 'auth_token_expires_at' => null]);

        $this->runMigrationStep(migrationPath: self::AUTH_TOKEN_MIGRATION, step: 'addAuthTokenExpiryAndHashTokens');

        $this->assertNotNull(DB::table('sellers')->where('id', $this->seller->id)->value('auth_token_expires_at'));
    }

    public function test_updater_revokes_the_shipped_oauth_client_and_keeps_a_personal_client(): void
    {
        $shippedHash = '$2y$10$nyTCjOeqCaESapdz7eOYyOnAvDHjgMmbar2MHjpu1Dw09mkik50a2';
        DB::table('oauth_clients')->where('revoked', 0)->update(['revoked' => 1]);
        $shippedId = DB::table('oauth_clients')->insertGetId([
            'name' => 'shipped', 'secret' => $shippedHash, 'redirect_uris' => '[]',
            'grant_types' => '["personal_access"]', 'revoked' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $service = app(SoftwareUpdateService::class);

        $this->assertTrue($service->replaceShippedOauthClients());
        $this->assertTrue($service->replaceShippedOauthClients());

        $this->assertSame(1, (int) DB::table('oauth_clients')->where('id', $shippedId)->value('revoked'));
        $this->assertSame(1, DB::table('oauth_clients')->where('revoked', 0)->where('grant_types', 'like', '%personal_access%')->count());
    }

    public function test_updater_leaves_an_unrelated_active_client_alone(): void
    {
        DB::table('oauth_clients')->where('revoked', 0)->update(['revoked' => 1]);
        $ownId = DB::table('oauth_clients')->insertGetId([
            'name' => 'own', 'secret' => password_hash('fake-'.uniqid(), PASSWORD_BCRYPT), 'redirect_uris' => '[]',
            'grant_types' => '["personal_access"]', 'revoked' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(SoftwareUpdateService::class)->replaceShippedOauthClients();

        $this->assertSame(0, (int) DB::table('oauth_clients')->where('id', $ownId)->value('revoked'));
        $this->assertSame(1, DB::table('oauth_clients')->where('revoked', 0)->count());
    }

    public function test_password_change_invalidates_the_issued_vendor_token(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);

        $this->vendorAuthService->updatePassword(id: $this->seller->id, password: 'Rotated#Pass123');

        $this->bearerGet(self::VENDOR_PROFILE_URI, $token)->assertStatus(401);
        $this->assertNull(DB::table('sellers')->where('id', $this->seller->id)->value('auth_token_expires_at'));
    }

    public function test_password_change_invalidates_the_issued_delivery_man_token(): void
    {
        $token = $this->deliverymanAuthService->issueAccessToken(account: $this->deliveryMan);

        $this->deliverymanAuthService->updatePassword(id: $this->deliveryMan->id, password: 'Rotated#Pass123');

        $this->bearerGet(self::DELIVERY_MAN_PROFILE_URI, $token)->assertStatus(401);
    }

    public function test_vendor_web_profile_password_change_invalidates_the_issued_token(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);

        app(VendorService::class)->updatePassword(id: $this->seller->id, password: 'Rotated#Pass123');

        $this->bearerGet(self::VENDOR_PROFILE_URI, $token)->assertStatus(401);
        $this->assertNull(DB::table('sellers')->where('id', $this->seller->id)->value('auth_token'));
        $this->assertNull(DB::table('sellers')->where('id', $this->seller->id)->value('auth_token_expires_at'));
    }

    public function test_admin_updating_a_delivery_man_password_invalidates_the_issued_token(): void
    {
        $token = $this->deliverymanAuthService->issueAccessToken(account: $this->deliveryMan);

        app(DeliveryManService::class)->update(id: $this->deliveryMan->id, data: ['password' => 'Rotated#Pass123']);

        $this->bearerGet(self::DELIVERY_MAN_PROFILE_URI, $token)->assertStatus(401);
        $this->assertNull(DB::table('delivery_men')->where('id', $this->deliveryMan->id)->value('auth_token_expires_at'));
    }

    public function test_admin_updating_a_delivery_man_without_a_password_keeps_the_token(): void
    {
        $token = $this->deliverymanAuthService->issueAccessToken(account: $this->deliveryMan);

        app(DeliveryManService::class)->update(id: $this->deliveryMan->id, data: ['address' => 'Same street 1']);

        $this->bearerGet(self::DELIVERY_MAN_PROFILE_URI, $token)->assertOk();
    }

    public function test_a_new_login_after_expiry_issues_a_working_token(): void
    {
        $this->vendorAuthService->issueAccessToken(account: $this->seller);
        DB::table('sellers')->where('id', $this->seller->id)->update(['auth_token_expires_at' => now()->subDay()]);

        $fresh = $this->vendorAuthService->issueAccessToken(account: $this->seller);

        $this->bearerGet(self::VENDOR_PROFILE_URI, $fresh)->assertOk();
    }

    public function test_migration_hashes_plain_rows_once_and_leaves_hashed_and_null_rows_alone(): void
    {
        $plain = 'legacyplaintoken'.str_repeat('x', 34);
        $other = Seller::query()->where('id', '!=', $this->seller->id)->first();
        DB::table('sellers')->where('id', $this->seller->id)->update(['auth_token' => $plain]);
        if ($other !== null) {
            DB::table('sellers')->where('id', $other->id)->update(['auth_token' => null]);
        }

        $this->runMigrationStep(migrationPath: self::AUTH_TOKEN_MIGRATION, step: 'addAuthTokenExpiryAndHashTokens');
        $this->runMigrationStep(migrationPath: self::AUTH_TOKEN_MIGRATION, step: 'addAuthTokenExpiryAndHashTokens');

        $this->assertSame(hash('sha256', $plain), DB::table('sellers')->where('id', $this->seller->id)->value('auth_token'));
        if ($other !== null) {
            $this->assertNull(DB::table('sellers')->where('id', $other->id)->value('auth_token'));
        }
        $this->bearerGet(self::VENDOR_PROFILE_URI, $plain)->assertOk();
    }

    public function test_secret_attributes_never_serialise(): void
    {
        $seller = Seller::query()->first()->forceFill([
            'auth_token' => 'a', 'cm_firebase_token' => 'b', 'cm_firebase_token_web' => 'c',
            'bank_name' => 'd', 'branch' => 'e', 'account_no' => 'f', 'holder_name' => 'g',
        ]);
        $this->assertSame([], array_intersect(
            ['password', 'auth_token', 'auth_token_expires_at', 'cm_firebase_token', 'cm_firebase_token_web', 'bank_name', 'branch', 'account_no', 'holder_name'],
            array_keys($seller->toArray()),
        ));

        $deliveryMan = DeliveryMan::query()->first()->forceFill(['bank_name' => 'd', 'account_no' => 'f', 'fcm_token' => 'x']);
        $this->assertSame([], array_intersect(
            ['password', 'auth_token', 'auth_token_expires_at', 'fcm_token', 'bank_name', 'branch', 'account_no', 'holder_name'],
            array_keys($deliveryMan->toArray()),
        ));

        $user = User::query()->first()->forceFill(['cm_firebase_token' => 'b', 'temporary_token' => 't']);
        $this->assertSame([], array_intersect(
            ['password', 'remember_token', 'cm_firebase_token', 'cm_firebase_token_web', 'temporary_token'],
            array_keys($user->toArray()),
        ));
    }

    public function test_vendor_profile_resource_still_exposes_the_bank_fields(): void
    {
        $token = $this->vendorAuthService->issueAccessToken(account: $this->seller);
        DB::table('sellers')->where('id', $this->seller->id)->update(['bank_name' => 'Bank X', 'account_no' => '123']);

        $data = $this->bearerGet(self::VENDOR_PROFILE_URI, $token)->assertOk()->json('content.data');

        $this->assertSame('Bank X', $data['bank_name'] ?? null);
        $this->assertSame('123', $data['account_no'] ?? null);
    }

    public function test_passport_lifetimes_match_the_configured_policy(): void
    {
        $this->assertSame(365, (int) CarbonInterval::instance(Passport::tokensExpireIn())->totalDays);
        $this->assertSame(365, (int) CarbonInterval::instance(Passport::personalAccessTokensExpireIn())->totalDays);
        $this->assertSame(395, (int) CarbonInterval::instance(Passport::refreshTokensExpireIn())->totalDays);
    }

    public function test_installer_writes_secure_cookie_only_for_https_installs(): void
    {
        $this->assertSame('SESSION_SECURE_COOKIE=true', $this->installerEnvironmentLine(scheme: 'https'));
        $this->assertNull($this->installerEnvironmentLine(scheme: 'http'));
    }

    public function test_schema_has_the_expiry_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('sellers', 'auth_token_expires_at'));
        $this->assertTrue(Schema::hasColumn('delivery_men', 'auth_token_expires_at'));
    }

    private function bearerGet(string $uri, string $token): TestResponse
    {
        return $this->getJson($uri, ['Authorization' => 'Bearer '.$token]);
    }

    private function installerEnvironmentLine(string $scheme): ?string
    {
        $directory = sys_get_temp_dir().'/api-token-env-'.bin2hex(random_bytes(6));
        File::makeDirectory($directory);
        $originalBasePath = $this->app->basePath();
        $installer = new class
        {
            use InstallationTrail;
        };

        try {
            URL::forceScheme($scheme);
            session(['admin_name' => 'admin', 'admin_email' => 'admin@example.test', 'purchase_key' => 'k', 'username' => 'u']);
            $this->app->setBasePath($directory);
            $installer::updateEnvironmentFile(Request::create('/', 'GET', ['DB_PASSWORD' => 'x', 'DB_HOST' => 'h', 'DB_DATABASE' => 'd', 'DB_USERNAME' => 'u']));
            $lines = explode(PHP_EOL, (string) file_get_contents($directory.'/.env'));
        } finally {
            $this->app->setBasePath($originalBasePath);
            URL::forceScheme('http');
            File::deleteDirectory($directory);
        }

        foreach ($lines as $line) {
            if (str_starts_with($line, 'SESSION_SECURE_COOKIE=')) {
                return $line;
            }
        }

        return null;
    }
}
