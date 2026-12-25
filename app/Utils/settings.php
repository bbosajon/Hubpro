<?php

use App\Enums\CacheGroup;
use App\Enums\WebConfigKey;
use App\Models\Shop;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Services\New\ColorService;
use App\Services\New\Language\LanguageChangeNotifyService;
use App\Services\New\LoginSetupService;
use App\Services\New\RecaptchaService;
use App\Services\New\SoftwareUpdateService;
use App\Utils\FileExistenceCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\AI\app\Services\AIUsageManagerService;
use Modules\AI\app\Services\New\AISettingService;

if (! function_exists('isApplicationInstalled')) {
    function isApplicationInstalled(): bool
    {
        $isInstalled = RequestMemo::remember(key: 'settings:application-installed', resolver: fn (): bool => detectApplicationInstallation(
            installFlag: envFileValue('APP_INSTALL'),
            hasEnvironmentFile: is_file(app()->environmentFilePath()),
            databaseName: envFileValue('DB_DATABASE'),
        ));

        if (! $isInstalled) {
            RequestMemo::forget(key: 'settings:application-installed');
        }

        return $isInstalled;
    }
}

if (! function_exists('detectApplicationInstallation')) {
    function detectApplicationInstallation(mixed $installFlag, bool $hasEnvironmentFile, mixed $databaseName): bool
    {
        if ($installFlag === 'true') {
            return true;
        }

        if ($installFlag === 'false' || ! $hasEnvironmentFile || $databaseName === null || $databaseName === '') {
            return false;
        }

        $installedCacheKey = '_schema_has_business_settings';
        $installedCacheSeconds = 21600;

        if (rescue(callback: fn () => Cache::get($installedCacheKey) === true, rescue: false, report: false)) {
            return true;
        }

        try {
            $hasBusinessSettingsTable = Schema::hasTable('business_settings');
        } catch (Throwable) {
            return true;
        }

        if ($hasBusinessSettingsTable) {
            rescue(callback: fn () => Cache::put($installedCacheKey, true, $installedCacheSeconds), report: false);
        }

        return $hasBusinessSettingsTable;
    }
}

if (! function_exists('getWebConfig')) {
    function getWebConfig($name): string|object|array|null
    {
        if ($name === 'auction_feature_status'
            && function_exists('getCheckAddonPublishedStatus')
            && ! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            return null;
        }

        if (! isApplicationInstalled()) {
            return null;
        }

        return RequestMemo::remember(key: 'web-config:value:'.$name, resolver: function () use ($name) {
            $data = RequestMemo::remember(key: 'web-config:table', resolver: function (): Collection {
                try {
                    return app(BusinessSettingService::class)->getCachedList();
                } catch (PDOException|QueryException) {
                    return collect();
                }
            })->firstWhere('type', $name);

            $value = isset($data) ? resolveWebConfigValue($name, $data) : null;

            return $name === 'recaptcha' ? app(RecaptchaService::class)->usableSettings(settings: $value) : $value;
        });
    }
}

if (! function_exists('isInHouseShopVerified')) {
    function isInHouseShopVerified(): bool
    {
        return (bool) getWebConfig(name: WebConfigKey::IN_HOUSE_SHOP_VERIFIED_BADGE_STATUS);
    }
}

if (! function_exists('isInHouseShopTemporarilyClosed')) {
    function isInHouseShopTemporarilyClosed(): bool
    {
        return (bool) (getWebConfig(name: 'temporary_close')['status'] ?? 0);
    }
}

if (! function_exists('getInHouseShopConfig')) {
    function getInHouseShopConfig($key = null): string|object|array|null
    {
        $shopConfig = AppCache::remember(
            group: CacheGroup::SHOPS,
            key: 'shops.in-house',
            build: fn () => Shop::where('author_type', 'admin')->first() ?? Helpers::createDefaultShop(),
        );
        if (isset($key)) {
            return $shopConfig[$key] ?? null;
        }

        return $shopConfig;
    }
}

