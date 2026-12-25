<?php

namespace App\Providers;

use Illuminate\Support\Facades\App;
use Illuminate\Support\ServiceProvider;

class ThemeServiceProvider extends ServiceProvider
{
    private const THEMES = ['default', 'theme_aster'];

    public function register(): void
    {
        if (App::runningInConsole()) {
            foreach (self::THEMES as $theme) {
                view()->addLocation(base_path('resources/themes/'.$theme));
            }

            return;
        }

        $path = base_path('resources/themes/'.config('app.theme'));
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include ($path.'/file_names.php'));
        }
        view()->addLocation($path);
    }

    public function boot() {}
}
