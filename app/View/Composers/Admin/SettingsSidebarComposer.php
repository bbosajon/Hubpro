<?php

namespace App\View\Composers\Admin;

use App\Enums\BusinessModule;
use App\Utils\Helpers;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class SettingsSidebarComposer
{
    private const PAGES_AND_MEDIA_PATTERNS = [
        'admin/settings/pages-and-media/list',
        'admin/settings/pages-and-media/page*',
        'admin/settings/pages-and-media/add',
        'admin/settings/pages-and-media/update',
        'admin/settings/pages-and-media/privacy-policy',
        'admin/settings/pages-and-media/about-us',
        'admin/settings/helpTopic/index',
        'admin/settings/pages-and-media/features-section',
        'admin/settings/pages-and-media/company-reliability',
        'admin/settings/wholesale/pages-and-media*',
        'admin/settings/auction/hero-section',
        'admin/settings/auction/company-reliability',
    ];

    private const SLUG_PATTERN = '/[^a-z0-9\-]+/i';

    public function compose(View $view): void
    {
        $isTaxAvailable = function_exists('getCheckAddonPublishedStatus') && getCheckAddonPublishedStatus(moduleName: 'TaxModule');
        $taxRoutes = $isTaxAvailable ? $this->taxRoutes() : [];

        $themeRoutes = config('get_theme_routes') ?: [];
        $themeMenu = $this->themeMenu(themeRoutes: $themeRoutes);

        $view->with([
            'v2Tax' => $isTaxAvailable,
            'v2TaxRoutes' => $taxRoutes,
            'v2TaxActive' => in_array(true, array_column($taxRoutes, 'isOn'), true),
            'v2Ai' => function_exists('getCheckAddonPublishedStatus') && getCheckAddonPublishedStatus(moduleName: 'AI'),
            'v2ContentWholesale' => Route::has('admin.settings.wholesale.pages-and-media.index')
                && businessModuleManager()->isAvailableInPanel(BusinessModule::WHOLESALE),
            'v2ContentAuction' => Route::has('admin.settings.auction.company-reliability')
                && function_exists('getCheckAddonPublishedStatus')
                && getCheckAddonPublishedStatus(moduleName: 'Auction')
                && getWebConfig(name: 'auction_feature_status'),
            'v2ContentRetail' => theme_root_path() == 'default',
            'v2PagesActive' => request()->is(self::PAGES_AND_MEDIA_PATTERNS),
            'v2ThemeRoutes' => $themeRoutes,
            'v2ThemeMenu' => $themeMenu,
            'v2AddonMenu' => $this->addonMenu(),
        ]);
    }

    private function taxRoutes(): array
    {
        $rows = include base_path('Modules/TaxModule/Addon/tax_routes.php');

        return array_map(fn (array $row): array => $row + [
            'isOn' => (bool) (strstr(request()->url(), $row['path'])
                || (! empty($row['active_patterns']) && request()->is($row['active_patterns']))),
        ], $rows);
    }

    private function themeMenu(array $themeRoutes): array
    {
        $menu = [];

        foreach (($themeRoutes['route_list'] ?? []) as $route) {
            if (! isset($route['module_permission']) || ! Helpers::module_permission_check($route['module_permission'])) {
                continue;
            }

            $slug = $this->slug('theme-'.$route['name']);
            $subs = [];
            $isActive = $this->isPathActive($route['path']);

            foreach (($route['route_list'] ?? []) as $sub) {
                $isSubActive = $this->isPathActive($sub['path']);
                $subs[] = $sub + [
                    'slug' => $slug.'-'.$this->slug($sub['name']),
                    'isActive' => $isSubActive,
                ];
                $isActive = $isActive || $isSubActive;
            }

            $menu[] = $route + ['slug' => $slug, 'isActive' => $isActive, 'subs' => $subs];
        }

        return $menu;
    }

    private function addonMenu(): array
    {
        $menu = [];

        foreach ((config('addon_admin_routes') ?: []) as $group) {
            foreach ($group as $route) {
                $menu[] = $route + [
                    'slug' => 'addon-'.$this->slug($route['name']),
                    'isActive' => (bool) strstr(request()->url(), $route['path']),
                ];
            }
        }

        return $menu;
    }

    private function isPathActive(string $path): bool
    {
        return request()->is($path) || request()->is($path.'*');
    }

    private function slug(string $name): string
    {
        return preg_replace(self::SLUG_PATTERN, '-', strtolower($name));
    }
}
