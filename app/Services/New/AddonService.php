<?php

namespace App\Services\New;

use App\Traits\ActivationClass;
use FilesystemIterator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

class AddonService
{
    use ActivationClass;

    public const REASON_ADDON_NOT_FOUND = 'addon-not-found';

    public const REASON_ARCHIVE_UNREADABLE = 'archive-unreadable';

    public const REASON_INVALID_ARCHIVE = 'invalid-archive';

    public const REASON_ALREADY_INSTALLED = 'already-installed';

    public const REASON_MODULES_DIRECTORY_NOT_WRITABLE = 'modules-directory-not-writable';

    public const REASON_SERVER_REQUIREMENT_UNMET = 'server-requirement-unmet';

    public const REASON_BUNDLE_EXTRACTION_FAILED = 'bundle-extraction-failed';

    public const REASON_INCOMPATIBLE_VERSION = 'incompatible-version';

    public const REASON_UPDATE_PENDING = 'update-pending';

    public const REASON_INSTALLATION_RECORD_NOT_WRITABLE = 'installation-record-not-writable';

    public const REASON_ADDON_INFO_NOT_WRITABLE = 'addon-info-not-writable';

    public const REASON_MODULE_STATUSES_NOT_WRITABLE = 'module-statuses-not-writable';

    public const REASON_PAYMENTS_IN_PROGRESS = 'payments-in-progress';

    public const NOT_ACTIVATED_INFO = ['purchase_code' => '', 'username' => '', 'is_published' => 0];

    public const RELEASE_INFO_FILE = 'Addon/release-info.php';

    private const ADDON_INFO_FILE = 'Addon/info.php';

    private const ACTIVATION_CONFIG_FILE = 'config/system-addons.php';

    private const MODULES_DIRECTORY = 'Modules';

    private const ADDON_PATH_PATTERN = '#^Modules/[A-Za-z0-9_-]+$#';

    private const BUNDLED_STOREFRONT_ADDON = 'Builder';

    private const HIDDEN_ADDONS = ['Blog', 'TaxModule', 'AI'];

    private const MACOS_METADATA_FOLDER = '__MACOSX';

    private const MODULE_ASSETS_DIRECTORY = 'module-assets';

    private const THUMBNAIL_CANDIDATES = ['module-assets/thumbnail.png', 'public/thumbnail.png'];

    private const GATEWAYS_ADDON = 'Gateways';

    private const UNDECLARED_VERSION_LABEL = '1.0';

    private const GATEWAYS_THUMBNAIL = 'public/assets/backend/media/modules-thumb/gateways-thumbnail.webp';

    private string $bundleFailureDetail = '';

    /** @return array<int, array{path: string, info: array, isVersionSupported: bool, isUpdatePending: bool, isActive: bool, displayVersion: string, supportedVersions: ?string, thumbnailUrl: ?string}> */
    public function getList(): array
    {
        $addons = [];

        foreach ($this->getInstalledPaths() as $path) {
            $info = $this->find(id: $path);

            if ($info !== null) {
                $isVersionSupported = $this->isVersionSupported(path: $path, info: $info);
                $isUpdatePending = $this->isUpdatePending(path: $path, info: $info);

                $addons[] = [
                    'path' => $path,
                    'info' => $info,
                    'isVersionSupported' => $isVersionSupported,
                    'isUpdatePending' => $isUpdatePending,
                    'isActive' => $isVersionSupported && ! $isUpdatePending && ! empty($info['is_published']),
                    'displayVersion' => isset($info['version']) ? (string) $info['version'] : self::UNDECLARED_VERSION_LABEL,
                    'supportedVersions' => getAddonSupportedVersions(moduleName: basename($path)),
                    'thumbnailUrl' => $this->thumbnailUrl(path: $path, info: $info),
                ];
            }
        }

        return $addons;
    }

    public function find(mixed $id): ?array
    {
        if (! $this->isAddonPath($id)) {
            return null;
        }

        $infoPath = $this->infoPath($id);
        $info = file_exists($infoPath) ? include $infoPath : null;

        return is_array($info) ? $info : null;
    }