if (! function_exists('forgetWebConfig')) {
    function forgetWebConfig(): bool
    {
        AppCache::forgetGroup(CacheGroup::SETTINGS);
        RequestMemo::forgetPrefixed(prefix: 'web-config:');

        return true;
    }

    function resolveWebConfigValue($name, $data)
    {
        $arrayOfCompaniesValue = ['company_web_logo', 'company_web_logo_png', 'company_mobile_logo', 'company_footer_logo', 'company_fav_icon', 'loader_gif', 'blog_feature_download_app_icon', 'blog_feature_download_app_background', 'auction_home_bg_image'];
        $arrayOfBanner = ['shop_banner', 'offer_banner', 'bottom_banner'];
        $mergeArray = array_merge($arrayOfCompaniesValue, $arrayOfBanner);

        $config = json_decode($data['value'], true);
        if (in_array($name, $mergeArray)) {
            $folderName = in_array($name, $arrayOfCompaniesValue) ? 'company' : 'shop';
            $value = isset($config['image_name']) ? $config : ['image_name' => $data['value'], 'storage' => 'public'];
            $config = storageLink($folderName, $value['image_name'], $value['storage']);
        }

        if ($name == 'company_reliability') {
            $result = [];
            foreach ($config as $key => $configValue) {
                $value = isset($configValue['image']) && is_array($configValue['image']) ? $configValue['image'] : (['image_name' => '', 'storage' => 'public']);
                $configValue['image_full_url'] = storageLink('company-reliability', $value['image_name'], $value['storage']);
                $result[] = $configValue;
            }

            return $result;
        }

        if ($name == 'auction_commitments') {
            $result = [];
            foreach ($config as $key => $configValue) {
                $value = isset($configValue['image']) && is_array($configValue['image']) ? $configValue['image'] : (['image_name' => '', 'storage' => 'public']);
                $configValue['image_full_url'] = storageLink('auction-commitments', $value['image_name'], $value['storage']);
                $result[] = $configValue;
            }

            return $result;
        }

        if (is_null($config)) {
            $config = $data['value'];
        }

        return $config;
    }
}

if (! function_exists('storageDataProcessing')) {
    function storageDataProcessing($name, $value)
    {
        $arrayOfCompaniesValue = ['company_web_logo', 'company_mobile_logo', 'company_footer_logo', 'company_fav_icon', 'loader_gif'];
        if (in_array($name, $arrayOfCompaniesValue)) {
            if (! is_array($value)) {
                return storageLink('company', $value, 'public');
            } else {
                return storageLink('company', $value['image_name'], $value['storage']);
            }
        } else {
            return $value;
        }
    }
}

if (! function_exists('imagePathProcessing')) {
    function imagePathProcessing($imageData, $path): array|string|null
    {
        if ($imageData) {
            $imageData = is_string($imageData) ? $imageData : (array) $imageData;
            $imageArray = [
                'image_name' => is_array($imageData) ? $imageData['image_name'] : $imageData,
                'storage' => $imageData['storage'] ?? 'public',
            ];

            return storageLink($path, $imageArray['image_name'], $imageArray['storage']);
        }

        return null;
    }
}

if (! function_exists('storageLink')) {
    function storageLink($path, $data, $type): string|array
    {
        if ($type == 's3' && config('filesystems.storage_default') == 's3') {
            $fullPath = ltrim($path.'/'.$data, '/');
            if (fileCheck(disk: 's3', path: $fullPath) && ! empty($data)) {
                return [
                    'key' => $data,
                    'path' => Storage::disk('s3')->url($fullPath),
                    'status' => 200,
                ];
            }
        } else {
            if (fileCheck(disk: 'public', path: $path.'/'.$data) && ! empty($data)) {
                $resultPath = asset('storage/app/public/'.$path.'/'.$data);
                if (DOMAIN_POINTED_DIRECTORY == 'public') {
                    $resultPath = asset('storage/'.$path.'/'.$data);
                }

                return [
                    'key' => $data,
                    'path' => $resultPath,
                    'status' => 200,
                ];
            }
        }

        return [
            'key' => $data,
            'path' => null,
            'status' => 404,
        ];
    }
}

if (! function_exists('storageLinkForGallery')) {
    function storageLinkForGallery($path, $type): ?string
    {
        if ($type == 's3' && config('filesystems.storage_default') == 's3') {
            $fullPath = ltrim($path, '/');
            if (fileCheck(disk: 's3', path: $fullPath)) {
                return Storage::disk('s3')->url($fullPath);
            }
        } else {
            if (fileCheck(disk: 'public', path: $path)) {
                if (DOMAIN_POINTED_DIRECTORY == 'public') {
                    $result = str_replace('storage/app/public', 'storage', 'storage/app/public/'.$path);
                } else {
                    $result = 'storage/app/public/'.$path;
                }

                return asset($result);
            }
        }

        return null;
    }
}

if (! function_exists('fileCheck')) {
    function fileCheck($disk, $path): bool
    {
        return FileExistenceCache::exists(disk: $disk, path: $path);
    }
}

if (! function_exists('getLoginConfig')) {
    function getLoginConfig($key): string|object|array|null
    {
        return app(LoginSetupService::class)->getValueByKey(key: $key);
    }
}

if (! function_exists('getActiveAIProviderConfig')) {
    function getActiveAIProviderConfig(): ?array
    {
        return app(AISettingService::class)->getCachedActiveProviderSummary();
    }
}

if (! function_exists('getAIGenerateRemainingCount')) {
    function getAIGenerateRemainingCount(): int
    {
        return class_exists(AIUsageManagerService::class)
            ? app(AIUsageManagerService::class)->getGenerateRemainingCount()
            : 0;
    }
}

