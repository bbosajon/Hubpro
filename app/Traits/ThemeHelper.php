<?php

namespace App\Traits;

use Throwable;

trait ThemeHelper
{
    private static array $themeRoutesByTheme = [];

    public function getThemeRoutesArray(): array
    {
        $theme = theme_root_path();

        if ($theme === 'default') {
            return [];
        }

        if (! isset(self::$themeRoutesByTheme[$theme])) {
            $routesFile = base_path((DOMAIN_POINTED_DIRECTORY == 'public' ? 'public' : 'resources').'/themes/'.$theme.'/public/addon/theme_routes.php');

            try {
                self::$themeRoutesByTheme[$theme] = is_file($routesFile) ? include $routesFile : [];
            } catch (Throwable $exception) {
                self::$themeRoutesByTheme[$theme] = [];
            }
        }

        return self::$themeRoutesByTheme[$theme];
    }
}