    /** @return array<string, mixed>|null */
    public function findBy(array $params): ?array
    {
        foreach ($this->getList() as $addon) {
            if ($this->matchesParams($addon['info'], $params)) {
                return $addon['info'];
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function updateBy(array $params, array $data): ?array
    {
        foreach ($this->getList() as $addon) {
            if ($this->matchesParams($addon['info'], $params)) {
                return $this->update(id: $addon['path'], data: $data);
            }
        }

        return null;
    }

    public function exists(array $params): bool
    {
        return $this->findBy(params: $params) !== null;
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    public function create(UploadedFile $archive): array
    {
        $temporaryDirectory = storage_path('app/temp/');

        if (! File::exists($temporaryDirectory)) {
            File::makeDirectory($temporaryDirectory, 0775, true);
        }

        $temporaryPath = $archive->storeAs('temp', $archive->getClientOriginalName());

        $zip = new ZipArchive;

        if ($zip->open(storage_path('app/'.$temporaryPath)) !== true) {
            $this->cleanUpAfterUpload();

            return $this->failed(reason: self::REASON_ARCHIVE_UNREADABLE);
        }

        $addonFolder = $this->resolveAddonFolder($zip);
        $zip->extractTo(storage_path('app/temp'));

        $uploadedInfoPath = storage_path('app/temp/'.$addonFolder.'/Addon/info.php');

        if (! File::exists($uploadedInfoPath)) {
            $zip->close();
            $this->cleanUpAfterUpload();

            return $this->failed(reason: self::REASON_INVALID_ARCHIVE);
        }

        $uploadedInfo = include $uploadedInfoPath;

        if (! $this->isVersionSupported(path: $addonFolder, info: is_array($uploadedInfo) ? $uploadedInfo : [])) {
            $zip->close();
            $this->cleanUpAfterUpload();

            return $this->failed(reason: self::REASON_INCOMPATIBLE_VERSION, detail: (string) getAddonSupportedVersions(moduleName: $addonFolder));
        }

        $modulesPath = base_path(self::MODULES_DIRECTORY);

        if (! File::exists($modulesPath)) {
            File::makeDirectory($modulesPath, 0775, true);
        }

        $installedPath = self::MODULES_DIRECTORY.'/'.$addonFolder;
        $replacedInfo = null;

        if (File::exists($modulesPath.'/'.$addonFolder)) {
            $installedInfo = $this->find(id: $installedPath) ?? [];

            if ($this->isVersionSupported(path: $installedPath, info: $installedInfo)) {
                $zip->close();
                $this->cleanUpAfterUpload();

                return $this->failed(reason: self::REASON_ALREADY_INSTALLED);
            }

            $replacedInfo = $installedInfo;
            File::deleteDirectory($modulesPath.'/'.$addonFolder);
        }

        if (! is_writable($modulesPath)) {
            @chmod($modulesPath, 0775);
        }

        if (! is_writable($modulesPath) || ! @$zip->extractTo($modulesPath)) {
            $zip->close();
            $this->cleanUpAfterUpload();

            return $this->failed(reason: self::REASON_MODULES_DIRECTORY_NOT_WRITABLE, detail: $modulesPath);
        }

        $zip->close();
        @File::chmod($modulesPath.'/'.$addonFolder.'/Addon', 0777);

        $this->sanitizeExtractedAddon($modulesPath.'/'.$addonFolder);
        $this->publishModuleAssets($addonFolder);
        $this->syncPublicModuleLinks();

        if ($replacedInfo !== null) {
            $this->restoreActivation(path: $installedPath, replacedInfo: $replacedInfo);
        }

        if ($addonFolder === self::BUNDLED_STOREFRONT_ADDON) {
            $this->extractStorefrontBundle();
        }

        $isRecorded = $this->recordInstallation(path: $installedPath);
        $this->registerModuleStatus(addonFolder: $addonFolder, installedPath: $installedPath);
        forgetAddonPublishedStatuses();
        $this->cleanUpAfterUpload();

        return $isRecorded ? $this->succeeded() : $this->installationRecordFailure();
    }

    public function update(mixed $id, array $data): ?array
    {
        $info = $this->find(id: $id);

        if ($info === null) {
            return null;
        }

        $info = array_merge($info, $data);

        return $this->writeInfo(path: $id, info: $info) === self::REASON_ADDON_INFO_NOT_WRITABLE ? null : $info;
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    public function updateStatus(mixed $id, bool $status, bool $hasPaymentsInProgress = false): array
    {
        $info = $this->find(id: $id);

        if ($info === null) {
            return $this->failed(reason: self::REASON_ADDON_NOT_FOUND);
        }

        if (! $status && $hasPaymentsInProgress) {
            return $this->failed(reason: self::REASON_PAYMENTS_IN_PROGRESS);
        }

        if ($status && ! $this->isVersionSupported(path: $id, info: $info)) {
            return $this->failed(reason: self::REASON_INCOMPATIBLE_VERSION, detail: (string) getAddonSupportedVersions(moduleName: basename($id)));
        }

        if ($status && $this->isUpdatePending(path: $id, info: $info)) {
            return $this->failed(reason: self::REASON_UPDATE_PENDING);
        }

        $info['is_published'] = $status ? 1 : 0;
        $writeFailure = $this->writeInfo(path: $id, info: $info);

        if ($writeFailure === self::REASON_ADDON_INFO_NOT_WRITABLE) {
            return $this->writeFailure(reason: $writeFailure, path: $id);
        }

        $isAlwaysOn = in_array(basename($id), getAlwaysOnAddons(), true);

        if (($status || ! $isAlwaysOn) && ! $this->writeModuleStatus(addonFolder: basename($id), isEnabled: $status)) {
            $info['is_published'] = $status ? 0 : 1;
            $this->writeInfo(path: $id, info: $info);

            return $this->writeFailure(reason: self::REASON_MODULE_STATUSES_NOT_WRITABLE, path: $id);
        }

        if ($status) {
            $this->runMigrations(path: $id);
        }

        if (($info['name'] ?? '') === self::BUNDLED_STOREFRONT_ADDON) {
            if (! $status) {
                $this->removeStorefrontBundle();
            } else {
                $bundle = $this->activateStorefrontBundle();

                if (! $bundle['status']) {
                    $info['is_published'] = 0;
                    $this->writeInfo(path: $id, info: $info);

                    return $bundle;
                }
            }
        }

        $this->clearCompiledFiles();

        return $writeFailure === null ? $this->succeeded() : $this->writeFailure(reason: $writeFailure, path: $id);
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    public function completeInstallation(string $id): array
    {
        $ownReleaseFailure = $this->applyShippedReleaseInfo()['failures'][trim($id, '/')] ?? null;

        if ($ownReleaseFailure !== null) {
            return $ownReleaseFailure;
        }

        $this->enableMissingAlwaysOnModules();
        $info = $this->find(id: $id);

        if ($info === null) {
            return $this->failed(reason: self::REASON_ADDON_NOT_FOUND);
        }

        if (! $this->isVersionSupported(path: $id, info: $info)) {
            return $this->failed(reason: self::REASON_INCOMPATIBLE_VERSION, detail: (string) getAddonSupportedVersions(moduleName: basename($id)));
        }

        $addonFolder = basename($id);
        $previousInstallation = getAddonInstallationRecords(refresh: true)[$addonFolder] ?? null;

        $this->publishModuleAssets($addonFolder);
        $this->syncPublicModuleLinks();

        if ($previousInstallation !== null) {
            $this->restoreActivation(path: $id, replacedInfo: $previousInstallation);
        } elseif (! empty($info['is_published'])) {
            $this->runMigrations(path: $id);
        }

        if ($addonFolder === self::BUNDLED_STOREFRONT_ADDON && ! empty($this->find(id: $id)['is_published'])) {
            $bundle = $this->activateStorefrontBundle();

            if (! $bundle['status']) {
                return $bundle;
            }
        }

        $isRecorded = $this->recordInstallation(path: $id);
        $this->clearCompiledFiles();

        return $isRecorded ? $this->succeeded() : $this->installationRecordFailure();
    }

    public function updateWhere(array $params, array $data): int
    {
        $affected = 0;

        foreach ($this->getList() as $addon) {
            if ($this->matchesParams($addon['info'], $params)) {
                $this->update(id: $addon['path'], data: $data);
                $affected++;
            }
        }

        return $affected;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        return $this->updateWhere(params: $params, data: $data) > 0;
    }

    /** @return array{active: int, inactive: int} */
    public function getStatusCounts(): array
    {
        $counts = ['active' => 0, 'inactive' => 0];

        foreach ($this->getList() as $addon) {
            $counts[$addon['isActive'] ? 'active' : 'inactive']++;
        }

        return $counts;
    }

    public function delete(mixed $id): bool
    {
        if ($this->find(id: $id) === null) {
            return false;
        }

        $directory = realpath(base_path(trim($id, '/')));

        if ($directory === false || dirname($directory) !== realpath(base_path(self::MODULES_DIRECTORY))) {
            return false;
        }

        if (basename($directory) === 'Gateways') {
            copy(base_path('app/Traits/Payment.txt'), base_path('app/Traits/Payment.php'));
        }

        if (! File::deleteDirectory($directory)) {
            return false;
        }

        $this->syncPublicModuleLinks();
        forgetAddonPublishedStatuses();

        return true;
    }

    /** @return array{status: int, activationUrl: string, reason: ?string, detail: string} */
    public function activateByDomain(string $path, string $username, string $purchaseCode): array
    {
        $info = $this->find(id: $path);

        $response = Http::post(base64_decode('aHR0cHM6Ly9jaGVjay42YW10ZWNoLmNvbS9hcGkvdjEvYWN0aXZhdGlvbi1jaGVjaw=='), [
            base64_decode('dXNlcm5hbWU=') => $username,
            base64_decode('cHVyY2hhc2Vfa2V5') => $purchaseCode,
            base64_decode('c29mdHdhcmVfaWQ=') => $info['software_id'] ?? null,
            base64_decode('ZG9tYWlu') => $this->getCurrentDomain(),
        ])->json();

        $status = isset($response['active']) ? (int) (base64_decode($response['active']) ?? 1) : 0;

        $writeFailure = ! $status || $info === null ? null : $this->writeInfo(path: $path, info: array_merge($info, [
            'is_published' => 1,
            'username' => $username,
            'purchase_code' => $purchaseCode,
        ]));
        $recordFailure = $writeFailure === null ? null : $this->writeFailure(reason: $writeFailure, path: $path);

        return [
            'status' => $status,
            'reason' => $recordFailure['reason'] ?? null,
            'detail' => $recordFailure['detail'] ?? '',
            'activationUrl' => base64_decode('aHR0cHM6Ly9hY3RpdmF0aW9uLjZhbXRlY2guY29t')
                .'?username='.$username
                .'&purchase_code='.$purchaseCode
                .'&domain='.url('/').'&',
        ];
    }

    /** @return array{status: int, message: string} */
    public function activateByPurchaseKey(array $data): array
    {
        $response = $this->getRequestConfig(
            username: $data['username'],
            purchaseKey: $data['purchase_key'],
            softwareId: $data['software_id'] ?? SOFTWARE_ID,
            softwareType: $data['software_type'] ?? base64_decode('cHJvZHVjdA=='),
            name: $data['name'] ?? null,
            identifier: $data['email'] ?? null,
        );

        $this->updateActivationConfig(app: $data['addon_name'] ?? null, response: $response);

        return [
            'status' => (int) ($response['active'] ?? 0),
            'message' => $response['message'] ?? '',
        ];
    }

    private function getCurrentDomain(): string
    {
        return str_replace(['http://', 'https://', 'www.'], '', url('/'));
    }

    public function recordShippedVersions(): bool
    {
        $records = getAddonInstallationRecords(refresh: true);

        foreach (glob(getAddonModulePath(moduleName: '*', relativePath: 'Addon/info.php')) ?: [] as $infoPath) {
            $moduleName = basename(dirname($infoPath, 2));

            if (isset($records[$moduleName])) {
                continue;
            }

            $info = include $infoPath;
            $releaseInfo = $this->readReleaseInfo(releaseInfoPath: dirname($infoPath, 2).'/'.self::RELEASE_INFO_FILE);

            if (is_array($info)) {
                $records[$moduleName] = addonInstallationRecord(info: $releaseInfo === null ? $info : $this->mergeReleaseInfo(releaseInfo: $releaseInfo, installedInfo: $info));
            }
        }

        return writeAddonInstallationRecords(records: $records);
    }

    /** @return array{status: bool, reason: ?string, detail: string, appliedPaths: array<int, string>, failures: array<string, array{status: bool, reason: ?string, detail: string}>} */
    public function applyShippedReleaseInfo(): array
    {
        $appliedPaths = [];
        $failures = [];

        foreach (glob(base_path(self::MODULES_DIRECTORY.'/*/'.self::RELEASE_INFO_FILE)) ?: [] as $releaseInfoPath) {
            $path = self::MODULES_DIRECTORY.'/'.basename(dirname($releaseInfoPath, 2));
            $releaseInfo = $this->readReleaseInfo(releaseInfoPath: $releaseInfoPath);

            if (! $this->isAddonPath($path) || $releaseInfo === null) {
                continue;
            }

            $writeFailure = $this->writeReleaseInfo(path: $path, releaseInfo: $releaseInfo);

            if ($writeFailure !== null) {
                $failures[$path] = $this->writeFailure(reason: $writeFailure, path: $path);

                continue;
            }

            File::delete($releaseInfoPath);
            $appliedPaths[] = $path;
        }

        $firstFailure = reset($failures) ?: $this->succeeded();

        return [...$firstFailure, 'appliedPaths' => $appliedPaths, 'failures' => $failures];
    }

    public function deactivateShippedAddons(): bool
    {
        foreach ($this->shippedInfoPaths() as $infoPath) {
            $info = include $infoPath;

            if (is_array($info) && ! $this->exportToFile(filePath: $infoPath, data: array_merge($info, self::NOT_ACTIVATED_INFO))) {
                return false;
            }
        }

        return true;
    }

    public function convertShippedAddonsToReleaseInfo(): bool
    {
        foreach ($this->shippedInfoPaths() as $infoPath) {
            $info = include $infoPath;
            $releaseInfoPath = dirname($infoPath, 2).'/'.self::RELEASE_INFO_FILE;

            if (is_array($info) && ! $this->exportToFile(filePath: $releaseInfoPath, data: array_diff_key($info, self::NOT_ACTIVATED_INFO))) {
                return false;
            }

            if (! File::delete($infoPath)) {
                return false;
            }
        }

        return true;
    }

    public function deactivateShippedModuleStatuses(): bool
    {
        $statusesFile = getModuleStatusesFile();

        if (! $this->isWritableFile(filePath: $statusesFile)) {
            return false;
        }

        $shippedStatuses = [];

        foreach (getModuleStatuses(refresh: true) as $moduleName => $isEnabled) {
            if (! is_file(base_path(self::MODULES_DIRECTORY.'/'.$moduleName.'/module.json'))) {
                continue;
            }

            $isLicensedAddon = is_file(base_path(self::MODULES_DIRECTORY.'/'.$moduleName.'/'.self::ADDON_INFO_FILE)) && ! in_array($moduleName, getAlwaysOnAddons(), true);
            $shippedStatuses[$moduleName] = ! $isLicensedAddon && $isEnabled === true;
        }

        $isWritten = file_put_contents($statusesFile, json_encode($shippedStatuses, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL) !== false;
        getModuleStatuses(refresh: true);

        return $isWritten;
    }

    public function removeShippedModuleStatuses(): bool
    {
        return ! is_file(getModuleStatusesFile()) || File::delete(getModuleStatusesFile());
    }

    public function writeDefaultActivationConfig(): bool
    {
        return $this->exportToFile(filePath: base_path(self::ACTIVATION_CONFIG_FILE), data: $this->getDefaultAddonsConfig());
    }

    /** @return array<int, string> */
    public function enableMissingAlwaysOnModules(): array
    {
        $enabledPaths = [];
        $statuses = getModuleStatuses(refresh: true);

        foreach (getAlwaysOnAddons() as $moduleName) {
            $path = self::MODULES_DIRECTORY.'/'.$moduleName;
            $isMissing = is_file(base_path($path.'/module.json')) && ! array_key_exists($moduleName, $statuses);

            if ($isMissing && $this->writeModuleStatus(addonFolder: $moduleName, isEnabled: true, keepExistingStatus: true)) {
                $enabledPaths[] = $path;
            }
        }

        forgetAddonPublishedStatuses();

        return $enabledPaths;
    }

    /** @return array<int, string> */
    public function getEnabledMigrationPaths(array $paths): array
    {
        forgetAddonPublishedStatuses();
        $statuses = getModuleStatuses();
        $migrationPaths = [];

        foreach (array_unique($paths) as $path) {
            if (! $this->isAddonPath($path)) {
                continue;
            }

            $moduleName = basename($path);
            $version = $this->find(id: $path)['version'] ?? null;
            $migrationPath = base_path(trim($path, '/').'/database/migrations');
            $isEnabled = ($statuses[$moduleName] ?? false) === true
                && isAddonVersionSupported(moduleName: $moduleName, version: $version)
                && ! isAddonUpdatePending(moduleName: $moduleName, version: $version);

            if ($isEnabled && File::isDirectory($migrationPath)) {
                $migrationPaths[] = $migrationPath;
            }
        }

        return $migrationPaths;
    }

    public function getInstalledPaths(): array
    {
        $paths = [];

        foreach (scandir(base_path(self::MODULES_DIRECTORY)) ?: [] as $entry) {
            if (in_array($entry, ['.', '..', '.DS_Store', ...self::HIDDEN_ADDONS], true)) {
                continue;
            }

            $path = self::MODULES_DIRECTORY.'/'.$entry;

            if (is_dir(base_path($path)) && file_exists($this->infoPath($path))) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    private function isVersionSupported(string $path, array $info): bool
    {
        return isAddonVersionSupported(moduleName: basename($path), version: $info['version'] ?? null);
    }

    private function thumbnailUrl(string $path, array $info): ?string
    {
        foreach (self::THUMBNAIL_CANDIDATES as $candidate) {
            if (is_file(base_path('public/'.$path.'/'.$candidate))) {
                return dynamicAsset(path: $path.'/'.$candidate);
            }
        }

        $configuredThumbnail = isset($info['module_name']) ? config(strtolower($info['module_name']).'.thumbnail') : null;

        if (is_string($configuredThumbnail) && $configuredThumbnail !== '') {
            return $configuredThumbnail;
        }

        return basename($path) === self::GATEWAYS_ADDON ? dynamicAsset(path: self::GATEWAYS_THUMBNAIL) : null;
    }

    private function isUpdatePending(string $path, array $info): bool
    {
        return isAddonUpdatePending(moduleName: basename($path), version: $info['version'] ?? null);
    }

    private function recordInstallation(string $path): bool
    {
        $info = $this->find(id: $path);

        return $info === null || recordAddonInstallation(moduleName: basename($path), info: $info);
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    private function installationRecordFailure(): array
    {
        return $this->failed(reason: self::REASON_INSTALLATION_RECORD_NOT_WRITABLE, detail: getAddonInstallationRecordFile());
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    private function writeFailure(string $reason, string $path): array
    {
        return match ($reason) {
            self::REASON_ADDON_INFO_NOT_WRITABLE => $this->failed(reason: $reason, detail: $this->infoPath($path)),
            self::REASON_MODULE_STATUSES_NOT_WRITABLE => $this->failed(reason: $reason, detail: getModuleStatusesFile()),
            default => $this->installationRecordFailure(),
        };
    }

    private function shippedInfoPaths(): array
    {
        return glob(base_path(self::MODULES_DIRECTORY.'/*/'.self::ADDON_INFO_FILE)) ?: [];
    }

    private function exportToFile(string $filePath, array $data): bool
    {
        return $this->isWritableFile(filePath: $filePath) && file_put_contents($filePath, '<?php return '.var_export($data, true).';') !== false;
    }

    private function isWritableFile(string $filePath): bool
    {
        return is_file($filePath) ? is_writable($filePath) : is_dir(dirname($filePath)) && is_writable(dirname($filePath));
    }

    private function readReleaseInfo(string $releaseInfoPath): ?array
    {
        if (! is_file($releaseInfoPath)) {
            return null;
        }

        $this->forgetCachedInfo(infoPath: $releaseInfoPath);
        $releaseInfo = include $releaseInfoPath;

        return is_array($releaseInfo) ? $releaseInfo : null;
    }

    private function mergeReleaseInfo(array $releaseInfo, ?array $installedInfo): array
    {
        $activation = array_merge(self::NOT_ACTIVATED_INFO, array_intersect_key($installedInfo ?? [], self::NOT_ACTIVATED_INFO));

        return array_merge($installedInfo ?? [], array_diff_key($releaseInfo, self::NOT_ACTIVATED_INFO), $activation);
    }

    private function writeReleaseInfo(string $path, array $releaseInfo): ?string
    {
        $installedInfo = $this->find(id: $path);
        $info = $this->mergeReleaseInfo(releaseInfo: $releaseInfo, installedInfo: $installedInfo);
        $writeFailure = $this->writeInfo(path: $path, info: $info);
        $isUnrecordedNewAddon = $installedInfo === null && hasAddonInstallationRecordFile() && ! isset(getAddonInstallationRecords(refresh: true)[basename($path)]);

        if ($writeFailure === null && $isUnrecordedNewAddon && ! recordAddonInstallation(moduleName: basename($path), info: $info)) {
            return self::REASON_INSTALLATION_RECORD_NOT_WRITABLE;
        }

        return $writeFailure;
    }

    private function syncInstallationActivation(string $path, array $info): bool
    {
        $moduleName = basename($path);
        $installation = getAddonInstallationRecords()[$moduleName] ?? null;
        $isRecordedVersion = $installation !== null && ($installation['version'] ?? null) === (isset($info['version']) ? (string) $info['version'] : null);

        return ! $isRecordedVersion || recordAddonInstallation(moduleName: $moduleName, info: $info);
    }

    private function restoreActivation(string $path, array $replacedInfo): void
    {
        $activation = array_intersect_key($replacedInfo, self::NOT_ACTIVATED_INFO);

        $this->forgetCachedInfo(infoPath: $this->infoPath($path));
        $this->update(id: $path, data: $activation);

        if (! empty($activation['is_published'])) {
            $this->runMigrations(path: $path);
        }
    }

    private function isAddonPath(mixed $path): bool
    {
        return is_string($path) && preg_match(self::ADDON_PATH_PATTERN, trim($path, '/')) === 1;
    }

    private function infoPath(string $path): string
    {
        return base_path(trim($path, '/').'/'.self::ADDON_INFO_FILE);
    }

    private function writeInfo(string $path, array $info): ?string
    {
        $infoPath = $this->infoPath($path);

        if (! $this->exportToFile(filePath: $infoPath, data: $info)) {
            return self::REASON_ADDON_INFO_NOT_WRITABLE;
        }

        $this->forgetCachedInfo(infoPath: $infoPath);

        return $this->syncInstallationActivation(path: $path, info: $info) ? null : self::REASON_INSTALLATION_RECORD_NOT_WRITABLE;
    }

    private function forgetCachedInfo(string $infoPath): void
    {
        clearstatcache(true, $infoPath);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($infoPath, true);
        }
    }

    private function runMigrations(string $path): void
    {
        $migrationsPath = trim($path, '/').'/database/migrations';

        if (File::isDirectory(base_path($migrationsPath))) {
            Artisan::call('migrate', ['--path' => $migrationsPath, '--force' => true]);
        }
    }

    private function clearCompiledFiles(): void
    {
        Artisan::call('optimize:clear');
        Artisan::call('view:clear');
        Artisan::call('queue:restart');
        SoftwareUpdateService::discardCompiledPhpCache();
        forgetAddonPublishedStatuses();
    }

    private function registerModuleStatus(string $addonFolder, string $installedPath): void
    {
        $isPublished = ! empty($this->find(id: $installedPath)['is_published']);

        $this->writeModuleStatus(addonFolder: $addonFolder, isEnabled: $isPublished, keepExistingStatus: ! $isPublished);
    }

    private function writeModuleStatus(string $addonFolder, bool $isEnabled, bool $keepExistingStatus = false): bool
    {
        $handle = @fopen(getModuleStatusesFile(), 'c+');

        if ($handle === false) {
            return false;
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                return false;
            }

            $contents = (string) stream_get_contents($handle);
            $statuses = trim($contents) === '' ? [] : json_decode($contents, true);

            if (! is_array($statuses)) {
                return false;
            }

            $isUnchanged = ($statuses[$addonFolder] ?? null) === $isEnabled;
            $isKept = $keepExistingStatus && array_key_exists($addonFolder, $statuses);

            if ($isUnchanged || $isKept) {
                return true;
            }

            $statuses[$addonFolder] = $isEnabled;

            return ftruncate($handle, 0)
                && rewind($handle)
                && fwrite($handle, json_encode($statuses, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL) !== false
                && fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function resolveAddonFolder(ZipArchive $zip): string
    {
        $firstEntryFolder = explode('/', $zip->getNameIndex(0))[0];

        if ($firstEntryFolder !== self::MACOS_METADATA_FOLDER) {
            return explode('.', $firstEntryFolder)[0];
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (! str_contains($zip->getNameIndex($index), self::MACOS_METADATA_FOLDER)) {
                return explode('/', $zip->getNameIndex($index))[0];
            }
        }

        return explode('.', $firstEntryFolder)[0];
    }

    private function cleanUpAfterUpload(): void
    {
        if (File::exists(base_path(self::MODULES_DIRECTORY.'/'.self::MACOS_METADATA_FOLDER))) {
            File::deleteDirectory(base_path(self::MODULES_DIRECTORY.'/'.self::MACOS_METADATA_FOLDER));
        }

        if (File::isDirectory(storage_path('app/temp'))) {
            File::cleanDirectory(storage_path('app/temp'));
        }
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    private function activateStorefrontBundle(): array
    {
        $issues = $this->storefrontBundleRequirementIssues();

        if ($issues !== []) {
            return $this->failed(
                reason: self::REASON_SERVER_REQUIREMENT_UNMET,
                detail: $issues[0]['message'].' — '.$issues[0]['fix'],
            );
        }

        if (! $this->extractStorefrontBundle()) {
            Log::error('Builder bundle extraction failed: '.($this->bundleFailureDetail ?: 'unknown'));

            return $this->failed(
                reason: self::REASON_BUNDLE_EXTRACTION_FAILED,
                detail: $this->bundleFailureDetail,
            );
        }

        return $this->succeeded();
    }

    /** @return array<int, array{message: string, fix: string}> */
    private function storefrontBundleRequirementIssues(): array
    {
        $issues = [];

        if (PHP_VERSION_ID < 80100) {
            $issues[] = ['message' => translate('PHP 8.1 or higher is required').' ('.PHP_VERSION.')', 'fix' => translate('Upgrade php from your hosting control panel')];
        }

        foreach (['zip', 'pdo_mysql', 'mbstring', 'fileinfo', 'openssl', 'tokenizer', 'xml', 'ctype', 'bcmath'] as $extension) {
            if (! extension_loaded($extension)) {
                $issues[] = ['message' => translate('Php extension not loaded').": {$extension}", 'fix' => translate('Enable it in php ini or via your hosting panel')];
            }
        }

        if (! extension_loaded('gd') && ! extension_loaded('imagick')) {
            $issues[] = ['message' => translate('No image extension gd or imagick is loaded'), 'fix' => translate('Enable the gd extension in php ini')];
        }

        foreach (['symlink', 'copy', 'unlink', 'rmdir', 'glob', 'realpath'] as $function) {
            if (! function_exists($function)) {
                $issues[] = ['message' => translate('Php function is disabled').": {$function}", 'fix' => translate('Remove it from disable functions in php ini')];
            }
        }

        foreach ([public_path(), base_path('bootstrap/cache'), storage_path(), base_path(self::MODULES_DIRECTORY.'/'.self::BUNDLED_STOREFRONT_ADDON)] as $writablePath) {
            if (is_dir($writablePath) && ! is_writable($writablePath)) {
                $label = str_replace(base_path().DIRECTORY_SEPARATOR, '', $writablePath);
                $issues[] = ['message' => translate('Path is not writable').": {$label}", 'fix' => translate('Grant write permission to the web server user')];
            }
        }

        if (! file_exists($this->storefrontBundlePath())) {
            $issues[] = ['message' => translate('Builder pre built bundle is missing'), 'fix' => translate('Re-upload the addon zip, the bundle appears incomplete')];
        }

        return $issues;
    }

    private function extractStorefrontBundle(): bool
    {
        $this->bundleFailureDetail = '';

        $failure = $this->extractZipTo($this->storefrontBundlePath(), public_path('build'));

        if ($failure !== '') {
            $this->bundleFailureDetail = $failure;

            return false;
        }

        if (! $this->linkPublicBuildToProjectRoot()) {
            $this->bundleFailureDetail = 'could not create the "build" entry at the project root '.base_path()
                .' (required for this docroot). Grant the web-server user write permission to the project root, or enable symlink().';

            return false;
        }

        return true;
    }

    private function removeStorefrontBundle(): void
    {
        $rootLink = base_path('build');

        if (is_link($rootLink)) {
            @unlink($rootLink);
        }

        $bundle = public_path('build');

        if (! is_link($bundle) && File::isDirectory($bundle)) {
            File::deleteDirectory($bundle);
        }
    }

    private function storefrontBundlePath(): string
    {
        return base_path(self::MODULES_DIRECTORY.'/'.self::BUNDLED_STOREFRONT_ADDON.'/resources/dist/build.zip');
    }

    private function linkPublicBuildToProjectRoot(): bool
    {
        $target = public_path('build');

        if (! File::isDirectory($target)) {
            return false;
        }

        if ($this->rebuildProjectRootBuild($target, base_path('build'))) {
            return true;
        }

        Log::warning('Builder: could not create "build" at the project root '.base_path()
            .' — grant the web-server user write permission there (or create the symlink over SSH). public/build was created normally.');

        $rootDocroot = (defined('DOMAIN_POINTED_DIRECTORY') ? DOMAIN_POINTED_DIRECTORY : 'public') !== 'public';

        return ! $rootDocroot;
    }

    private function rebuildProjectRootBuild(string $target, string $link): bool
    {
        try {
            if (is_link($link) || is_file($link)) {
                @unlink($link);
            } elseif (File::isDirectory($link)) {
                File::deleteDirectory($link);
            }

            if (@symlink($target, $link)) {
                return true;
            }

            return File::copyDirectory($target, $link);
        } catch (\Throwable) {
            return false;
        }
    }

    private function extractZipTo(string $zipPath, string $targetDir): string
    {
        if (! file_exists($zipPath)) {
            return 'source bundle not found at '.$zipPath;
        }

        $stagingDir = $targetDir.'_tmp_'.getmypid();

        if (File::isDirectory($stagingDir)) {
            File::deleteDirectory($stagingDir);
        }

        if (! File::makeDirectory($stagingDir, 0755, true, true)) {
            return 'could not create a staging directory next to '.$targetDir.' — the parent directory is not writable by the web-server user';
        }

        $zip = new ZipArchive;
        $opened = $zip->open($zipPath);

        if ($opened !== true) {
            File::deleteDirectory($stagingDir);

            return 'ZipArchive could not open the bundle (error code '.$opened.') — the zip is likely corrupt or truncated; re-upload the addon';
        }

        if (! $zip->extractTo($stagingDir)) {
            $zip->close();
            File::deleteDirectory($stagingDir);

            return 'extraction failed — likely out of disk space or an open_basedir restriction';
        }

        $zip->close();

        if (is_link($targetDir)) {
            @unlink($targetDir);
        } elseif (File::isDirectory($targetDir) && ! File::deleteDirectory($targetDir)) {
            File::deleteDirectory($stagingDir);

            return 'could not remove the existing '.$targetDir.' — its files are owned by a different user than the web server; delete public/build over SSH and retry';
        }

        if (! @rename($stagingDir, $targetDir)) {
            File::deleteDirectory($stagingDir);

            return 'could not move the extracted bundle into '.$targetDir;
        }

        return '';
    }

    protected function syncPublicModuleLinks(): void
    {
        if (DOMAIN_POINTED_DIRECTORY != 'public') {
            return;
        }

        try {
            $this->doSyncPublicModuleLinks();
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function doSyncPublicModuleLinks(): void
    {
        $publicModulesPath = public_path(self::MODULES_DIRECTORY);
        $modulesBasePath = base_path(self::MODULES_DIRECTORY);

        if (is_link($publicModulesPath)) {
            @unlink($publicModulesPath);
        }

        if (! File::isDirectory($publicModulesPath)) {
            File::makeDirectory($publicModulesPath, 0775, true);
        }

        foreach (scandir($publicModulesPath) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $entryPath = $publicModulesPath.DIRECTORY_SEPARATOR.$entry;
            $sourceAssets = $modulesBasePath.DIRECTORY_SEPARATOR.$entry.DIRECTORY_SEPARATOR.'module-assets';

            if ($entry === self::MACOS_METADATA_FOLDER) {
                $this->removePath($entryPath);

                continue;
            }

            if (is_link($entryPath)) {
                @unlink($entryPath);

                continue;
            }

            if (! File::isDirectory($entryPath)) {
                continue;
            }

            $sourceMissing = ! File::isDirectory($sourceAssets);

            if ($sourceMissing) {
                $this->removePath($entryPath.DIRECTORY_SEPARATOR.'module-assets');
            }

            if ($sourceMissing && File::isDirectory($entryPath) && count(scandir($entryPath)) === 2) {
                @rmdir($entryPath);
            }
        }

        foreach (File::directories($modulesBasePath) as $modulePath) {
            $sourceAssets = $modulePath.DIRECTORY_SEPARATOR.'module-assets';

            if (! File::isDirectory($sourceAssets)) {
                continue;
            }

            $moduleStubPath = $publicModulesPath.DIRECTORY_SEPARATOR.basename($modulePath);
            $assetsPath = $moduleStubPath.DIRECTORY_SEPARATOR.'module-assets';

            if (! File::isDirectory($moduleStubPath)) {
                File::makeDirectory($moduleStubPath, 0775, true);
            }

            $this->removePath($assetsPath);

            if (! File::copyDirectory($sourceAssets, $assetsPath)) {
                $this->copyAddonAssetsBestEffort($sourceAssets, $assetsPath);
            }
        }

        $this->clearCompiledFiles();
    }

    private function publishModuleAssets(string $addonFolder): void
    {
        $sourceAssets = base_path(self::MODULES_DIRECTORY.'/'.$addonFolder.'/'.self::MODULE_ASSETS_DIRECTORY);

        if (! File::isDirectory($sourceAssets)) {
            return;
        }

        $publicModulesPath = public_path(self::MODULES_DIRECTORY);

        if (is_link($publicModulesPath)) {
            @unlink($publicModulesPath);
        }

        $publicAssets = $publicModulesPath.'/'.$addonFolder.'/'.self::MODULE_ASSETS_DIRECTORY;

        $this->removePath($publicAssets);
        File::ensureDirectoryExists(dirname($publicAssets), 0775);

        if (! File::copyDirectory($sourceAssets, $publicAssets)) {
            $this->copyAddonAssetsBestEffort($sourceAssets, $publicAssets);
        }
    }

    private function copyAddonAssetsBestEffort(string $source, string $destination): void
    {
        $this->removePath($destination);
        File::makeDirectory($destination, 0775, true);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $target = $destination.DIRECTORY_SEPARATOR.substr($item->getPathname(), strlen($source) + 1);

            if ($item->isDir()) {
                if (is_link($target) || (file_exists($target) && ! is_dir($target))) {
                    @unlink($target);
                }

                if (! is_dir($target)) {
                    @mkdir($target, 0775, true);
                }

                continue;
            }

            if (is_link($target) || is_dir($target)) {
                $this->removePath($target);
            }

            @copy($item->getPathname(), $target);
        }
    }

    private function sanitizeExtractedAddon(string $moduleDir): void
    {
        if (! File::isDirectory($moduleDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($moduleDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isFile() && $item->getFilename() === '.DS_Store') {
                @unlink($item->getPathname());
            }
        }

        foreach (['build', 'build-public'] as $strayBuildDirectory) {
            $strayPath = $moduleDir.'/resources/dist/'.$strayBuildDirectory;

            if (File::isDirectory($strayPath)) {
                File::deleteDirectory($strayPath);
            }
        }
    }

    private function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (File::isDirectory($path)) {
            File::deleteDirectory($path);
        }
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    private function succeeded(): array
    {
        return ['status' => true, 'reason' => null, 'detail' => ''];
    }

    /** @return array{status: bool, reason: ?string, detail: string} */
    private function failed(string $reason, string $detail = ''): array
    {
        return ['status' => false, 'reason' => $reason, 'detail' => $detail];
    }

    private function matchesParams(array $info, array $params): bool
    {
        foreach ($params as $key => $value) {
            $stored = $info[$key] ?? null;

            $isMatch = is_array($value) ? in_array($stored, $value, false) : $stored == $value;

            if (! $isMatch) {
                return false;
            }
        }

        return true;
    }
}
