<?php

use App\Services\New\BusinessSettingService;
use App\Services\New\Language\LanguageCodeConversionService;
use App\Services\New\PaymentRequestGuardService;
use App\Traits\MigrationReplacementTrait;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    use MigrationReplacementTrait;

    private const CONVERT_LANGUAGE_CODES = '2026_10_19_000100_convert_language_codes_to_standard';

    private const MOVE_APPLE_LOGIN_KEY = '2026_10_29_103337_move_apple_login_key_to_private_storage';

    private const RENAME_LEGACY_LANGUAGE_KEYS = '2026_10_31_130727_rename_legacy_language_keys_in_localized_settings';

    private const RECORD_PAYMENT_GATEWAY_GUARD_INSTALL_TIME = '2026_11_04_155605_record_payment_gateway_guard_install_time';

    private const APPLE_LOGIN_SETTING_TYPE = 'apple_login';

    private const PUBLIC_DISK = 'public';

    public function up(): void
    {
        if (! Schema::hasTable('business_settings')) {
            return;
        }

        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CONVERT_LANGUAGE_CODES, step: fn () => app(LanguageCodeConversionService::class)->convertAll());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::MOVE_APPLE_LOGIN_KEY, step: fn () => $this->moveAppleLoginKeyToPrivateStorage());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::RENAME_LEGACY_LANGUAGE_KEYS, step: fn () => app(LanguageCodeConversionService::class)->renameAliasedKeysInLocalizedSettings());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::RECORD_PAYMENT_GATEWAY_GUARD_INSTALL_TIME, step: fn () => $this->recordPaymentGatewayGuardInstallTime());
    }

    public function down(): void {}

    private function moveAppleLoginKeyToPrivateStorage(): void
    {
        $privateDisk = Storage::disk(BusinessSettingService::PRIVATE_FILE_DISK);
        $publicDisk = Storage::disk(self::PUBLIC_DISK);

        foreach ($this->storedAppleKeyFileNames() as $fileName) {
            $this->moveKeyFile(path: BusinessSettingService::APPLE_LOGIN_KEY_DIRECTORY.$fileName, from: $publicDisk, to: $privateDisk);
        }
    }

    private function storedAppleKeyFileNames(): array
    {
        $credentials = json_decode((string) DB::table('business_settings')->where('type', self::APPLE_LOGIN_SETTING_TYPE)->value('value'), true);

        if (! is_array($credentials)) {
            return [];
        }

        $fileNames = [];

        foreach ($credentials as $credential) {
            $fileName = is_array($credential) ? basename((string) ($credential['service_file'] ?? '')) : '';

            if ($fileName !== '') {
                $fileNames[] = $fileName;
            }
        }

        return array_unique($fileNames);
    }

    private function moveKeyFile(string $path, Filesystem $from, Filesystem $to): void
    {
        if (! $to->exists($path) && $from->exists($path)) {
            $contents = $from->get($path);

            if ($contents === null || $contents === '') {
                return;
            }

            $to->put($path, $contents);
        }

        if ($to->exists($path) && $from->exists($path)) {
            $from->delete($path);
        }
    }

    private function recordPaymentGatewayGuardInstallTime(): void
    {
        $businessSettingService = app(BusinessSettingService::class);

        if (! $businessSettingService->exists(params: ['type' => PaymentRequestGuardService::INSTALLED_AT_SETTING])) {
            $businessSettingService->create(data: [
                'type' => PaymentRequestGuardService::INSTALLED_AT_SETTING,
                'value' => now()->toDateTimeString(),
            ]);
        }
    }
};
