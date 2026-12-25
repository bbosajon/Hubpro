<?php

use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

return new class extends Migration
{
    use MigrationReplacementTrait;

    private const UPGRADE_OAUTH_CLIENTS = '2026_10_27_100000_upgrade_oauth_clients_to_passport_13_schema';

    private const DROP_PERSONAL_ACCESS_CLIENTS = '2026_10_27_100100_drop_oauth_personal_access_clients_table';

    private const REMOVE_CLIENT_CREDENTIALS_GRANT = '2026_10_29_234922_remove_client_credentials_grant_from_personal_access_and_password_clients';

    private const ADD_GUEST_TOKEN_HASH = '2026_10_31_100442_add_token_hash_to_guest_users_table';

    private const ADD_AUTH_TOKEN_EXPIRY = '2026_10_31_100912_add_auth_token_expiry_and_hash_existing_tokens';

    private const ADD_SELLER_LOGIN_LOCKOUT = '2026_10_31_103800_add_login_lockout_columns_to_sellers_table';

    private const BACKFILL_AUTH_TOKEN_EXPIRY = '2026_10_31_120000_backfill_auth_token_expiry';

    private const WIDEN_DELIVERY_MAN_IDENTITY_IMAGE = '2026_11_04_233051_change_identity_image_to_text_on_delivery_men_table';

    private const NORMALIZE_DELIVERY_MAN_PHONES = '2026_11_05_185720_normalize_delivery_men_phone_numbers';

    private const LEGACY_OAUTH_COLUMNS = ['user_id', 'redirect', 'personal_access_client', 'password_client'];

    private const CLIENT_CREDENTIALS_GRANT = 'client_credentials';

    private const USER_GRANTS = ['personal_access', 'password'];

    private const TOKEN_TABLES = ['sellers', 'delivery_men'];

    private const TOKEN_CHUNK = 500;

    private const TOKEN_LIFETIME_DAYS = 90;

    private const HASHED_TOKEN_PATTERN = '/^[0-9a-f]{64}$/';

    private const IDENTITY_IMAGE_PREVIOUS_LENGTH = 191;

    private const PHONE_CHUNK = 500;

    private const AMBIGUOUS_PHONE_MESSAGE = 'Delivery man phone left as stored: the number carries a dialling code that does not match country_code';

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::UPGRADE_OAUTH_CLIENTS, step: fn () => $this->upgradeOauthClientsToPassport13());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::DROP_PERSONAL_ACCESS_CLIENTS, step: fn () => Schema::dropIfExists('oauth_personal_access_clients'));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::REMOVE_CLIENT_CREDENTIALS_GRANT, step: fn () => $this->removeClientCredentialsGrantFromUserClients());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_GUEST_TOKEN_HASH, step: fn () => $this->addGuestTokenHash());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_AUTH_TOKEN_EXPIRY, step: fn () => $this->addAuthTokenExpiryAndHashTokens());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_SELLER_LOGIN_LOCKOUT, step: fn () => $this->addSellerLoginLockoutColumns());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::BACKFILL_AUTH_TOKEN_EXPIRY, step: fn () => $this->backfillAuthTokenExpiry());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::WIDEN_DELIVERY_MAN_IDENTITY_IMAGE, step: fn () => $this->widenDeliveryManIdentityImage());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::NORMALIZE_DELIVERY_MAN_PHONES, step: fn () => $this->normalizeDeliveryManPhones());
    }

    public function down(): void
    {
        $this->narrowDeliveryManIdentityImage();

        foreach (['login_hit_count', 'is_temp_blocked', 'temp_block_time'] as $column) {
            if (Schema::hasColumn('sellers', $column)) {
                Schema::table('sellers', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        foreach (self::TOKEN_TABLES as $table) {
            if (Schema::hasColumn($table, 'auth_token_expires_at')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('auth_token_expires_at'));
            }
        }

        if (Schema::hasColumn('guest_users', 'token_hash')) {
            Schema::table('guest_users', function (Blueprint $table): void {
                $table->dropUnique(['token_hash']);
                $table->dropColumn('token_hash');
            });
        }
    }

    private function widenDeliveryManIdentityImage(): void
    {
        Schema::table('delivery_men', fn (Blueprint $table) => $table->text('identity_image')->nullable()->change());
    }

    private function narrowDeliveryManIdentityImage(): void
    {
        $longestIdentityImage = (int) DB::table('delivery_men')->max(DB::raw('CHAR_LENGTH(identity_image)'));

        if ($longestIdentityImage > self::IDENTITY_IMAGE_PREVIOUS_LENGTH) {
            throw new RuntimeException('Cannot shorten delivery_men.identity_image to '.self::IDENTITY_IMAGE_PREVIOUS_LENGTH.' characters: a stored value is '.$longestIdentityImage.' characters long. Shorten or clear those identity images first.');
        }

        Schema::table('delivery_men', fn (Blueprint $table) => $table->string('identity_image', self::IDENTITY_IMAGE_PREVIOUS_LENGTH)->nullable()->change());
    }

    private function upgradeOauthClientsToPassport13(): void
    {
        if (! Schema::hasColumn('oauth_clients', 'grant_types')) {
            Schema::table('oauth_clients', function (Blueprint $table) {
                $table->nullableMorphs('owner', after: 'user_id');
                $table->after('provider', function (Blueprint $table) {
                    $table->text('redirect_uris')->nullable();
                    $table->text('grant_types')->nullable();
                });
            });

            foreach (Passport::client()->cursor() as $client) {
                Model::withoutTimestamps(fn () => $client->forceFill([
                    'owner_id' => $client->user_id,
                    'owner_type' => $client->user_id
                        ? config('auth.providers.'.($client->provider ?: config('auth.guards.api.provider')).'.model')
                        : null,
                    'redirect_uris' => $client->redirect_uris,
                    'grant_types' => $client->grant_types,
                ])->save());
            }

            Schema::table('oauth_clients', function (Blueprint $table) {
                $table->dropColumn(self::LEGACY_OAUTH_COLUMNS);
                $table->text('redirect_uris')->nullable(false)->change();
                $table->text('grant_types')->nullable(false)->change();
            });
        }

        $this->hashClientSecrets();
    }

    private function hashClientSecrets(): void
    {
        foreach (Passport::client()->newQuery()->whereNotNull('secret')->cursor() as $client) {
            if (Hash::isHashed($client->secret) && ! Hash::needsRehash($client->secret)) {
                continue;
            }

            $client->timestamps = false;
            $client->forceFill(['secret' => $client->secret])->save();
        }
    }

    private function removeClientCredentialsGrantFromUserClients(): void
    {
        if (! Schema::hasColumn('oauth_clients', 'grant_types')) {
            return;
        }

        foreach (DB::table('oauth_clients')->select(['id', 'grant_types'])->get() as $client) {
            $grantTypes = json_decode((string) $client->grant_types, true) ?: [];

            if (! in_array(self::CLIENT_CREDENTIALS_GRANT, $grantTypes, true) || array_intersect(self::USER_GRANTS, $grantTypes) === []) {
                continue;
            }

            DB::table('oauth_clients')->where('id', $client->id)->update([
                'grant_types' => json_encode(array_values(array_diff($grantTypes, [self::CLIENT_CREDENTIALS_GRANT]))),
            ]);
        }
    }

    private function addGuestTokenHash(): void
    {
        if (! Schema::hasTable('guest_users') || Schema::hasColumn('guest_users', 'token_hash')) {
            return;
        }

        Schema::table('guest_users', fn (Blueprint $table) => $table->char('token_hash', 64)->nullable()->unique()->after('fcm_token'));
    }

    private function addAuthTokenExpiryAndHashTokens(): void
    {
        foreach (self::TOKEN_TABLES as $table) {
            if (! Schema::hasColumn($table, 'auth_token_expires_at')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dateTime('auth_token_expires_at')->nullable()->after('auth_token'));
            }

            DB::table($table)
                ->whereNotNull('auth_token')
                ->where('auth_token', '<>', '')
                ->select(['id', 'auth_token'])
                ->orderBy('id')
                ->chunkById(self::TOKEN_CHUNK, function ($rows) use ($table): void {
                    foreach ($rows as $row) {
                        if (preg_match(self::HASHED_TOKEN_PATTERN, (string) $row->auth_token) !== 1) {
                            DB::table($table)->where('id', $row->id)->update(['auth_token' => hash('sha256', (string) $row->auth_token)]);
                        }
                    }
                });
        }

        $this->backfillAuthTokenExpiry();
    }

    private function backfillAuthTokenExpiry(): void
    {
        foreach (self::TOKEN_TABLES as $table) {
            if (! Schema::hasColumn($table, 'auth_token_expires_at')) {
                continue;
            }

            DB::table($table)
                ->whereNotNull('auth_token')
                ->where('auth_token', '<>', '')
                ->whereNull('auth_token_expires_at')
                ->update(['auth_token_expires_at' => now()->addDays(self::TOKEN_LIFETIME_DAYS)]);
        }
    }

    private function addSellerLoginLockoutColumns(): void
    {
        Schema::table('sellers', function (Blueprint $table) {
            if (! Schema::hasColumn('sellers', 'login_hit_count')) {
                $table->unsignedTinyInteger('login_hit_count')->default(0);
            }

            if (! Schema::hasColumn('sellers', 'is_temp_blocked')) {
                $table->boolean('is_temp_blocked')->default(0);
            }

            if (! Schema::hasColumn('sellers', 'temp_block_time')) {
                $table->timestamp('temp_block_time')->nullable();
            }
        });
    }

    private function normalizeDeliveryManPhones(): void
    {
        if (! Schema::hasTable('delivery_men') || ! Schema::hasColumn('delivery_men', 'full_phone')) {
            return;
        }

        DB::table('delivery_men')
            ->select(['id', 'country_code', 'phone', 'full_phone'])
            ->orderBy('id')
            ->chunkById(self::PHONE_CHUNK, function ($deliveryMen): void {
                foreach ($deliveryMen as $deliveryMan) {
                    $this->normalizeDeliveryManPhone(deliveryMan: $deliveryMan);
                }
            });
    }

    private function normalizeDeliveryManPhone(object $deliveryMan): void
    {
        $dialDigits = preg_replace('/\D/', '', (string) $deliveryMan->country_code);
        $phone = trim((string) $deliveryMan->phone);
        $phoneDigits = preg_replace('/\D/', '', $phone);

        if ($phoneDigits === '') {
            return;
        }

        $isPrefixed = str_starts_with($phone, '+');
        $isAmbiguous = $isPrefixed && ($dialDigits === '' || ! str_starts_with($phoneDigits, $dialDigits) || $phoneDigits === $dialDigits);

        if ($isAmbiguous) {
            Log::warning(self::AMBIGUOUS_PHONE_MESSAGE, ['delivery_man_id' => $deliveryMan->id, 'phone' => $deliveryMan->phone, 'country_code' => $deliveryMan->country_code]);

            return;
        }

        $countryCode = $dialDigits === '' ? null : '+'.$dialDigits;
        $localPhone = $isPrefixed ? substr($phoneDigits, strlen($dialDigits)) : $phoneDigits;
        $normalized = ['country_code' => $countryCode, 'phone' => $localPhone, 'full_phone' => ($countryCode ?? '').$localPhone];

        if ($normalized === ['country_code' => $deliveryMan->country_code, 'phone' => $deliveryMan->phone, 'full_phone' => $deliveryMan->full_phone]) {
            return;
        }

        DB::table('delivery_men')->where('id', $deliveryMan->id)->update($normalized);
    }
};
