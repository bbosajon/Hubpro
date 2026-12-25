<?php

namespace App\Traits;

use Exception;
use Illuminate\Support\Facades\File;

trait AddonHelper
{
    public function get_addons(): array
    {
        $dir = 'Modules';
        $directories = self::getDirectories($dir);
        $addons = [];
        foreach ($directories as $directory) {
            $sub_dirs = self::getDirectories('Modules/'.$directory);
            if (in_array('Addon', $sub_dirs)) {
                $addons[] = 'Modules/'.$directory;
            }
        }

        $array = [];
        foreach ($addons as $item) {
            $full_data = include $item.'/Addon/info.php';
            $array[] = [
                'addon_name' => $full_data['name'],
                'software_id' => $full_data['software_id'],
                'is_published' => $full_data['is_published'],
            ];
        }

        return $array;
    }

    public function getAddonAdminRoutes(): array
    {
        return getAddonAdminRouteGroups();
    }

    public function getPaymentPublishStatus(): int
    {
        return getPaymentGatewaysPublishedStatus();
    }

    public function getDirectories(string $path): array
    {
        $module_dir = base_path('Modules');

        try {
            if (! File::exists($module_dir)) {
                File::makeDirectory($module_dir);
                File::chmod($module_dir, 0777);
            }
        } catch (Exception $exception) {
            report($exception);
        }

        $directories = [];
        $items = scandir(base_path($path));
        foreach ($items as $item) {
            if ($item != '.' && $item != '..' && is_dir(base_path($path.'/'.$item))) {
                $directories[] = $item;
            }
        }

        return $directories;
    }

    public function getModuleNameList(): array
    {
        $moduleFileJsonData = [];
        $modulesStatusesFile = base_path('modules_statuses.json');
        if (File::exists($modulesStatusesFile)) {
            $moduleFileJsonData = json_decode(File::get($modulesStatusesFile), true);
        }

        return $moduleFileJsonData;
    }
}
