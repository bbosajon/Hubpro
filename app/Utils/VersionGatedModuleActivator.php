<?php

namespace App\Utils;

use Nwidart\Modules\Activators\FileActivator;
use Nwidart\Modules\Module;

class VersionGatedModuleActivator extends FileActivator
{
    private const ADDON_INFO_FILE = '/Addon/info.php';

    private array $supportedVersions = [];

    public function hasStatus(Module|string $module, bool $status): bool
    {
        $moduleName = $module instanceof Module ? $module->getName() : $module;
        $modulePath = $module instanceof Module ? $module->getPath() : config('modules.paths.modules').DIRECTORY_SEPARATOR.$moduleName;

        if (! $this->isVersionSupported(moduleName: $moduleName, modulePath: $modulePath)) {
            return $status === false;
        }

        return parent::hasStatus($module, $status);
    }

    private function isVersionSupported(string $moduleName, string $modulePath): bool
    {
        if (! array_key_exists($moduleName, $this->supportedVersions)) {
            $installedVersion = $this->installedVersion(modulePath: $modulePath);

            $isVersionSupported = ! function_exists('isAddonVersionSupported')
                || isAddonVersionSupported(moduleName: $moduleName, version: $installedVersion);
            $isUpdatePending = function_exists('isAddonUpdatePending')
                && isAddonUpdatePending(moduleName: $moduleName, version: $installedVersion);

            $this->supportedVersions[$moduleName] = $isVersionSupported && ! $isUpdatePending;
        }

        return $this->supportedVersions[$moduleName];
    }

    private function installedVersion(string $modulePath): mixed
    {
        $infoPath = $modulePath.self::ADDON_INFO_FILE;

        if (! is_file($infoPath)) {
            return null;
        }

        $info = include $infoPath;

        return is_array($info) ? ($info['version'] ?? null) : null;
    }
}