if (! function_exists('getCustomerFromQuery')) {
    function getCustomerFromQuery()
    {
        $customerId = auth('customer')->id();

        if ($customerId === null) {
            return null;
        }

        return RequestMemo::remember(key: 'settings:customer:'.$customerId, resolver: fn () => User::find($customerId));
    }
}

if (! function_exists('getFCMTopicListToSubscribe')) {
    function getFCMTopicListToSubscribe(): array
    {
        $businessModuleTopics = array_values(array_filter(array_map(
            fn (string $moduleKey): ?string => config('business_modules.modules.'.$moduleKey.'.customer_push_topic'),
            array_keys(businessModuleManager()->available()),
        )));
        $topics = [...$businessModuleTopics, 'maintenance_mode_start_user_app', LanguageChangeNotifyService::TOPIC];

        return array_merge((session('customer_fcm_topic') ?? []), $topics);
    }
}

if (! function_exists('checkDateFormatInMDY')) {
    function checkDateFormatInMDY($date): bool
    {
        try {
            Carbon::createFromFormat('m/d/Y', trim($date))->startOfDay();
        } catch (InvalidFormatException|ErrorException|TypeError) {
            return false;
        }

        return true;
    }
}

if (! function_exists('checkDateFormatInMDYAndTime')) {
    function checkDateFormatInMDYAndTime($dateTime): bool
    {
        try {
            Carbon::createFromFormat('m/d/Y h:i:s A', $dateTime);
        } catch (InvalidFormatException|ErrorException) {
            return false;
        }

        return true;
    }
}

if (! function_exists('checkTimeFormatInRequestTime')) {
    function checkTimeFormatInRequestTime($time): bool
    {
        try {
            Carbon::createFromFormat('h:i:s A', $time);
        } catch (InvalidFormatException|ErrorException) {
            return false;
        }

        return true;
    }
}

if (! function_exists('getColorNameByCode')) {
    function getColorNameByCode($code)
    {
        return app(ColorService::class)->getCachedNameMap()[$code] ?? null;
    }
}

if (! function_exists('checkServerUploadMaxFileSizeInMB')) {
    function checkServerUploadMaxFileSizeInMB(?int $maxLimit = 25): int
    {
        $size = ini_get('upload_max_filesize');
        $unit = strtoupper(substr($size, -1));
        $num = (int) $size;

        $uploadMaxFileSizeInKB = match (true) {
            $unit === 'G' => $num * 1024 * 1024,
            $unit === 'M' => $num * 1024,
            $unit === 'K' => $num,
            is_numeric($unit) => ceil($num / 1024),
            default => 2048,
        };

        $maximumUploadSize = max($uploadMaxFileSizeInKB, 2048);

        return min($maximumUploadSize, $maxLimit * 1024);
    }
}

if (! function_exists('getStoreTempResponse')) {
    function getStoreTempResponse($response): void
    {
        $folder = base_path('storage/app/temp-note');
        $counterFile = $folder.'/temp-note-counter.txt';

        is_dir($folder) || mkdir($folder, 0777, true);

        $serial = (int) @file_get_contents($counterFile) + 1;
        file_put_contents($counterFile, $serial);

        $data = '<?php return '.var_export($response, true).';';
        file_put_contents("$folder/temp-note-$serial.php", $data);
    }
}

if (! function_exists('getDemoModeFormButton')) {
    function getDemoModeFormButton($type = ''): string
    {
        $result = '';
        if ($type == 'class') {
            $result = config('app.mode') != 'demo' ? '' : 'call-demo-alert';
        } elseif ($type == 'button') {
            $result = config('app.mode') != 'demo' ? 'submit' : 'button';
        }

        return $result;
    }
}

if (! function_exists('showDemoModeInputValue')) {
    function showDemoModeInputValue($value = null): ?string
    {
        return config('app.mode') != 'demo' ? $value : '';
    }
}

if (! function_exists('envFileValue')) {
    function envFileValue(string $key, mixed $default = null): mixed
    {
        $values = RequestMemo::remember(key: Helpers::ENV_FILE_VALUES_MEMO_KEY, resolver: function (): array {
            $values = [];
            $file = app()->environmentFilePath();
            if (is_file($file)) {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                        continue;
                    }
                    [$k, $v] = explode('=', $line, 2);
                    $values[trim($k)] = trim(trim($v), "\"'");
                }
            }

            return $values;
        });

        return ($values[$key] ?? '') !== '' ? $values[$key] : $default;
    }
}

if (! function_exists('isSoftwareUpdateUnfinished')) {
    function isSoftwareUpdateUnfinished(): bool
    {
        return app(SoftwareUpdateService::class)->isUpdateUnfinished(installedVersion: envFileValue('SOFTWARE_VERSION'));
    }
}
